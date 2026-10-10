using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.Diagnostics;
using System.Drawing;
using System.Linq;
using System.Runtime.InteropServices;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Automation;
using System.Windows.Forms;

namespace EightWest.Desktop
{
    internal sealed class DesktopInputExecutor
    {
        // A newly started target may take this long, within its action's own
        // expiry, to reach its first input-idle state before input is claimed.
        private const int ReadinessMilliseconds = 2000;
        private readonly SessionGate gate;
        private readonly DesktopObserver observer;
        private readonly Func<NativeMethods.Input[], uint> sender;
        private readonly NativeTextInsertion.Sender textSender;
        private readonly HashSet<ushort> heldKeys = new HashSet<ushort>();
        private readonly HashSet<ushort> heldUnicode = new HashSet<ushort>();
        private readonly object heldSync = new object();
        private string heldEpoch;
        private uint heldMouse;
        // Every keyboard/mouse batch, cleanup included, goes through sender. Tests
        // substitute it to observe batches; production always calls SendInput.
        public DesktopInputExecutor(SessionGate gate, DesktopObserver observer, Func<NativeMethods.Input[], uint> sender = null)
            : this(gate, observer, sender, null) { }
        internal DesktopInputExecutor(SessionGate gate, DesktopObserver observer, Func<NativeMethods.Input[], uint> sender,
            NativeTextInsertion.Sender textSender)
        {
            this.gate = gate; this.observer = observer;
            this.sender = sender ?? (events => NativeMethods.SendInput((uint)events.Length, events, Marshal.SizeOf(typeof(NativeMethods.Input))));
            this.textSender = textSender ?? NativeTextInsertion.ReplaceSelection;
            gate.Stopped += (g, r) => ReleaseKeys(g?.epoch);
        }
        public Task<bool> ReviewRequired(DesktopAction action, DesktopObservation observation)
        {
            return observer.Reads.Run(allowed =>
                {
                    if (!allowed()) throw new InvalidOperationException("observation_cancelled");
                    if (action.contract == DesktopContract.ControlVersion) return action.review_decision != "ordinary";
                    try
                    {
                        var json = DesktopReadWorker.Serializer();
                        return json.Deserialize<bool>(DesktopReadProcess.Run(json.Serialize(new DesktopReadRequest {
                            operation = "review", action = action, observation = new DesktopObservation {
                                process_id = observation.process_id, left = observation.left, top = observation.top } }), allowed));
                    }
                    catch (Exception error) when (DesktopActionPreparation.ReadFailure(error) != null) { throw; }
                    catch { return true; } // Keep the legacy unavailable-review result.
                },
                () => gate.Grant?.epoch == action.epoch && gate.CanObserve(DesktopContract.Now));
        }

        // The model's effect string cannot approve itself. Only narrowly recognized
        // local navigation controls bypass the separate native human-review surface.
        public static bool RequiresHumanReview(DesktopAction action, DesktopObservation observation)
        {
            // V2 review is produced by the independent server policy adapter and
            // bound to the exact task, action and real observation. A model cannot
            // supply this decision. Fresh local geometry/password checks still apply.
            if (action.contract == DesktopContract.ControlVersion) return action.review_decision != "ordinary";
            if (action.kind == "focus" || action.kind == "scroll" || action.kind == "navigate") return false;
            if (action.kind == "key")
            {
                if (action.key == "ENTER" || action.key == "BACKSPACE") return true;
                return false;
            }
            if (action.kind == "type")
            {
                try
                {
                    var focused = AutomationElement.FocusedElement;
                    return focused == null || focused.Current.IsPassword || focused.Current.ProcessId != observation.process_id
                        || focused.Current.ControlType != ControlType.Edit
                        || !focused.TryGetCurrentPattern(ValuePattern.Pattern, out var value)
                        || ((ValuePattern)value).Current.IsReadOnly
                        || IsAddressBar(focused) || action.text.Contains("\n") || action.text.Contains("\t");
                }
                catch { return true; }
            }
            if (action.kind == "click" || action.kind == "double_click")
            {
                try
                {
                    var target = AutomationElement.FromPoint(new System.Windows.Point(observation.left + action.x, observation.top + action.y));
                    var current = target.Current;
                    if (current.ProcessId != observation.process_id || current.IsPassword) return true;
                    if (current.ControlType == ControlType.Edit && !IsAddressBar(target)) return false;
                    if (action.kind == "double_click") return true;
                    // Page-controlled labels are not evidence that a button is benign.
                    return true;
                }
                catch { return true; }
            }
            return true;
        }

        private static bool IsAddressBar(AutomationElement element)
        {
            var id = element.Current.AutomationId;
            return id == "addressEditBox" || id == "view_1022";
        }

        public async Task<DesktopResult> Execute(WindowChoice target, DesktopAction action, DesktopObservation previous)
        {
            var result = new DesktopResult { contract = action.contract, session_id = action.session_id, task_id = action.task_id,
                epoch = action.epoch, action_id = action.action_id, state = "refused", finished_at = DesktopContract.Now };
            // A target still starting up is refused before any claim or input,
            // and before the fresh view that the claim relies on.
            if (!await TargetReady(target, action)) { result.reason = "target_not_ready"; return result; }
            // A typed edit is read back from the same focused editor before and
            // after typing. Only counts of the requested text leave each read.
            var typed = action.kind == "type" ? action.text : null;
            // Bind the native focused child before the fresh observation/readback.
            // Unsupported controls retain the existing keyboard delivery path.
            var nativeText = typed == null ? null : NativeTextInsertion.Capture(target.Handle, (uint)target.ProcessId);
            int before = -1, after = -1;
            DesktopObservation fresh; bool review;
            try
            {
                // Fresh facts verify the old observation's geometry; never silently reinterpret
                // coordinates against a moved/resized window or different page.
                fresh = await observer.ObserveAsync(target, false, gate, typed, count => before = count);
                if (!fresh.available || !SessionGate.SameReviewedTarget(previous, fresh, action))
                { result.reason = fresh.reason ?? "target_changed"; return result; }
                review = await ReviewRequired(action, fresh);
            }
            // A bounded read failure before the claim is a truthful refusal. It
            // never escapes to leave the server action claimed with no receipt.
            catch (Exception error) when (DesktopActionPreparation.ReadFailure(error) != null)
            { result.reason = error.Message; return result; }
            var reason = action.contract == DesktopContract.ControlVersion
                ? gate.ClaimReviewed(action, previous, fresh, DesktopContract.Now, review)
                : gate.Claim(action, previous, DesktopContract.Now, review);
            if (reason != null) { result.reason = reason; return result; }
            var delivery = "uncertain";
            try
            {
                switch (action.kind)
                {
                    case "focus":
                        if (!gate.InjectIfActive(action.epoch, DesktopContract.Now, () =>
                        {
                            if (!NativeMethods.SetForegroundWindow(target.Handle) || NativeMethods.GetForegroundWindow() != target.Handle)
                                throw new InvalidOperationException("focus_not_confirmed");
                        }))
                            throw new OperationCanceledException();
                        break;
                    case "click": case "double_click": case "right_click": case "middle_click":
                    case "scroll":
                        await PositionedMouse(action, fresh);
                        break;
                    case "type": await Type(action, action.text, nativeText); break;
                    case "key": await Chord(action, action.key); break;
                    case "navigate":
                        await Chord(action, "CTRL+L"); await Type(action, action.url); await Chord(action, "ENTER"); break;
                    default: throw new InvalidOperationException("unsupported_action");
                }
                delivery = "confirmed";
            }
            catch (OperationCanceledException) { delivery = "stopped"; }
            catch { /* A refused or partially inserted batch is uncertain delivery. */ }
            finally { ReleaseKeys(action.epoch); }
            var verify = typed != null && delivery == "confirmed";
            // OS acceptance of input is not task completion. The server evaluates the
            // post-action observation; missing observation is returned honestly.
            await DesktopActionPreparation.CompleteResult(result, async () =>
            {
                // Allow the target's input queue to process the final key-up
                // before taking a new view; this does not assert completion.
                await Task.Delay(150);
                return await observer.ObserveAsync(target, true, gate, verify ? typed : null, count => after = count);
            }, () => gate.Grant?.epoch == action.epoch && gate.CanObserve(DesktopContract.Now), () => DesktopContract.Now);
            // Delivery alone decides the state; a typed edit's readback only
            // qualifies executed input (A5.3). Uncertain input is never executed.
            result.state = DesktopActionPreparation.InputOutcome(delivery,
                typed == null ? null : DesktopActionPreparation.Readback(before, after), out var qualified);
            result.reason = qualified ?? result.reason;
            return result;
        }

        public async Task<DesktopResult> Select(WindowChoice target, DesktopAction action, DesktopWindowInventory inventory)
        {
            var result = new DesktopResult { contract = action.contract, session_id = action.session_id, task_id = action.task_id,
                epoch = action.epoch, action_id = action.action_id, state = "refused", finished_at = DesktopContract.Now };
            if (target == null || !DesktopObserver.IsDefaultDesktop()
                || !DesktopObserver.Windows().Any(w => w.Handle == target.Handle && w.ProcessId == target.ProcessId && w.Application == target.Application))
            { result.reason = "target_changed"; return result; }
            result.reason = gate.ClaimSelection(action, inventory, DesktopContract.Now);
            if (result.reason != null) return result;
            try
            {
                if (!gate.InjectIfActive(action.epoch, DesktopContract.Now, () =>
                {
                    if (!DesktopObserver.IsDefaultDesktop()) throw new OperationCanceledException();
                    if (NativeMethods.IsIconic(target.Handle)) NativeMethods.ShowWindowAsync(target.Handle, 9);
                    NativeMethods.SetForegroundWindow(target.Handle);
                })) throw new OperationCanceledException();
                await Task.Delay(150);
                if (NativeMethods.GetForegroundWindow() != target.Handle) throw new InvalidOperationException("focus_not_confirmed");
                result.state = "executed";
            }
            catch { result.state = "unknown"; result.reason = "selection_not_confirmed"; }
            return await DesktopActionPreparation.CompleteResult(result, () => observer.ObserveAsync(target, true, gate),
                () => result.state == "executed" && gate.Grant?.epoch == action.epoch && gate.CanObserve(DesktopContract.Now), () => DesktopContract.Now);
        }

        public async Task<DesktopResult> Launch(DesktopAction action, DesktopWindowInventory reviewed,
            Func<Task<DesktopWindowInventory>> capture = null)
        {
            var result = new DesktopResult { contract = action.contract, session_id = action.session_id, task_id = action.task_id,
                epoch = action.epoch, action_id = action.action_id, state = "refused", finished_at = DesktopContract.Now };
            DesktopWindowInventory fresh;
            try
            {
                // The original inventory may have aged during independent review.
                // Only a new bounded OS capture can supply launch-time evidence.
                // The optional delegate is the disposable-fixture test seam; no
                // transport/model value can supply it.
                fresh = await (capture == null ? observer.InventoryAsync(gate) : capture());
            }
            catch (InvalidOperationException error) when (DesktopActionPreparation.ReadFailure(error) != null
                || error.Message == "desktop_locked" || error.Message == "inactive")
            { result.reason = error.Message; result.finished_at = DesktopContract.Now; return result; }
            result.finished_at = DesktopContract.Now;
            result.reason = gate.ClaimLaunch(action, reviewed, fresh, DesktopContract.Now);
            if (result.reason != null) return result;
            try
            {
                // Process metadata reads do not hold the input/Stop lock. The
                // existing injection check below still rechecks this exact task.
                var application = DesktopLaunch.ResolveApplication(action.text, fresh, ReadWindowExecutable);
                if (!gate.InjectIfActive(action.epoch, DesktopContract.Now, () =>
                {
                    if (!DesktopObserver.IsDefaultDesktop()) throw new OperationCanceledException();
                    // This process belongs to the interactive user, outside the finite
                    // terminal job. Literal arguments never pass through cmd/PowerShell.
                    // CreateProcess reports actual elevation requirements without holding
                    // the Stop lock while a shell broker waits for a UAC decision.
                    using (Process.Start(new ProcessStartInfo(application, action.url) { UseShellExecute = false })) { }
                })) throw new OperationCanceledException();
                result.state = "executed"; result.reason = "application_started";
            }
            catch (Win32Exception error) { result.reason = error.NativeErrorCode == 740 ? "elevation_required" : "application_start_failed"; }
            catch (OperationCanceledException) { result.reason = "stopped_before_launch"; }
            catch { result.state = "unknown"; result.reason = "launch_not_confirmed"; }
            result.finished_at = DesktopContract.Now;
            // OS process creation is not proof of a ready window or completed task.
            // The caller must discover and select the resulting real window.
            return result;
        }

        private static string ReadWindowExecutable(DesktopWindow window)
        {
            try
            {
                if (!long.TryParse(window.window, out var handle) || handle <= 0) return null;
                NativeMethods.GetWindowThreadProcessId(new IntPtr(handle), out var owner);
                if (owner != window.process_id) return null;
                using (var process = Process.GetProcessById(window.process_id))
                using (var self = Process.GetCurrentProcess())
                {
                    if (process.SessionId != self.SessionId || !DesktopObserver.IsOrdinaryProcess(process.Id)
                        || !string.Equals(process.ProcessName, window.application, StringComparison.OrdinalIgnoreCase)) return null;
                    var path = process.MainModule?.FileName;
                    return process.HasExited ? null : path;
                }
            }
            catch (Exception error) when (error is ArgumentException || error is InvalidOperationException
                || error is Win32Exception || error is UnauthorizedAccessException)
            { return null; }
        }

        // Readiness, not a delay: WaitForInputIdle returns at once for a process
        // past its first input-idle state and waits only while a newly started
        // target is still initializing. It runs off the UI thread, so Stop and
        // the lease pulse stay live. False only when the bounded wait timed out.
        private static Task<bool> TargetReady(WindowChoice target, DesktopAction action)
        {
            var remaining = (action.expires_at - DesktopContract.Now) * 1000;
            // An expired action is refused by its own claim, before any input.
            if (remaining <= 0) return Task.FromResult(true);
            var wait = (int)Math.Min(ReadinessMilliseconds, remaining);
            return Task.Run(() =>
            {
                try { using (var process = Process.GetProcessById(target.ProcessId)) return process.WaitForInputIdle(wait); }
                // No message loop to wait on (a console window), an exited process or
                // no access: this probe never fails the action. The fresh observation
                // and per-event checks decide instead.
                catch (Exception) { return true; }
            });
        }

        private async Task Send(DesktopAction action, NativeMethods.Input[] events)
        {
            // Yield between every OS input batch so native Stop/takeover can preempt typing.
            await Task.Yield();
            if (action.expires_at <= DesktopContract.Now || !DesktopObserver.IsDefaultDesktop()
                || NativeMethods.GetForegroundWindow().ToInt64().ToString() != action.window)
                throw new OperationCanceledException();
            Inject(action, events);
        }

        // One SendInput batch under the Stop fence; Windows never interleaves other
        // input inside it. A partial insert is uncertain delivery: the inserted
        // downs stay recorded as held, so ReleaseKeys still sends their ups.
        internal void Inject(DesktopAction action, NativeMethods.Input[] events)
        {
            if (!gate.InjectIfActive(action.epoch, DesktopContract.Now, () =>
            {
                lock (heldSync)
                {
                    var inserted = (int)Math.Min(sender(events), (uint)events.Length);
                    if (inserted > 0) heldEpoch = action.epoch;
                    for (var i = 0; i < inserted; i++) Track(events[i]);
                    if (inserted != events.Length) throw new InvalidOperationException("input_refused");
                }
            })) throw new OperationCanceledException();
        }

        private void Track(NativeMethods.Input input)
        {
            if (input.Type == 0)
            {
                heldMouse |= input.Data.Mouse.Flags & 0x002a;
                heldMouse &= ~((input.Data.Mouse.Flags & 0x0054) >> 1);
            }
            if (input.Type == 1 && input.Data.Keyboard.VirtualKey != 0)
            {
                if ((input.Data.Keyboard.Flags & 2) == 0) heldKeys.Add(input.Data.Keyboard.VirtualKey);
                else heldKeys.Remove(input.Data.Keyboard.VirtualKey);
            }
            if (input.Type == 1 && (input.Data.Keyboard.Flags & 4) != 0)
            {
                if ((input.Data.Keyboard.Flags & 2) == 0) heldUnicode.Add(input.Data.Keyboard.Scan);
                else heldUnicode.Remove(input.Data.Keyboard.Scan);
            }
        }

        internal static NativeMethods.Input[] PositionedMouseBatch(DesktopAction action, DesktopObservation observation, System.Drawing.Rectangle screen)
        {
            var x = observation.left + action.x;
            var y = observation.top + action.y;
            if (!screen.Contains(x, y) || screen.Width <= 1 || screen.Height <= 1) throw new InvalidOperationException("outside_screen");
            var events = new List<NativeMethods.Input> { MouseEvent((int)(((long)x - screen.Left) * 65535 / (screen.Width - 1)),
                (int)(((long)y - screen.Top) * 65535 / (screen.Height - 1)), 0, 0x8000 | 0x4000 | 0x0001) };
            if (action.kind == "scroll") events.Add(MouseEvent(0, 0, unchecked((uint)(action.amount * 120)), 0x0800));
            else
            {
                if (action.kind != "click" && action.kind != "double_click" && action.kind != "right_click" && action.kind != "middle_click")
                    throw new InvalidOperationException("unsupported_action");
                var down = action.kind == "right_click" ? 0x0008u : action.kind == "middle_click" ? 0x0020u : 0x0002u;
                for (var i = 0; i < (action.kind == "double_click" ? 2 : 1); i++)
                { events.Add(MouseEvent(0, 0, 0, down)); events.Add(MouseEvent(0, 0, 0, down << 1)); }
            }
            return events.ToArray();
        }
        private static NativeMethods.Input MouseEvent(int x, int y, uint data, uint flags)
            => new NativeMethods.Input { Type = 0, Data = new NativeMethods.InputUnion {
                Mouse = new NativeMethods.MouseInput { X = x, Y = y, Data = data, Flags = flags, Extra = new UIntPtr(NativeMethods.InputTag) } } };

        internal bool TryPositionedMouse(DesktopAction action, DesktopObservation observation)
        {
            var events = PositionedMouseBatch(action, observation, SystemInformation.VirtualScreen);
            var point = new System.Drawing.Point(observation.left + action.x, observation.top + action.y);
            using (var batch = new ControlBarPointerBatch())
            {
                if (!ControlBar.PreparePointer(point)) return false;
                for (var i = 0; i < events.Length; i++) events[i].Data.Mouse.Extra = batch.Tag;
                var delivered = false;
                var inserted = -1;
                ControlBarPointerBatch.Receipt receipt = null;
                // Mouse-only accounting needs the hook receipt: a vetoed partial
                // down was never forwarded, so sending its cleanup up could end
                // the user's bar gesture. Shared Inject/typing stay unchanged.
                Action injectMouse = () =>
                {
                    lock (heldSync)
                    {
                        inserted = (int)Math.Min(sender(events), (uint)events.Length);
                        receipt = batch.Finish(inserted);
                        for (var i = 0; i < inserted; i++)
                        {
                            // Unobserved accepted events retain conservative
                            // held-input cleanup and an uncertain outcome.
                            if (i < receipt.Seen && (receipt.Passed & (1u << i)) == 0) continue;
                            var recorded = events[i];
                            // An unobserved up cannot clear a known/possible
                            // down: closing this batch suppresses late events.
                            if (i >= receipt.Seen) recorded.Data.Mouse.Flags &= ~0x0054u;
                            heldEpoch = action.epoch; Track(recorded);
                        }
                        // Every event witnessed and vetoed is known zero
                        // delivery even if the OS reports fewer insertions.
                        var allVetoed = receipt.Vetoed && receipt.Seen == events.Length && receipt.Passed == 0;
                        if (!allVetoed && (inserted != events.Length || receipt.Seen != inserted)) throw new InvalidOperationException("input_refused");
                        if (!gate.Input.CanInject(action.epoch)) throw new OperationCanceledException();
                        if (!allVetoed && receipt.Passed != (1u << events.Length) - 1) throw new InvalidOperationException("input_refused");
                        delivered = !allVetoed;
                    }
                };
                try
                {
                    if (!gate.InjectIfActive(action.epoch, DesktopContract.Now, injectMouse)) throw new OperationCanceledException();
                }
                catch (Exception error)
                {
                    // Close before diagnostic I/O so a failed sender's late
                    // events cannot enter capture while the log is being written.
                    batch.Dispose();
                    // Log after the injection/session locks have unwound. Do not
                    // swallow the failure, change the result, or retry the click.
                    CompanionDiagnostics.RecordPointer(action.task_id, action.action_id, events.Length,
                        inserted, receipt?.Seen ?? 0, receipt?.Passed ?? 0, receipt?.Vetoed ?? false, error);
                    throw;
                }
                return delivered;
            }
        }

        private async Task PositionedMouse(DesktopAction action, DesktopObservation observation)
        {
            await Task.Yield();
            while (true)
            {
                // Same deadline/desktop/foreground checks as Send, plus the
                // existing Stop/epoch fence while yielding to a user's gesture.
                var foreground = NativeMethods.GetForegroundWindow();
                if (action.expires_at <= DesktopContract.Now || !DesktopObserver.IsDefaultDesktop()
                    || foreground.ToInt64().ToString() != action.window
                    || gate.Grant?.epoch != action.epoch || !gate.CanObserve(DesktopContract.Now))
                    throw new OperationCanceledException();
                // A real user gesture can last longer than one message turn.
                // Never apply the old point after the target moves or changes DPI.
                if (!NativeMethods.GetWindowRect(foreground, out var rect) || rect.Left != observation.left || rect.Top != observation.top
                    || rect.Right - rect.Left != observation.width || rect.Bottom - rect.Top != observation.height
                    || NativeMethods.GetDpiForWindow(foreground) != observation.dpi)
                    throw new OperationCanceledException();
                if (TryPositionedMouse(action, observation)) return;
                await Task.Delay(15);
            }
        }
        internal static NativeMethods.Input KeyEvent(ushort code, bool up, bool unicode)
            => new NativeMethods.Input { Type = 1, Data = new NativeMethods.InputUnion {
                Keyboard = new NativeMethods.KeyboardInput { VirtualKey = unicode ? (ushort)0 : code,
                    Scan = unicode ? code : (ushort)0, Flags = (up ? 2u : 0u) | (unicode ? 4u : 0u), Extra = new UIntPtr(NativeMethods.InputTag) } } };
        // One SendInput batch per character: its down, then its up. A surrogate
        // pair sends both downs, then both ups, so no code point is split. The
        // downs, in order, are exactly the requested text.
        internal static IEnumerable<NativeMethods.Input[]> TextBatches(string text)
        {
            for (var i = 0; i < text.Length; i++)
            {
                if (char.IsHighSurrogate(text[i]) && i + 1 < text.Length && char.IsLowSurrogate(text[i + 1]))
                {
                    yield return new[] { KeyEvent(text[i], false, true), KeyEvent(text[i + 1], false, true),
                        KeyEvent(text[i], true, true), KeyEvent(text[i + 1], true, true) };
                    i++;
                }
                else yield return new[] { KeyEvent(text[i], false, true), KeyEvent(text[i], true, true) };
            }
        }
        private async Task Type(DesktopAction a, string text, NativeTextInsertion.Target native = null)
        {
            if (native != null)
            {
                // Keep the UI/connection pulse running during the bounded send.
                // Once attempted, failure stays uncertain; never type it again.
                await Task.Run(() => NativeTextInsertion.Deliver(gate, a,
                    () => DesktopObserver.IsDefaultDesktop() && native.Current(),
                    () => textSender(native.Editor, text, NativeTextInsertion.TimeoutMilliseconds)));
                return;
            }
            // Expiry, desktop, foreground and the Stop fence are checked before every character.
            foreach (var events in TextBatches(text)) await Send(a, events);
        }
        private async Task Chord(DesktopAction a, string chord)
        {
            var codes = DesktopContract.KeyChord(chord) ?? throw new InvalidOperationException("unsupported_key");
            foreach (var code in codes) await Send(a, new[] { KeyEvent(code, false, false) });
            foreach (var code in codes.Reverse()) await Send(a, new[] { KeyEvent(code, true, false) });
        }
        public void ReleaseKeys(string epoch)
        {
            lock (heldSync)
            {
                if (epoch == null || heldEpoch != epoch) return;
                foreach (var key in heldKeys.ToArray()) sender(new[] { KeyEvent(key, true, false) });
                heldKeys.Clear();
                foreach (var character in heldUnicode.ToArray()) sender(new[] { KeyEvent(character, true, true) });
                heldUnicode.Clear();
                // Releasing a possibly held button is cleanup, never a new click.
                if (heldMouse != 0) sender(new[] { new NativeMethods.Input { Type = 0, Data = new NativeMethods.InputUnion {
                    Mouse = new NativeMethods.MouseInput { Flags = heldMouse << 1, Extra = new UIntPtr(NativeMethods.InputTag) } } } });
                heldMouse = 0;
                heldEpoch = null;
            }
        }
    }
}

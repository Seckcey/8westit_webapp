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
        private readonly SessionGate gate;
        private readonly DesktopObserver observer;
        private readonly HashSet<ushort> heldKeys = new HashSet<ushort>();
        private readonly HashSet<ushort> heldUnicode = new HashSet<ushort>();
        private readonly object heldSync = new object();
        private string heldEpoch;
        private uint heldMouse;
        public DesktopInputExecutor(SessionGate gate, DesktopObserver observer)
        { this.gate = gate; this.observer = observer; gate.Stopped += (g, r) => ReleaseKeys(g?.epoch); }
        public Task<bool> ReviewRequired(DesktopAction action, DesktopObservation observation)
        {
            return observer.Reads.Run(allowed => !allowed() || RequiresHumanReview(action, observation),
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
            DesktopObservation fresh; bool review;
            try
            {
                // Fresh facts verify the old observation's geometry; never silently reinterpret
                // coordinates against a moved/resized window or different page.
                fresh = await observer.ObserveAsync(target, false, gate);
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
                        await MouseMove(action, fresh);
                        for (var i = 0; i < (action.kind == "double_click" ? 2 : 1); i++)
                        {
                            var down = action.kind == "right_click" ? 0x0008u : action.kind == "middle_click" ? 0x0020u : 0x0002u;
                            await Mouse(action, 0, 0, 0, down);
                            await Mouse(action, 0, 0, 0, down << 1);
                        }
                        break;
                    case "scroll":
                        await MouseMove(action, fresh);
                        await Mouse(action, 0, 0, unchecked((uint)(action.amount * 120)), 0x0800);
                        break;
                    case "type": await Type(action, action.text); break;
                    case "key": await Chord(action, action.key); break;
                    case "navigate":
                        await Chord(action, "CTRL+L"); await Type(action, action.url); await Chord(action, "ENTER"); break;
                    default: throw new InvalidOperationException("unsupported_action");
                }
                result.state = "executed";
            }
            catch (OperationCanceledException) { result.state = "unknown"; result.reason = "stopped_during_input"; }
            catch { result.state = "unknown"; result.reason = "input_not_confirmed"; }
            finally { ReleaseKeys(action.epoch); }
            // OS acceptance of input is not task completion. The server evaluates the
            // post-action observation; missing observation is returned honestly.
            return await DesktopActionPreparation.CompleteResult(result, async () =>
            {
                // Allow the target's input queue to process the final key-up
                // before taking a new view; this does not assert completion.
                await Task.Delay(150);
                return await observer.ObserveAsync(target, true, gate);
            }, () => gate.Grant?.epoch == action.epoch && gate.CanObserve(DesktopContract.Now), () => DesktopContract.Now);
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

        public DesktopResult Launch(DesktopAction action, DesktopWindowInventory inventory)
        {
            var result = new DesktopResult { contract = action.contract, session_id = action.session_id, task_id = action.task_id,
                epoch = action.epoch, action_id = action.action_id, state = "refused", finished_at = DesktopContract.Now };
            result.reason = gate.ClaimLaunch(action, inventory, DesktopContract.Now);
            if (result.reason != null) return result;
            try
            {
                if (!gate.InjectIfActive(action.epoch, DesktopContract.Now, () =>
                {
                    if (!DesktopObserver.IsDefaultDesktop()) throw new OperationCanceledException();
                    // This process belongs to the interactive user, outside the finite
                    // terminal job. Literal arguments never pass through cmd/PowerShell.
                    // CreateProcess reports actual elevation requirements without holding
                    // the Stop lock while a shell broker waits for a UAC decision.
                    using (Process.Start(new ProcessStartInfo(action.text, action.url) { UseShellExecute = false })) { }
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

        private async Task Send(DesktopAction action, NativeMethods.Input input)
        {
            // Yield between every OS input event so native Stop/takeover can preempt typing.
            await Task.Yield();
            if (action.expires_at <= DesktopContract.Now || !DesktopObserver.IsDefaultDesktop()
                || NativeMethods.GetForegroundWindow().ToInt64().ToString() != action.window)
                throw new OperationCanceledException();
            if (!gate.InjectIfActive(action.epoch, DesktopContract.Now, () =>
            {
                lock (heldSync)
                {
                    if (NativeMethods.SendInput(1, new[] { input }, Marshal.SizeOf(typeof(NativeMethods.Input))) != 1)
                        throw new InvalidOperationException("input_refused");
                    heldEpoch = action.epoch;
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
            })) throw new OperationCanceledException();
        }

        private async Task MouseMove(DesktopAction action, DesktopObservation observation)
        {
            var screen = SystemInformation.VirtualScreen;
            var x = observation.left + action.x;
            var y = observation.top + action.y;
            if (!screen.Contains(x, y) || screen.Width <= 1 || screen.Height <= 1) throw new InvalidOperationException("outside_screen");
            await Mouse(action, (int)(((long)x - screen.Left) * 65535 / (screen.Width - 1)),
                (int)(((long)y - screen.Top) * 65535 / (screen.Height - 1)), 0, 0x8000 | 0x4000 | 0x0001);
        }
        private async Task Mouse(DesktopAction a, int x, int y, uint data, uint flags)
        {
            await Send(a, new NativeMethods.Input { Type = 0, Data = new NativeMethods.InputUnion {
                Mouse = new NativeMethods.MouseInput { X = x, Y = y, Data = data, Flags = flags, Extra = new UIntPtr(NativeMethods.InputTag) } } });
        }
        private async Task Key(DesktopAction a, ushort code, bool up, bool unicode = false)
        {
            await Send(a, new NativeMethods.Input { Type = 1, Data = new NativeMethods.InputUnion {
                Keyboard = new NativeMethods.KeyboardInput { VirtualKey = unicode ? (ushort)0 : code,
                    Scan = unicode ? code : (ushort)0, Flags = (up ? 2u : 0u) | (unicode ? 4u : 0u), Extra = new UIntPtr(NativeMethods.InputTag) } } });
        }
        private async Task Type(DesktopAction a, string text)
        {
            foreach (var character in text) { await Key(a, character, false, true); await Key(a, character, true, true); }
        }
        private async Task Chord(DesktopAction a, string chord)
        {
            var codes = DesktopContract.KeyChord(chord) ?? throw new InvalidOperationException("unsupported_key");
            foreach (var code in codes) await Key(a, code, false);
            foreach (var code in codes.Reverse()) await Key(a, code, true);
        }
        public void ReleaseKeys(string epoch)
        {
            lock (heldSync)
            {
                if (epoch == null || heldEpoch != epoch) return;
                foreach (var key in heldKeys.ToArray())
                {
                    var input = new NativeMethods.Input { Type = 1, Data = new NativeMethods.InputUnion {
                        Keyboard = new NativeMethods.KeyboardInput { VirtualKey = key, Flags = 2, Extra = new UIntPtr(NativeMethods.InputTag) } } };
                    NativeMethods.SendInput(1, new[] { input }, Marshal.SizeOf(typeof(NativeMethods.Input)));
                }
                heldKeys.Clear();
                foreach (var character in heldUnicode.ToArray())
                {
                    var input = new NativeMethods.Input { Type = 1, Data = new NativeMethods.InputUnion {
                        Keyboard = new NativeMethods.KeyboardInput { Scan = character, Flags = 6, Extra = new UIntPtr(NativeMethods.InputTag) } } };
                    NativeMethods.SendInput(1, new[] { input }, Marshal.SizeOf(typeof(NativeMethods.Input)));
                }
                heldUnicode.Clear();
                // Releasing a possibly held button is cleanup, never a new click.
                if (heldMouse != 0) NativeMethods.SendInput(1, new[] { new NativeMethods.Input { Type = 0, Data = new NativeMethods.InputUnion {
                    Mouse = new NativeMethods.MouseInput { Flags = heldMouse << 1, Extra = new UIntPtr(NativeMethods.InputTag) } } } }, Marshal.SizeOf(typeof(NativeMethods.Input)));
                heldMouse = 0;
                heldEpoch = null;
            }
        }
    }
}

using System;
using System.Collections.Generic;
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
        private bool heldMouse;
        public DesktopInputExecutor(SessionGate gate, DesktopObserver observer)
        { this.gate = gate; this.observer = observer; gate.Stopped += (g, r) => ReleaseKeys(); }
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
            // Fresh facts verify the old observation's geometry; never silently reinterpret
            // coordinates against a moved/resized window or different page.
            var fresh = await observer.ObserveAsync(target, false, gate);
            if (!fresh.available || !SessionGate.SameReviewedTarget(previous, fresh))
            { result.reason = fresh.reason ?? "target_changed"; return result; }
            var review = await ReviewRequired(action, fresh);
            var reason = action.contract == DesktopContract.ControlVersion
                ? gate.ClaimReviewed(action, previous, fresh, DesktopContract.Now, review)
                : gate.Claim(action, previous, DesktopContract.Now, review);
            if (reason != null) { result.reason = reason; return result; }
            try
            {
                switch (action.kind)
                {
                    case "focus":
                        if (!gate.InjectIfActive(action.epoch, DesktopContract.Now, () => NativeMethods.SetForegroundWindow(target.Handle)))
                            throw new OperationCanceledException();
                        break;
                    case "click": case "double_click":
                        await MouseMove(action, fresh);
                        for (var i = 0; i < (action.kind == "double_click" ? 2 : 1); i++)
                        {
                            await Mouse(action, 0, 0, 0, 0x0002);
                            await Mouse(action, 0, 0, 0, 0x0004);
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
            finally { ReleaseKeys(); }
            if (gate.CanObserve(DesktopContract.Now)) result.observation = await observer.ObserveAsync(target, true, gate);
            result.finished_at = DesktopContract.Now;
            // OS acceptance of input is not task completion. The server evaluates the
            // post-action observation; missing observation is returned honestly.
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
                result.observation = await observer.ObserveAsync(target, true, gate);
            }
            catch { result.state = "unknown"; result.reason = "selection_not_confirmed"; }
            result.finished_at = DesktopContract.Now;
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
                if (NativeMethods.SendInput(1, new[] { input }, Marshal.SizeOf(typeof(NativeMethods.Input))) != 1)
                    throw new InvalidOperationException("input_refused");
                if (input.Type == 0 && (input.Data.Mouse.Flags & 0x0002) != 0) heldMouse = true;
                if (input.Type == 0 && (input.Data.Mouse.Flags & 0x0004) != 0) heldMouse = false;
                if (input.Type == 1 && input.Data.Keyboard.VirtualKey != 0)
                {
                    if ((input.Data.Keyboard.Flags & 2) == 0) heldKeys.Add(input.Data.Keyboard.VirtualKey);
                    else heldKeys.Remove(input.Data.Keyboard.VirtualKey);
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
            var map = new Dictionary<string, ushort> { ["TAB"] = 9, ["ENTER"] = 13, ["ESC"] = 27,
                ["UP"] = 38, ["DOWN"] = 40, ["LEFT"] = 37, ["RIGHT"] = 39, ["HOME"] = 36,
                ["END"] = 35, ["PAGEUP"] = 33, ["PAGEDOWN"] = 34, ["BACKSPACE"] = 8, ["A"] = 65, ["L"] = 76 };
            var parts = chord.Split('+');
            if (parts.Length > 1) await Key(a, parts[0] == "CTRL" ? (ushort)17 : (ushort)16, false);
            var code = map[parts[parts.Length - 1]];
            await Key(a, code, false); await Key(a, code, true);
            if (parts.Length > 1) await Key(a, parts[0] == "CTRL" ? (ushort)17 : (ushort)16, true);
        }
        public void ReleaseKeys()
        {
            foreach (var key in heldKeys.ToArray())
            {
                var input = new NativeMethods.Input { Type = 1, Data = new NativeMethods.InputUnion {
                    Keyboard = new NativeMethods.KeyboardInput { VirtualKey = key, Flags = 2, Extra = new UIntPtr(NativeMethods.InputTag) } } };
                NativeMethods.SendInput(1, new[] { input }, Marshal.SizeOf(typeof(NativeMethods.Input)));
            }
            heldKeys.Clear();
            // Releasing a possibly held button is cleanup, never a new click.
            if (heldMouse) NativeMethods.SendInput(1, new[] { new NativeMethods.Input { Type = 0, Data = new NativeMethods.InputUnion {
                Mouse = new NativeMethods.MouseInput { Flags = 0x0004, Extra = new UIntPtr(NativeMethods.InputTag) } } } }, Marshal.SizeOf(typeof(NativeMethods.Input)));
            heldMouse = false;
        }
    }
}

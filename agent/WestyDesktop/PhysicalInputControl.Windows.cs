using System;
using System.Runtime.InteropServices;
using System.Threading;
using System.Windows.Forms;

namespace EightWest.Desktop
{
    internal sealed class NativePhysicalInputControl : IDisposable
    {
        private readonly SessionGate gate;
        private readonly Control dispatcher;
        private readonly Action<string> stop;
        private readonly Action<string> releaseInput;
        private readonly ControlBarMouse barMouse;
        private readonly ManualResetEventSlim ready = new ManualResetEventSlim();
        private readonly Thread thread;
        private readonly System.Threading.Timer watchdog;
        private readonly NativeMethods.HookCallback keyboardCallback, mouseCallback;
        private IntPtr keyboard, mouse;
        private uint threadId;
        private volatile bool available, disposed;

        public NativePhysicalInputControl(SessionGate gate, Control dispatcher, Action<string> stop, Action<string> releaseInput)
        {
            this.gate = gate; this.dispatcher = dispatcher; this.stop = stop;
            this.releaseInput = releaseInput;
            barMouse = dispatcher is ControlBar bar ? new ControlBarMouse(bar) : null;
            keyboardCallback = Keyboard; mouseCallback = Mouse;
            gate.Input.Cancelled += Cancelled;
            thread = new Thread(Run) { IsBackground = true, Name = "Westy physical input handoff" };
            thread.SetApartmentState(ApartmentState.STA); thread.Start();
            // This timer is independent of the UI message loop. If the UI hangs,
            // physical input is released without waiting for it to process Stop.
            watchdog = new System.Threading.Timer(_ => gate.Input.CheckHeartbeat(), null, 250, 250);
        }
        private void Run()
        {
            try
            {
                threadId = NativeMethods.GetCurrentThreadId();
                // Create the thread's message queue before exposing readiness.
                NativeMethods.PeekMessage(out var ignored, IntPtr.Zero, 0, 0, 0);
                var module = NativeMethods.GetModuleHandle(null);
                keyboard = NativeMethods.SetWindowsHookEx(13, keyboardCallback, module, 0);
                mouse = NativeMethods.SetWindowsHookEx(14, mouseCallback, module, 0);
                available = keyboard != IntPtr.Zero && mouse != IntPtr.Zero;
                ready.Set();
                if (available && !disposed) Application.Run();
            }
            catch (Exception) { /* The finally path releases input and ends control. */ }
            finally
            {
                available = false;
                if (!disposed) gate.Input.Fail();
                gate.Input.Release();
                if (keyboard != IntPtr.Zero) NativeMethods.UnhookWindowsHookEx(keyboard);
                if (mouse != IntPtr.Zero) NativeMethods.UnhookWindowsHookEx(mouse);
                ready.Set();
            }
        }
        public bool Ready => !disposed && ready.Wait(750) && available;
        public void Begin()
        {
            if (!Ready) throw new InvalidOperationException("input_control_unavailable");
            // A modifier held before control began must not transform the first
            // synthetic text into shortcuts. Only release existing modifiers.
            foreach (ushort key in new ushort[] { 16, 17, 18, 91, 92, 160, 161, 162, 163, 164, 165 })
            {
                if ((NativeMethods.GetAsyncKeyState(key) & 0x8000) == 0) continue;
                var input = new NativeMethods.Input { Type = 1, Data = new NativeMethods.InputUnion {
                    Keyboard = new NativeMethods.KeyboardInput { VirtualKey = key, Flags = 2, Extra = new UIntPtr(NativeMethods.InputTag) } } };
                NativeMethods.SendInput(1, new[] { input }, Marshal.SizeOf(typeof(NativeMethods.Input)));
            }
        }
        private void Cancelled(string epoch, string reason)
        {
            // Never run UI/network work or take the injection lock in a hook.
            ThreadPool.QueueUserWorkItem(_ =>
            {
                try
                {
                    if (disposed) return;
                    // Release only this task's held keys/buttons even when the
                    // UI is stalled. This callback runs outside the hook thread.
                    releaseInput(epoch);
                    if (disposed || dispatcher.IsDisposed || !dispatcher.IsHandleCreated) return;
                    dispatcher.BeginInvoke(new Action(() =>
                    {
                        if (!disposed && gate.Grant?.epoch == epoch) stop(reason);
                    }));
                }
                catch (InvalidOperationException) { /* Input is already released. */ }
            });
        }
        private IntPtr Keyboard(int code, IntPtr message, IntPtr data)
        {
            if (code >= 0)
            {
                var value = (NativeMethods.KeyboardHook)Marshal.PtrToStructure(data, typeof(NativeMethods.KeyboardHook));
                if (gate.Input.SuppressKeyboard(value.Key, (value.Flags & 0x80) != 0, (value.Flags & 0x10) != 0,
                    value.Extra == new UIntPtr(NativeMethods.InputTag))) return new IntPtr(1);
            }
            return NativeMethods.CallNextHookEx(keyboard, code, message, data);
        }
        private IntPtr Mouse(int code, IntPtr message, IntPtr data)
        {
            if (code >= 0)
            {
                var value = (NativeMethods.MouseHook)Marshal.PtrToStructure(data, typeof(NativeMethods.MouseHook));
                var kind = message.ToInt32();
                if ((value.Flags & 1) != 0 && ControlBarPointerBatch.IsTag(value.Extra))
                {
                    var suppress = gate.Input.SuppressMouse(true, true,
                        kind == 0x0202 || kind == 0x0205 || kind == 0x0208 || kind == 0x020c);
                    if (ControlBarPointerBatch.Suppress(value.Extra, suppress)) return new IntPtr(1);
                    return NativeMethods.CallNextHookEx(mouse, code, message, data);
                }
                // Positioned batches have their own tag. A legacy-tagged left
                // up here is cleanup; a later physical bar press now owns that
                // button and must receive its own up instead of this one.
                if ((value.Flags & 1) != 0 && value.Extra == new UIntPtr(NativeMethods.InputTag)
                    && kind == 0x0202 && barMouse?.PhysicalGesture == true) return new IntPtr(1);
                var barDecision = barMouse?.Filter(kind, new System.Drawing.Point(value.Point.X, value.Point.Y),
                    (value.Flags & 1) != 0, gate.Input.Active, barMouse.ControlEpoch);
                if (barDecision ?? gate.Input.SuppressMouse((value.Flags & 1) != 0, value.Extra == new UIntPtr(NativeMethods.InputTag),
                    kind == 0x0202 || kind == 0x0205 || kind == 0x0208 || kind == 0x020c)) return new IntPtr(1);
            }
            return NativeMethods.CallNextHookEx(mouse, code, message, data);
        }
        public void Dispose()
        {
            if (disposed) return;
            disposed = true; gate.Input.Release(); gate.Input.Cancelled -= Cancelled; watchdog.Dispose();
            if (threadId != 0) NativeMethods.PostThreadMessage(threadId, 0x0012, IntPtr.Zero, IntPtr.Zero);
            if (thread.Join(1000)) ready.Dispose();
        }
    }
}

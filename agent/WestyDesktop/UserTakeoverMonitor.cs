using System;
using System.Collections.Generic;
using System.Runtime.InteropServices;

namespace EightWest.Desktop
{
    internal sealed class UserTakeoverMonitor : IDisposable
    {
        private readonly SessionGate gate;
        private readonly TakeoverInput input = new TakeoverInput();
        private readonly NativeMethods.HookCallback keyboardCallback, mouseCallback;
        private IntPtr keyboard, mouse;
        public UserTakeoverMonitor(SessionGate gate)
        {
            this.gate = gate; keyboardCallback = Keyboard; mouseCallback = Mouse;
            var module = NativeMethods.GetModuleHandle(null);
            keyboard = NativeMethods.SetWindowsHookEx(13, keyboardCallback, module, 0);
            mouse = NativeMethods.SetWindowsHookEx(14, mouseCallback, module, 0);
            if (keyboard == IntPtr.Zero || mouse == IntPtr.Zero) { Dispose(); throw new InvalidOperationException("takeover_monitor_unavailable"); }
            gate.StartingInputObservation += Begin;
        }
        private void Begin()
        {
            if (!DesktopObserver.IsDefaultDesktop() || !NativeMethods.GetCursorPos(out var cursor))
                throw new InvalidOperationException("takeover_monitor_unavailable");
            var held = new List<int>();
            for (var key = 1; key < 256; key++)
                if ((NativeMethods.GetAsyncKeyState(key) & 0x8000) != 0) held.Add(key);
            input.Begin(true, cursor.X, cursor.Y, held);
        }
        private IntPtr Keyboard(int code, IntPtr message, IntPtr data)
        {
            if (code >= 0 && gate.ObservingOrActing)
            {
                var value = (NativeMethods.KeyboardHook)Marshal.PtrToStructure(data, typeof(NativeMethods.KeyboardHook));
                if (input.Keyboard(message.ToInt32(), (int)value.Key, value.Extra.ToUInt64() == NativeMethods.InputTag))
                    gate.Stop("user_took_over");
            }
            return NativeMethods.CallNextHookEx(keyboard, code, message, data);
        }
        private IntPtr Mouse(int code, IntPtr message, IntPtr data)
        {
            if (code >= 0 && gate.ObservingOrActing)
            {
                var value = (NativeMethods.MouseHook)Marshal.PtrToStructure(data, typeof(NativeMethods.MouseHook));
                if (input.Mouse(message.ToInt32(), value.Point.X, value.Point.Y, value.Data, value.Extra.ToUInt64() == NativeMethods.InputTag))
                    gate.Stop("user_took_over");
            }
            return NativeMethods.CallNextHookEx(mouse, code, message, data);
        }
        public void Dispose()
        {
            gate.StartingInputObservation -= Begin;
            if (keyboard != IntPtr.Zero) NativeMethods.UnhookWindowsHookEx(keyboard);
            if (mouse != IntPtr.Zero) NativeMethods.UnhookWindowsHookEx(mouse);
            keyboard = mouse = IntPtr.Zero;
        }
    }
}

using System;
using System.Runtime.InteropServices;

namespace EightWest.Desktop
{
    internal sealed class UserTakeoverMonitor : IDisposable
    {
        private readonly SessionGate gate;
        private readonly NativeMethods.HookCallback keyboardCallback, mouseCallback;
        private IntPtr keyboard, mouse;
        public UserTakeoverMonitor(SessionGate gate)
        {
            this.gate = gate; keyboardCallback = Keyboard; mouseCallback = Mouse;
            var module = NativeMethods.GetModuleHandle(null);
            keyboard = NativeMethods.SetWindowsHookEx(13, keyboardCallback, module, 0);
            mouse = NativeMethods.SetWindowsHookEx(14, mouseCallback, module, 0);
            if (keyboard == IntPtr.Zero || mouse == IntPtr.Zero) { Dispose(); throw new InvalidOperationException("takeover_monitor_unavailable"); }
        }
        private IntPtr Keyboard(int code, IntPtr message, IntPtr data)
        {
            if (code >= 0 && gate.ObservingOrActing)
            {
                var value = (NativeMethods.KeyboardHook)Marshal.PtrToStructure(data, typeof(NativeMethods.KeyboardHook));
                if (value.Extra.ToUInt64() != NativeMethods.InputTag) gate.Stop("user_took_over");
            }
            return NativeMethods.CallNextHookEx(keyboard, code, message, data);
        }
        private IntPtr Mouse(int code, IntPtr message, IntPtr data)
        {
            if (code >= 0 && gate.ObservingOrActing)
            {
                var value = (NativeMethods.MouseHook)Marshal.PtrToStructure(data, typeof(NativeMethods.MouseHook));
                if (value.Extra.ToUInt64() != NativeMethods.InputTag) gate.Stop("user_took_over");
            }
            return NativeMethods.CallNextHookEx(mouse, code, message, data);
        }
        public void Dispose()
        {
            if (keyboard != IntPtr.Zero) NativeMethods.UnhookWindowsHookEx(keyboard);
            if (mouse != IntPtr.Zero) NativeMethods.UnhookWindowsHookEx(mouse);
            keyboard = mouse = IntPtr.Zero;
        }
    }
}

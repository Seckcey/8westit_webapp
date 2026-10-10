using System;
using System.Drawing;
using System.Runtime.InteropServices;

namespace EightWest.Desktop
{
    // Used only on the hook thread. Trust the live owned HWND and Windows hit
    // testing/capture, never a cached rectangle which could expose another app.
    internal sealed class ControlBarMouse
    {
        private readonly ControlBar bar;
        private IntPtr pressedWindow, pressedCapture;
        private string pressedEpoch;
        private bool pressed, cancelled;
        internal ControlBarMouse(ControlBar bar) { this.bar = bar; }

        // null leaves the existing input policy in charge; true suppresses.
        internal bool? Filter(int message, Point point, bool injected, bool active, string epoch)
        {
            if (injected) return null;
            var window = bar.VisibleHandle;
            var live = window != IntPtr.Zero && NativeMethods.IsWindowVisible(window);
            var foregroundCapture = CaptureOwner(0);
            var capture = live ? CaptureOwner(NativeMethods.GetWindowThreadProcessId(window, out _)) : IntPtr.Zero;
            var hit = live && Owned(WindowFromPoint(point), window)
                && (foregroundCapture == IntPtr.Zero || Owned(foregroundCapture, window))
                && (capture == IntPtr.Zero || Owned(capture, window));
            if (!Owned(capture, window)) capture = IntPtr.Zero;
            if (pressed && (!active || !live || window != pressedWindow || epoch != pressedEpoch
                || (pressedCapture != IntPtr.Zero && capture == IntPtr.Zero)))
            {
                var cancelCapture = capture != IntPtr.Zero ? capture : pressedCapture;
                if (!cancelled && cancelCapture != IntPtr.Zero && Owned(cancelCapture, pressedWindow))
                    PostMessage(cancelCapture, 0x001F, IntPtr.Zero, IntPtr.Zero); // WM_CANCELMODE, never block the hook.
                cancelled = true;
            }
            if (pressed)
            {
                if (capture != IntPtr.Zero && !cancelled) pressedCapture = capture;
                if (message == 0x0202)
                {
                    var deliver = !cancelled && (capture != IntPtr.Zero || hit);
                    pressed = false; cancelled = false; pressedWindow = pressedCapture = IntPtr.Zero; pressedEpoch = null;
                    return !deliver;
                }
                if (message == 0x0201) return true;
                if (!cancelled && message == 0x0200 && (capture != IntPtr.Zero || hit)) return false;
                return null;
            }
            if (!active || !hit) return null;
            if (message == 0x0200) return false;
            if (message == 0x0201)
            {
                pressed = true; pressedWindow = window; pressedEpoch = epoch; pressedCapture = IntPtr.Zero;
                return false;
            }
            // A release without an owned press, wheels, other buttons and all
            // events outside the visible bar retain ordinary suppression.
            return null;
        }

        private static bool Owned(IntPtr candidate, IntPtr window)
            => candidate != IntPtr.Zero && GetAncestor(candidate, 2) == window;
        private static IntPtr CaptureOwner(uint thread)
        {
            var info = new GuiThreadInfo { Size = Marshal.SizeOf(typeof(GuiThreadInfo)) };
            return GetGUIThreadInfo(thread, ref info) ? info.Capture : IntPtr.Zero;
        }
        [StructLayout(LayoutKind.Sequential)] private struct GuiThreadInfo
        {
            public int Size, Flags;
            public IntPtr Active, Focus, Capture, MenuOwner, MoveSize, Caret;
            public NativeMethods.Rect CaretRect;
        }
        [DllImport("user32.dll")] private static extern IntPtr WindowFromPoint(Point point);
        [DllImport("user32.dll")] private static extern IntPtr GetAncestor(IntPtr window, uint flags);
        [DllImport("user32.dll")] private static extern bool GetGUIThreadInfo(uint thread, ref GuiThreadInfo info);
        [DllImport("user32.dll")] private static extern bool PostMessage(IntPtr window, uint message, IntPtr wParam, IntPtr lParam);
    }
}

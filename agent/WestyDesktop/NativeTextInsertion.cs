using System;
using System.Runtime.InteropServices;
using System.Text;

namespace EightWest.Desktop
{
    // Native Edit/RichEdit controls accept text at their existing selection.
    // This avoids VK_PACKET translation without replacing the whole document,
    // using the clipboard, or changing the control's undo mode/history.
    internal static class NativeTextInsertion
    {
        internal const uint TimeoutMilliseconds = 250;
        internal delegate bool Sender(IntPtr editor, string text, uint timeout);

        internal sealed class Target
        {
            internal IntPtr Window, Editor;
            internal uint Process, WindowThread, EditorThread;
            internal string Class;
            internal bool Current()
            {
                var current = Capture(Window, Process);
                return current != null && current.Editor == Editor && current.WindowThread == WindowThread
                    && current.EditorThread == EditorThread && current.Class == Class;
            }
        }

        internal static Target Capture(IntPtr window, uint process)
        {
            if (NativeMethods.GetForegroundWindow() != window || !IsWindowEnabled(window)) return null;
            var thread = NativeMethods.GetWindowThreadProcessId(window, out var owner);
            if (thread == 0 || owner != process) return null;
            var info = new GuiThreadInfo { Size = (uint)Marshal.SizeOf(typeof(GuiThreadInfo)) };
            if (!GetGUIThreadInfo(thread, ref info) || info.Focus == IntPtr.Zero
                || GetAncestor(info.Focus, 2) != window) return null;
            var editorThread = NativeMethods.GetWindowThreadProcessId(info.Focus, out var editorOwner);
            if (editorThread == 0 || editorOwner != process || !IsSupportedEditor(info.Focus, out var name)) return null;
            return new Target { Window = window, Editor = info.Focus, Process = process,
                WindowThread = thread, EditorThread = editorThread, Class = name };
        }

        internal static bool IsSupportedEditor(IntPtr editor, out string name)
        {
            name = null;
            if (!IsWindowUnicode(editor)) return false;
            for (var parent = editor; parent != IntPtr.Zero; parent = GetAncestor(parent, 1))
                if (!IsWindowEnabled(parent)) return false;
            // Programmatic replacement can bypass these native edit styles.
            // Use the ordinary keyboard path for those controls instead.
            var style = GetWindowLongPtr(editor, -16).ToInt64();
            if ((style & (0x0800 | 0x0020)) != 0) return false; // ES_READONLY / ES_PASSWORD
            var value = new StringBuilder(256);
            if (RealGetWindowClass(editor, value, (uint)value.Capacity) == 0) return false;
            name = value.ToString();
            return IsSupportedClass(name);
        }

        internal static bool IsSupportedClass(string name)
            => string.Equals(name, "Edit", StringComparison.OrdinalIgnoreCase)
                || string.Equals(name, "RichEdit20W", StringComparison.OrdinalIgnoreCase)
                || string.Equals(name, "RICHEDIT50W", StringComparison.OrdinalIgnoreCase)
                || string.Equals(name, "RichEdit20WPT", StringComparison.OrdinalIgnoreCase)
                || string.Equals(name, "RichEditD2D", StringComparison.OrdinalIgnoreCase)
                || string.Equals(name, "RichEditD2DPT", StringComparison.OrdinalIgnoreCase);

        internal static void Deliver(SessionGate gate, DesktopAction action, Func<bool> current, Func<bool> send)
        {
            // Same Stop fence as SendInput. At most one bounded message is
            // attempted; an expired/changed/stopped target receives no message.
            if (!gate.InjectIfActive(action.epoch, DesktopContract.Now, () =>
            {
                if (action.expires_at <= DesktopContract.Now || !current()) throw new OperationCanceledException();
                if (!send()) throw new InvalidOperationException("input_not_confirmed");
            })) throw new OperationCanceledException();
        }

        internal static bool ReplaceSelection(IntPtr editor, string text, uint timeout)
        {
            // EM_REPLACESEL is a system message, so Windows marshals the UTF-16
            // string across processes. TRUE keeps the control's native Undo.
            // A nonzero transport result only confirms handler completion;
            // existing editor readback still decides whether the text matches.
            // Zero/timeout may finish later. Never fall back or replay it.
            // Standard Edit needs CRLF to create a real line; RichEdit accepts
            // it too. Readback already compares Windows/newline forms equally.
            var nativeText = text.Replace("\r\n", "\n").Replace("\n", "\r\n");
            return SendMessageTimeout(editor, 0x00C2, new UIntPtr(1), nativeText, 0x0023,
                timeout, out var ignored) != IntPtr.Zero; // BLOCK | ABORTIFHUNG | ERRORONEXIT
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct GuiThreadInfo
        {
            internal uint Size, Flags;
            internal IntPtr Active, Focus, Capture, MenuOwner, MoveSize, Caret;
            internal NativeMethods.Rect CaretRect;
        }
        [DllImport("user32.dll")] private static extern bool GetGUIThreadInfo(uint thread, ref GuiThreadInfo info);
        [DllImport("user32.dll")] private static extern IntPtr GetAncestor(IntPtr window, uint flags);
        [DllImport("user32.dll")] private static extern bool IsWindowUnicode(IntPtr window);
        [DllImport("user32.dll")] private static extern bool IsWindowEnabled(IntPtr window);
        [DllImport("user32.dll", EntryPoint = "GetWindowLongPtrW")] private static extern IntPtr GetWindowLongPtr(IntPtr window, int index);
        [DllImport("user32.dll", EntryPoint = "RealGetWindowClassW", CharSet = CharSet.Unicode)]
        private static extern uint RealGetWindowClass(IntPtr window, StringBuilder value, uint capacity);
        [DllImport("user32.dll", EntryPoint = "SendMessageTimeoutW", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern IntPtr SendMessageTimeout(IntPtr window, uint message, UIntPtr parameter,
            string text, uint flags, uint timeout, out UIntPtr result);
    }
}

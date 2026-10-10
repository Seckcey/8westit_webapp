using System;
using System.Collections.Concurrent;
using System.Diagnostics;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;
using System.Windows.Forms;

// Explicit Default-desktop diagnostic only. No windows, focus changes, keys,
// clicks, wheel input, product requests or files in an application. Its own
// tagged one-pixel motion is suppressed by this probe's hook. If tag delivery
// fails completely, at most one pixel can pass before the probe stops.
internal static class PointerTagProbe
{
    private static readonly ConcurrentQueue<string> observations = new ConcurrentQueue<string>();
    private static readonly ManualResetEventSlim ready = new ManualResetEventSlim();
    private static readonly AutoResetEvent observed = new AutoResetEvent(false);
    private static HookCallback callback;
    private static IntPtr hook;
    private static uint hookThread;
    private static long expectedTag;
    private static int interrupted;

    internal static int Run()
    {
        var name = new StringBuilder(256);
        if (!Environment.UserInteractive || Process.GetCurrentProcess().SessionId == 0
            || !GetUserObjectInformation(GetThreadDesktop(GetCurrentThreadId()), 2, name, 512, out _)
            || name.ToString() != "Default") throw new Exception("probe_requires_interactive_Default");
        using (var mutex = new Mutex(false, @"Local\WestyDefaultForegroundTest"))
        {
            var acquired = false;
            try { acquired = mutex.WaitOne(0); } catch (AbandonedMutexException) { acquired = true; }
            if (!acquired) throw new Exception("Default_input_owned_by_another_fixture");
            Thread thread = null;
            try
            {
                var foreground = GetForegroundWindow();
                GetCursorPos(out var before);
                Console.WriteLine("START " + DateTimeOffset.UtcNow.ToString("O") + " pid=" + Process.GetCurrentProcess().Id
                    + " senderThread=" + GetCurrentThreadId() + " inputBytes=" + Marshal.SizeOf(typeof(Input)));
                thread = new Thread(() =>
                {
                    hookThread = GetCurrentThreadId(); PeekMessage(out _, IntPtr.Zero, 0, 0, 0);
                    callback = Mouse;
                    hook = SetWindowsHookEx(14, callback, GetModuleHandle(null), 0);
                    ready.Set();
                    try { if (hook != IntPtr.Zero) Application.Run(); }
                    finally { if (hook != IntPtr.Zero) UnhookWindowsHookEx(hook); }
                }) { IsBackground = true };
                thread.SetApartmentState(ApartmentState.STA); thread.Start();
                if (!ready.Wait(1000) || hook == IntPtr.Zero) throw new Exception("probe_hook_unavailable");
                // Control tag, then the exact high-word pattern used by private17.
                foreach (var tag in new[] { 0x0000000038574553UL, 0x38574553A75100E1UL })
                {
                    if (Volatile.Read(ref interrupted) != 0 || GetForegroundWindow() != foreground)
                        throw new Exception("outside_activity_probe_stopped");
                    foreach (var button in new[] { 1, 2, 4, 5, 6 })
                        if ((GetAsyncKeyState(button) & 0x8000) != 0) throw new Exception("held_mouse_button_probe_stopped");
                    Interlocked.Exchange(ref expectedTag, unchecked((long)tag));
                    var input = new Input { Type = 0, Mouse = new MouseInput { X = 1, Flags = 1, Extra = new UIntPtr(tag) } };
                    var started = Stopwatch.StartNew();
                    var inserted = SendInput(1, new[] { input }, Marshal.SizeOf(typeof(Input)));
                    var returned = started.ElapsedTicks;
                    var acknowledged = observed.WaitOne(750);
                    Console.WriteLine("SEND tag=0x" + tag.ToString("X16") + " inserted=" + inserted + " returnTicks=" + returned
                        + " acknowledged=" + acknowledged + " hookThread=" + hookThread);
                    while (observations.TryDequeue(out var row)) Console.WriteLine(row);
                    if (inserted != 1 || !acknowledged || Volatile.Read(ref interrupted) != 0)
                        throw new Exception("probe_delivery_incomplete_no_retry");
                }
                GetCursorPos(out var after);
                Console.WriteLine("RESULT cursorBefore=" + before.X + "," + before.Y + " cursorAfter=" + after.X + "," + after.Y
                    + " foregroundUnchanged=" + (GetForegroundWindow() == foreground));
                return 0;
            }
            catch (Exception error) { Console.WriteLine("PROBE NOT PASSED: " + error.Message); return 1; }
            finally
            {
                if (hookThread != 0) PostThreadMessage(hookThread, 0x0012, IntPtr.Zero, IntPtr.Zero);
                if (thread != null && !thread.Join(1500)) Console.WriteLine("HOOK CLEANUP NOT CONFIRMED");
                mutex.ReleaseMutex();
                Console.WriteLine("END " + DateTimeOffset.UtcNow.ToString("O") + "; probe mutex released");
            }
        }
    }
    private static IntPtr Mouse(int code, IntPtr message, IntPtr data)
    {
        if (code < 0) return CallNextHookEx(hook, code, message, data);
        var value = (MouseHook)Marshal.PtrToStructure(data, typeof(MouseHook));
        var expected = unchecked((ulong)Interlocked.Read(ref expectedTag));
        var actual = value.Extra.ToUInt64();
        if ((value.Flags & 1) != 0 && message.ToInt32() == 0x0200 && expected != 0
            && (actual & uint.MaxValue) == (expected & uint.MaxValue))
        {
            observations.Enqueue("HOOK tag=0x" + actual.ToString("X16") + " expected=0x" + expected.ToString("X16")
                + " flags=" + value.Flags + " message=" + message.ToInt32() + " point=" + value.Point.X + "," + value.Point.Y
                + " ticks=" + Stopwatch.GetTimestamp() + " suppressed=true");
            observed.Set();
            return new IntPtr(1);
        }
        if ((value.Flags & 1) != 0 && expected != 0)
            observations.Enqueue("UNMATCHED injectedTag=0x" + actual.ToString("X16") + " expected=0x" + expected.ToString("X16")
                + " message=" + message.ToInt32() + " passed=true; source not attributed");
        Interlocked.Exchange(ref interrupted, 1);
        return CallNextHookEx(hook, code, message, data);
    }
    private delegate IntPtr HookCallback(int code, IntPtr message, IntPtr data);
    [StructLayout(LayoutKind.Sequential)] private struct Point { public int X, Y; }
    [StructLayout(LayoutKind.Sequential)] private struct MouseInput { public int X, Y; public uint Data, Flags, Time; public UIntPtr Extra; }
    [StructLayout(LayoutKind.Sequential)] private struct Input { public uint Type; public MouseInput Mouse; }
    [StructLayout(LayoutKind.Sequential)] private struct MouseHook { public Point Point; public uint Data, Flags, Time; public UIntPtr Extra; }
    [StructLayout(LayoutKind.Sequential)] private struct Message { public IntPtr Window; public uint Id; public UIntPtr WParam; public IntPtr LParam; public uint Time; public Point Point; public uint Private; }
    [DllImport("user32.dll")] private static extern IntPtr SetWindowsHookEx(int type, HookCallback callback, IntPtr module, uint thread);
    [DllImport("user32.dll")] private static extern bool UnhookWindowsHookEx(IntPtr hook);
    [DllImport("user32.dll")] private static extern IntPtr CallNextHookEx(IntPtr hook, int code, IntPtr message, IntPtr data);
    [DllImport("user32.dll")] private static extern uint SendInput(uint count, Input[] input, int size);
    [DllImport("user32.dll")] private static extern bool GetCursorPos(out Point point);
    [DllImport("user32.dll")] private static extern IntPtr GetForegroundWindow();
    [DllImport("user32.dll")] private static extern short GetAsyncKeyState(int key);
    [DllImport("user32.dll")] private static extern IntPtr GetThreadDesktop(uint thread);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] private static extern bool GetUserObjectInformation(IntPtr handle, int index, StringBuilder value, uint size, out uint needed);
    [DllImport("user32.dll")] private static extern bool PeekMessage(out Message message, IntPtr window, uint first, uint last, uint flags);
    [DllImport("user32.dll")] private static extern bool PostThreadMessage(uint thread, uint message, IntPtr wParam, IntPtr lParam);
    [DllImport("kernel32.dll")] private static extern uint GetCurrentThreadId();
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode)] private static extern IntPtr GetModuleHandle(string module);
}

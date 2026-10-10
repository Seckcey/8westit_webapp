using System;
using System.Diagnostics;
using System.Drawing;
using System.Linq;
using System.Linq.Expressions;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Runtime.Serialization;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Windows.Forms;

// Explicit opt-in Default-desktop trial. Synthetic carriers exercise the real
// Windows pointer queue and are classified as physical ONLY inside this test
// adapter. It is not proof of a hardware mouse, touchpad, or RDP input path.
internal static class PointerApproachCases
{
    private const BindingFlags Hidden = BindingFlags.NonPublic | BindingFlags.Instance;
    private const uint Carrier = 0x8E570171, NativeTag = 0x38574553;
    private static int assertions;
    private static object gate, input, hook;
    private static MethodInfo mouse;
    private static Func<UIntPtr, bool> pointerTag;
    private static Form target, bar;
    private static IntPtr mouseHook, keyboardHook, scratch;
    private static HookCallback mouseCallback, keyboardCallback;
    private static string interrupted;
    private static bool blockCarrierMotion, sendingNative;
    private static int targetClicks, nativeBatches, carrierBatches;
    private static string phase = "acquire";
    private static readonly Stopwatch timer = new Stopwatch();
    private static void Set(object value, string key, object data) => value.GetType().GetProperty(key).SetValue(value, data);
    private static void Check(bool condition, string reason) { assertions++; if (!condition) throw new Exception(reason); }
    private static object Call(object value, string method, params object[] args)
        => value.GetType().GetMethod(method, Hidden | BindingFlags.Public).Invoke(value, args);
    private static void Verify()
    {
        if (interrupted != null) throw new Exception(interrupted);
        if (timer.ElapsedMilliseconds > 10000) throw new Exception("bounded trial expired");
        if (GetForegroundWindow() != target.Handle) throw new Exception("foreground left the owned fixture; stopping");
    }
    private static void Pump(int milliseconds = 35)
    {
        var until = timer.ElapsedMilliseconds + milliseconds;
        do { Application.DoEvents(); Thread.Sleep(1); Verify(); } while (timer.ElapsedMilliseconds < until);
    }
    private static void Interrupt(string reason)
    {
        interrupted = reason;
        if (input != null) Call(input, "Release"); // Atomic release, never a blocking gate lock in the hook.
    }

    internal static int Run(string executable)
    {
        using (var mutex = new Mutex(false, @"Local\WestyDefaultForegroundTest"))
        {
            var acquired = false;
            try
            {
                acquired = mutex.WaitOne(0);
                if (!acquired) throw new Exception("Default foreground test mutex is owned elsewhere");
                var desktop = new StringBuilder(128);
                Check(GetUserObjectInformation(GetThreadDesktop(GetCurrentThreadId()), 2, desktop, 256, out _)
                    && desktop.ToString() == "Default", "explicit trial requires Default desktop");
                Console.WriteLine("START UTC " + DateTimeOffset.UtcNow.ToString("O") + "; mutex acquired; synthetic mouse only");
                timer.Start();
                Application.EnableVisualStyles(); Application.SetCompatibleTextRenderingDefault(false);
                var assembly = Assembly.LoadFrom(executable);
                pointerTag = (Func<UIntPtr, bool>)Delegate.CreateDelegate(typeof(Func<UIntPtr, bool>),
                    assembly.GetType("EightWest.Desktop.ControlBarPointerBatch", true).GetMethod("IsTag", BindingFlags.Static | BindingFlags.NonPublic));
                Check(Environment.UserInteractive && Process.GetCurrentProcess().SessionId != 0
                    && (bool)assembly.GetType("EightWest.Desktop.DesktopObserver", true)
                        .GetMethod("IsDefaultDesktop", BindingFlags.Static | BindingFlags.Public | BindingFlags.NonPublic).Invoke(null, null),
                    "fixture requires an interactive Default input desktop before showing any window");
                gate = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.SessionGate", true));
                input = gate.GetType().GetProperty("Input").GetValue(gate);
                var grant = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopGrant", true));
                Set(grant, "contract", assembly.GetType("EightWest.Desktop.DesktopContract").GetField("ControlVersion").GetRawConstantValue());
                foreach (var name in new[] { "session_id", "task_id", "conversation_id", "epoch" }) Set(grant, name, Guid.NewGuid().ToString("N"));
                Set(grant, "origin_channel", "companion"); Set(grant, "subject", "t1u2"); Set(grant, "display_name", "Fixture");
                Set(grant, "device_name", "Owned UI fixture"); Set(grant, "intent", "Bounded synthetic pointer trial");
                Set(grant, "expires_at", DateTimeOffset.UtcNow.ToUnixTimeSeconds() + 20); Set(grant, "allowed_origins", new string[0]);
                var epoch = (string)grant.GetType().GetProperty("epoch").GetValue(grant);
                Call(gate, "StartAuthorizedTask", grant, DateTimeOffset.UtcNow.ToUnixTimeSeconds());
                var area = Screen.FromPoint(Cursor.Position).WorkingArea;
                target = new Form { Text = "Westy owned pointer fixture", StartPosition = FormStartPosition.Manual,
                    FormBorderStyle = FormBorderStyle.None, Bounds = area, BackColor = Color.FromArgb(38, 52, 68) };
                target.Controls.Add(new Label { Text = "Temporary Westy input fixture", AutoSize = true, Location = new Point(30, 30), ForeColor = Color.White });
                target.MouseDown += (s, e) => { if (e.Button == MouseButtons.Left) targetClicks++; };
                target.Show(); target.Activate();
                phase = "initial foreground";
                if (!SetForegroundWindow(target.Handle)) throw new Exception("Windows declined owned foreground; no input sent");
                Pump();
                Action stop = () => Call(gate, "Stop", "native_stop");
                phase = "show nonactivating bar";
                bar = (Form)Activator.CreateInstance(assembly.GetType("EightWest.Desktop.ControlBar", true), new object[] { stop });
                bar.GetType().GetProperty("Controlling").SetValue(bar, true); bar.Show(); Pump();
                phase = "install fixture hooks";
                hook = FormatterServices.GetUninitializedObject(assembly.GetType("EightWest.Desktop.NativePhysicalInputControl", true));
                hook.GetType().GetField("gate", Hidden).SetValue(hook, gate);
                var filter = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.ControlBarMouse", true), Hidden | BindingFlags.Public, null, new object[] { bar }, null);
                hook.GetType().GetField("barMouse", Hidden).SetValue(hook, filter);
                mouse = hook.GetType().GetMethod("Mouse", Hidden); scratch = Marshal.AllocHGlobal(Marshal.SizeOf(typeof(MouseData)));
                mouseCallback = MouseHook; keyboardCallback = KeyboardHook;
                mouseHook = SetWindowsHookEx(14, mouseCallback, GetModuleHandle(null), 0);
                keyboardHook = SetWindowsHookEx(13, keyboardCallback, GetModuleHandle(null), 0);
                Check(mouseHook != IntPtr.Zero && keyboardHook != IntPtr.Zero, "bounded hook adapters installed");
                var start = new Point(area.Left + area.Width / 2, area.Top + area.Height / 2);
                phase = "initial pointer";
                Move(start); Pump();
                Check(Cursor.Position == start, "real Windows cursor starts inside owned target");
                blockCarrierMotion = true;
                phase = "blocked pointer baseline";
                Move(new Point(start.X + 20, start.Y)); Pump();
                Check(Cursor.Position == start, "nonzero low-level return actually prevents ordinary cursor approach");
                blockCarrierMotion = false;
                phase = "pointer approach";
                var destination = bar.Controls[0].PointToScreen(new Point(30, 20));
                for (var i = 1; i <= 8; i++)
                {
                    var step = new Point(start.X + (destination.X - start.X) * i / 8, start.Y + (destination.Y - start.Y) * i / 8);
                    Move(step); Pump(10); Check(Cursor.Position == step, "real Windows cursor reaches approach step " + i);
                    Call(input, "Pulse", epoch);
                }
                Check((bool)input.GetType().GetProperty("Active").GetValue(input), "approach leaves task active");
                // Outside buttons/wheels remain suppressed in the real queue.
                Move(start); var beforeClicks = targetClicks;
                phase = "outside click suppression";
                CarrierInput(2); CarrierInput(4); Pump();
                Check(targetClicks == beforeClicks, "outside synthetic physical click never reaches target");

                var executorType = assembly.GetType("EightWest.Desktop.DesktopInputExecutor", true);
                var ctor = executorType.GetConstructors()[0]; var senderType = ctor.GetParameters()[2].ParameterType;
                var send = assembly.GetType("EightWest.Desktop.NativeMethods", true).GetMethod("SendInput", BindingFlags.NonPublic | BindingFlags.Static);
                Func<Array, uint> sender = events => {
                    Verify(); nativeBatches++; sendingNative = true;
                    try { return (uint)send.Invoke(null, new object[] { (uint)events.Length, events, Marshal.SizeOf(events.GetType().GetElementType()) }); }
                    finally { sendingNative = false; }
                };
                var parameter = Expression.Parameter(senderType.GetGenericArguments()[0]);
                var sendDelegate = Expression.Lambda(senderType, Expression.Invoke(Expression.Constant(sender), Expression.Convert(parameter, typeof(Array))), parameter).Compile();
                var observer = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopObserver", true), new object[] { 2500 });
                var executor = ctor.Invoke(new[] { gate, observer, sendDelegate });
                var action = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopAction", true));
                var view = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopObservation", true));
                Set(action, "kind", "click"); Set(action, "epoch", epoch); Set(action, "window", target.Handle.ToInt64().ToString());
                Set(action, "expires_at", DateTimeOffset.UtcNow.ToUnixTimeSeconds() + 15);
                GetWindowRect(target.Handle, out var rect);
                Set(view, "left", rect.Left); Set(view, "top", rect.Top); Set(view, "width", rect.Right - rect.Left);
                Set(view, "height", rect.Bottom - rect.Top); Set(view, "dpi", (int)GetDpiForWindow(target.Handle));
                // Start a real owned grip capture and queue a task mouse action.
                var grip = bar.Controls[1].PointToScreen(new Point(30, 20)); Move(grip); CarrierInput(2); Pump();
                phase = "owned grip and pending action";
                Check((bool)bar.GetType().GetProperty("PhysicalGesture", Hidden).GetValue(bar), "actual carrier press owns the bar gesture");
                Set(action, "x", start.X - rect.Left); Set(action, "y", start.Y - rect.Top);
                var actionTask = (Task)Call(executor, "PositionedMouse", action, view);
                Pump(70);
                Check(!actionTask.IsCompleted && nativeBatches == 0, "actual positioned action waits while the user holds the bar");
                var oldBar = bar.Bounds; Move(new Point(grip.X - 50, grip.Y - 30)); Pump();
                Check(bar.Bounds.Location != oldBar.Location, "nonactivating bar actually follows the injected drag in Windows");
                CarrierInput(4); Pump(80);
                Check(actionTask.IsCompleted && !actionTask.IsFaulted && !actionTask.IsCanceled && nativeBatches == 1,
                    "release resumes one atomic task mouse batch");
                Check(targetClicks == beforeClicks + 1 && GetForegroundWindow() == target.Handle,
                    "resumed click reaches target without bar focus theft");
                // Request the point beneath the bar: it must move clear first.
                var obstructed = bar.Controls[0].PointToScreen(new Point(30, 20));
                phase = "task point under bar";
                Set(action, "x", obstructed.X - rect.Left); Set(action, "y", obstructed.Y - rect.Top);
                actionTask = (Task)Call(executor, "PositionedMouse", action, view); Pump(80);
                Check(actionTask.IsCompleted && !actionTask.IsFaulted && !bar.Bounds.Contains(obstructed)
                    && targetClicks == beforeClicks + 2 && nativeBatches == 2,
                    "task click beneath bar clears it and reaches only the owned target");
                // A genuine Windows button message ends the synthetic grant.
                Move(bar.Controls[0].PointToScreen(new Point(30, 20))); CarrierInput(2); CarrierInput(4); Pump();
                phase = "takeover result";
                Check(!(bool)input.GetType().GetProperty("Active").GetValue(input), "actual takeover button ends fixture grant");
                Console.WriteLine("PASS " + assertions + " Default-desktop Windows queue assertions. All mouse input injected; hardware acceptance NOT tested.");
                return 0;
            }
            catch (Exception error) { Console.WriteLine("TRIAL NOT PASSED at " + phase + ": " + error.GetBaseException().Message
                + "; carrier batches=" + carrierBatches + "; native batches=" + nativeBatches + "; owned target clicks=" + targetClicks); return 1; }
            finally
            {
                if (gate != null) Call(gate, "Stop", "fixture_closed");
                if (mouseHook != IntPtr.Zero) UnhookWindowsHookEx(mouseHook);
                if (keyboardHook != IntPtr.Zero) UnhookWindowsHookEx(keyboardHook);
                bar?.Dispose(); target?.Dispose();
                if (scratch != IntPtr.Zero) Marshal.FreeHGlobal(scratch);
                if (acquired) { mutex.ReleaseMutex(); Console.WriteLine("END UTC " + DateTimeOffset.UtcNow.ToString("O") + "; hooks/windows closed; mutex released"); }
            }
        }
    }
    private static IntPtr MouseHook(int code, IntPtr message, IntPtr data)
    {
        if (code < 0) return CallNextHookEx(mouseHook, code, message, data);
        var value = (MouseData)Marshal.PtrToStructure(data, typeof(MouseData));
        var tag = value.Extra.ToUInt64();
        var ours = (value.Flags & 1) != 0 && (tag == Carrier || ((tag == NativeTag || pointerTag(value.Extra)) && sendingNative));
        if (!ours) { Interrupt("outside mouse activity; fixture stopped without suppressing it"); return CallNextHookEx(mouseHook, code, message, data); }
        if (GetForegroundWindow() != target.Handle || interrupted != null) { Interrupt("owned input lost foreground"); return new IntPtr(1); }
        if (value.Extra.ToUInt64() == Carrier)
        {
            if (blockCarrierMotion && message.ToInt32() == 0x0200) return new IntPtr(1);
            value.Flags = 0; value.Extra = UIntPtr.Zero; // Labelled synthetic physical-path adapter; production is unchanged.
            Marshal.StructureToPtr(value, scratch, false);
            return (IntPtr)mouse.Invoke(hook, new object[] { code, message, scratch });
        }
        return (IntPtr)mouse.Invoke(hook, new object[] { code, message, data });
    }
    private static IntPtr KeyboardHook(int code, IntPtr message, IntPtr data)
    { if (code >= 0) Interrupt("outside keyboard activity; fixture stopped without suppressing it"); return CallNextHookEx(keyboardHook, code, message, data); }
    private static void Move(Point point)
    {
        Verify();
        var root = GetAncestor(WindowFromPoint(point), 2);
        if (root != target.Handle && root != bar.Handle) throw new Exception("pointer route left owned windows");
        var screen = SystemInformation.VirtualScreen;
        CarrierInput(0xC001, (int)(((long)point.X - screen.Left) * 65535 / (screen.Width - 1)),
            (int)(((long)point.Y - screen.Top) * 65535 / (screen.Height - 1)));
    }
    private static void CarrierInput(uint flags, int x = 0, int y = 0)
    {
        Verify();
        carrierBatches++;
        Check(SendInput(1, new[] { new MouseInputEvent { Type = 0, Mouse = new MouseInput { X = x, Y = y, Flags = flags, Extra = new UIntPtr(Carrier) } } },
            Marshal.SizeOf(typeof(MouseInputEvent))) == 1, "carrier accepted by Windows");
    }
    private delegate IntPtr HookCallback(int code, IntPtr message, IntPtr data);
    [StructLayout(LayoutKind.Sequential)] private struct MouseData { public int X, Y; public uint Data, Flags, Time; public UIntPtr Extra; }
    [StructLayout(LayoutKind.Sequential)] private struct MouseInput { public int X, Y; public uint Data, Flags, Time; public UIntPtr Extra; }
    [StructLayout(LayoutKind.Sequential)] private struct MouseInputEvent { public uint Type; public MouseInput Mouse; }
    [StructLayout(LayoutKind.Sequential)] private struct Rect { public int Left, Top, Right, Bottom; }
    [DllImport("user32.dll")] private static extern IntPtr SetWindowsHookEx(int kind, HookCallback callback, IntPtr module, uint thread);
    [DllImport("user32.dll")] private static extern bool UnhookWindowsHookEx(IntPtr hook);
    [DllImport("user32.dll")] private static extern IntPtr CallNextHookEx(IntPtr hook, int code, IntPtr message, IntPtr data);
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode)] private static extern IntPtr GetModuleHandle(string name);
    [DllImport("user32.dll")] private static extern bool SetForegroundWindow(IntPtr window);
    [DllImport("user32.dll")] private static extern IntPtr GetForegroundWindow();
    [DllImport("user32.dll")] private static extern IntPtr WindowFromPoint(Point point);
    [DllImport("user32.dll")] private static extern IntPtr GetAncestor(IntPtr window, uint flags);
    [DllImport("user32.dll")] private static extern uint SendInput(uint count, MouseInputEvent[] input, int size);
    [DllImport("user32.dll")] private static extern bool GetWindowRect(IntPtr window, out Rect rect);
    [DllImport("user32.dll")] private static extern uint GetDpiForWindow(IntPtr window);
    [DllImport("user32.dll")] private static extern IntPtr GetThreadDesktop(uint thread);
    [DllImport("kernel32.dll")] private static extern uint GetCurrentThreadId();
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] private static extern bool GetUserObjectInformation(IntPtr handle, int index, StringBuilder value, uint length, out uint needed);
}

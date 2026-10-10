using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Runtime.Serialization;
using System.Text;
using System.Windows.Forms;

internal static class Program
{
    private const BindingFlags Hidden = BindingFlags.Instance | BindingFlags.NonPublic;
    private const BindingFlags Static = BindingFlags.Static | BindingFlags.NonPublic;
    private static Assembly production;
    private static int assertions;
    private static void Check(bool value, string name)
    { assertions++; if (!value) throw new Exception(name); }
    private static object Call(object value, string name, params object[] args)
        => value.GetType().GetMethod(name, Hidden | BindingFlags.Public).Invoke(value, args);
    private static void Pump() { for (var i = 0; i < 4; i++) Application.DoEvents(); }
    private static Form Create(string name, params object[] args)
        => (Form)Activator.CreateInstance(production.GetType("EightWest.Desktop." + name, true), Hidden | BindingFlags.Public, null, args, null);

    [STAThread]
    private static int Main(string[] args)
    {
        if (args.Length == 1 && args[0] == "--pointer-tag-probe") return PointerTagProbe.Run();
        if (args.Length == 2 && args[0] == "--default-pointer")
            return PointerApproachCases.Run(Path.GetFullPath(args[1]));
        // No SwitchDesktop, input injection, hooks, broker, installed companion,
        // network, or user's windows. All HWND tests live on a private desktop.
        if (args.Length > 0 && args[0] == "--isolated")
        {
            var name = new StringBuilder(256);
            if (!GetUserObjectInformation(GetThreadDesktop(GetCurrentThreadId()), 2, name, 512, out _)
                || !name.ToString().StartsWith("WestyUiFixture-", StringComparison.Ordinal))
                throw new Exception("UI fixture refuses the user's desktop");
            return Run(args.Skip(1).ToArray());
        }
        var desktopName = "WestyUiFixture-" + Guid.NewGuid().ToString("N");
        var desktop = CreateDesktop(desktopName, IntPtr.Zero, IntPtr.Zero, 0, 0x10000000, IntPtr.Zero);
        if (desktop == IntPtr.Zero) throw new Exception("CreateDesktop failed: " + Marshal.GetLastWin32Error());
        try
        {
            var arguments = new[] { Assembly.GetExecutingAssembly().Location, "--isolated" }.Concat(args).ToArray();
            if (arguments.Any(a => a.Contains("\""))) throw new Exception("Unexpected quote in fixture argument");
            var command = new StringBuilder(string.Join(" ", arguments.Select(a => "\"" + a + "\"")));
            var start = new StartupInfo { Size = Marshal.SizeOf(typeof(StartupInfo)), Desktop = desktopName,
                Flags = 0x100, Input = GetStdHandle(-10), Output = GetStdHandle(-11), Error = GetStdHandle(-12) };
            if (!CreateProcess(null, command, IntPtr.Zero, IntPtr.Zero, true, 0x08000000, IntPtr.Zero, null, ref start, out var child))
                throw new Exception("CreateProcess failed: " + Marshal.GetLastWin32Error());
            try
            {
                if (WaitForSingleObject(child.Process, 30000) != 0) { TerminateProcess(child.Process, 124); return 124; }
                GetExitCodeProcess(child.Process, out var result); return unchecked((int)result);
            }
            finally { CloseHandle(child.Thread); CloseHandle(child.Process); }
        }
        finally { CloseDesktop(desktop); }
    }

    // The child process starts directly on its isolated desktop, before the CLR
    // or WinForms can create any hidden HWNDs.
    [System.Runtime.CompilerServices.MethodImpl(System.Runtime.CompilerServices.MethodImplOptions.NoInlining)]
    private static int Run(string[] args)
    {
            production = Assembly.LoadFrom(Path.GetFullPath(args[0]));
            if (args.Length > 1 && args[1] == "--baseline")
            {
                var small = new Rectangle(0, 40, 300, 400);
                var old = Reach(new Rectangle(20, -30, 600, 700), 46, new Size(540, 720), new[] { small }, small);
                Check(!CaptionFits(old, 46, new[] { small }), "baseline reproduces an unreachable Close on a work area below minimum size");
                using (var bar = Create("ControlBar", (Action)(() => { })))
                    Check(bar.StartPosition == FormStartPosition.WindowsDefaultLocation && bar.Width >= 500,
                        "baseline reproduces a large bar with no deliberate edge placement");
                Console.WriteLine("REPRODUCED " + assertions + " baseline UI defects; laptop clipping cause remains unproven.");
                return 0;
            }
            Application.EnableVisualStyles(); Application.SetCompatibleTextRenderingDefault(false);
            if (args.Length == 2 && args[1] == "--pointer-boundary-baseline")
            { PointerBoundaryCases.Reproduce(production); return 0; }
            if (args.Length == 2 && args[1] == "--pointer-boundary")
            { PointerBoundaryCases.Run(production); return 0; }
            if (args.Length == 2 && (args[1] == "--pointer-confirmation" || args[1] == "--pointer-confirmation-baseline"))
            { PointerBoundaryCases.Confirmation(production, args[1] == "--pointer-confirmation-baseline"); return 0; }
            if (args.Length == 3 && args[1] == "--existing")
            {
                var existing = Assembly.LoadFrom(Path.GetFullPath(args[2])).GetType("Program", true);
                existing.GetMethod("ReachableCases", Static).Invoke(null, null);
                existing.GetMethod("PlacementCases", Static).Invoke(null, null);
                existing.GetMethod("TakeoverCallbacks", Static).Invoke(null, new object[] { args[0] });
                Console.WriteLine("PASS existing caption/restore/takeover focused methods on the isolated desktop.");
                return 0;
            }
            Geometry(); Chat(); Bar(); assertions += PositionedMouseCases.Run(production); assertions += PointerBoundaryCases.Run(production);
            Console.WriteLine("PASS " + assertions + " focused UI assertions on an isolated desktop; no physical-input acceptance claim.");
            return 0;
    }

    private static Rectangle Reach(Rectangle bounds, int caption, Size minimum, Rectangle[] areas, Rectangle nearest, int frame = 0)
        => (Rectangle)production.GetType("EightWest.Desktop.CompanionWindow").GetMethod("Reachable", Static)
            .Invoke(null, new object[] { bounds, caption, minimum, areas, nearest, frame });
    private static bool CaptionFits(Rectangle bounds, int caption, Rectangle[] areas, int frame = 0)
        => areas.Any(a => a.Contains(new Rectangle(bounds.Left + frame, bounds.Top, caption, caption)))
            && areas.Any(a => a.Contains(new Rectangle(bounds.Right - frame - caption, bounds.Top, caption, caption)));
    private static Rectangle Edge(Rectangle bounds, Rectangle area, int margin, bool first)
        => (Rectangle)production.GetType("EightWest.Desktop.ControlBar").GetMethod("EdgeBounds", Static)
            .Invoke(null, new object[] { bounds, area, margin, first });
    private static void Geometry()
    {
        var areas = new[] { new Rectangle(0, 40, 1920, 1040), new Rectangle(-1600, -900, 1600, 860),
            new Rectangle(1920, 300, 1280, 680), new Rectangle(60, 0, 1860, 1080), new Rectangle(0, 0, 300, 400) };
        foreach (var dpi in new[] { 96, 120, 144, 192, 240, 288 })
        foreach (var area in areas)
        {
            var caption = 31 * dpi / 96;
            var unreachable = new Rectangle(area.Left - 50, area.Top - 200, 436 * dpi / 96, 679 * dpi / 96);
            var actual = Reach(unreachable, caption, new Size(360 * dpi / 96, 480 * dpi / 96), new[] { area }, area);
            Check(area.Contains(actual) && CaptionFits(actual, caption, new[] { area }), "caption and Close fit at DPI " + dpi + " in " + area);
            var bar = Edge(new Rectangle(unreachable.Location, new Size(400 * dpi / 96, 52 * dpi / 96)), area, 8 * dpi / 96, true);
            Check(area.Contains(bar) && bar.Bottom <= area.Bottom && bar.Right <= area.Right, "initial edge bar fits work area at DPI " + dpi);
            var dragged = Edge(new Rectangle(area.Left + 20, area.Top + area.Height / 2, bar.Width, bar.Height), area, 8 * dpi / 96, false);
            Check(area.Contains(dragged) && dragged.Left <= area.Left + 8 * dpi / 96, "drag release docks at the nearest edge");
        }
        var primary = new Rectangle(0, 0, 1920, 1040); var right = new Rectangle(1920, 0, 1920, 1040);
        var spanning = new Rectangle(1700, 100, 436, 679);
        Check(Reach(spanning, 31, new Size(360, 480), new[] { primary, right }, primary) == spanning,
            "reachable placement spanning monitors is preserved");
        var snapped = new Rectangle(-7, 0, 974, 1047);
        Check(Reach(snapped, 31, new Size(360, 480), new[] { primary }, primary, 8) == snapped,
            "invisible frame of a snapped window is not mistaken for clipping");
    }
    private static bool CaptionFits(Form window)
    {
        var client = window.RectangleToScreen(window.ClientRectangle);
        return CaptionFits(window.Bounds, client.Top - window.Top,
            Screen.AllScreens.Select(s => s.WorkingArea).ToArray(), client.Left - window.Left);
    }
    private static void Chat()
    {
        using (var chat = Create("CompanionWindow"))
        {
            Call(chat, "Present"); Pump();
            var handle = chat.Handle; var area = Screen.FromControl(chat).WorkingArea;
            Check(CaptionFits(chat), "initial title bar and Close are reachable");
            var valid = chat.Bounds;
            chat.Top = area.Top - 70; Pump();
            Check(CaptionFits(chat) && chat.Handle == handle, "programmatic/OS move with clipped caption is corrected without recreating the chat");
            chat.WindowState = FormWindowState.Minimized; Pump(); chat.Hide(); Call(chat, "Present"); Pump();
            Check(chat.Visible && chat.WindowState == FormWindowState.Normal && CaptionFits(chat), "hidden minimized chat reopens reachable");
            chat.WindowState = FormWindowState.Minimized; Pump(); chat.WindowState = FormWindowState.Normal; Pump();
            Check(CaptionFits(chat) && chat.Handle == handle, "OS restore keeps caption reachable and WebView host handle stable");
            chat.Bounds = valid; chat.Hide(); Call(chat, "Present"); Pump();
            Check(chat.Bounds == valid, "valid user size and location survive reopen");
            chat.MinimumSize = new Size(area.Width + 100, area.Height + 100);
            chat.Bounds = new Rectangle(area.Left, area.Top - 80, area.Width + 200, area.Height + 200); Pump();
            Check(chat.MinimumSize.Width <= area.Width && chat.MinimumSize.Height <= area.Height && CaptionFits(chat),
                "minimum is capped to the actual work area before correcting the caption");
            chat.Bounds = valid;
            Call(chat, "OnResizeBegin", EventArgs.Empty); chat.Top = area.Top - 70; Pump();
            Check(chat.Top == area.Top - 70, "placement does not fight an in-progress user drag");
            Call(chat, "OnResizeEnd", EventArgs.Empty); Pump();
            Check(CaptionFits(chat), "finished user drag clamps unreachable caption");
        }
    }
    private static void Bar()
    {
        var stopped = 0;
        using (var target = new Form { StartPosition = FormStartPosition.Manual, Bounds = new Rectangle(80, 80, 300, 220), Text = "Owned fixture target" })
        using (var bar = Create("ControlBar", (Action)(() => stopped++)))
        {
            target.Show(); target.Activate(); Pump(); var foreground = GetForegroundWindow();
            bar.Show(); Pump();
            var area = Screen.FromControl(bar).WorkingArea;
            Check(area.Contains(bar.Bounds), "shown bar stays within its real monitor work area");
            Check(GetForegroundWindow() == foreground, "showing the bar preserves foreground");
            Check(bar.Height <= 52 * Math.Max(96, GetDpiForWindow(bar.Handle)) / 96 && bar.FormBorderStyle == FormBorderStyle.None,
                "compact single-row bar removes the obstructive extra caption");
            var mouseActivate = Message.Create(bar.Handle, 0x0021, target.Handle, IntPtr.Zero);
            var messageArgs = new object[] { mouseActivate }; bar.GetType().GetMethod("WndProc", Hidden).Invoke(bar, messageArgs);
            Check(((Message)messageArgs[0]).Result == new IntPtr(3) && GetForegroundWindow() == foreground,
                "clicks request MA_NOACTIVATE while preserving delivery");
            var button = (Button)bar.Controls[0]; var notice = (Label)bar.Controls[1];
            bar.GetType().GetProperty("Controlling").SetValue(bar, true);
            Check(button.Text == "Take control · Escape" && notice.Text.Contains("ESCAPE"), "Take control and Escape stay visible");
            Check(button.Bounds.Width > 0 && button.Bounds.Height > 0 && bar.ClientRectangle.Contains(button.Bounds), "takeover button is fully visible");
            Check(!button.Bounds.IntersectsWith(notice.Bounds), "notice never covers the takeover button");
            Check(bar.GetChildAtPoint(new Point(button.Left + 10, button.Top + 10)) == button, "takeover button owns its visible hit target");
            button.PerformClick(); Check(stopped == 1, "production Take control callback remains usable");
            SendMessage(bar.Handle, 0x0312, new IntPtr(1), IntPtr.Zero); Check(stopped == 2, "registered emergency hotkey callback still stops");
            var focus = GetFocus(); var activeForm = Form.ActiveForm;
            var clickPoint = new IntPtr(10 | (10 << 16));
            SendMessage(button.Handle, 0x0201, new IntPtr(1), clickPoint);
            SendMessage(button.Handle, 0x0202, IntPtr.Zero, clickPoint); Pump();
            Check(stopped == 3, "real button window dispatch delivers a full press/release click");
            Console.WriteLine("Owned fixture focus before=" + focus + " after=" + GetFocus() + "; active before=" + activeForm?.Text
                + " after=" + Form.ActiveForm?.Text + "; foreground before=" + foreground + " after=" + GetForegroundWindow());
            Check(GetFocus() == focus && Form.ActiveForm == activeForm && GetForegroundWindow() == foreground,
                "button dispatch preserves focus, active form and foreground");
            var evidence = Environment.GetEnvironmentVariable("WESTY_UI_FIXTURE_OUTPUT");
            if (!string.IsNullOrEmpty(evidence))
            {
                using (var bitmap = new Bitmap(bar.Width, bar.Height))
                {
                    bar.DrawToBitmap(bitmap, new Rectangle(Point.Empty, bitmap.Size));
                    bitmap.Save(Path.Combine(evidence, "control-bar.png"));
                }
            }
            var bounds = bar.Bounds; bar.Hide(); bar.Show(); Pump();
            Check(bar.Bounds == bounds && GetForegroundWindow() == foreground, "hide/reopen retains edge placement without focus theft");
            var accepted = (bool)bar.GetType().GetProperty("CaptureExclusionRequested", Hidden).GetValue(bar);
            if (accepted)
            {
                Check(GetWindowDisplayAffinity(bar.Handle, out var affinity) && affinity == 0x11, "OS confirms capture exclusion on the actual owned HWND");
                Console.WriteLine("Capture exclusion affinity accepted; pixel composition on the user's/laptop desktop is not exercised.");
            }
            else Console.WriteLine("Capture exclusion unavailable on isolated desktop; no pixel-exclusion pass claimed.");
            Mouse(bar, button, notice, target);
        }
    }
    private static void Mouse(Form bar, Button button, Label notice, Form target)
    {
        var filterType = production.GetType("EightWest.Desktop.ControlBarMouse", true);
        var filter = Activator.CreateInstance(filterType, Hidden | BindingFlags.Public, null, new object[] { bar }, null);
        Func<int, Point, bool, bool, string, bool?> route = (message, point, injected, active, epoch)
            => (bool?)Call(filter, "Filter", message, point, injected, active, epoch);
        // These policy-only calls do not post an actual UI message. Explicitly
        // acknowledge simulated consumption; PointerBoundaryCases queues real
        // private HWND messages and checks the pending interval separately.
        Action consumedUp = () => Call(bar, "AcknowledgePhysicalRelease", bar, new MouseEventArgs(MouseButtons.Left, 1, 10, 10, 0));
        var inside = button.PointToScreen(new Point(10, 10)); var outside = target.PointToScreen(new Point(30, 30));
        Check(route(0x0201, outside, false, true, "a") == null, "outside press retains physical suppression");
        target.Capture = true;
        Check(route(0x0201, inside, false, true, "a") == null, "another window's capture cannot receive the bar exception");
        target.Capture = false;
        using (var cover = new Form { TopMost = true, StartPosition = FormStartPosition.Manual, Bounds = bar.Bounds, FormBorderStyle = FormBorderStyle.None })
        {
            cover.Show(); Pump();
            Check(route(0x0201, inside, false, true, "a") == null, "an occluding window cannot borrow the bar's rectangle");
        }
        Pump();
        Check(route(0x0201, inside, true, true, "a") == null, "injected input cannot use the physical UI exception");
        Check(route(0x0202, inside, false, true, "a") == null, "unpaired release cannot leak to the bar");
        Check(route(0x0201, inside, false, true, "a") == false, "owned visible button accepts physical press");
        button.Capture = true;
        Check(route(0x0200, outside, false, true, "a") == false, "owned capture keeps the gesture when pointer leaves bar");
        Check(route(0x0202, outside, false, true, "a") == false, "owned press receives its matching release through capture");
        button.Capture = false; consumedUp();
        Check(route(0x0200, outside, false, true, "a") == false, "ordinary motion remains possible after release without ending control");
        Check(route(0x020A, outside, false, true, "a") == null && route(0x0201, outside, false, true, "a") == null,
            "outside wheel and buttons still retain suppression while ordinary motion passes");
        Check(route(0x0201, inside, false, true, "a") == false, "second owned gesture begins");
        button.Capture = true; route(0x0200, inside, false, true, "a"); bar.Hide(); Pump();
        Check(route(0x0202, outside, false, false, null) == true, "hide/Stop drains pending release instead of leaking to another app");
        bar.Show(); Pump(); inside = button.PointToScreen(new Point(10, 10));
        route(0x0201, inside, false, true, "a"); button.Capture = true; route(0x0200, inside, false, true, "a");
        Check(route(0x0202, inside, false, true, "b") == true, "replacement task cannot inherit an old press"); Pump();
        button.Capture = false;
        route(0x0201, inside, false, true, "b"); button.Capture = true; route(0x0200, inside, false, true, "b");
        button.Capture = false;
        Check(route(0x0202, inside, false, true, "b") == true, "lost owned capture cancels the old press");
        var grip = notice.PointToScreen(new Point(12, 12));
        route(0x0201, grip, false, true, "b"); notice.Capture = true;
        Check(route(0x0200, outside, false, true, "b") == false, "grip drag may leave bar while the owned control holds capture");
        Check(route(0x0202, outside, false, true, "b") == false, "grip drag delivers release"); notice.Capture = false; consumedUp();
        // Exercise production Mouse/Keyboard with actual bar HWNDs and synthetic
        // hook structs. Bypassing constructor avoids installing hooks/watchdog.
        var gateType = production.GetType("EightWest.Desktop.SessionGate", true);
        var gate = Activator.CreateInstance(gateType); var input = gateType.GetProperty("Input").GetValue(gate);
        Call(input, "Start", "fixture");
        var hookType = production.GetType("EightWest.Desktop.NativePhysicalInputControl", true);
        var hook = FormatterServices.GetUninitializedObject(hookType);
        hookType.GetField("gate", Hidden).SetValue(hook, gate); hookType.GetField("barMouse", Hidden).SetValue(hook, filter);
        var memory = Marshal.AllocHGlobal(64);
        try {
            Func<Point, int, int> callback = (point, message) => {
                Marshal.StructureToPtr(new MouseData { X = point.X, Y = point.Y }, memory, false);
                return ((IntPtr)Call(hook, "Mouse", 0, new IntPtr(message), memory)).ToInt32();
            };
            Check(callback(outside, 0x0201) == 1, "actual hook suppresses outside physical press");
            Check(callback(outside, 0x0200) == 0 && (bool)input.GetType().GetProperty("Active").GetValue(input),
                "hook policy passes ordinary outside motion and keeps the lease active; not a hardware movement test");
            Check(callback(inside, 0x0201) == 0, "actual hook passes owned button press"); button.Capture = true;
            Check(callback(inside, 0x0202) == 0, "actual hook passes owned button release"); button.Capture = false; consumedUp();
            Marshal.StructureToPtr(new KeyboardData { Key = 0x1b }, memory, false);
            Check(((IntPtr)Call(hook, "Keyboard", 0, new IntPtr(0x0100), memory)).ToInt32() == 1
                && !(bool)input.GetType().GetProperty("Active").GetValue(input), "Escape still immediately releases the synthetic input lease");
        } finally { Marshal.FreeHGlobal(memory); }
        var prepare = bar.GetType().GetMethod("PreparePointer", Static);
        Func<Point, bool> preparePoint = point => (bool)prepare.Invoke(null, new object[] { point });
        inside = button.PointToScreen(new Point(10, 10));
        var oldBounds = bar.Bounds;
        route(0x0201, inside, false, true, "c");
        Check(!preparePoint(inside) && bar.Bounds == oldBounds, "a pending physical press blocks task pointer input before UI capture begins");
        button.Capture = true;
        Check(!preparePoint(inside), "a captured button blocks task pointer input");
        route(0x0202, inside, false, true, "c");
        Check(!preparePoint(inside), "capture still protects the queued release after the hook has passed it");
        button.Capture = false; consumedUp();
        var focus = GetFocus();
        Check(preparePoint(inside) && !bar.Bounds.Contains(inside), "released bar moves clear of the exact task point before a mouse batch");
        Check(GetFocus() == focus, "clearing a task point does not steal focus");
        inside = button.PointToScreen(new Point(10, 10));
        notice.Capture = true; oldBounds = bar.Bounds;
        Check(!preparePoint(outside) && bar.Bounds == oldBounds, "an owned drag blocks all task mouse batches without releasing the user's capture");
        notice.Capture = false;
        Check(preparePoint(outside), "mouse preparation resumes when the user releases the drag");
        route(0x0201, inside, false, true, "c"); button.Capture = true; route(0x0200, inside, false, true, "c");
        bar.Dispose();
        Check(route(0x0202, outside, false, true, "c") == true, "destroyed bar drains old release deterministically");
    }
    [StructLayout(LayoutKind.Sequential)] private struct MouseData { public int X, Y; public uint Data, Flags, Time; public UIntPtr Extra; }
    [StructLayout(LayoutKind.Sequential)] private struct KeyboardData { public uint Key, Scan, Flags, Time; public UIntPtr Extra; }
    [DllImport("user32.dll", CharSet = CharSet.Unicode, SetLastError = true)] private static extern IntPtr CreateDesktop(string name, IntPtr device, IntPtr mode, uint flags, uint access, IntPtr security);
    [DllImport("user32.dll")] private static extern bool CloseDesktop(IntPtr desktop);
    [DllImport("user32.dll")] private static extern IntPtr GetThreadDesktop(uint thread);
    [DllImport("kernel32.dll")] private static extern uint GetCurrentThreadId();
    [DllImport("user32.dll")] private static extern IntPtr GetForegroundWindow();
    [DllImport("user32.dll")] private static extern IntPtr GetFocus();
    [DllImport("user32.dll")] private static extern int GetDpiForWindow(IntPtr window);
    [DllImport("user32.dll")] private static extern bool GetWindowDisplayAffinity(IntPtr window, out uint affinity);
    [DllImport("user32.dll")] private static extern IntPtr SendMessage(IntPtr window, uint message, IntPtr wParam, IntPtr lParam);
    [DllImport("user32.dll", CharSet = CharSet.Unicode)] private static extern bool GetUserObjectInformation(IntPtr handle, int index, StringBuilder value, uint length, out uint needed);
    [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)] private struct StartupInfo
    {
        public int Size; public string Reserved, Desktop, Title;
        public int X, Y, Width, Height, XChars, YChars, Fill, Flags;
        public short Show, ReservedSize; public IntPtr ReservedBytes, Input, Output, Error;
    }
    [StructLayout(LayoutKind.Sequential)] private struct ProcessInfo { public IntPtr Process, Thread; public uint Id, ThreadId; }
    [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)] private static extern bool CreateProcess(string app, StringBuilder command,
        IntPtr processSecurity, IntPtr threadSecurity, bool inherit, uint flags, IntPtr environment, string directory, ref StartupInfo start, out ProcessInfo process);
    [DllImport("kernel32.dll")] private static extern IntPtr GetStdHandle(int type);
    [DllImport("kernel32.dll")] private static extern uint WaitForSingleObject(IntPtr handle, uint milliseconds);
    [DllImport("kernel32.dll")] private static extern bool GetExitCodeProcess(IntPtr process, out uint code);
    [DllImport("kernel32.dll")] private static extern bool TerminateProcess(IntPtr process, uint code);
    [DllImport("kernel32.dll")] private static extern bool CloseHandle(IntPtr handle);
}

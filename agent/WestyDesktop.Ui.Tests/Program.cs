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
            if (args.Length == 3 && args[1] == "--existing")
            {
                var existing = Assembly.LoadFrom(Path.GetFullPath(args[2])).GetType("Program", true);
                existing.GetMethod("ReachableCases", Static).Invoke(null, null);
                existing.GetMethod("PlacementCases", Static).Invoke(null, null);
                Console.WriteLine("PASS existing caption/restore focused methods on the isolated desktop.");
                return 0;
            }
            Geometry(); Glow(); Chat(); Bar();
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
    private static object GlowCall(string name, params object[] args)
        => production.GetType("EightWest.Desktop.ControlGlow").GetMethod(name, Static).Invoke(null, args);
    private static void Glow()
    {
        foreach (var monitor in new[] { new Rectangle(0, 0, 1920, 1080), new Rectangle(-1600, -900, 1600, 900),
            new Rectangle(1920, 300, 1280, 720), new Rectangle(0, 0, 3840, 2160), new Rectangle(5, 5, 30, 20) })
        foreach (var thickness in new[] { 22, 33, 44 })
        {
            var strips = (Rectangle[])GlowCall("Strips", monitor, thickness);
            var t = Math.Max(1, Math.Min(thickness, Math.Min(monitor.Width, monitor.Height) / 2));
            var area = strips.Sum(s => (long)Math.Max(0, s.Width) * Math.Max(0, s.Height));
            Check(strips.All(s => s.Width <= 0 || s.Height <= 0 || monitor.Contains(s)), "glow strips stay on their monitor " + monitor);
            Check(area == (long)monitor.Width * monitor.Height - (long)(monitor.Width - 2 * t) * (monitor.Height - 2 * t),
                "glow strips cover exactly the monitor border " + monitor + " at " + thickness);
            for (var i = 0; i < strips.Length; i++) for (var j = i + 1; j < strips.Length; j++)
                Check(!strips[i].IntersectsWith(strips[j]), "glow strips never overlap " + monitor);
        }
        var alpha = Enumerable.Range(0, 22).Select(d => (int)GlowCall("Alpha", d, 22, 3)).ToArray();
        Check(alpha[0] == 235 && (int)GlowCall("Alpha", 22, 22, 3) == 0 && (int)GlowCall("Alpha", -1, 22, 3) == 0,
            "glow is strongest at the screen edge and gone at its inner edge");
        Check(alpha.Skip(3).Zip(alpha.Skip(4), (a, b) => a >= b).All(x => x), "glow fades steadily inward");
        var screen = new Rectangle(-100, 50, 400, 300);
        var strip = (Rectangle[])GlowCall("Strips", screen, 22); var top = strip[0]; var left = strip[2];
        var topPixels = (int[])GlowCall("Pixels", top, screen, alpha); var leftPixels = (int[])GlowCall("Pixels", left, screen, alpha);
        int A(int pixel) => (pixel >> 24) & 0xff;
        Check(A(topPixels[0]) == 235 && A(topPixels[200]) == 235, "top edge row is the crisp line");
        Check(A(topPixels[21 * top.Width + 5]) == alpha[5] && A(leftPixels[5]) == alpha[5],
            "corner rows of the top strip continue the left edge without a seam");
        Check(A(topPixels[21 * top.Width + 200]) == alpha[21] && A(leftPixels[21]) == alpha[21], "glow fades to its inner edge");
        Check(topPixels.All(p => ((p >> 16) & 0xff) <= A(p) && ((p >> 8) & 0xff) <= A(p) && (p & 0xff) <= A(p)), "glow pixels are premultiplied");
        var levels = Enumerable.Range(0, 96).Select(i => (int)(byte)GlowCall("Level", i)).ToArray();
        Check(levels[0] == 255 && levels[48] == 255 && levels.Min() == 158 && levels[24] == 158, "glow pulses between full and 62% every 2.4 seconds");
    }
    private static IntPtr[] GlowHandles(Form bar)
    {
        var glow = bar.GetType().GetField("glow", Hidden).GetValue(bar);
        return ((System.Collections.Generic.IEnumerable<IntPtr>)glow.GetType().GetProperty("Handles", Hidden).GetValue(glow)).ToArray();
    }
    private static void GlowWindows(Form bar, IntPtr foreground)
    {
        const int need = 0x00080000 | 0x20 | 0x80 | 0x08000000 | 0x08; // layered, click-through, tool, no-activate, topmost
        var handles = GlowHandles(bar);
        var expected = Screen.AllScreens.Sum(s => ((Rectangle[])GlowCall("Strips", s.Bounds, 22)).Count(r => r.Width > 0 && r.Height > 0));
        Check(handles.Length == expected && handles.Length >= 4, "every monitor edge glows while the bar is shown: " + handles.Length + " of " + expected);
        foreach (var handle in handles)
        {
            Check(IsWindowVisible(handle) && (GetWindowLong(handle, -20) & need) == need, "glow edge is visible, layered, click-through, tool, no-activate and topmost");
            Check(GetWindowTextLength(handle) == 0, "glow edge has no title, so it is never listed as a window");
            Check(SendMessage(handle, 0x0084, IntPtr.Zero, IntPtr.Zero) == new IntPtr(-1), "glow edge passes every hit test through");
        }
        Check(GetForegroundWindow() == foreground, "showing the glow preserves foreground");
        var order = new System.Collections.Generic.List<IntPtr>();
        for (var window = GetTopWindow(IntPtr.Zero); window != IntPtr.Zero; window = GetWindow(window, 2)) order.Add(window);
        Check(order.IndexOf(bar.Handle) >= 0 && handles.All(h => order.IndexOf(h) > order.IndexOf(bar.Handle)), "the control bar stays above the glow");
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
            GlowWindows(bar, foreground);
            Check(bar.Height <= 52 * Math.Max(96, GetDpiForWindow(bar.Handle)) / 96 && bar.FormBorderStyle == FormBorderStyle.None,
                "compact single-row bar removes the obstructive extra caption");
            var mouseActivate = Message.Create(bar.Handle, 0x0021, target.Handle, IntPtr.Zero);
            var messageArgs = new object[] { mouseActivate }; bar.GetType().GetMethod("WndProc", Hidden).Invoke(bar, messageArgs);
            Check(((Message)messageArgs[0]).Result == new IntPtr(3) && GetForegroundWindow() == foreground,
                "clicks request MA_NOACTIVATE while preserving delivery");
            var button = (Button)bar.Controls[0]; var notice = (Label)bar.Controls[1];
            bar.GetType().GetProperty("Controlling").SetValue(bar, true);
            Check(button.Text == "Take control · Ctrl+Alt+F12" && notice.Text.Contains("Stop"), "Take control and explicit Stop stay visible: " + button.Text + " / " + notice.Text);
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
            var glowing = GlowHandles(bar);
            var bounds = bar.Bounds; bar.Hide(); Pump();
            Check(GlowHandles(bar).Length == 0 && glowing.All(h => !IsWindow(h)), "hiding the bar removes the glow from every monitor");
            bar.Show(); Pump();
            Check(bar.Bounds == bounds && GetForegroundWindow() == foreground, "hide/reopen retains edge placement without focus theft");
            GlowWindows(bar, foreground);
            if (GetWindowDisplayAffinity(GlowHandles(bar)[0], out var glowAffinity) && glowAffinity == 0x11)
                Console.WriteLine("Glow capture exclusion accepted on the isolated desktop.");
            else Console.WriteLine("Glow capture exclusion unavailable on isolated desktop; no pixel-exclusion pass claimed.");
            var accepted = (bool)bar.GetType().GetProperty("CaptureExclusionRequested", Hidden).GetValue(bar);
            if (accepted)
            {
                Check(GetWindowDisplayAffinity(bar.Handle, out var affinity) && affinity == 0x11, "OS confirms capture exclusion on the actual owned HWND");
                Console.WriteLine("Capture exclusion affinity accepted; pixel composition on the user's/laptop desktop is not exercised.");
            }
            else Console.WriteLine("Capture exclusion unavailable on isolated desktop; no pixel-exclusion pass claimed.");
        }
    }
    [DllImport("user32.dll", CharSet = CharSet.Unicode, SetLastError = true)] private static extern IntPtr CreateDesktop(string name, IntPtr device, IntPtr mode, uint flags, uint access, IntPtr security);
    [DllImport("user32.dll")] private static extern bool CloseDesktop(IntPtr desktop);
    [DllImport("user32.dll")] private static extern IntPtr GetThreadDesktop(uint thread);
    [DllImport("kernel32.dll")] private static extern uint GetCurrentThreadId();
    [DllImport("user32.dll")] private static extern IntPtr GetForegroundWindow();
    [DllImport("user32.dll")] private static extern IntPtr GetFocus();
    [DllImport("user32.dll")] private static extern int GetDpiForWindow(IntPtr window);
    [DllImport("user32.dll")] private static extern bool GetWindowDisplayAffinity(IntPtr window, out uint affinity);
    [DllImport("user32.dll")] private static extern IntPtr SendMessage(IntPtr window, uint message, IntPtr wParam, IntPtr lParam);
    [DllImport("user32.dll")] private static extern bool IsWindow(IntPtr window);
    [DllImport("user32.dll")] private static extern bool IsWindowVisible(IntPtr window);
    [DllImport("user32.dll")] private static extern int GetWindowLong(IntPtr window, int index);
    [DllImport("user32.dll")] private static extern int GetWindowTextLength(IntPtr window);
    [DllImport("user32.dll")] private static extern IntPtr GetTopWindow(IntPtr window);
    [DllImport("user32.dll")] private static extern IntPtr GetWindow(IntPtr window, uint command);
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

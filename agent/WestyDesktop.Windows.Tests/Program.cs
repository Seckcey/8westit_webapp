using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Runtime.Serialization;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Threading;
using System.Windows.Forms;
using EightWest.Desktop;

internal static class Program
{
    private static int assertions;
    private static void Check(bool value, string name)
    { assertions++; if (!value) throw new Exception(name); }

    [STAThread]
    private static int Main(string[] args)
    {
        if (args.Length == 2 && args[0] == "--takeover") return TakeoverCallbacks(args[1]);
        // A second copy of this test executable exercises real cross-process
        // Windows events. It never instantiates the companion, broker or agent.
        if (args.Length == 3 && args[0] == "--secondary")
        {
            using (var other = new CompanionInstance(args[1]))
            {
                if (other.IsPrimary) return 2;
                if (args[2] == "show") other.RequestShow();
                return 0;
            }
        }
        var name = "fixture-" + Guid.NewGuid().ToString("N");
        using (var first = new CompanionInstance(name))
        {
            Check(first.IsPrimary, "first process owns the instance");
            Check(!first.TakeShowRequest(), "background starts without a launch request");
            Child(name, "background");
            Check(!first.TakeShowRequest(), "duplicate logon cannot reveal a window");
            Child(name, "show");
            Check(first.TakeShowRequest(), "second manual launch reaches the original process");
            Check(!first.TakeShowRequest(), "launch event is consumed once");
            Child(name, "show");
            Check(first.TakeShowRequest(), "later manual launch still works");
            using (var isolated = new CompanionInstance(name + "-isolated"))
            {
                Check(isolated.IsPrimary, "different instance has independent ownership");
                isolated.RequestShow();
                Check(!first.TakeShowRequest() && isolated.TakeShowRequest(), "signal stays in its named instance");
            }
            var signal = (EventWaitHandle)typeof(CompanionInstance).GetField("show", BindingFlags.NonPublic | BindingFlags.Instance).GetValue(first);
            var security = signal.GetAccessControl();
            var rules = security.GetAccessRules(true, true, typeof(SecurityIdentifier));
            Check(security.AreAccessRulesProtected, "event does not inherit broad permissions");
            Check(rules.Count == 1 && rules[0].IdentityReference.Value == WindowsIdentity.GetCurrent().User.Value,
                "only the current user receives the activation event ACL");
        }
        using (var reopened = new CompanionInstance(name)) Check(reopened.IsPrimary, "exit releases ownership");
        Application.EnableVisualStyles(); Application.SetCompatibleTextRenderingDefault(false);
        using (var window = new CompanionWindow())
        {
            window.Show(); Application.DoEvents();
            Check(window.Visible && window.Connect.Visible, "manual launch has a visible connection path");
            Check(!window.StopControl.Visible, "opening UI grants no computer control");
            Check(window.Text == "Westy Companion", "native window uses the Companion product name");
            var logo = (PictureBox)window.Controls.Find("westy-brand-logo", true)[0];
            Check(logo.Image != null && logo.Image.Width == 2172 && logo.Image.Height == 724,
                "authentic horizontal logo is embedded at its original dimensions");
            Check(((Bitmap)logo.Image).GetPixel(0, 0).A == 0 && logo.SizeMode == PictureBoxSizeMode.Zoom,
                "logo transparency and aspect ratio are retained");
            Check(window.Icon != null, "Companion window and tray icon resource is available");
            var original = window.Handle;
            window.Hide(); window.Present(); Application.DoEvents();
            Check(window.Visible && window.Handle == original, "manual reopen preserves the same window");
            CheckLayout(window);
            if (args.Length == 1)
            {
                Directory.CreateDirectory(args[0]);
                Capture(window, Path.Combine(args[0], "westy-launch.png"));
                window.ClientSize = new Size(350, 470);
                window.Status.Text = CompanionLaunch.ConnectionMessage("revoked");
                window.Connect.Text = "Reconnect Westy"; Application.DoEvents();
                CheckLayout(window);
                Capture(window, Path.Combine(args[0], "westy-reconnect.png"));
            }
        }
        Console.WriteLine("PASS " + assertions + " Windows companion launch assertions");
        return 0;
    }

    private static int TakeoverCallbacks(string executable)
    {
        // Keep the existing CI entrypoint, but exercise explicit production
        // controls and simulated callback structs. No hooks are installed and
        // no mouse/keyboard input is sent to the operating system.
        var assembly = Assembly.LoadFrom(Path.GetFullPath(executable));
        var gateType = assembly.GetType("EightWest.Desktop.SessionGate", true);
        Check(assembly.GetType("EightWest.Desktop.UserTakeoverMonitor", false) == null,
            "production has no passive mouse/keyboard takeover monitor");
        Check(assembly.GetType("EightWest.Desktop.TakeoverInput", false) == null,
            "production has no passive input cancellation classifier");
        var grantType = assembly.GetType("EightWest.Desktop.DesktopGrant", true);
        var gate = Activator.CreateInstance(gateType);
        var grant = Activator.CreateInstance(grantType);
        Action<string, object> set = (name, value) => grantType.GetProperty(name).SetValue(grant, value);
        var now = DateTimeOffset.UtcNow.ToUnixTimeSeconds();
        set("contract", assembly.GetType("EightWest.Desktop.DesktopContract", true).GetField("ControlVersion").GetRawConstantValue());
        foreach (var name in new[] { "session_id", "task_id", "conversation_id", "epoch" }) set(name, Guid.NewGuid().ToString("N"));
        set("origin_channel", "companion"); set("subject", "t1u2"); set("display_name", "Synthetic user");
        set("device_name", "Synthetic explicit control test"); set("intent", "Test deliberate Stop without controlling anything");
        set("expires_at", now + 60); set("allowed_origins", new string[0]);
        Action start = () => gateType.GetMethod("StartAuthorizedTask").Invoke(gate, new[] { grant, (object)now });
        Func<bool> active = () => (bool)gateType.GetProperty("Active").GetValue(gate);
        var barType = assembly.GetType("EightWest.Desktop.ControlBar", true);
        Action stop = () => gateType.GetMethod("Stop").Invoke(gate, new object[] { "native_stop" });
        using (var bar = (Form)Activator.CreateInstance(barType, new object[] { stop }))
        {
            barType.GetProperty("Controlling").SetValue(bar, true);
            Check(((Label)bar.Controls[1]).Text == "Press ESCAPE to take control and cancel the task.",
                "active control displays the exact Escape handoff notice");
            var parameters = (CreateParams)barType.GetProperty("CreateParams", BindingFlags.NonPublic | BindingFlags.Instance).GetValue(bar);
            Check((parameters.ExStyle & 0x08000000) != 0
                && (bool)barType.GetProperty("ShowWithoutActivation", BindingFlags.NonPublic | BindingFlags.Instance).GetValue(bar),
                "control notice never requests activation or keyboard focus");
            start(); bar.Show(); Application.DoEvents();
            Check(active(), "opening the production control bar does not stop its grant");
            var button = (Button)bar.Controls[0];
            Check(button.Text.StartsWith("Take control"), "the explicit takeover control is visible");
            Check(button.Text == "Take control · Escape", "exclusive control advertises its available cancellation key");
            button.PerformClick();
            Check(!active() && (string)gateType.GetProperty("LastReason").GetValue(gate) == "native_stop",
                "the production Take control button ends the grant explicitly");
            start();
            var hotkey = Message.Create(bar.Handle, 0x0312, new IntPtr(1), IntPtr.Zero);
            barType.GetMethod("WndProc", BindingFlags.NonPublic | BindingFlags.Instance).Invoke(bar, new object[] { hotkey });
            Check(!active(), "the explicit registered hotkey path still ends control");
        }
        // Exercise the actual native callback, including flag/tag interpretation,
        // with synthetic memory. Bypass its constructor to avoid OS hook setup.
        var hookType = assembly.GetType("EightWest.Desktop.NativePhysicalInputControl", true);
        var hook = FormatterServices.GetUninitializedObject(hookType);
        hookType.GetField("gate", BindingFlags.NonPublic | BindingFlags.Instance).SetValue(hook, gate);
        var keyboard = hookType.GetMethod("Keyboard", BindingFlags.NonPublic | BindingFlags.Instance);
        var mouse = hookType.GetMethod("Mouse", BindingFlags.NonPublic | BindingFlags.Instance);
        var memory = Marshal.AllocHGlobal(Math.Max(Marshal.SizeOf(typeof(NativeMethods.KeyboardHook)), Marshal.SizeOf(typeof(NativeMethods.MouseHook))));
        try
        {
            start();
            var key = new NativeMethods.KeyboardHook { Key = 65 };
            Marshal.StructureToPtr(key, memory, false);
            Check((IntPtr)keyboard.Invoke(hook, new object[] { 0, new IntPtr(0x0100), memory }) == new IntPtr(1),
                "production hook consumes physical typing during active control");
            key.Key = 27; key.Flags = 0x10; key.Extra = new UIntPtr(NativeMethods.InputTag);
            Marshal.StructureToPtr(key, memory, false);
            keyboard.Invoke(hook, new object[] { 0, new IntPtr(0x0100), memory });
            var input = gateType.GetProperty("Input").GetValue(gate);
            Check((bool)input.GetType().GetProperty("Active").GetValue(input), "injected Escape keeps production control active");
            Marshal.StructureToPtr(new NativeMethods.MouseHook(), memory, false);
            Check((IntPtr)mouse.Invoke(hook, new object[] { 0, new IntPtr(0x0200), memory }) == new IntPtr(1),
                "production hook consumes physical mouse movement during active control");
            key.Flags = 0; key.Extra = UIntPtr.Zero; Marshal.StructureToPtr(key, memory, false);
            Check((IntPtr)keyboard.Invoke(hook, new object[] { 0, new IntPtr(0x0100), memory }) == new IntPtr(1)
                && !(bool)input.GetType().GetProperty("Active").GetValue(input),
                "production Escape callback releases input before any UI continuation");
            var injected = false;
            Check(!(bool)gateType.GetMethod("InjectIfActive").Invoke(gate, new object[] {
                grantType.GetProperty("epoch").GetValue(grant), now, new Action(() => injected = true) }) && !injected,
                "Escape closes the real injection gate while the UI Stop callback is pending");
            stop();
        }
        finally { Marshal.FreeHGlobal(memory); }
        Console.WriteLine("PASS " + assertions + " Windows production explicit takeover assertions (no injected OS input)");
        return 0;
    }

    private static void Child(string name, string action)
    {
        using (var child = Process.Start(new ProcessStartInfo(Assembly.GetExecutingAssembly().Location,
            "--secondary " + name + " " + action) { UseShellExecute = false, CreateNoWindow = true }))
        {
            if (!child.WaitForExit(10000)) { child.Kill(); throw new Exception("fixture child timed out"); }
            Check(child.ExitCode == 0, "a second process never becomes the primary");
        }
    }
    private static void Capture(Form window, string path)
    {
        using (var bitmap = new Bitmap(window.Width, window.Height))
        { window.DrawToBitmap(bitmap, new Rectangle(Point.Empty, bitmap.Size)); bitmap.Save(path); }
    }
    private static void CheckLayout(CompanionWindow window)
    {
        foreach (var control in new Control[] { window.Connect, window.Status, window.Controls.Find("westy-brand-logo", true)[0],
            window.Controls.Find("welcome-description", true)[0] })
        {
            var corner = window.PointToClient(control.PointToScreen(new Point(control.Width, control.Height)));
            Check(corner.X <= window.ClientSize.Width && corner.Y <= window.ClientSize.Height,
                "welcome and reconnect controls fit inside the visible window");
        }
        var description = (Label)window.Controls.Find("welcome-description", true)[0];
        Check(description.Height >= description.GetPreferredSize(new Size(description.Width, 0)).Height,
            "welcome text is fully wrapped");
    }
}

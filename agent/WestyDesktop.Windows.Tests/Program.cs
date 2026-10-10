using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Runtime.Serialization;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Threading;
using System.Threading.Tasks;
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
        if (args.Length > 0 && args[0] == "--read-slot-repro") return DesktopReadCases.Reproduce();
        if (args.Length == 2 && args[0] == "--read-provider") return DesktopReadCases.Provider(args[1]);
        if (args.Length >= 1 && args[0] == "--read-isolation") return DesktopReadCases.Isolation(args.Length > 1 ? args[1] : null);
        if (args.Length == 2 && args[0] == "--read-clock") return DesktopReadCases.Clock(args[1]);
        if (args.Length == 2 && args[0] == "--launch-resolution") return DesktopReadCases.Launch(args[1]);
        if (args.Length == 3 && args[0] == "--launch-proof")
        {
            using (var file = new StreamWriter(new FileStream(args[1], FileMode.CreateNew, FileAccess.Write, FileShare.Read)))
                file.Write(Process.GetCurrentProcess().Id + "\n" + args[2]);
            return 0;
        }
        if (args.Length == 1 && args[0] == "--read-client") { DesktopReadCases.Client(); return Environment.ExitCode; }
        if (args.Length == 2 && args[0] == "--connection-recovery") return DesktopConnectionCases.Run(args[1]);
        if (args.Length == 2 && args[0] == "--takeover") return TakeoverCallbacks(args[1]);
        if (args.Length == 2 && args[0] == "--native-text") return NativeTextInsertionCases.Run(args[1]);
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
            var version = (Label)window.Controls.Find("westy-running-version", true)[0];
            Check(version.Visible && version.Text == "Companion " + typeof(CompanionWindow).Assembly.GetName().Version.ToString(3),
                "visible version comes from the running Companion assembly");
            Check(version.AccessibilityObject.Name == "Running Westy " + version.Text,
                "screen readers receive the actual running version number");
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
        ReachableCases();
        PlacementCases();
        Console.WriteLine("PASS " + assertions + " Windows companion launch assertions");
        return 0;
    }

    // The pure placement rule with synthetic work areas, so monitor removal,
    // offsets, negative coordinates and taskbar sides need no real hardware.
    private static void ReachableCases()
    {
        var minimum = new Size(360, 480);
        var primary = new Rectangle(0, 0, 1920, 1040);
        Func<Rectangle, Rectangle[], Rectangle, Rectangle> reach = (window, areas, nearest)
            => CompanionWindow.Reachable(window, 31, minimum, areas, nearest);
        Check(reach(new Rectangle(700, -500, 436, 679), new[] { primary }, primary) == new Rectangle(700, 0, 436, 679),
            "a window left on a removed upper monitor moves straight down into the remaining work area");
        var lower = new Rectangle(1920, 300, 1280, 984);
        Check(reach(new Rectangle(2000, 100, 436, 679), new[] { primary, lower }, lower) == new Rectangle(2000, 300, 436, 679),
            "a caption above a lower-offset monitor's work area moves into that monitor");
        Check(reach(new Rectangle(2000, 400, 436, 679), new[] { primary, lower }, lower) == new Rectangle(2000, 400, 436, 679),
            "a reachable caption on a lower-offset monitor is kept");
        var leftMonitor = new Rectangle(-1920, 0, 1920, 1040);
        Check(reach(new Rectangle(-1500, 100, 436, 679), new[] { leftMonitor, primary }, leftMonitor) == new Rectangle(-1500, 100, 436, 679)
            && reach(new Rectangle(-1500, -200, 436, 679), new[] { leftMonitor, primary }, leftMonitor) == new Rectangle(-1500, 0, 436, 679),
            "negative virtual coordinates are kept when reachable and corrected when not");
        var topTaskbar = new Rectangle(0, 40, 1920, 1040);
        Check(reach(new Rectangle(100, 10, 436, 679), new[] { topTaskbar }, topTaskbar) == new Rectangle(100, 40, 436, 679),
            "a caption under a top taskbar moves below it");
        var leftTaskbar = new Rectangle(60, 0, 1860, 1080);
        Check(reach(new Rectangle(20, 100, 436, 679), new[] { leftTaskbar }, leftTaskbar) == new Rectangle(60, 100, 436, 679),
            "a caption under a left taskbar moves beside it");
        var right = new Rectangle(1920, 0, 1920, 1040);
        Check(reach(new Rectangle(1700, 100, 436, 679), new[] { primary, right }, primary) == new Rectangle(1700, 100, 436, 679),
            "a caption straddling two monitors with both ends reachable is kept");
        var shorter = new Rectangle(1920, 0, 1280, 700);
        Check(reach(new Rectangle(1800, 690, 436, 300), new[] { primary, shorter }, primary) == new Rectangle(1484, 690, 436, 300),
            "a close button over the gap below a shorter monitor is brought back into reach");
        Check(reach(new Rectangle(100, 10, 500, 1300), new[] { primary }, primary) == new Rectangle(100, 10, 500, 1300),
            "a reachable caption keeps the user's size even when taller than the work area");
        Check(reach(new Rectangle(100, -20, 500, 1300), new[] { primary }, primary) == new Rectangle(100, 0, 500, 1040),
            "only a dimension larger than the work area shrinks, then the window shifts inside");
        var tiny = new Rectangle(0, 0, 300, 400);
        Check(reach(new Rectangle(50, -50, 400, 500), new[] { tiny }, tiny) == new Rectangle(0, 0, 300, 400),
            "a work area smaller than the old minimum keeps both caption and Close in reach");
        Check(CompanionWindow.Reachable(new Rectangle(-7, 0, 974, 1047), 31, minimum, new[] { primary }, primary, 8)
            == new Rectangle(-7, 0, 974, 1047), "a snapped or edge-flush window's invisible resize border does not count against its caption");
    }

    // Real window placements on this machine's own work area, through the
    // production restore and reopen paths, on a separate window instance.
    private static void PlacementCases()
    {
        using (var window = new CompanionWindow())
        {
            window.Present(); Application.DoEvents();
            var handle = window.Handle; var size = window.Size;
            var area = Screen.FromRectangle(window.Bounds).WorkingArea;
            var offTop = new Point(area.Left + 100, area.Top - 60);
            window.Location = offTop; window.Hide(); window.Present(); Application.DoEvents();
            Check(CaptionReachable(window) && window.Size == size && window.Handle == handle,
                "an off-top window reopens with its caption reachable, the same size and the same window");
            window.Location = offTop; window.WindowState = FormWindowState.Minimized; Application.DoEvents();
            window.Present(); Application.DoEvents();
            Check(window.WindowState == FormWindowState.Normal && CaptionReachable(window) && window.Size == size && window.Handle == handle,
                "minimize then reopen restores an off-top window with its caption reachable");
            window.Location = offTop; window.WindowState = FormWindowState.Minimized; Application.DoEvents();
            window.WindowState = FormWindowState.Normal; Application.DoEvents();
            Check(CaptionReachable(window) && window.Size == size && window.Handle == handle,
                "a restore without Present (taskbar or Alt+Tab) still brings the caption into reach");
            var valid = new Rectangle(area.Left + 40, area.Top + 40, 500, 600);
            window.Bounds = valid; window.WindowState = FormWindowState.Minimized; Application.DoEvents();
            window.Present(); Application.DoEvents();
            Check(window.Bounds == valid && window.Handle == handle, "a valid user placement and size are kept across minimize and reopen");
            window.Bounds = new Rectangle(area.Left + 20, area.Top - 100, 500, area.Height + 200);
            Check(window.Height > area.Height, "fixture window is taller than its work area with an unreachable caption");
            window.Hide(); window.Present(); Application.DoEvents();
            Check(CaptionReachable(window) && window.Height == Math.Max(window.MinimumSize.Height, area.Height) && window.Width == 500,
                "an oversized unreachable window shrinks only its height to the work area and is never below its minimum");
            window.Bounds = valid; window.WindowState = FormWindowState.Minimized; Application.DoEvents();
            window.Hide(); window.Present(); Application.DoEvents();
            Check(window.Visible && !NativeMethods.IsIconic(window.Handle) && window.WindowState == FormWindowState.Normal
                && window.Bounds == valid && window.Handle == handle, "a window hidden while minimized reopens visible, restored and reachable");
        }
    }
    private static bool CaptionReachable(Form window)
    {
        var client = window.RectangleToScreen(window.ClientRectangle);
        var caption = client.Top - window.Top;
        var areas = Screen.AllScreens.Select(screen => screen.WorkingArea).ToArray();
        return caption > 0 && new[] { client.Left, client.Right - caption }.All(x =>
            areas.Any(area => area.Contains(new Rectangle(x, window.Top, caption, caption))));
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
        ReadSlotRefusals(assembly, gate, start, stop);
        InputBatches(assembly, gate, start, stop);
        ProcessFailureKinds(assembly, executable);
        InventoryWire(assembly);
        Console.WriteLine("PASS " + assertions + " Windows production explicit takeover assertions (no injected OS input)");
        return 0;
    }

    // Stands in for SendInput through the production seam, bound to the
    // production Input type. It records each batch and inserts at most
    // insertLimit events. Nothing reaches the operating system.
    private static readonly List<string> sent = new List<string>();
    private static int insertLimit = int.MaxValue;
    private static uint FakeSend<T>(T[] events)
    {
        lock (sent) sent.Add(string.Join(" ", events.Select(e => Describe(e))));
        return (uint)Math.Min(events.Length, insertLimit);
    }
    private static Delegate FakeSender(Assembly assembly)
    {
        var input = assembly.GetType("EightWest.Desktop.NativeMethods+Input", true);
        return Delegate.CreateDelegate(typeof(Func<,>).MakeGenericType(input.MakeArrayType(), typeof(uint)),
            typeof(Program).GetMethod("FakeSend", BindingFlags.NonPublic | BindingFlags.Static).MakeGenericMethod(input));
    }
    private static string Describe(object input)
    {
        Func<object, string, object> field = (value, name) => value.GetType().GetField(name).GetValue(value);
        var keyboard = field(field(input, "Data"), "Keyboard");
        var flags = (uint)field(keyboard, "Flags");
        var tagged = (uint)field(input, "Type") == 1 && (UIntPtr)field(keyboard, "Extra") == new UIntPtr(NativeMethods.InputTag);
        return (tagged ? "" : "untagged:") + ((flags & 2) != 0 ? "up:" : "down:")
            + ((flags & 4) != 0 ? "U+" + ((ushort)field(keyboard, "Scan")).ToString("X4") : "VK" + (ushort)field(keyboard, "VirtualKey"));
    }
    private static string Thrown(Action call)
    {
        try { call(); return null; }
        catch (TargetInvocationException error)
        { return error.InnerException is OperationCanceledException ? "cancelled" : error.InnerException.Message; }
    }

    // Production key delivery through the SendInput seam: one batch per
    // character, the Stop fence, and partial-insert cleanup by ReleaseKeys.
    private static void InputBatches(Assembly assembly, object gate, Action start, Action stop)
    {
        var executorType = assembly.GetType("EightWest.Desktop.DesktopInputExecutor", true);
        var observer = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopObserver", true), new object[] { 2500 });
        var executor = executorType.GetConstructors()[0].Invoke(new object[] { gate, observer, FakeSender(assembly) });
        var batches = executorType.GetMethod("TextBatches", BindingFlags.NonPublic | BindingFlags.Static);
        var inject = executorType.GetMethod("Inject", BindingFlags.NonPublic | BindingFlags.Instance);
        var release = executorType.GetMethod("ReleaseKeys");
        Func<string, Array[]> split = text => ((System.Collections.IEnumerable)batches.Invoke(null, new object[] { text })).Cast<Array>().ToArray();
        Func<Array, string> shape = batch => string.Join(" ", batch.Cast<object>().Select(Describe));
        Check(split("Wé💻").Select(shape).SequenceEqual(new[] { "down:U+0057 up:U+0057", "down:U+00E9 up:U+00E9",
            "down:U+D83D down:U+DCBB up:U+D83D up:U+DCBB" }),
            "each character is one tagged batch of its down then up; a surrogate pair is both downs then both ups");
        var requested = "Westy desktop interaction test, 💻!";
        var downs = split(requested).SelectMany(batch => batch.Cast<object>()).Select(Describe)
            .Where(e => e.StartsWith("down:U+")).Select(e => (char)Convert.ToUInt16(e.Substring(7), 16)).ToArray();
        Check(new string(downs) == requested, "the batches' downs reproduce the requested text exactly, once each");
        var actionType = assembly.GetType("EightWest.Desktop.DesktopAction", true);
        var action = Activator.CreateInstance(actionType);
        try
        {
            start();
            var epoch = Property(Property(gate, "Grant"), "epoch");
            actionType.GetProperty("epoch").SetValue(action, epoch);
            lock (sent) sent.Clear();
            insertLimit = int.MaxValue;
            inject.Invoke(executor, new object[] { action, split("t")[0] });
            release.Invoke(executor, new object[] { epoch });
            Check(sent.SequenceEqual(new[] { "down:U+0074 up:U+0074" }),
                "a character's down and up reach SendInput as one batch and leave nothing held");
            insertLimit = 1;
            Check(Thrown(() => inject.Invoke(executor, new object[] { action, split("t")[0] })) == "input_refused",
                "a partially inserted batch fails as unconfirmed input");
            insertLimit = int.MaxValue;
            release.Invoke(executor, new object[] { epoch });
            Check(sent.Last() == "up:U+0074" && sent.Count == 3, "ReleaseKeys sends the up of a partial batch's inserted down");
            insertLimit = 3;
            Check(Thrown(() => inject.Invoke(executor, new object[] { action, split("💻")[0] })) == "input_refused",
                "a partially inserted surrogate pair fails as unconfirmed input");
            insertLimit = int.MaxValue;
            release.Invoke(executor, new object[] { epoch });
            Check(sent.Last() == "up:U+DCBB" && sent.Count == 5, "ReleaseKeys sends only the still-held down's up");
            stop();
            Check(Thrown(() => inject.Invoke(executor, new object[] { action, split("t")[0] })) == "cancelled" && sent.Count == 5,
                "after Stop the injection fence refuses a batch before SendInput");
        }
        finally { insertLimit = int.MaxValue; if ((bool)Property(gate, "Active")) stop(); }
    }

    // D2 against the WebView2 SDK shipped beside the production exe: every kind it defines
    // keeps its reviewed chat recovery, and a kind a later runtime adds (an undefined value
    // names itself by number in ProcessFailedKind.ToString()) fails closed to Disconnect.
    private static void ProcessFailureKinds(Assembly assembly, string executable)
    {
        var core = Assembly.LoadFrom(Path.Combine(Path.GetDirectoryName(Path.GetFullPath(executable)), "Microsoft.Web.WebView2.Core.dll"));
        var kindType = core.GetType("Microsoft.Web.WebView2.Core.CoreWebView2ProcessFailedKind", true);
        var classify = assembly.GetType("EightWest.Desktop.CompanionLaunch", true).GetMethod("ChatProcessFailure");
        Func<string, string> recovery = kind => (string)classify.Invoke(null, new object[] { kind });
        var reviewed = new Dictionary<string, string> {
            ["GpuProcessExited"] = "recovered", ["UtilityProcessExited"] = "recovered", ["SandboxHelperProcessExited"] = "recovered",
            ["PpapiPluginProcessExited"] = "recovered", ["PpapiBrokerProcessExited"] = "recovered", ["FrameRenderProcessExited"] = "recovered",
            ["RenderProcessExited"] = "reopen", ["RenderProcessUnresponsive"] = "reopen",
            ["BrowserProcessExited"] = "close", ["UnknownProcessExited"] = "close" };
        var shipped = Enum.GetNames(kindType);
        Check(shipped.OrderBy(k => k, StringComparer.Ordinal).SequenceEqual(reviewed.Keys.OrderBy(k => k, StringComparer.Ordinal)),
            "the shipped WebView2 SDK defines exactly the ten reviewed process-failure kinds");
        foreach (var kind in shipped)
            Check(recovery(kind) == reviewed[kind], "a shipped WebView2 process failure keeps its reviewed chat recovery: " + kind);
        var future = Enum.ToObject(kindType, Enum.GetValues(kindType).Cast<object>().Max(value => Convert.ToInt64(value)) + 1).ToString();
        Check(recovery(future) == "close", "a process-failure kind a later runtime adds fails closed to the existing Disconnect");
    }

    // R2 wire shapes through the production DTOs and the serializer the production transport
    // uses: a genuine zero-window success keeps exactly its three legacy keys with windows: [],
    // and an unreadable list is exactly available:false, its reason and its time.
    private static void InventoryWire(Assembly assembly)
    {
        var web = Assembly.Load(assembly.GetReferencedAssemblies().Single(name => name.Name == "System.Web.Extensions"));
        var serializerType = web.GetType("System.Web.Script.Serialization.JavaScriptSerializer", true);
        var serializer = Activator.CreateInstance(serializerType);
        var serialize = serializerType.GetMethod("Serialize", new[] { typeof(object) });
        var parse = serializerType.GetMethod("DeserializeObject", new[] { typeof(string) });
        Func<object, IDictionary<string, object>> wire = value
            => (IDictionary<string, object>)parse.Invoke(serializer, new[] { serialize.Invoke(serializer, new[] { value }) });
        Func<IDictionary<string, object>, string> keys = value => string.Join(",", value.Keys.OrderBy(k => k, StringComparer.Ordinal));
        var now = DateTimeOffset.UtcNow.ToUnixTimeSeconds();
        var inventoryType = assembly.GetType("EightWest.Desktop.DesktopWindowInventory", true);
        var legacy = Activator.CreateInstance(inventoryType);
        inventoryType.GetProperty("inventory_id").SetValue(legacy, Guid.NewGuid().ToString("N"));
        inventoryType.GetProperty("observed_at").SetValue(legacy, now);
        inventoryType.GetProperty("windows").SetValue(legacy, Array.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopWindow", true), 0));
        var zero = wire(legacy);
        Check(keys(zero) == "inventory_id,observed_at,windows" && zero["windows"] is object[] listed && listed.Length == 0,
            "a genuine zero-window inventory stays the exact legacy three-key success with windows: []");
        var unavailableType = assembly.GetType("EightWest.Desktop.DesktopWindowsUnavailable", true);
        var unavailable = Activator.CreateInstance(unavailableType);
        unavailableType.GetProperty("reason").SetValue(unavailable, "observation_busy");
        unavailableType.GetProperty("observed_at").SetValue(unavailable, now);
        var refused = wire(unavailable);
        Check(keys(refused) == "available,observed_at,reason" && refused["available"] is bool available && !available
            && (string)refused["reason"] == "observation_busy" && Convert.ToInt64(refused["observed_at"]) == now,
            "an unreadable window list is exactly available:false, its reason and its time: no id, windows or titles");
    }

    // Leading arguments; optional trailing parameters keep their defaults.
    private static object[] Arguments(MethodBase method, params object[] given)
        => method.GetParameters().Select((parameter, i) => i < given.Length ? given[i] : Type.Missing).ToArray();
    private static object Property(object value, string name) => value.GetType().GetProperty(name).GetValue(value);
    // Production async methods run from the thread pool, so their awaits never
    // need this STA thread's message loop. Each wait is bounded.
    private static object Await(Func<object> start)
    {
        Task inner = null;
        Check(Task.Run(() => { inner = (Task)start(); }).Wait(10000) && inner.Wait(10000), "production call completes within its bound");
        return Property(inner, "Result");
    }

    // A synthetic read holds the production read slot, so no accessibility
    // provider is read. The busy slot must give an honest unavailable view and
    // a refused pre-claim receipt; no input is sent.
    private static void ReadSlotRefusals(Assembly assembly, object gate, Action start, Action stop)
    {
        var observerType = assembly.GetType("EightWest.Desktop.DesktopObserver", true);
        var observer = Activator.CreateInstance(observerType, new object[] { 300 });
        var reads = observerType.GetField("Reads", BindingFlags.NonPublic | BindingFlags.Instance).GetValue(observer);
        var run = reads.GetType().GetMethod("Run").MakeGenericMethod(typeof(bool));
        var hold = new ManualResetEventSlim(); var holding = new ManualResetEventSlim();
        var blocking = Task.Run(() => (Task)run.Invoke(reads, new object[] {
            new Func<Func<bool>, bool>(allowed => { holding.Set(); return hold.Wait(10000); }), new Func<bool>(() => true) }));
        Check(holding.Wait(5000), "fixture read holds the production read slot");
        var choiceType = assembly.GetType("EightWest.Desktop.WindowChoice", true);
        var target = Activator.CreateInstance(choiceType);
        var process = Process.GetCurrentProcess().Id;
        choiceType.GetProperty("Handle").SetValue(target, new IntPtr(123));
        choiceType.GetProperty("ProcessId").SetValue(target, process);
        choiceType.GetProperty("Application").SetValue(target, "notepad");
        try
        {
            start();
            var observe = observerType.GetMethod("ObserveAsync");
            var view = Await(() => observe.Invoke(observer, Arguments(observe, target, true, gate)));
            Check(!(bool)Property(view, "available") && (string)Property(view, "reason") == "observation_busy"
                && Property(view, "image_png") == null && ((Array)Property(view, "elements")).Length == 0,
                "a held read slot answers observe with an unavailable view carrying no pixels or elements");
            Check((string)Property(view, "window") == "123" && (int)Property(view, "process_id") == process
                && (string)Property(view, "application") == "notepad", "the unavailable view keeps the target identity");
            var executorType = assembly.GetType("EightWest.Desktop.DesktopInputExecutor", true);
            var executor = executorType.GetConstructors()[0].Invoke(new object[] { gate, observer, FakeSender(assembly) });
            lock (sent) sent.Clear();
            var actionType = assembly.GetType("EightWest.Desktop.DesktopAction", true);
            var action = Activator.CreateInstance(actionType);
            var grant = Property(gate, "Grant");
            foreach (var name in new[] { "contract", "session_id", "task_id", "epoch" })
                actionType.GetProperty(name).SetValue(action, Property(grant, name));
            actionType.GetProperty("action_id").SetValue(action, Guid.NewGuid().ToString("N"));
            actionType.GetProperty("kind").SetValue(action, "click");
            actionType.GetProperty("expires_at").SetValue(action, DateTimeOffset.UtcNow.ToUnixTimeSeconds() + 20);
            var execute = executorType.GetMethod("Execute");
            var receipt = Await(() => execute.Invoke(executor, new object[] { target, action, null }));
            Check((string)Property(receipt, "state") == "refused" && (string)Property(receipt, "reason") == "observation_busy" && sent.Count == 0,
                "a read-slot failure before the claim returns a refused receipt, sends no input and leaves nothing claimed");
        }
        finally { stop(); hold.Set(); }
        try { blocking.Wait(5000); } catch (AggregateException) { /* The fixture read itself timed out, as intended. */ }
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
            window.Controls.Find("welcome-description", true)[0], window.Controls.Find("westy-running-version", true)[0] })
        {
            var corner = window.PointToClient(control.PointToScreen(new Point(control.Width, control.Height)));
            Check(corner.X <= window.ClientSize.Width && corner.Y <= window.ClientSize.Height,
                "welcome and reconnect controls fit inside the visible window");
        }
        var description = (Label)window.Controls.Find("welcome-description", true)[0];
        var version = (Label)window.Controls.Find("westy-running-version", true)[0];
        var logo = window.Controls.Find("westy-brand-logo", true)[0];
        Check(version.Top >= logo.Bottom && version.Height >= version.GetPreferredSize(new Size(version.Width, 0)).Height,
            "version remains below the logo and is fully visible");
        Check(description.Height >= description.GetPreferredSize(new Size(description.Width, 0)).Height,
            "welcome text is fully wrapped");
    }
}

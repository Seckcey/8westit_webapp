using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Reflection;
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
        foreach (var control in new Control[] { window.Connect, window.Status,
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

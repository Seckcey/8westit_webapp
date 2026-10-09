using System;
using System.Diagnostics;
using System.Security.Principal;
using System.Windows.Forms;

namespace EightWest.Desktop
{
    internal static class Program
    {
        [STAThread]
        private static void Main(string[] args)
        {
            if (args != null && args.Length == 1 && args[0] == "--desktop-read")
            {
                if (Environment.UserInteractive && DesktopObserver.IsOrdinaryProcess(Process.GetCurrentProcess().Id))
                    DesktopReadProcess.Serve(DesktopReadWorker.Read);
                return;
            }
            if (!CompanionLaunch.TryParse(args, out var show)) return;
            try
            {
                // Background/noninteractive starts stay quiet. Manual launches
                // get a safe explanation without exposing identity or token data.
                if (!Environment.UserInteractive || Process.GetCurrentProcess().SessionId == 0
                    || WindowsIdentity.GetCurrent().IsSystem) return;
                if (!DesktopObserver.IsOrdinaryProcess(Process.GetCurrentProcess().Id))
                {
                    if (show) MessageBox.Show(CompanionLaunch.IdentityRefusalMessage, "Milepost — Westy");
                    return;
                }
                using (var single = new CompanionInstance("v1"))
                {
                    if (!single.IsPrimary) { if (show) single.RequestShow(); return; }
                    Application.EnableVisualStyles(); Application.SetCompatibleTextRenderingDefault(false);
                    Application.Run(new CompanionContext(single, show));
                }
            }
            catch (UnauthorizedAccessException)
            { if (show) MessageBox.Show("Westy could not open in this Windows session. Contact your support team.", "Milepost — Westy"); }
        }
    }
}

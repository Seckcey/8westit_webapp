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
            if (!Environment.UserInteractive || Process.GetCurrentProcess().SessionId == 0
                || WindowsIdentity.GetCurrent().IsSystem || !DesktopObserver.IsOrdinaryProcess(Process.GetCurrentProcess().Id)) return;
            if (!CompanionLaunch.TryParse(args, out var show)) return;
            try
            {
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

using System;
using System.Diagnostics;
using System.Security.Principal;
using System.Threading;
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
            using (var single = new Mutex(true, "Local\\8WestIT.WestyDesktop.v1", out var created))
            {
                if (!created) return;
                Application.EnableVisualStyles(); Application.SetCompatibleTextRenderingDefault(false);
                Application.Run(new CompanionContext());
                single.ReleaseMutex();
            }
        }
    }
}

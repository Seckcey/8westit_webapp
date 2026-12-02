using System;
using System.IO;
using System.ServiceProcess;

namespace Milepost.InstallerTests.LegacyService
{
    /// <summary>
    /// An intentionally inert SCM service used only inside the guarded x86 -> x64
    /// installer integration test. It has no worker thread, configuration access,
    /// process launch, or network path; ServiceBase.Run keeps it alive until SCM
    /// asks it to stop.
    /// </summary>
    internal static class LegacyServiceFixture
    {
        private static int Main(string[] args)
        {
            // The upgrade reporter starts this test executable from its build
            // directory. Only its own stdin can release these two fixture leases.
            if (args.Length == 3 && args[0] == "--hold-module-leases")
            {
                using (File.Open(args[1], FileMode.Open, FileAccess.Read, FileShare.Read))
                using (File.Open(args[2], FileMode.Open, FileAccess.Read, FileShare.Read))
                {
                    Console.WriteLine("held");
                    Console.Out.Flush();
                    if (Console.ReadLine() != "release") return 1;
                }
                return 0;
            }
            ServiceBase.Run(new ServiceBase
            {
                ServiceName = "EightWestAgent",
                CanStop = true,
                CanShutdown = true,
                AutoLog = false,
            });
            return 0;
        }
    }
}

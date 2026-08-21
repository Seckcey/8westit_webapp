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
        private static void Main()
        {
            ServiceBase.Run(new ServiceBase
            {
                ServiceName = "EightWestAgent",
                CanStop = true,
                CanShutdown = true,
                AutoLog = false,
            });
        }
    }
}

using System;
using System.Collections.Generic;
using System.IO;
using System.Threading;

namespace EightWest.Agent
{
    internal static class LanInstaller
    {
        internal const int Parallel = 3;
        internal static readonly TimeSpan TargetBudget = TimeSpan.FromMinutes(15);
        internal static readonly TimeSpan StartCutoff = TimeSpan.FromMinutes(80);
        internal static readonly TimeSpan HardDeadline = TimeSpan.FromMinutes(88);
        internal static readonly TimeSpan PollInterval = TimeSpan.FromSeconds(5);
        internal static readonly TimeSpan StartConfirm = TimeSpan.FromSeconds(120);
        internal static readonly TimeSpan BusyRetryDelay = TimeSpan.FromSeconds(60);
        internal static readonly TimeSpan TaskLifetime = TimeSpan.FromHours(2);
        internal static readonly TimeSpan StopGrace = TimeSpan.FromSeconds(5);

        private static readonly CancellationTokenSource Shutdown = new CancellationTokenSource();
        private static string _portalUrl;
        private static Func<string> _tokenProvider;

        internal static void Init(string portalUrl, Func<string> tokenProvider)
        {
            _portalUrl = portalUrl?.TrimEnd('/');
            _tokenProvider = tokenProvider;
        }

        internal static void Stop() => Shutdown.Cancel();

        internal static void StartupCleanup()
        {
            try { LanInstallPackage.CleanStaleCache(WindowsPackageUpdate.CacheRoot); }
            catch (Exception e) { Log.Warn("LAN install cache cleanup: " + e.GetType().Name + " " + e.HResult); }
            try
            {
                string windows = Environment.GetFolderPath(Environment.SpecialFolder.Windows);
                if (!string.IsNullOrEmpty(windows))
                    LanInstallStaging.CleanStaleLocal(Path.Combine(windows, "Temp"), DateTime.UtcNow);
            }
            catch (Exception e) { Log.Warn("LAN install staging cleanup: " + e.GetType().Name + " " + e.HResult); }
        }

        internal static JobResult Run(string payloadJson, int jobId) => throw new NotImplementedException();

        internal static List<TargetResult> RunTargets(LanInstallPayload p, string msiPath, LanInstallDeps deps, CancellationToken stop)
            => throw new NotImplementedException();

        internal static List<TargetResult> AllFailed(LanInstallPayload p, string fetchReason) => throw new NotImplementedException();
        internal static TargetResult ClassifyTaskResult(int taskResult, bool afterRetry) => throw new NotImplementedException();
        internal static string BuildFinalOutput(List<TargetResult> r, params string[] secrets) => throw new NotImplementedException();
    }
}

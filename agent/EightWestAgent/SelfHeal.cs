using System;
using System.Diagnostics;
using System.IO;
using System.Reflection;
using System.Threading;
using System.Threading.Tasks;

namespace EightWest.Agent
{
    /// <summary>
    /// Recovers from a "stale running image" — the update landed on disk (the MSI upgraded
    /// EightWestAgent.exe) but the live service process was never cycled, so it keeps running
    /// (and reporting) the OLD binary while the portal re-advertises the same update forever.
    /// (Observed live on the 1.1.8 rollout: on-disk = 1.1.8, running service still = 1.1.7,
    /// looping in its 6 h update backoff until a human restarted the service.)
    ///
    /// <see cref="CheckStaleBinary"/> compares the RUNNING assembly version (<see cref="Worker.Version"/>,
    /// derived from the loaded assembly) against the assembly version of the on-disk service exe
    /// (this process's ImagePath). When on-disk is strictly newer, it requests a one-shot SYSTEM
    /// service restart (net stop/start via a Scheduled Task, decoupled from this process) so SCM
    /// relaunches the new binary. A restart preserves identity/token (state.json) and the
    /// EnrollKey (registry) — nothing about those is touched.
    ///
    /// SAFETY: idempotent + loop-safe — restarts AT MOST ONCE per detected on-disk version
    /// (persisted marker in state.json), holds off while an update was just launched (lets the
    /// MSI + its own restart settle), and NEVER throws (best-effort; the main loop must keep
    /// running regardless).
    /// </summary>
    internal static class SelfHeal
    {
        // Hold off self-heal while a self-update was launched this recently: the update path's
        // own MSI + service restart may still be settling. Only after this passes with the
        // mismatch still present do we conclude the restart genuinely missed and step in.
        private static readonly TimeSpan UpdateSettleGrace = TimeSpan.FromMinutes(10);

        /// <summary>
        /// Detect + recover a stale running image. Best-effort; swallows all exceptions. Safe
        /// to call at startup and periodically from the main loop.
        /// </summary>
        public static void CheckStaleBinary(AgentState state)
        {
            try
            {
                var running = ParseVersionPrefix(Worker.Version);
                var exePath = CurrentExePath();
                if (running == null || string.IsNullOrEmpty(exePath)) return;

                var onDisk = OnDiskVersion(exePath);
                if (onDisk == null) return;

                // Healthy: the running image has caught up to (or is newer than) the on-disk
                // binary. Clear any stale marker so a FUTURE update gets a fresh single retry.
                if (Compare(onDisk, running) <= 0)
                {
                    if (!string.IsNullOrEmpty(state.SelfHealRestartVersion))
                    {
                        Log.Info($"SelfHeal: running {Canon(running)} >= on-disk {Canon(onDisk)}; clearing self-heal marker.");
                        state.ClearSelfHealMarker();
                    }
                    return;
                }

                // Mismatch: the on-disk binary is NEWER than this process — an update landed
                // but the service was not cycled.
                var onDiskStr = Canon(onDisk);
                Log.Warn($"SelfHeal: on-disk binary {onDiskStr} is NEWER than the running process {Canon(running)} " +
                         $"— an update landed but the service was not cycled. exe={exePath}");

                // Let the update path's own MSI/restart settle before we intervene, so we never
                // race a legitimate in-flight upgrade.
                if (state.RecentUpdateAttempt(UpdateSettleGrace))
                {
                    Log.Info("SelfHeal: an update was launched recently; deferring self-restart to let the installer settle.");
                    return;
                }

                // Loop-safety: restart AT MOST ONCE per detected on-disk version.
                if (state.AlreadySelfHealedFor(onDiskStr))
                {
                    Log.Warn($"SelfHeal: already requested a self-restart for {onDiskStr} at {state.SelfHealRestartAtUtc} " +
                             "but the process is STILL the old image — not restarting again (manual attention needed).");
                    return;
                }

                if (Interlocked.CompareExchange(ref restartPending, 1, 0) == 0)
                    Task.Run(() =>
                    {
                        try { RequestServiceRestart(state, onDiskStr); }
                        finally { Interlocked.Exchange(ref restartPending, 0); }
                    });
            }
            catch (Exception)
            {
                // NEVER throw — self-heal is best-effort; the main loop must keep running.
                Log.Warn("Self-heal could not check the installed agent version.");
            }
        }

        /// <summary>
        /// Full path of the on-disk service exe this process launched from (= the service
        /// ImagePath). Reading version info from it reflects the CURRENT file on disk, even
        /// after an MSI swapped it underneath the still-running process.
        /// </summary>
        private static string CurrentExePath()
        {
            try
            {
                using (var p = Process.GetCurrentProcess())
                {
                    var path = p.MainModule?.FileName;
                    if (!string.IsNullOrEmpty(path) && File.Exists(path)) return path;
                }
            }
            catch { /* fall through */ }
            try
            {
                var loc = Assembly.GetExecutingAssembly().Location;
                if (!string.IsNullOrEmpty(loc) && File.Exists(loc)) return loc;
            }
            catch { }
            return null;
        }

        /// <summary>
        /// Read the assembly metadata at the service path. Windows can return the running
        /// image's cached version resource even after another executable replaces that file.
        /// </summary>
        internal static Version OnDiskVersion(string exePath)
        {
            try { return AssemblyName.GetAssemblyName(exePath).Version; }
            catch { return null; }
        }

        /// <summary>
        /// Parse the leading numeric "a.b[.c[.d]]" of a version string, ignoring any
        /// InformationalVersion suffix (e.g. "1.1.9+abc123" or "1.1.9-rc1"). Null when there is
        /// no leading numeric component.
        /// </summary>
        internal static Version ParseVersionPrefix(string s)
        {
            if (string.IsNullOrWhiteSpace(s)) return null;
            s = s.Trim();
            int i = 0;
            while (i < s.Length && (char.IsDigit(s[i]) || s[i] == '.')) i++;
            var prefix = s.Substring(0, i).Trim('.');
            return Version.TryParse(prefix, out var v) ? v : null;
        }

        /// <summary>
        /// Compare two versions on Major.Minor.Build only (our 3-part semantic scheme), so a
        /// differing part count / phantom revision never registers as a spurious diff (e.g.
        /// "1.1.8" vs "1.1.8.0").
        /// </summary>
        private static int Compare(Version a, Version b)
        {
            int c;
            if ((c = a.Major.CompareTo(b.Major)) != 0) return c;
            if ((c = a.Minor.CompareTo(b.Minor)) != 0) return c;
            int ab = a.Build < 0 ? 0 : a.Build, bb = b.Build < 0 ? 0 : b.Build;
            return ab.CompareTo(bb);
        }

        /// <summary>Canonical "M.m.b" string for logs and the loop-safety marker.</summary>
        private static string Canon(Version v) =>
            v.Major + "." + v.Minor + "." + (v.Build < 0 ? 0 : v.Build);

        private static int restartPending;

        internal static string BuildTaskXml() => SystemTask.Definition("net.exe",
            "stop " + Program.ServiceName, "start " + Program.ServiceName);

        private static void RequestServiceRestart(AgentState state, string onDiskStr)
        {
            if (state.HasPendingTokenSave()) return;
            var result = SystemTask.TryRegisterAndRun(SystemTask.Heal, BuildTaskXml(), out var error);
            if (result != TaskStart.NotStarted)
            {
                state.RecordSelfHealRestart(onDiskStr);
                if (result == TaskStart.Started) Log.Info("Self-heal requested a service restart to load " + onDiskStr + ".");
                else Log.Warn("Task Scheduler could not confirm the requested self-heal restart. " + error);
            }
            else Log.Warn("Self-heal could not start the restart task. " + error);
        }
    }
}

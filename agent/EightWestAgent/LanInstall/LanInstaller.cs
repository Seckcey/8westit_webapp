using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;

namespace EightWest.Agent
{
    internal sealed class LanInstallDelivery
    {
        private readonly object _gate = new object();
        private readonly CancellationTokenSource _cancel = new CancellationTokenSource();
        private readonly Action<Task, TimeSpan> _wait;
        private TaskCompletionSource<bool> _drained;
        private int _pending;
        private bool _stopping;

        internal LanInstallDelivery(Action<Task, TimeSpan> wait) { _wait = wait; }
        internal CancellationToken StopToken
        {
            get { lock (_gate) return _stopping ? new CancellationToken(true) : _cancel.Token; }
        }

        internal bool TryBegin()
        {
            lock (_gate)
            {
                if (_stopping) return false;
                if (_pending == 0) _drained = new TaskCompletionSource<bool>(TaskCreationOptions.RunContinuationsAsynchronously);
                _pending++;
                return true;
            }
        }

        internal void Finish()
        {
            lock (_gate)
            {
                if (--_pending == 0) _drained.SetResult(true);
            }
        }

        internal void Stop()
        {
            try
            {
                Task pending;
                lock (_gate)
                {
                    if (!_stopping)
                    {
                        _stopping = true;
                        // Request cancellation without running potentially blocking I/O callbacks on the service thread.
                        _cancel.CancelAfter(0);
                    }
                    pending = _pending > 0 ? _drained.Task : null;
                }
                if (pending != null) _wait(pending, TimeSpan.FromSeconds(8));
            }
            catch (Exception e) { Log.Warn("LAN install shutdown " + e.GetType().Name + " " + e.HResult); }
        }
    }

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

        internal static readonly LanInstallDelivery Delivery = new LanInstallDelivery((signal, timeout) => signal.Wait(timeout));
        private static string _portalUrl;
        private static Func<string> _tokenProvider;

        internal static void Init(string portalUrl, Func<string> tokenProvider)
        {
            _portalUrl = portalUrl?.TrimEnd('/');
            _tokenProvider = tokenProvider;
        }

        internal static void Stop() => Delivery.Stop();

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

        internal static JobResult Run(string payloadJson, int jobId)
        {
            LanInstallPayload payload = null;
            FileStream held = null;
            string path = null;
            try
            {
                string portal = _portalUrl;
                var bearer = _tokenProvider;
                if (jobId < 1 || !LanInstallPayload.TryParse(payloadJson, portal, out payload, out _))
                    return EmptyResult(1);
                payload.JobId = jobId;
                var stop = Delivery.StopToken;
                held = LanInstallPackage.Fetch(portal, bearer?.Invoke(), jobId, payload.Package, stop, out path, out var reason);
                List<TargetResult> rows;
                if (stop.IsCancellationRequested) rows = StoppedTargets(payload);
                else if (held == null) rows = AllFailed(payload, reason);
                else
                {
                    var deps = new LanInstallDeps {
                        PortalUrl = portal, Sink = new LanInstallProgress(portal, bearer),
                        UtcNow = () => DateTime.UtcNow, Wait = (delay, cancel) => !cancel.WaitHandle.WaitOne(delay),
                        SenderAddresses = LanDeployer.SenderAddresses, Arp = LanInstallTargetCheck.ResolveMac,
                        Resolve = LanInstallTargetCheck.ResolveName, Smb445Open = ip => LanDeployer.TcpOpen(ip, 445, 1000),
                        Share = new LanInstallShare(), Starter = new RemoteTaskStarter(jobId)
                    };
                    rows = RunTargets(payload, path, deps, stop);
                }
                int installed = rows.Count(r => r.State == LanState.Installed);
                Log.Info("LAN install job " + jobId + " installed " + installed + " of " + rows.Count);
                return new JobResult { Success = installed > 0, ExitCode = installed > 0 ? 0 : 1, Output = BuildFinalOutput(rows) };
            }
            catch (Exception e)
            {
                Log.Warn("LAN install job failed " + e.GetType().Name + " " + e.HResult);
                return EmptyResult(-1);
            }
            finally
            {
                payload?.Clear();
                try { held?.Dispose(); }
                catch (Exception e) { Log.Warn("LAN install close " + e.GetType().Name + " " + e.HResult); }
                try { if (path != null) LanInstallPackage.Remove(path); }
                catch (Exception e) { Log.Warn("LAN install cache cleanup " + e.GetType().Name + " " + e.HResult); }
            }
        }

        internal static JobResult EmptyResult(int code) => new JobResult { Success = false, ExitCode = code, Output = "{\"v\":1,\"targets\":[]}" };

        private static List<TargetResult> StoppedTargets(LanInstallPayload p) => p.Targets.Select(t =>
            new TargetResult { Ip = t.Ip, State = LanState.Failed, Detail = "sender stopped" }).ToList();

        internal static JobResult StoppedBeforeStart(string json)
        {
            LanInstallPayload p = null;
            try
            {
                if (!LanInstallPayload.TryParse(json, _portalUrl, out p, out _)) return EmptyResult(1);
                return new JobResult { Success = false, ExitCode = 1, Output = BuildFinalOutput(StoppedTargets(p)) };
            }
            catch (Exception e)
            {
                Log.Warn("LAN install stopped result " + e.GetType().Name + " " + e.HResult);
                return EmptyResult(-1);
            }
            finally { p?.Clear(); }
        }

        internal static List<TargetResult> RunTargets(LanInstallPayload p, string msiPath, LanInstallDeps deps, CancellationToken stop)
            => throw new NotImplementedException();

        internal static List<TargetResult> AllFailed(LanInstallPayload p, string fetchReason)
        {
            bool download = fetchReason == "download_failed";
            if (!download && fetchReason != LanReason.PackageChanged && fetchReason != LanReason.PackageUntrusted &&
                fetchReason != LanReason.PackageRevocationOffline) throw new ArgumentException("Unknown package failure.");
            return p.Targets.Select(t => new TargetResult { Ip = t.Ip, State = LanState.Failed,
                Reason = download ? null : fetchReason, Detail = download ? "download failed" : "" }).ToList();
        }

        internal static TargetResult ClassifyTaskResult(int taskResult, bool afterRetry)
        {
            if (taskResult < 0 || taskResult > 65535)
                return new TargetResult { State = LanState.Failed, Reason = LanReason.TaskCreateFailed,
                    Detail = "task result 0x" + unchecked((uint)taskResult).ToString("X8", CultureInfo.InvariantCulture) };
            if (taskResult == 0 || taskResult == 3010)
                return new TargetResult { State = LanState.Installed, MsiExit = taskResult, Detail = taskResult == 0 ? "" : "restart required" };
            if (taskResult == 1618 && !afterRetry) return null; // No terminal receipt until the retry finishes.
            return new TargetResult { State = LanState.Failed, Reason = taskResult == 1618 ? LanReason.MsiBusy : LanReason.MsiExit, MsiExit = taskResult };
        }

        internal static string BuildFinalOutput(List<TargetResult> r, params string[] secrets)
        {
            if (r == null || r.Count > LanDeployer.MaxTargets) throw new ArgumentException("Invalid result count.");
            var seen = new HashSet<string>(StringComparer.Ordinal);
            var targets = new List<Dictionary<string, object>>(r.Count);
            foreach (var row in r)
            {
                var fields = LanInstallProgress.TargetFields(row, secrets);
                if (!seen.Add(row.Ip)) throw new ArgumentException("Duplicate result address.");
                targets.Add(fields);
            }
            string output = new JavaScriptSerializer().Serialize(new { v = 1, targets });
            if (Encoding.UTF8.GetByteCount(output) > 60000) throw new InvalidDataException("Result too large.");
            return output;
        }
    }
}

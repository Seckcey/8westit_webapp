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
        {
            DateTime jobStart = deps.UtcNow();
            DateTime jobHardEnd = jobStart + HardDeadline;
            var slots = p.Targets.Select(t => new TargetSlot(t)).ToArray();
            var coordinator = new RunCoordinator(p, msiPath, deps, stop, jobStart, jobHardEnd, slots);
            return coordinator.Execute();
        }

        private sealed class TargetSlot
        {
            internal readonly LanTarget Target;
            internal readonly object PostGate = new object();
            internal bool Started;
            internal bool StageEntered;
            internal int LastStateRank = -1;
            internal TargetResult FinalResult;

            internal TargetSlot(LanTarget target) { Target = target; }
        }

        private sealed class RunCoordinator
        {
            private readonly object _gate = new object();
            private readonly LanInstallPayload _payload;
            private readonly string _msiPath;
            private readonly LanInstallDeps _deps;
            private readonly CancellationToken _stop;
            private readonly DateTime _jobStart;
            private readonly DateTime _jobHardEnd;
            private readonly TargetSlot[] _slots;
            private int _nextIndex;
            private int _aliveWorkers;
            private bool _finalised;
            private bool _credentialRetired;
            private bool _canaryPassed;
            private bool _canaryBusy;

            internal RunCoordinator(LanInstallPayload payload, string msiPath, LanInstallDeps deps,
                CancellationToken stop, DateTime jobStart, DateTime jobHardEnd, TargetSlot[] slots)
            {
                _payload = payload;
                _msiPath = msiPath;
                _deps = deps;
                _stop = stop;
                _jobStart = jobStart;
                _jobHardEnd = jobHardEnd;
                _slots = slots;
            }

            private bool ShouldAbort()
            {
                if (_stop.IsCancellationRequested) return true;
                lock (_gate) return _finalised;
            }

            private int AliveCount()
            {
                lock (_gate) return _aliveWorkers;
            }

            internal List<TargetResult> Execute()
            {
                int workerCount = Math.Min(Parallel, _slots.Length);
                lock (_gate) _aliveWorkers = workerCount;
                using (_stop.Register(() => { lock (_gate) Monitor.PulseAll(_gate); }))
                {
                    for (int i = 0; i < workerCount; i++)
                    {
                        var thread = new Thread(WorkerLoop)
                        {
                            IsBackground = true,
                            Name = "LanInstallTarget-" + (i + 1).ToString(CultureInfo.InvariantCulture)
                        };
                        thread.SetApartmentState(ApartmentState.MTA);
                        thread.Start();
                    }

                    TimeSpan slice = TimeSpan.FromMilliseconds(100);
                    while (!_stop.IsCancellationRequested && AliveCount() > 0)
                    {
                        DateTime now = _deps.UtcNow();
                        if (now >= _jobHardEnd) break;
                        TimeSpan left = _jobHardEnd - now;
                        if (!_deps.Wait(left < slice ? left : slice, _stop)) break;
                    }

                    if (_stop.IsCancellationRequested && AliveCount() > 0)
                    {
                        DateTime graceEnd = _deps.UtcNow() + StopGrace;
                        int maxSlices = (int)(StopGrace.Ticks / slice.Ticks);
                        for (int i = 0; i < maxSlices && AliveCount() > 0 && _deps.UtcNow() < graceEnd; i++)
                            _deps.Wait(slice, CancellationToken.None);
                    }

                    lock (_gate)
                    {
                        _finalised = true;
                        Monitor.PulseAll(_gate);
                    }

                    bool stopped = _stop.IsCancellationRequested;
                    foreach (var slot in _slots)
                    {
                        lock (slot.PostGate)
                        {
                            TargetResult snapshot = null;
                            lock (_gate)
                            {
                                if (slot.FinalResult == null)
                                {
                                    TargetResult terminal;
                                    if (stopped)
                                    {
                                        terminal = new TargetResult
                                        {
                                            Ip = slot.Target.Ip,
                                            State = LanState.Failed,
                                            Cleanup = slot.StageEntered ? "left" : "none",
                                            Detail = "sender stopped"
                                        };
                                    }
                                    else if (!slot.Started)
                                    {
                                        terminal = new TargetResult
                                        {
                                            Ip = slot.Target.Ip,
                                            State = LanState.Skipped,
                                            Reason = LanReason.Budget,
                                            Cleanup = "none",
                                            Detail = ""
                                        };
                                    }
                                    else
                                    {
                                        terminal = new TargetResult
                                        {
                                            Ip = slot.Target.Ip,
                                            State = LanState.Failed,
                                            Reason = LanReason.Budget,
                                            Cleanup = slot.StageEntered ? "left" : "none",
                                            Detail = "in flight"
                                        };
                                    }
                                    slot.LastStateRank = 5;
                                    slot.FinalResult = terminal;
                                    snapshot = CloneResult(terminal);
                                }
                            }
                            if (snapshot != null) ReportSafe(snapshot);
                        }
                    }

                    return _slots.Select(s => s.FinalResult).ToList();
                }
            }

            private void WorkerLoop()
            {
                try
                {
                    while (!ShouldAbort())
                    {
                        TargetSlot slot;
                        lock (_gate)
                        {
                            if (_finalised || _stop.IsCancellationRequested || _nextIndex >= _slots.Length) break;
                            slot = _slots[_nextIndex++];
                        }

                        DateTime targetStart = _deps.UtcNow();
                        if (targetStart >= _jobHardEnd) break;
                        if (targetStart - _jobStart >= StartCutoff)
                        {
                            CompleteSlot(slot, new TargetResult
                            {
                                Ip = slot.Target.Ip,
                                State = LanState.Skipped,
                                Reason = LanReason.Budget,
                                Cleanup = "none",
                                Detail = ""
                            });
                            continue;
                        }

                        lock (_gate)
                        {
                            if (_finalised || _stop.IsCancellationRequested) break;
                            slot.Started = true;
                        }

                        RunOneTarget(slot, targetStart);
                    }
                }
                finally
                {
                    lock (_gate)
                    {
                        _aliveWorkers--;
                        Monitor.PulseAll(_gate);
                    }
                }
            }

            private void RunOneTarget(TargetSlot slot, DateTime targetStart)
            {
                string ip = slot.Target.Ip;
                DateTime targetEnd = targetStart + TargetBudget;
                DateTime targetDeadline = targetEnd < _jobHardEnd ? targetEnd : _jobHardEnd;

                IEnumerable<string> senderAddresses;
                try { senderAddresses = _deps.SenderAddresses?.Invoke(); }
                catch { senderAddresses = Array.Empty<string>(); }

                if (ShouldAbort()) return;
                if (!LanDeployer.IsOnSenderSubnet(ip, senderAddresses))
                {
                    CompleteSlot(slot, new TargetResult { Ip = ip, State = LanState.Skipped, Reason = LanReason.OutsideSubnet, Cleanup = "none", Detail = "" });
                    return;
                }

                if (ShouldAbort()) return;
                if (!LanInstallTargetCheck.MacMatches(slot.Target.Mac, _deps.Arp, ip))
                {
                    CompleteSlot(slot, new TargetResult { Ip = ip, State = LanState.Skipped, Reason = LanReason.MacChanged, Cleanup = "none", Detail = "" });
                    return;
                }

                if (!TryAdvanceProgress(slot, LanState.Checking, 1)) return;

                bool portOpen = false;
                try { portOpen = _deps.Smb445Open != null && _deps.Smb445Open(ip); }
                catch { portOpen = false; }
                if (ShouldAbort()) return;
                if (!portOpen)
                {
                    CompleteSlot(slot, new TargetResult { Ip = ip, State = LanState.Failed, Reason = LanReason.SmbUnreachable, Cleanup = "none", Detail = "smb win32 53" });
                    return;
                }

                string address = LanInstallTargetCheck.ChooseAddress(ip, slot.Target.Name, _deps.Resolve);
                if (ShouldAbort()) return;

                bool ownsCanary = false;
                lock (_gate)
                {
                    while (!_finalised && !_stop.IsCancellationRequested && !_credentialRetired && !_canaryPassed && _canaryBusy)
                        Monitor.Wait(_gate);
                    if (_finalised || _stop.IsCancellationRequested) return;
                    if (_credentialRetired)
                    {
                        ownsCanary = false;
                    }
                    else if (!_canaryPassed)
                    {
                        _canaryBusy = true;
                        ownsCanary = true;
                    }
                }

                if (IsCredentialRetired())
                {
                    CompleteSlot(slot, new TargetResult { Ip = ip, State = LanState.Failed, Reason = LanReason.AuthFailed, Cleanup = "none", Detail = "credential rejected earlier" });
                    return;
                }

                ShareSession shareSession = null;
                RemoteSession schedulerSession = null;
                StagedInstaller staged = null;
                string activeTaskId = null;
                bool needStopTask = false;
                bool allTasksRemoved = true;
                TargetResult outcome = null;
                bool useCreds = _payload.AccountMode != "machine";

                try
                {
                    try
                    {
                        char[] credA = useCreds ? _payload.CredUser : null;
                        char[] credB = useCreds ? _payload.CredPass : null;
                        try
                        {
                            shareSession = _deps.Share.Open(address, credA, credB);
                        }
                        catch (ShareException ex)
                        {
                            if (useCreds && ex.CredentialRejected) RetireCredential();
                            outcome = new TargetResult { Ip = ip, State = LanState.Failed, Reason = ex.Reason, Cleanup = "none", Detail = ex.Detail };
                            return;
                        }

                        if (ShouldAbort()) return;

                        string adminRoot;
                        string msiexecPath;
                        try
                        {
                            adminRoot = shareSession.AdminShareLocalPath();
                            msiexecPath = LanInstallStaging.SystemMsiexecPath(adminRoot);
                        }
                        catch (ShareException ex)
                        {
                            outcome = new TargetResult { Ip = ip, State = LanState.Failed, Reason = ex.Reason, Cleanup = "none", Detail = ex.Detail };
                            return;
                        }
                        catch (ArgumentException)
                        {
                            outcome = new TargetResult { Ip = ip, State = LanState.Failed, Reason = LanReason.CopyFailed, Cleanup = "none", Detail = "share path win32 161" };
                            return;
                        }

                        if (ShouldAbort()) return;

                        try
                        {
                            schedulerSession = _deps.Starter.Connect(address, credA, credB);
                        }
                        catch (RemoteStartException ex)
                        {
                            if (useCreds && ex.Reason == LanReason.AuthFailed) RetireCredential();
                            outcome = new TargetResult { Ip = ip, State = LanState.Failed, Reason = ex.Reason, Cleanup = "none", Detail = ex.Detail };
                            return;
                        }

                        lock (_gate)
                        {
                            _canaryPassed = true;
                            if (ownsCanary)
                            {
                                _canaryBusy = false;
                                ownsCanary = false;
                            }
                            Monitor.PulseAll(_gate);
                        }

                        if (!TryAdvanceProgress(slot, LanState.Copying, 2)) return;

                        lock (_gate)
                        {
                            if (_finalised || _stop.IsCancellationRequested) return;
                            slot.StageEntered = true;
                        }

                        try
                        {
                            staged = shareSession.Stage(_msiPath, _payload.Package.Sha256, _payload.Package.Bytes,
                                () => ShouldAbort() || _deps.UtcNow() >= targetDeadline);
                        }
                        catch (ShareException ex)
                        {
                            if (ShouldAbort()) return;
                            string stageCleanup = ex.CleanupResult ?? (ex.Detail == "staged hash mismatch" ? "done" : "none");
                            outcome = new TargetResult { Ip = ip, State = LanState.Failed, Reason = ex.Reason, Cleanup = stageCleanup, Detail = ex.Detail };
                            return;
                        }
                        catch (OperationCanceledException)
                        {
                            if (ShouldAbort() || _deps.UtcNow() >= _jobHardEnd) return;
                            outcome = new TargetResult { Ip = ip, State = LanState.Failed, Reason = LanReason.Timeout, Cleanup = "none", Detail = "" };
                            return;
                        }

                        if (!TryAdvanceProgress(slot, LanState.Starting, 3)) return;

                        string arguments;
                        try
                        {
                            string localMsiPath = LanInstallStaging.LocalMsiPath(adminRoot, staged.RelativePath);
                            arguments = RemoteTaskStarter.BuildArguments(localMsiPath, new string(_payload.EnrollToken), _deps.PortalUrl);
                        }
                        catch (ArgumentException)
                        {
                            outcome = new TargetResult { Ip = ip, State = LanState.Failed, Reason = LanReason.TaskCreateFailed, Detail = "arguments" };
                            return;
                        }

                        for (int attempt = 0; attempt < 2; attempt++)
                        {
                            if (ShouldAbort()) return;
                            DateTime attemptStart = _deps.UtcNow();
                            if (attemptStart >= _jobHardEnd) return;
                            if (attemptStart >= targetEnd)
                            {
                                outcome = new TargetResult { Ip = ip, State = LanState.Failed, Reason = LanReason.Timeout, Detail = "" };
                                return;
                            }

                            try
                            {
                                activeTaskId = schedulerSession.StartInstall(msiexecPath, arguments, attemptStart + TaskLifetime);
                            }
                            catch (RemoteStartException ex)
                            {
                                outcome = new TargetResult { Ip = ip, State = LanState.Failed, Reason = ex.Reason, Detail = ex.Detail };
                                return;
                            }

                            DateTime confirmDeadline = attemptStart + StartConfirm;
                            if (confirmDeadline > targetDeadline) confirmDeadline = targetDeadline;
                            bool confirmedStart = false;
                            int consecutiveErrors = 0;
                            bool retryBusy = false;

                            while (true)
                            {
                                if (ShouldAbort()) return;

                                StartState pollState = StartState.Pending;
                                int taskResult = 0;
                                RemoteStartException pollError = null;
                                try
                                {
                                    pollState = schedulerSession.Poll(activeTaskId, out taskResult);
                                }
                                catch (RemoteStartException ex)
                                {
                                    pollError = ex;
                                }

                                if (ShouldAbort()) return;

                                if (pollError != null)
                                {
                                    if (++consecutiveErrors >= 3)
                                    {
                                        needStopTask = true;
                                        outcome = new TargetResult { Ip = ip, State = LanState.Failed, Reason = LanReason.TaskServiceBlocked, Detail = pollError.Detail };
                                        return;
                                    }
                                }
                                else
                                {
                                    consecutiveErrors = 0;
                                    if (pollState == StartState.Missing)
                                    {
                                        needStopTask = false;
                                        outcome = new TargetResult { Ip = ip, State = LanState.Failed, Detail = "task missing" };
                                        return;
                                    }
                                    if (pollState == StartState.Running || pollState == StartState.Finished)
                                    {
                                        confirmedStart = true;
                                        if (!TryAdvanceProgress(slot, LanState.Installing, 4)) return;
                                    }
                                    if (pollState == StartState.Finished)
                                    {
                                        var classified = ClassifyTaskResult(taskResult, attempt > 0);
                                        if (classified != null)
                                        {
                                            classified.Ip = ip;
                                            needStopTask = false;
                                            outcome = classified;
                                            return;
                                        }

                                        allTasksRemoved &= SafeRemove(schedulerSession, activeTaskId, false);
                                        activeTaskId = null;
                                        DateTime beforeRetry = _deps.UtcNow();
                                        if (beforeRetry >= _jobHardEnd) return;
                                        if (beforeRetry >= targetEnd)
                                        {
                                            outcome = new TargetResult { Ip = ip, State = LanState.Failed, Reason = LanReason.Timeout, Detail = "" };
                                            return;
                                        }
                                        TimeSpan untilDeadline = targetDeadline - beforeRetry;
                                        if (untilDeadline < BusyRetryDelay)
                                        {
                                            if (!_deps.Wait(untilDeadline, _stop) || ShouldAbort() || _deps.UtcNow() >= _jobHardEnd) return;
                                            outcome = new TargetResult { Ip = ip, State = LanState.Failed, Reason = LanReason.Timeout, Detail = "" };
                                            return;
                                        }
                                        if (!_deps.Wait(BusyRetryDelay, _stop) || ShouldAbort()) return;
                                        retryBusy = true;
                                        break;
                                    }
                                }

                                DateTime now = _deps.UtcNow();
                                DateTime bound = confirmedStart ? targetDeadline : confirmDeadline;
                                if (now >= bound)
                                {
                                    if (now >= _jobHardEnd) return;
                                    needStopTask = true;
                                    outcome = !confirmedStart && now >= attemptStart + StartConfirm
                                        ? new TargetResult { Ip = ip, State = LanState.Failed, Reason = LanReason.TaskCreateFailed, Detail = "task not started" }
                                        : new TargetResult { Ip = ip, State = LanState.Failed, Reason = LanReason.Timeout, Detail = "" };
                                    return;
                                }

                                TimeSpan remaining = bound - now;
                                TimeSpan delay = remaining < PollInterval ? remaining : PollInterval;
                                if (!_deps.Wait(delay, _stop) || ShouldAbort()) return;
                                if (_deps.UtcNow() >= _jobHardEnd) return;
                            }

                            if (!retryBusy) return;
                        }
                    }
                    finally
                    {
                        if (ownsCanary)
                        {
                            lock (_gate)
                            {
                                _canaryBusy = false;
                                Monitor.PulseAll(_gate);
                            }
                        }

                        if (outcome != null && !ShouldAbort())
                        {
                            if (activeTaskId != null)
                                allTasksRemoved &= SafeRemove(schedulerSession, activeTaskId, needStopTask);

                            if (staged != null)
                            {
                                bool folderCleaned = false;
                                bool interrupted = false;
                                for (int tryIndex = 0; tryIndex < 5; tryIndex++)
                                {
                                    if (tryIndex > 0)
                                    {
                                        if (!_deps.Wait(TimeSpan.FromSeconds(2), _stop) || ShouldAbort())
                                        {
                                            interrupted = true;
                                            break;
                                        }
                                    }
                                    if (SafeCleanup(shareSession, staged))
                                    {
                                        folderCleaned = true;
                                        break;
                                    }
                                }
                                if (interrupted) outcome = null;
                                else outcome.Cleanup = allTasksRemoved && folderCleaned ? "done" : "left";
                            }
                        }
                    }
                }
                catch (Exception e)
                {
                    Log.Warn("LAN install target " + ip + " error " + e.GetType().Name + " " + e.HResult);
                    if (!ShouldAbort())
                        outcome = new TargetResult { Ip = ip, State = LanState.Failed, Cleanup = staged != null ? "left" : "none", Detail = "" };
                }
                finally
                {
                    try { schedulerSession?.Dispose(); } catch { }
                    try { shareSession?.Dispose(); } catch { }
                    if (outcome != null && !ShouldAbort())
                    {
                        outcome.Ip = ip;
                        CompleteSlot(slot, outcome);
                    }
                }
            }

            private bool IsCredentialRetired()
            {
                lock (_gate) return _credentialRetired;
            }

            private void RetireCredential()
            {
                lock (_gate)
                {
                    _credentialRetired = true;
                    Monitor.PulseAll(_gate);
                }
            }

            private bool TryAdvanceProgress(TargetSlot slot, string state, int rank)
            {
                lock (slot.PostGate)
                {
                    TargetResult snapshot;
                    lock (_gate)
                    {
                        if (_finalised || _stop.IsCancellationRequested || slot.FinalResult != null) return false;
                        if (rank <= slot.LastStateRank) return true;
                        slot.LastStateRank = rank;
                        snapshot = new TargetResult { Ip = slot.Target.Ip, State = state, Cleanup = "none", Detail = "" };
                    }
                    ReportSafe(snapshot);
                    return !ShouldAbort();
                }
            }

            private void CompleteSlot(TargetSlot slot, TargetResult result)
            {
                lock (slot.PostGate)
                {
                    TargetResult snapshot;
                    lock (_gate)
                    {
                        if (_finalised || slot.FinalResult != null) return;
                        slot.LastStateRank = 5;
                        slot.FinalResult = result;
                        snapshot = CloneResult(result);
                    }
                    ReportSafe(snapshot);
                }
            }

            private void ReportSafe(TargetResult snapshot)
            {
                try { _deps.Sink?.Report(_payload.JobId, snapshot); }
                catch { }
            }

            private static bool SafeRemove(RemoteSession session, string taskId, bool stopFirst)
            {
                try { return session != null && session.Remove(taskId, stopFirst); }
                catch { return false; }
            }

            private static bool SafeCleanup(ShareSession session, StagedInstaller staged)
            {
                try { return session != null && session.Cleanup(staged); }
                catch { return false; }
            }

            private static TargetResult CloneResult(TargetResult r) => new TargetResult
            {
                Ip = r.Ip,
                State = r.State,
                Reason = r.Reason,
                MsiExit = r.MsiExit,
                Cleanup = r.Cleanup,
                Detail = r.Detail
            };
        }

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

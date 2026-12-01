using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Threading;
using System.Threading.Tasks;
using EightWest.Endpoint;

namespace EightWest.Agent
{
    // A serializer DTO. Restored state controls retries, never file identity or readiness.
    public sealed class ModuleStatus
    {
        public string Name { get; set; }
        public string Version { get; set; }
        public string Sha256 { get; set; }
        public long Bytes { get; set; }
        public string State { get; set; }
        public string Error { get; set; }
        public int Percent { get; set; }
        public int Failures { get; set; }
        public int IntegrityFailures { get; set; }
        public long NextTicks { get; set; }
        internal bool Matches(ModulePin pin) => Name == pin.Name && Version == pin.Version && Bytes == pin.Size && Sha256 == pin.Sha256;
        internal static ModuleStatus For(ModulePin pin) => new ModuleStatus { Name = pin.Name, Version = pin.Version,
            Bytes = pin.Size, Sha256 = pin.Sha256, State = "absent", Error = "" };
        internal ModuleStatus Copy() => (ModuleStatus)MemberwiseClone();
        internal object Wire() => new { name = Name, version = Version, state = State, error = Error, pct = Percent };
    }

    internal sealed class ModuleFetcher
    {
        private readonly object gate = new object();
        private readonly AgentState state;
        private readonly ModuleStore store;
        private readonly ModuleTransfer transfer;
        private readonly Func<ModulePin, long, ModuleResponse> request;
        private readonly Func<bool> rustBusy;
        private readonly Func<EventWaitHandle> listen;
        private readonly Func<DateTime> now;
        private readonly WaitHandle stop;
        private readonly AutoResetEvent wake = new AutoResetEvent(false);
        private readonly TaskCompletionSource<bool> cleaned = new TaskCompletionSource<bool>(TaskCreationOptions.RunContinuationsAsynchronously);
        private readonly Random random = new Random();
        private readonly List<ModuleStatus> rows = new List<ModuleStatus>();
        private readonly Dictionary<string, ModuleImage> leases = new Dictionary<string, ModuleImage>();
        private ModulePin[] pending;
        private int generation;
        private int cleanedGeneration = -1;
        private DateTime? healthy;
        private bool cancelled, rejected, dirty;
        internal Task StartupCleanup => cleaned.Task;
        internal static object[] Absent() => ModulePins.Current.Select(p => ModuleStatus.For(p).Wire()).ToArray();

        internal ModuleFetcher(AgentState state, ModuleStore store, Func<ModulePin, long, ModuleResponse> request,
            Func<bool> rustBusy, WaitHandle stop, Func<DateTime> now = null, Func<EventWaitHandle> listen = null)
        {
            this.state = state; this.store = store; this.request = request; this.rustBusy = rustBusy;
            this.stop = stop; this.now = now ?? (() => DateTime.UtcNow); transfer = new ModuleTransfer(store);
            this.listen = listen ?? ModuleStore.ListenForRejection;
            pending = RestorePending(state.PendingModules);
            foreach (var pin in Wanted())
            {
                var saved = state.ModuleStates?.FirstOrDefault(r => r != null && r.Matches(pin));
                var row = ModuleStatus.For(pin);
                if (saved != null)
                {
                    row.Failures = Math.Max(0, saved.Failures); row.IntegrityFailures = Math.Max(0, saved.IntegrityFailures);
                    row.NextTicks = Math.Min(saved.NextTicks, this.now().AddDays(1).Ticks);
                    if (row.NextTicks > this.now().Ticks && RetryErrors.Contains(saved.Error))
                    { row.State = "failed"; row.Error = saved.Error; }
                }
                rows.Add(row);
            }
        }
        private static readonly string[] RetryErrors = { "network", "http", "io", "range", "disk_space", "not_published", "hash_mismatch", "size_mismatch", "busy" };
        private static ModulePin[] RestorePending(ModuleStatus[] saved)
        {
            try
            {
                if (saved?.Length != ModulePins.Current.Count) return Array.Empty<ModulePin>();
                var pins = saved.Select(p => ModulePins.FromDirective(p.Name, p.Version, p.Bytes, p.Sha256)).ToArray();
                return pins.Select(p => p.Name).Distinct().Count() == pins.Length ? pins : Array.Empty<ModulePin>();
            }
            catch { return Array.Empty<ModulePin>(); }
        }
        private ModulePin[] Wanted() => ModulePins.Current.Concat(pending.Where(p => !ModulePins.Current.Any(own => own.Name == p.Name && own.Version == p.Version))).ToArray();
        private static string Id(ModulePin pin) => pin.Name + "/" + pin.Version + "/" +
            pin.Size.ToString(CultureInfo.InvariantCulture) + "/" + pin.Sha256;
        internal void Start()
        {
            var thread = new Thread(Run) { IsBackground = true, Name = "Milepost modules", Priority = ThreadPriority.BelowNormal };
            thread.Start();
        }
        internal void Stop() { lock (gate) { cancelled = true; wake.Set(); } }
        private bool Stopped() { lock (gate) return cancelled || stop.WaitOne(0); }
        internal void CoreHealthy(DateTime when)
        { lock (gate) { if (!healthy.HasValue) { healthy = when; wake.Set(); } } }
        internal static bool StartDue(DateTime first, DateTime when, bool rustEnded) => rustEnded || when - first >= TimeSpan.FromMinutes(5);
        internal void BadImage(string path)
        {
            if (!string.Equals(path, ModulePins.Execution.StorePath(store.Install), StringComparison.OrdinalIgnoreCase)) return;
            lock (gate)
            {
                rejected = true;
                wake.Set();
            }
        }
        internal void SetPending(ModulePin[] plan)
        {
            lock (gate)
            {
                if (pending.Select(Id).SequenceEqual(plan.Select(Id))) return;
                pending = (ModulePin[])plan.Clone(); generation++; dirty = true;
                var want = Wanted();
                rows.RemoveAll(row => !want.Any(row.Matches));
                foreach (var pin in want) if (!rows.Any(r => r.Matches(pin))) rows.Add(ModuleStatus.For(pin));
                wake.Set();
            }
        }
        internal bool Ready(ModulePin[] plan)
        {
            bool verified;
            lock (gate)
                verified = plan.Length == ModulePins.Current.Count && pending.Select(Id).SequenceEqual(plan.Select(Id))
                    && plan.All(pin => leases.ContainsKey(Id(pin)) && rows.Any(r => r.Matches(pin) && r.State == "ready"));
            if (!verified) return false;
            try
            {
                foreach (var pin in plan) using (store.Open(pin, false)) { }
                lock (gate) return pending.Select(Id).SequenceEqual(plan.Select(Id)) && plan.All(pin => leases.ContainsKey(Id(pin)));
            }
            catch (IOException) { return false; }
            catch (UnauthorizedAccessException) { return false; }
        }
        internal object[] Heartbeat()
        {
            lock (gate)
                return ModulePins.Current.Select(own =>
                {
                    var current = rows.First(r => r.Matches(own));
                    var next = rows.FirstOrDefault(r => r.Name == own.Name && r.Version != own.Version);
                    return (next != null && current.State == "ready" && next.State != "ready" ? next : current).Wire();
                }).ToArray();
        }
        internal static TimeSpan Delay(string error, int count, int retryAfter, int jitter)
        {
            if (error == "busy") return TimeSpan.FromSeconds(Math.Max(60, Math.Min(900, retryAfter)) + Math.Max(0, Math.Min(60, jitter)));
            bool integrity = error == "hash_mismatch" || error == "size_mismatch";
            return TimeSpan.FromMinutes(Math.Min(integrity ? 1440 : 360, (integrity ? 60 : 5) * (1 << Math.Min(10, Math.Max(0, count - 1)))));
        }
        private void Progress(ModulePin pin, string phase, int pct)
        {
            lock (gate)
            {
                var r = rows.FirstOrDefault(row => row.Matches(pin));
                if (r != null) { r.State = phase; r.Percent = Math.Max(0, Math.Min(100, pct)); r.Error = ""; }
            }
        }
        private bool Fail(ModulePin pin, ModuleFailure error)
        {
            lock (gate)
            {
                var r = rows.FirstOrDefault(row => row.Matches(pin));
                if (r == null) return false;
                bool blocked = error.Message == "store_acl" || error.Message == "store_content";
                if (blocked && r.State == "blocked" && r.Error == error.Message && r.NextTicks == 0) return false;
                r.State = blocked ? "blocked" : "failed"; r.Error = error.Message; r.Percent = 0;
                if (blocked) r.NextTicks = 0;
                else
                {
                    bool slow = error.Message == "size_mismatch" || error.Message == "hash_mismatch";
                    if (slow) r.IntegrityFailures = Math.Min(r.IntegrityFailures, 29) + 1;
                    else if (error.Message != "busy") r.Failures = Math.Min(r.Failures, 29) + 1;
                    r.NextTicks = now().Add(Delay(error.Message, slow ? r.IntegrityFailures : r.Failures, error.RetryAfter, random.Next(61))).Ticks;
                }
                dirty = true;
                return true;
            }
        }
        private void Persist()
        {
            ModuleStatus[] current, next;
            lock (gate)
            {
                if (!dirty) return;
                current = rows.Select(r => r.Copy()).ToArray(); next = pending.Select(ModuleStatus.For).ToArray(); dirty = false;
            }
            try { state.SaveModules(current, next); }
            catch { lock (gate) dirty = true; }
        }
        private void Run()
        {
            EventWaitHandle companion = null;
            try
            {
                ModulePin[] initial; int initialRevision;
                lock (gate) { initial = Wanted(); initialRevision = generation; }
                try { Cleanup(initial); cleanedGeneration = initialRevision; } catch { /* Recheck each protected store before use. */ }
                finally { cleaned.TrySetResult(true); }
                companion = listen();
                bool due = false;
                var nextHint = DateTime.MinValue;
                while (!Stopped())
                {
                    try
                    {
                        DateTime? first; lock (gate) first = healthy;
                        if (!due && first.HasValue) due = StartDue(first.Value, now(), !rustBusy());
                        if (due)
                        {
                            if (companion != null && now() >= nextHint && companion.WaitOne(0))
                            {
                                lock (gate) rejected = true;
                                nextHint = now().AddMinutes(1);
                            }
                            Cycle();
                        }
                        Persist();
                    }
                    catch { RecordWorkerFailure(); }
                    if (WaitHandle.WaitAny(new[] { stop, wake }, due ? 5000 : 1000) == 0) break;
                }
            }
            catch (Exception) { RecordWorkerFailure(); }
            finally
            {
                cleaned.TrySetResult(true);
                companion?.Dispose();
                lock (gate) { foreach (var lease in leases.Values) lease.Dispose(); leases.Clear(); }
            }
        }
        private void RecordWorkerFailure()
        {
            ModulePin[] want;
            lock (gate) want = Wanted();
            foreach (var pin in want) Fail(pin, new ModuleFailure("io"));
            Persist();
            RuntimeDiagnostics.Phase("module_fetch_failed", "io");
        }
        internal void Cycle()
        {
            ModulePin[] want; int revision; bool drop;
            lock (gate) { want = Wanted(); revision = generation; drop = rejected; rejected = false; }
            if (cleanedGeneration != revision)
            {
                lock (gate) foreach (var id in leases.Keys.Except(want.Select(Id)).ToArray()) DropLease(id);
                try { Cleanup(want); cleanedGeneration = revision; }
                catch (IOException) { /* Retry pruning. Each module must still check its own ancestors. */ }
                catch (UnauthorizedAccessException) { /* Leave the inaccessible tree intact. */ }
            }
            foreach (var pin in want)
            {
                if (Stopped()) return;
                try
                {
                    if (drop && pin == ModulePins.Execution) RecheckRejected(pin);
                    bool delayed;
                    lock (gate)
                    {
                        if (generation != revision) return;
                        delayed = rows.First(r => r.Matches(pin)).NextTicks > now().Ticks;
                    }
                    if (delayed)
                    {
                        // Backoff governs transfers. A new folder protection failure must
                        // still reach the next heartbeat without waiting for a download.
                        try { using (store.Open(pin, false)) { } }
                        catch (FileNotFoundException) { }
                        catch (DirectoryNotFoundException) { }
                        continue;
                    }
                    bool held; lock (gate) held = leases.ContainsKey(Id(pin));
                    if (!held)
                    {
                        transfer.Ensure(pin, off => request(pin, off), (phase, pct) => Progress(pin, phase, pct),
                            () => Stopped() || Volatile.Read(ref generation) != revision);
                    }
                    using (store.Open(pin, false))
                    {
                        var lease = held ? null : ModuleImage.OpenVerified(pin.StorePath(store.Install), pin.Size, pin.Sha256);
                        lock (gate)
                        {
                            if (generation != revision) { lease?.Dispose(); return; }
                            if (lease != null) leases.Add(Id(pin), lease);
                            var r = rows.First(row => row.Matches(pin));
                            if (r.State != "ready" || r.Error != "") dirty = true;
                            r.State = "ready"; r.Error = ""; r.Percent = 100; r.NextTicks = 0; r.Failures = r.IntegrityFailures = 0;
                        }
                    }
                }
                catch (OperationCanceledException) { return; }
                catch (Exception e)
                {
                    lock (gate) DropLease(Id(pin));
                    var failure = e as ModuleFailure ?? new ModuleFailure("io");
                    if (Fail(pin, failure)) RuntimeDiagnostics.Phase("module_fetch_failed", pin.Name + " " + failure.Message);
                }
                Persist();
            }
        }
        private void DropLease(string id)
        { if (leases.TryGetValue(id, out var file)) { leases.Remove(id); file.Dispose(); } }
        private void RecheckRejected(ModulePin pin)
        {
            // A lease already proves this identity and prevents replacement. A
            // delayed hint must never remove a good file installed in the meantime.
            lock (gate) if (leases.ContainsKey(Id(pin))) return;
            string path = pin.StorePath(store.Install);
            if (!File.Exists(path)) return;
            using (store.Open(pin, false))
            {
                try { using (ModuleImage.OpenVerified(path, pin.Size, pin.Sha256)) { } }
                catch (InvalidDataException error)
                {
                    store.RemoveEntry(path);
                    throw new ModuleFailure(error.Message);
                }
            }
        }
        internal void Cleanup(ModulePin[] want)
        {
            if (!Directory.Exists(store.Root)) return;
            var keepDirs = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
            var keepFiles = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
            Exception incomplete = null;
            foreach (var pin in want)
            {
                string file = pin.StorePath(store.Install), dir = Path.GetDirectoryName(file);
                keepFiles.Add(file); keepFiles.Add(file + ".part"); keepDirs.Add(dir); keepDirs.Add(Path.GetDirectoryName(dir));
            }
            void Visit(string dir)
            {
                using (store.OpenTree(dir, false))
                    foreach (string child in Directory.EnumerateFileSystemEntries(dir))
                    {
                        try
                        {
                            if (keepFiles.Contains(child)) continue;
                            if (keepDirs.Contains(child))
                            {
                                if ((File.GetAttributes(child) & FileAttributes.ReparsePoint) == 0) Visit(child);
                            }
                            else store.RemoveEntry(child);
                        }
                        catch (Exception e) when (e is IOException || e is UnauthorizedAccessException)
                        { if (incomplete == null) incomplete = e; }
                    }
            }
            Visit(store.Root);
            if (incomplete != null) throw new IOException("module_cleanup_incomplete", incomplete);
        }
    }
}

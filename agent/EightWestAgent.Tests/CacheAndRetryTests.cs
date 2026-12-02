using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Threading;
using EightWest.Endpoint;

namespace EightWest.Agent.Tests
{
    internal static class CacheAndRetryTests
    {
        internal static void Run(Action<bool,string> check)
        {
            var parent = Directory.CreateDirectory(Path.Combine(Path.GetTempPath(), "s6-" + Guid.NewGuid().ToString("N")));
            var now = DateTime.UtcNow;
            var links = new List<string>();
            var oldState = AgentState.StorageDirectoryOverrideForTests;
            AgentState.StorageDirectoryOverrideForTests = parent.CreateSubdirectory("state").FullName;
            try
            {
                var root = parent.CreateSubdirectory("cache");
                string Attempt(int age)
                {
                    var d = root.CreateSubdirectory("milepost-package-" + new string('a', 64) + "-" + Guid.NewGuid().ToString("N"));
                    d.CreationTimeUtc = now.AddHours(-age);
                    return d.FullName;
                }
                var source = Attempt(48); var repair = Attempt(48); var current = Attempt(48);
                var running = Attempt(48); var recent = Attempt(23); var doomed = Attempt(25);
                var unrelated = root.CreateSubdirectory("milepost-package-short");
                unrelated.CreationTimeUtc = now.AddDays(-3);
                var safeTraversal = !PackageCache.MayEnter(FileAttributes.Directory | FileAttributes.ReparsePoint);
                check(safeTraversal, "H4 a reparse directory is never entered");
                if (!safeTraversal) return;
                var canary = parent.CreateSubdirectory("canary").FullName;
                File.WriteAllText(Path.Combine(canary, "keep"), "ok");
                var freshCache = Path.Combine(parent.CreateSubdirectory("fresh-parent").FullName, "InstallerCache");
                int created = 0;
                void OpenCleanCache() => WindowsPackageUpdate.PrepareCache(freshCache, (p,shared) => {}, p => {},
                    p => { created++; Directory.CreateDirectory(p); });
                OpenCleanCache();
                File.WriteAllText(Path.Combine(freshCache, "existing"), "repair");
                OpenCleanCache();
                check(created == 1 && File.ReadAllText(Path.Combine(freshCache, "existing")) == "repair",
                    "H4 creates a missing cache once and preserves a trusted existing cache");
                foreach (var scenario in new[] { "user owner", "junction", "untrusted parent", "rename refused" })
                {
                    var vendor = parent.CreateSubdirectory("vendor-" + scenario);
                    var cache = Path.Combine(vendor.FullName, "InstallerCache");
                    if (scenario == "junction") LanDeployLowTests.Junction(cache, canary, links);
                    else { Directory.CreateDirectory(cache); File.WriteAllText(Path.Combine(cache, "keep"), "original"); }
                    int replacements = 0;
                    var original = true;
                    var userAcl = new System.Security.AccessControl.DirectorySecurity();
                    userAcl.SetOwner(new System.Security.Principal.SecurityIdentifier("S-1-5-21-1-2-3-1001"));
                    userAcl.AddAccessRule(new System.Security.AccessControl.FileSystemAccessRule(
                        new System.Security.Principal.SecurityIdentifier("S-1-5-18"), System.Security.AccessControl.FileSystemRights.FullControl,
                        System.Security.AccessControl.AccessControlType.Allow));
                    void CheckAcl(string path, bool shared)
                    {
                        if (path == vendor.FullName && scenario == "untrusted parent") WindowsPackageUpdate.CheckDirectoryAccess(userAcl, shared);
                        if (path == cache && original)
                        {
                            if (scenario == "junction") throw new Exception("The junction was followed for its ACL");
                            WindowsPackageUpdate.CheckDirectoryAccess(userAcl, shared);
                        }
                    }
                    using (var pin = scenario == "rename refused" ? ModuleImage.OpenEntry(cache, true, 0x81, 1) : null)
                    {
                        bool failed = false;
                        try
                        {
                            WindowsPackageUpdate.PrepareCache(cache, CheckAcl, p => {}, p => {
                                original = false; replacements++; Directory.CreateDirectory(p);
                            });
                        }
                        catch (UpdateFailure failure) when (failure.Message == UpdateFailure.Cache) { failed = true; }
                        var moved = vendor.GetDirectories("InstallerCache.untrusted-*");
                        bool recover = scenario == "user owner" || scenario == "junction";
                        if (scenario == "junction" && moved.Length == 1) links.Add(moved[0].FullName);
                        check(failed != recover && replacements == (recover ? 1 : 0) && moved.Length == (recover ? 1 : 0)
                            && (!recover || System.Text.RegularExpressions.Regex.IsMatch(moved[0].Name, @"^InstallerCache\.untrusted-[0-9a-f]{32}$"))
                            && (!recover || Directory.GetFileSystemEntries(cache).Length == 0)
                            && (scenario != "user owner" || File.ReadAllText(Path.Combine(moved[0].FullName, "keep")) == "original")
                            && File.ReadAllText(Path.Combine(canary, "keep")) == "ok",
                            "H4 cache entry recovery: " + scenario + " (failed=" + failed + ", renamed=" + moved.Length + ", created=" + replacements + ")");
                    }
                }
                LanDeployLowTests.Junction(Path.Combine(doomed, "link"), canary, links);
                PackageCache.Sweep(root.FullName, null, repair, current, running, true, now);
                check(Directory.Exists(doomed), "H4 unknown install source preserves cache");
                PackageCache.Sweep(root.FullName, source, repair, current, running, true, now);
                check(new[] { source, repair, current, running, recent, unrelated.FullName }.All(Directory.Exists)
                    && !Directory.Exists(doomed) && File.Exists(Path.Combine(canary, "keep")), "H4 sweep preserves each exception and unlinks junction");
                var old = parent.CreateSubdirectory("old").FullName;
                foreach (var name in new[] { "run-update.cmd", "upgrade-task.xml", "self-heal-restart.cmd", "agent-1.msi", "agent-fresh.msi", "other.msi" })
                {
                    var p = Path.Combine(old, name); File.WriteAllText(p, "fixture");
                    if (name != "agent-fresh.msi") File.SetLastWriteTimeUtc(p, now.AddDays(-2));
                }
                using (File.Open(Path.Combine(old, "run-update.cmd"), FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete))
                {
                    PackageCache.SweepOldFiles(old, now);
                }
                // A pending deletion can remain visible until the last reader closes.
                check(File.Exists(Path.Combine(old, "run-update.cmd")), "H4 in-use old file kept");
                PackageCache.SweepOldFiles(old, now);
                check(Directory.GetFiles(old).Select(Path.GetFileName).OrderBy(n => n).SequenceEqual(new[] { "agent-fresh.msi", "other.msi" }),
                    "H4 only old plain updater files removed");

                const string prefix = "<Task xmlns='http://schemas.microsoft.com/windows/2004/02/mit/task'><Actions>";
                const string suffix = "</Actions></Task>";
                const string oldAction = "<Exec><Command>cmd.exe</Command></Exec>";
                check(PackageCache.IsOldTask(prefix + oldAction + suffix)
                    && !PackageCache.IsOldTask(prefix + oldAction + oldAction + suffix)
                    && !PackageCache.IsOldTask(SelfHeal.BuildTaskXml()), "H4 only the legacy shell task is removable");
                Enrollment(check, now);
                var own = ModulePins.Execution;
                ModuleStatus Row(int i)
                {
                    var r = ModuleStatus.For(ModulePins.FromDirective(own.Name, "9.0." + i, own.Size, own.Sha256));
                    r.Failures = 1; r.NextTicks = now.AddHours(i - 6).Ticks;
                    return r;
                }
                var rows = Enumerable.Range(0, 9).Select(Row).ToList();
                rows[8].NextTicks = now.AddDays(-7).AddTicks(-1).Ticks;
                var wanted = ModuleStatus.For(own); wanted.NextTicks = rows[8].NextTicks; wanted.Failures = 1; rows.Add(wanted);
                var state = new AgentState { ModuleStates = rows.ToArray() };
                using (var stop = new ManualResetEvent(false))
                {
                    var fetcher = new ModuleFetcher(state, new ModuleStore(parent.FullName), (p,o) => throw new IOException(),
                        () => true, stop, () => now);
                    fetcher.Persist();
                    check(state.ModuleStates.Count(r => r.Failures > 0) == 5, "H6 restored excess rows pruned");
                    var retained = AgentState.Load().ModuleStates.Where(r => r.Failures > 0).ToArray();
                    check(retained.Any(r => r.Matches(own)) && retained.Where(r => !r.Matches(own)).Select(r => r.Version)
                        .OrderBy(s => s).SequenceEqual(new[] { "9.0.4", "9.0.5", "9.0.6", "9.0.7" }), "H6 wanted row and four newest persisted");
                    var expired = Row(1);
                    expired.NextTicks = now.AddDays(-7).AddTicks(-1).Ticks;
                    var boundary = Row(2);
                    boundary.NextTicks = now.AddDays(-7).Ticks;
                    var aged = new AgentState { ModuleStates = new[] { expired, boundary } };
                    var ageFetcher = new ModuleFetcher(aged, new ModuleStore(parent.FullName), (p,o) => throw new IOException(),
                        () => true, stop, () => now);
                    ageFetcher.Persist();
                    check(aged.ModuleStates.All(row => row.Version != expired.Version) &&
                        aged.ModuleStates.Any(row => row.Version == boundary.Version), "H6 stale row expires below the cap at seven days plus one tick");
                }
            }
            finally
            {
                AgentState.StorageDirectoryOverrideForTests = oldState;
                foreach (var link in links) if (Directory.Exists(link)) Directory.Delete(link, false);
                parent.Delete(true);
            }
        }

        private static void Enrollment(Action<bool,string> check, DateTime now)
        {
            TimeSpan Wait(int code, int n, int? header = null, double jitter = .5) => EnrollmentRetry.Wait(code, n, header, jitter);
            check(Enumerable.Range(1, 7).Select(n => Wait(403,n).TotalMinutes).SequenceEqual(new double[] {2,4,8,16,32,60,60}), "H5 refusal wait");
            check(Wait(429,1).TotalMinutes == 10 && Wait(429,5).TotalMinutes == 32, "H5 busy floor");
            foreach (var code in new[] {0, 500, 503})
                check(Enumerable.Range(1,5).Select(n => Wait(code,n).TotalMinutes).SequenceEqual(new double[] {2,4,8,15,15}), "H5 offline wait");
            check(Wait(410,1) == TimeSpan.FromDays(3) && Wait(410,1,0,0) == TimeSpan.FromHours(1)
                && Wait(410,1,2592000,1) == TimeSpan.FromDays(7), "H5 default and absolute limits");
            check(Wait(410,1,100000,0).TotalSeconds == 90000 && Wait(410,1,100000,1).TotalSeconds == 110000, "H5 stop jitter");
            check(ApiException.ParseRetryAfter("0") == 0 && ApiException.ParseRetryAfter("2592000") == 2592000
                && new[] {"-1","2592001","3.5","later","",null}.All(v => ApiException.ParseRetryAfter(v) == null), "H5 integer header range");
            var key = new string('a',64);
            string fp = EnrollmentRetry.Fingerprint(key);
            var state = new AgentState { EnrollStopUntilUtc = now.AddDays(3).ToString("o"), EnrollStopFingerprint = fp };
            state.Save(); state = AgentState.Load();
            check(fp == "12373aaa6a29b002" && !File.ReadAllText(Path.Combine(AgentState.StorageDirectoryOverrideForTests, "state.json")).Contains(key)
                && EnrollmentRetry.Remaining(state,key,now) == TimeSpan.FromDays(3), "H5 stop survives reload without its key");
            check(EnrollmentRetry.Remaining(state,key+"b",now) == TimeSpan.Zero &&
                EnrollmentRetry.Remaining(state,key,now.AddDays(-6)) == TimeSpan.Zero && EnrollmentRetry.Remaining(state,key,now.AddDays(4)) == TimeSpan.Zero,
                "H5 changed key, elapsed stop or bad clock releases stop");

            var worker = new Worker();
            var type = typeof(Worker);
            var flags = BindingFlags.NonPublic | BindingFlags.Instance;
            type.GetField("_cfg", flags).SetValue(worker, new Config { EnrollKey = key, PortalUrl = "https://localhost" });
            type.GetField("_state", flags).SetValue(worker, state);
            state.TokenRotatedForVersion = "previous";
            int calls = 0;
            worker.SetRuntimeTestHooksForTests(new WorkerRuntimeTestHooks { UtcNow = () => now,
                PortalPost = (path,body,auth) => { calls++; throw new ApiException(403, "fixture"); } });
            check(!(bool)type.GetMethod("Enroll",flags).Invoke(worker,null), "H5 ordinary and 401 enrollment entry refuses");
            type.GetMethod("RotateTokenForHelloV2",flags).Invoke(worker,new object[] { true });
            check(calls == 0, "H5 stopped token rotation sends no request");
            state.EnrollStopFingerprint = EnrollmentRetry.Fingerprint("replaced");
            bool aware = false;
            worker.SetRuntimeTestHooksForTests(new WorkerRuntimeTestHooks { UtcNow = () => now,
                PortalPost = (path,body,auth) =>
                {
                    calls++;
                    var request = (Dictionary<string,object>)body;
                    aware = (int)request["enroll_stop"] == 1 && (string)request["enrollment_key"] == key;
                    throw new ApiException(410, "fixture", 259200);
                } });
            state.LastGoodEnrollKey = key;
            type.GetMethod("Enroll",flags).Invoke(worker,null);
            check(calls == 1 && aware, "H5 changed key reaches the endpoint with stop support");
            var saved = AgentState.Load();
            var remaining = EnrollmentRetry.Remaining(saved,key,now);
            check(saved.EnrollStopFingerprint == fp && remaining.TotalDays >= 2.7 && remaining.TotalDays <= 3.3
                && !File.ReadAllText(Path.Combine(AgentState.StorageDirectoryOverrideForTests,"state.json")).Contains(key),
                "H5 real 410 persists only the fingerprint and jittered wait");
            type.GetMethod("Enroll",flags).Invoke(worker,null);
            check(calls == 1, "H5 410 prevents an immediate replay");

            foreach (var token in new[] { null, "", "  ", "new-token" })
            {
                var probe = new Worker();
                var identity = new AgentState { AgentUid = "existing-id", AuthToken = "working", LastGoodEnrollKey = "previous" };
                type.GetField("_cfg",flags).SetValue(probe,new Config { EnrollKey = key, PortalUrl = "https://localhost" });
                type.GetField("_state",flags).SetValue(probe,identity);
                type.GetField("_api",flags).SetValue(probe,new ApiClient("https://localhost", "working"));
                int posts = 0;
                probe.SetRuntimeTestHooksForTests(new WorkerRuntimeTestHooks { PortalPost = (p,b,a) => {
                    posts++;
                    var answer = new Dictionary<string,object> { ["ok"] = true, ["heartbeat_secs"] = 259200 };
                    if (token != null) answer["token"] = token;
                    return answer;
                } });
                bool success = (bool)type.GetMethod("Enroll",flags).Invoke(probe,null);
                int interval = (int)type.GetField("_heartbeatSecs",flags).GetValue(probe);
                if (string.IsNullOrWhiteSpace(token))
                {
                    type.GetMethod("Enroll",flags).Invoke(probe,null);
                    check(!success && posts == 1 && identity.AuthToken == "working" && identity.LastGoodEnrollKey == "previous"
                        && interval == 60, "H5 missing or blank token preserves enrollment state and uses the ordinary retry");
                }
                else check(success && identity.AuthToken == token && interval == 3600, "H5 caps a successful enrollment heartbeat at one hour");
            }
            foreach (int status in new[] { 403, 410, 429, 503 })
            {
                var probe = new Worker();
                var identity = new AgentState { AgentUid = "existing-id" };
                var cfg = new Config { EnrollKey = key, PortalUrl = "https://localhost" };
                var current = new Config { EnrollKey = key, PortalUrl = cfg.PortalUrl };
                type.GetField("_cfg",flags).SetValue(probe,cfg);
                type.GetField("_state",flags).SetValue(probe,identity);
                type.GetField("_api",flags).SetValue(probe,new ApiClient(cfg.PortalUrl));
                var elapsed = TimeSpan.Zero;
                var wall = now;
                var sent = new List<string>();
                var reads = new List<TimeSpan>();
                int waits = 0;
                probe.SetRuntimeTestHooksForTests(new WorkerRuntimeTestHooks {
                    UtcNow = () => wall, EnrollmentElapsed = () => elapsed,
                    ReadEnrollmentConfig = () => { reads.Add(elapsed); return current; },
                    WaitForEnrollment = delay => {
                        elapsed += delay; wall = wall.AddMinutes(-10);
                        if (++waits == 1) current.EnrollKey = key + "b";
                        return waits > 2;
                    },
                    PortalPost = (p,b,a) => {
                        sent.Add((string)((Dictionary<string,object>)b)["enrollment_key"]);
                        return new Dictionary<string,object> { ["ok"] = true, ["token"] = "new" };
                    }
                });
                for (int i = 0; i < 4; i++) type.GetMethod("SetEnrollmentWait",flags).Invoke(probe,new object[] { status, null });
                check((bool)type.GetMethod("ScheduleRetry",flags).Invoke(probe,new object[] { false })
                    && waits == 1 && elapsed == TimeSpan.FromMinutes(5) && sent.SequenceEqual(new[] { key + "b" })
                    && reads.Count(t => t == elapsed) >= 2, "H5 correct key read during wait and immediately before POST despite a backwards clock: " + status);
            }
        }
    }
}

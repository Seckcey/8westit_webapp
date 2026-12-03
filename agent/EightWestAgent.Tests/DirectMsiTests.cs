using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Net;
using System.Net.Sockets;
using System.Reflection;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using EightWest.Endpoint;

namespace EightWest.Agent.Tests
{
    internal static class DirectMsiTests
    {
        internal static void Run(Action<bool,string> check)
        {
            var flags = BindingFlags.Instance | BindingFlags.NonPublic;
            var key = new string('b', 64);
            var token = "k2-" + new string('a', 26);
            var replacement = "k3-" + new string('c', 26);
            var now = DateTime.UtcNow;
            var scratch = Directory.CreateDirectory(Path.Combine(Path.GetTempPath(), "s5-" + Guid.NewGuid().ToString("N")));
            var priorDir = AgentState.StorageDirectoryOverrideForTests;
            var priorLog = Log.SinkForTests;
            var logs = new List<string>();
            try
            {
                AgentState.StorageDirectoryOverrideForTests = scratch.FullName;
                Log.SinkForTests = (level,line) => { lock (logs) logs.Add(line); };
                foreach (var credential in new[] { key, token })
                {
                    var worker = new Worker();
                    var config = new Config { PortalUrl = "https://localhost", EnrollKey = credential };
                    var state = new AgentState { LastGoodEnrollKey = credential };
                    typeof(Worker).GetField("_cfg", flags).SetValue(worker, config);
                    typeof(Worker).GetField("_state", flags).SetValue(worker, state);
                    typeof(Worker).GetField("_api", flags).SetValue(worker, new ApiClient(config.PortalUrl));
                    int calls = 0;
                    var current = credential;
                    var hooks = new WorkerRuntimeTestHooks {
                        UtcNow = () => now, ReadEnrollmentConfig = () => new Config { PortalUrl = config.PortalUrl, EnrollKey = current },
                        PortalPost = (path,body,auth) => {
                            calls++;
                            var data = (Dictionary<string,object>)body;
                            var isKey = current == key;
                            var field = isKey ? "enrollment_key" : "enroll_token";
                            check(path == (isKey ? "/api/enroll.php" : "/api/enroll_exchange.php") && auth == (calls == 3)
                                && data.Count == 7 && (int)data["enroll_stop"] == 1 && (string)data[field] == current
                                && data.ContainsKey("enroll_token") != data.ContainsKey("enrollment_key"), "credential form selects one endpoint and field, preserves rotation");
                            if (calls == 1) throw new ApiException(410,"refused",259200);
                            return new Dictionary<string,object> { ["ok"] = true, ["token"] = "renewed" };
                        }
                    };
                    worker.SetRuntimeTestHooksForTests(hooks);
                    bool Enroll() => (bool)typeof(Worker).GetMethod("Enroll",flags).Invoke(worker,null);
                    check(!Enroll() && !Enroll() && calls == 1 && state.LastGoodEnrollKey == "" && !state.IsEnrolled
                        && EnrollmentRetry.Remaining(AgentState.Load(), credential,now).TotalDays >= 2.7, "410 from either endpoint stops the same credential");
                    var stoppedUid = state.AgentUid;
                    current = InstallIntake.Decide(null, "Milepost-Office-" + replacement + " (1).msi").Token;
                    check(Enroll() && calls == 2 && state.AgentUid == stoppedUid && state.AuthToken == "renewed" && state.LastGoodEnrollKey == replacement
                        && string.IsNullOrEmpty(state.EnrollStopFingerprint), "row 18 new file-name instruction clears the stop and enrolls");
                    current = credential;
                    check(Enroll() && calls == 3 && state.LastGoodEnrollKey == current && state.AgentUid == stoppedUid,
                        "either credential form uses the current device bearer for rotation");
                }
                var empty = new Worker();
                var noKey = new Config { PortalUrl = "https://localhost", EnrollKey = EnrollKeyGuard.Placeholder };
                typeof(Worker).GetField("_cfg",flags).SetValue(empty,noKey);
                typeof(Worker).GetField("_state",flags).SetValue(empty,new AgentState());
                var elapsed = TimeSpan.Zero;
                int emptyCalls = 0;
                empty.SetRuntimeTestHooksForTests(new WorkerRuntimeTestHooks { EnrollmentElapsed = () => elapsed,
                    PortalPost = (p,b,a) => { emptyCalls++; throw new InvalidOperationException(); } });
                for (int i = 0; i < 3; i++) {
                    typeof(Worker).GetMethod("Enroll",flags).Invoke(empty,null);
                    elapsed += TimeSpan.FromHours(1);
                }
                check(emptyCalls == 0 && logs.Count(l => l == "This installer has no enrollment token. Download it again from the portal, or run msiexec with ENROLLTOKEN=...") == 1,
                    "row 18 empty install waits and logs the recovery instruction once per start");
                TestReports(check, token);
                TestWorkerReports(check, token);
                TestSeparateConnection(check, token);
                check(!logs.Any(l => l.Contains(token) || l.Contains(replacement)), "row 17 diagnostic lines exclude enrollment tokens");
            }
            finally
            {
                Log.SinkForTests = priorLog;
                AgentState.StorageDirectoryOverrideForTests = priorDir;
                scratch.Delete(true);
            }
        }

        private static void TestReports(Action<bool,string> check, string token)
        {
            int bits = 0;
            var stages = new List<string>();
            var uid = Guid.NewGuid().ToString();
            using (var entered = new ManualResetEventSlim())
            using (var release = new ManualResetEventSlim())
            {
                bool Claim(string current, int bit, int required)
                {
                    if (current != token || (bits & bit) != 0 || (bits & required) != required) return false;
                    bits |= bit;
                    return true;
                }
                void RefuseReport(string current, Dictionary<string,object> body)
                {
                    if (current != token || (string)body["agent_uid"] != uid || body.Values.Contains(token)) return;
                    stages.Add((string)body["stage"] + ":" + body["status"] + ":" + (body.ContainsKey("detail") ? body["detail"] : "-"));
                    entered.Set();
                    release.Wait(TimeSpan.FromSeconds(4));
                    throw new IOException("fixture refusal");
                }
                var funnel = new InstallFunnel("https://localhost", token, uid, Claim, RefuseReport);
                funnel.Exchange(false,0,9);
                funnel.Exchange(false,0,10);
                check(funnel.Pending.Wait(2000) && stages.Count == 0, "first and second unanswered exchanges produce no report");
                funnel.Start();
                check(entered.Wait(2000), "background funnel started");
                try
                {
                    funnel.Exchange(false,0,11);
                    funnel.Exchange(true,200,12);
                    funnel.RustDesk("completed",0,20);
                    funnel.Modules(true,1200,30);
                    funnel.Heartbeat();
                    funnel.Heartbeat();
                    check(!funnel.Pending.IsCompleted, "refused or slow report does not hold enrollment or heartbeat");
                }
                finally { release.Set(); }
                check(funnel.Pending.Wait(3000) && stages.SequenceEqual(new[] { "agent_start:completed:-",
                    "enroll_exchange:failed:unreachable", "rustdesk_install:completed:-", "module_fetch:completed:-", "complete:completed:-" }),
                    "all five stages sent once, unreachable reported only on third attempt");
                var resumed = new InstallFunnel("https://localhost", token, uid, Claim, RefuseReport);
                resumed.Start(); resumed.Exchange(true,200,1); resumed.Heartbeat(); resumed.Modules(false,0,1); resumed.RustDesk("failed",1,1);
                check(resumed.Pending.Wait(3000) && stages.Count == 5, "failed funnel reports are not retried after service restart");
            }
        }

        private static void TestWorkerReports(Action<bool,string> check, string token)
        {
            var flags = BindingFlags.Instance | BindingFlags.NonPublic;
            var worker = new Worker();
            var config = new Config { PortalUrl = "https://localhost", EnrollKey = token };
            var state = new AgentState();
            typeof(Worker).GetField("_cfg",flags).SetValue(worker,config);
            typeof(Worker).GetField("_state",flags).SetValue(worker,state);
            typeof(Worker).GetField("_api",flags).SetValue(worker,new ApiClient(config.PortalUrl));
            var reports = new List<string>();
            int mask = 0, exchanges = 0, beats = 0;
            bool usedThreadPool = true;
            var update = new UpdateSessionTests.Fake();
            state.ActiveUpdateSession = new UpdateSession(update);
            using (var sending = new ManualResetEventSlim())
            using (var release = new ManualResetEventSlim())
            {
                worker.SetRuntimeTestHooksForTests(new WorkerRuntimeTestHooks {
                    ReadEnrollmentConfig = () => config,
                    InstallStageClaim = (credential,bit,required) => {
                        if (credential != token || (mask & bit) != 0 || (mask & required) != required) return false;
                        mask |= bit;
                        return true;
                    },
                    InstallStagePost = (credential,body) => {
                        usedThreadPool = Thread.CurrentThread.IsThreadPoolThread;
                        reports.Add((string)body["stage"]);
                        sending.Set();
                        release.Wait(TimeSpan.FromSeconds(8));
                        throw new IOException("fixture stage refused");
                    },
                    PortalPost = (path,body,auth) => {
                        if (path == "/api/enroll_exchange.php" && !auth) {
                            exchanges++;
                            return new Dictionary<string,object> { ["ok"] = true, ["token"] = "device-bearer",
                                ["update"] = ModuleTests.CoreDirective(ModulePins.Current) };
                        }
                        if (path == "/api/heartbeat.php" && auth && state.AuthToken == "device-bearer") {
                            beats++;
                            return new Dictionary<string,object> { ["ok"] = true };
                        }
                        throw new InvalidOperationException("unexpected fixture request");
                    }
                });
                typeof(Worker).GetMethod("BindInstallFunnel",flags).Invoke(worker,null);
                var funnel = (InstallFunnel)typeof(Worker).GetField("_installFunnel",flags).GetValue(worker);
                check(sending.Wait(2000), "worker starts its stage reporter off the enrollment thread");
                try
                {
                    var contact = System.Threading.Tasks.Task.Run(() => {
                        var enrolled = (bool)typeof(Worker).GetMethod("Enroll",flags).Invoke(worker,null);
                        typeof(Worker).GetMethod("PushHeartbeatQuiet",flags).Invoke(worker,null);
                        var offer = typeof(Worker).GetField("_pendingUpdate",flags).GetValue(worker);
                        typeof(Worker).GetMethod("PublishUpdate",flags).Invoke(worker,new[] { offer });
                        return enrolled;
                    });
                    check(contact.Wait(5000) && contact.Result && exchanges == 1 && beats == 1 && !funnel.Pending.IsCompleted
                        && state.LastGoodEnrollKey == token, "worker enrolls and posts its authenticated heartbeat during a blocked report");
                    check(update.Started.Wait(1500) && !funnel.Pending.IsCompleted, "worker checks the actual update offer while a stage POST is blocked");
                    check(!usedThreadPool, "a blocked install stage does not occupy a thread-pool worker");
                }
                finally { release.Set(); update.Release.Set(); state.ActiveUpdateSession.Stop(); }
                check(funnel.Pending.Wait(2000) && reports.SequenceEqual(new[] { "agent_start", "enroll_exchange", "complete" })
                    && state.AuthToken == "device-bearer", "refused stage posts leave the worker enrolled and do not retry");
            }
        }

        private static void TestSeparateConnection(Action<bool,string> check, string token)
        {
            var listener = new TcpListener(IPAddress.Loopback, 0);
            listener.Start();
            var origin = "http://127.0.0.1:" + ((IPEndPoint)listener.LocalEndpoint).Port;
            var point = ServicePointManager.FindServicePoint(new Uri(origin));
            point.ConnectionLimit = 1; // One socket per connection group. Hold the real stage socket open.
            var api = new ApiClient(origin);
            var funnel = new InstallFunnel(origin, token, Guid.NewGuid().ToString(), (t,b,r) => true, api.PostInstallStage);
            try
            {
                var first = listener.AcceptTcpClientAsync();
                funnel.Start();
                if (!first.Wait(2500)) throw new TimeoutException("No stage connection");
                using (var stage = first.Result)
                {
                    var other = listener.AcceptTcpClientAsync();
                    var control = Task.Run(() => api.Get("/fixture/ordinary-api"));
                    if (!other.Wait(2500)) throw new TimeoutException("Stage occupied the ordinary API connection group");
                    using (var normal = other.Result)
                    using (var stream = normal.GetStream())
                    using (var reader = new StreamReader(stream, Encoding.ASCII, false, 1024, true))
                    {
                        stream.ReadTimeout = 2000;
                        var request = reader.ReadLine();
                        while (!string.IsNullOrEmpty(reader.ReadLine())) { }
                        var reply = Encoding.ASCII.GetBytes("HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}");
                        stream.Write(reply, 0, reply.Length);
                        check(request == "GET /fixture/ordinary-api HTTP/1.1" && control.Wait(1500) && !funnel.Pending.IsCompleted,
                            "ordinary API completes on a separate socket while the real stage HTTP request is stalled");
                    }
                }
            }
            finally { listener.Stop(); funnel.Pending.Wait(6000); }
        }
    }
}

using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Threading;
using System.Threading.Tasks;
using EightWest.Endpoint;

namespace EightWest.Agent.Tests
{
    internal static class UpdateSessionTests
    {
        internal sealed class Fake : IUpdateOperations
        {
            internal readonly ManualResetEventSlim Started = new ManualResetEventSlim(), Release = new ManualResetEventSlim();
            internal readonly List<string> Events = new List<string>();
            internal bool Gate, LiveHold, Fail, Locked, RefuseTask;
            internal Func<UpdateOffer, bool> Ready = o => true;
            internal int Downloads;
            public void Maintain(string current) { }
            internal Func<UpdateOffer, bool> MayPrepare = o => true;
            internal Action OnFailure;
            internal bool LocalEnabled = true;
            public bool Enabled() => LocalEnabled;
            public bool Allowed(UpdateOffer o) => MayPrepare(o);
            public bool ModulesReady(UpdateOffer o) => Ready(o);
            public string Prepare(UpdateOffer o, CancellationToken stop, Action<string> created)
            {
                Downloads++;
                created("attempt");
                Started.Set();
                Release.Wait(stop);
                if (Fail) throw new IOException();
                return "attempt/media";
            }
            public bool Enter() { Events.Add("gate"); return Gate; }
            public void Leave() { Events.Add("leave"); }
            public void Verify(UpdateOffer o, string m, Action run)
            {
                Locked = true; Events.Add("verify");
                try { OnVerify?.Invoke(); run(); } finally { Locked = false; }
            }
            internal Action OnVerify, BeforeLaunchCheck;
            public bool RestartsHeld()
            {
                if (Locked) BeforeLaunchCheck?.Invoke();
                return LiveHold;
            }
            public void Record(UpdateOffer o, string d) { Events.Add(Locked ? "record" : "unlocked"); }
            public bool RunTask(string m) { Events.Add(Locked ? "run" : "unlocked"); return !RefuseTask; }
            public void CleanUnstarted(string path) { Events.Add(Locked ? "delete while held" : "remove unstarted " + path); }
            public void Failed() { Events.Add("failed"); OnFailure?.Invoke(); }
            public void Delete(string d) { Events.Add("delete " + d); }
        }

        internal static void Run(Action<bool,string> check)
        {
            var cfg = new Config { PortalUrl = "https://localhost" };
            var directive = ModuleTests.CoreDirective(ModulePins.Current);
            var offer = Updater.Offer(directive, cfg);
            var clock = DateTime.UtcNow;
            var refused = new Fake { Gate = true, RefuseTask = true };
            var refusedSession = new UpdateSession(refused);
            try
            {
                refused.Release.Set();
                refusedSession.Answer(offer, false);
                check(SpinWait.SpinUntil(() => refusedSession.Quiet, 5000) && refused.Events.SequenceEqual(new[] {
                    "gate", "verify", "record", "run", "leave", "failed", "remove unstarted attempt" }), "H2 task refusal releases media, backs off and cleans the attempt");
            }
            finally { refusedSession.Stop(); }
            foreach (var scenario in new[] { "repeat during verify", "withdraw at launch check", "new signer list during verify" })
            {
                var fake = new Fake { Gate = true };
                fake.MayPrepare = o => !fake.Events.Contains("record");
                var session = new UpdateSession(fake);
                try
                {
                    if (scenario == "repeat during verify")
                        fake.OnVerify = () => session.Answer(Updater.Offer(ModuleTests.CoreDirective(ModulePins.Current), cfg), false);
                    else if (scenario == "withdraw at launch check")
                        fake.BeforeLaunchCheck = () => session.Answer(null, false);
                    else
                    {
                        var changed = ModuleTests.CoreDirective(ModulePins.Current);
                        ((Dictionary<string,object>)changed["authenticode"])["allowed_thumbprints"] = new[] { new string('B', 40) };
                        fake.OnVerify = () =>
                        {
                            if (fake.Events.Count(x => x == "verify") > 1) throw new InvalidDataException();
                            session.Answer(Updater.Offer(changed, cfg), false);
                        };
                    }
                    fake.Release.Set();
                    session.Answer(offer, false);
                    bool quiet = SpinWait.SpinUntil(() => session.Quiet, 1500);
                    session.Stop();
                    if (scenario == "new signer list during verify")
                        check(quiet && fake.Events.Count(x => x == "verify") == 1 && !fake.Events.Contains("record")
                            && !fake.Events.Contains("run") && fake.Events.Contains("failed") && fake.Events.Contains("delete attempt"), "H2 " + scenario);
                    else check(scenario == "repeat during verify"
                        ? quiet && fake.Events.Contains("run") && fake.Downloads == 1
                        : !fake.Events.Contains("record") && !fake.Events.Contains("run") && fake.Events.Contains("delete attempt"), "H2 " + scenario);
                }
                finally { session.Stop(); }
            }
            foreach (var scenario in new[] { "launch", "withdraw preparing", "withdraw ready", "expired", "failure", "stop", "disabled", "local switch changed", "legacy" })
            {
                var state = new AgentState();
                var real = new Updater.Operations(cfg, state);
                var fake = new Fake { MayPrepare = real.Allowed };
                var session = new UpdateSession(fake, () => clock);
                void Idle() { if (!SpinWait.SpinUntil(() => session.Quiet, 5000)) throw new TimeoutException("H2 " + scenario); }
                try
                {
                    var first = offer;
                    if (scenario == "legacy")
                    {
                        var legacy = new Dictionary<string,object>(directive);
                        legacy.Remove("package");
                        first = Updater.Offer(legacy, cfg);
                    }
                    var publish = Task.Run(() => session.Answer(first, false));
                    check(publish.Wait(1000), "H2 heartbeat returns independently of download");
                    if (scenario == "legacy")
                    {
                        Idle(); check(fake.Downloads == 0 && fake.Events.Count == 0 && state.VerifyFailCount == 0,
                            "H2 no package never downloads or penalizes a later package"); continue;
                    }
                    check(fake.Started.Wait(5000) && !fake.Events.Contains("gate"), "H2 no gate while downloading");
                    if (scenario == "withdraw preparing") session.Answer(null, false);
                    else if (scenario == "stop") session.Stop();
                    else
                    {
                        fake.Fail = scenario == "failure";
                        fake.Release.Set(); Idle();
                        if (scenario == "launch")
                        {
                            session.Answer(offer, false); Idle();
                            check(fake.Events.Count(s => s == "gate") >= 2 && !fake.Events.Contains("run"), "H2 busy gate keeps Ready");
                            fake.Gate = true; session.Answer(offer, true); Idle();
                            fake.LiveHold = true; session.Answer(offer, false); Idle();
                            check(!fake.Events.Contains("run"), "H2 held restarts never launch");
                            fake.LiveHold = false; session.Answer(offer, false); Idle();
                            check(fake.Events.SkipWhile(s => s != "verify").SequenceEqual(new[] { "verify", "record", "run", "leave" })
                                && fake.Downloads == 1, "H2 verifies, records and runs once with gate and file held");
                            continue;
                        }
                        if (scenario == "withdraw ready") session.Answer(null, false);
                        if (scenario == "disabled") session.Answer(Updater.Offer(directive, new Config { AutoUpdateEnabled = "0" }), false);
                        if (scenario == "local switch changed") { fake.LocalEnabled = false; session.Answer(offer, false); }
                        if (scenario == "expired") { clock = clock.AddDays(1); session.Answer(offer, false); }
                    }
                    Idle();
                    check(fake.Events.Contains("delete attempt") && fake.Events.Count(e => e == "failed") == (scenario == "stop" ? 0 : 1)
                        && !fake.Events.Contains("run") && fake.Downloads == 1, "H2 " + scenario + " cleans and records the expected failures");
                }
                finally { fake.Release.Set(); session.Stop(); }
            }
            var retry = new AgentState();
            var policy = new Updater.Operations(cfg, retry);
            var alternating = new Fake { Fail = true, MayPrepare = policy.Allowed, OnFailure = policy.Failed };
            var alternatingSession = new UpdateSession(alternating);
            try
            {
                alternating.Release.Set();
                var next = ModuleTests.CoreDirective(ModulePins.Current);
                var versions = (Dictionary<string,object>)((Dictionary<string,object>)next["package"])["versions"];
                var later = Version.Parse(offer.Target);
                var other = new Version(later.Major, later.Minor, 1).ToString();
                next["target_version"] = versions["agent"] = other;
                versions["msi"] = other + ".0";
                foreach (var item in new[] { directive, next, directive, next })
                {
                    alternatingSession.Answer(Updater.Offer(item, cfg), false);
                    if (!SpinWait.SpinUntil(() => alternatingSession.Quiet, 5000)) throw new TimeoutException("Alternating offers");
                }
                check(alternating.Downloads == 1 && AgentState.Load().VerifyFailCount == 1,
                    "H2 alternating A, B, A, B downloads only once during the persisted retry window");
            }
            finally { alternatingSession.Stop(); }

            var statePath = Path.Combine(AgentState.StorageDirectoryOverrideForTests, "state.json");
            File.WriteAllText(statePath, new System.Web.Script.Serialization.JavaScriptSerializer().Serialize(
                new { LastVerifyFailVersion = offer.Target, LastVerifyFailAtUtc = DateTime.UtcNow.ToString("o"), VerifyFailCount = 2 }));
            var migrated = AgentState.Load();
            check(migrated.VerifyFailCount == 2 && migrated.ShouldSkipUpdateForVerifyBackoff(TimeSpan.FromMinutes(5), TimeSpan.FromHours(6)),
                "H2 the last count and time from a version-keyed state file still apply");
            migrated.RecordVerifyFailure();
            check(AgentState.Load().VerifyFailCount == 3 && !File.ReadAllText(statePath).Contains("LastVerifyFailVersion"),
                "H2 the next failed preparation extends the saved wait without a target field");
            migrated.LastVerifyFailAtUtc = DateTime.UtcNow.AddDays(2).ToString("o");
            check(!migrated.ShouldSkipUpdateForVerifyBackoff(TimeSpan.FromMinutes(5), TimeSpan.FromHours(6)),
                "H2 a future failure timestamp cannot park every target after a clock correction");
        }
    }
}

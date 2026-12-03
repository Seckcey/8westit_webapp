using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Threading;
using System.Web.Script.Serialization;

namespace EightWest.Agent.Tests
{
    internal static class CredentialRefreshTests
    {
        private static readonly string Key = string.Concat(Enumerable.Repeat("ab", 32));
        private static readonly string Code = "k1z-" + new string('a', 26);
        private static readonly string Replacement = "k1z-" + new string('b', 26);
        private static readonly string OtherCustomer = "k2-" + new string('c', 26);
        private const string CodeFingerprint = "968255575df8e80b6ca05b476fc02ce3";

        internal static void Run(Action<bool,string> check)
        {
            var root = Directory.CreateDirectory(Path.Combine(Path.GetTempPath(), "mp-refresh-" + Guid.NewGuid().ToString("N")));
            var priorDir = AgentState.StorageDirectoryOverrideForTests;
            var priorLog = Log.SinkForTests;
            var priorDiagnostics = RuntimeDiagnostics.DiagnosticSinkForTests;
            var lines = new List<string>();
            void Capture(string line) { lock (lines) lines.Add(line); }
            try
            {
                Log.SinkForTests = (level, line) => Capture(line);
                RuntimeDiagnostics.DiagnosticSinkForTests = Capture;
                TestRules(check);
                TestSettlement(root, check);
                TestWriteFailures(root, check);
                TestFunnel(root, check);
                TestHeartbeats(root, check);
                var secrets = new[] { Key, Code, Replacement, OtherCustomer };
                check(!lines.Any(line => secrets.Concat(secrets.Select(EnrollCredential.Fingerprint))
                    .Concat(new[] { Rig.SignIn, Rig.NewSignIn }).Any(s => line.IndexOf(s, StringComparison.OrdinalIgnoreCase) >= 0)),
                    "S5b row 14 logs and diagnostic phases disclose no credential, offer, sign-in or fingerprint");
            }
            finally
            {
                Log.SinkForTests = priorLog;
                RuntimeDiagnostics.DiagnosticSinkForTests = priorDiagnostics;
                AgentState.StorageDirectoryOverrideForTests = priorDir;
                root.Delete(true);
            }
        }

        private static void TestRules(Action<bool,string> check)
        {
            check(EnrollCredential.Fingerprint(Key) == "2c9364bbe7942e52524e71e9c409a461"
                && EnrollCredential.Fingerprint(Code) == CodeFingerprint
                && EnrollCredential.Fingerprint(Key.ToUpperInvariant()) == EnrollCredential.Fingerprint(Key)
                && EnrollCredential.Fingerprint(Code.ToUpperInvariant()) == CodeFingerprint,
                "S5b row 14 fingerprint agrees with the portal in both credential forms and cases");
            var state = AgentState.NormalizeLoaded(new AgentState { PreviousEnrollKey = null, PendingEnrollFingerprint = null });
            check(state.PreviousEnrollKey == "" && state.PendingEnrollFingerprint == ""
                && !EnrollCredential.IsPending(state, Code) && EnrollCredential.PreviousFor(state, "") == "",
                "S5b row 12 older and null state has no pending credential");
            state.LastGoodEnrollKey = Key;
            state.PendingEnrollFingerprint = CodeFingerprint;
            state.PreviousEnrollKey = OtherCustomer.ToUpperInvariant();
            check(EnrollCredential.IsPending(state, Code.ToUpperInvariant())
                && !EnrollCredential.IsPending(state, EnrollKeyGuard.Placeholder) && !EnrollCredential.IsPending(state, Replacement)
                && EnrollCredential.PreviousFor(state, Code) == state.PreviousEnrollKey
                && EnrollCredential.PreviousFor(state, Replacement) == Replacement
                && EnrollCredential.PreviousFor(state, EnrollKeyGuard.Placeholder) == Key,
                "S5b row 11 only a matching real slot preserves the original previous credential");
            foreach (var invalid in new[] { null, "", " " + Replacement, Replacement.ToUpperInvariant(), Code, OtherCustomer, Key })
                check(!EnrollCredential.OfferUsable(invalid, Code.ToUpperInvariant()), "S5b row 14 rejects an unusable offer");
            check(EnrollCredential.OfferUsable(Replacement, Code.ToUpperInvariant())
                && !EnrollCredential.OfferUsable(Replacement, Key) && !EnrollCredential.OfferUsable(Replacement, null),
                "S5b row 14 only a different canonical code for the slot's link is usable");
            foreach (var status in new[] { 0, 201, 301, 400, 401, 403, 404, 410, 429, 500, 503 })
                foreach (var returned in new[] { true, false })
                    check(EnrollCredential.Classify(status, returned) == (status == 400 || status == 403 || status == 410
                        ? EnrollCredential.Outcome.Refused : EnrollCredential.Outcome.Transient), "S5b row 11 classifies HTTP " + status);
            check(EnrollCredential.Classify(200, true) == EnrollCredential.Outcome.Accepted
                && EnrollCredential.Classify(200, false) == EnrollCredential.Outcome.Refused, "S5b row 11 acceptance requires a returned token");
        }

        private sealed class FakeKey : IInstallIntakeKey
        {
            internal readonly Dictionary<string,object> Values = new Dictionary<string,object>
                { ["EnrollToken"] = "", ["InstallSource"] = "", ["InstallReported"] = 63 };
            internal readonly List<string> Writes = new List<string>();
            internal string FailAt;
            internal Action<string,object> BeforeWrite;
            internal string Slot => (string)Values["EnrollKey"];
            internal int Mask => (int)Values["InstallReported"];

            private void Fault(string point)
            {
                if (FailAt != point) return;
                FailAt = null;
                throw new IOException("fixture " + Replacement);
            }
            public string Read(string name) { Fault("read " + name); return (string)Values[name]; }
            public void Write(string name, object value)
            {
                Fault("before " + name);
                BeforeWrite?.Invoke(name, value);
                Values[name] = value;
                Writes.Add(name);
                Fault("after " + name);
            }
            internal bool Claim(string token, int bit, int required)
            {
                lock (InstallFunnel.RegistryGate)
                {
                    var mask = InstallFunnel.ClaimMask(Slot, Mask, token, bit, required);
                    if (!mask.HasValue) return false;
                    Values["InstallReported"] = mask.Value;
                    return true;
                }
            }
            public void Dispose() { }
        }

        private sealed class Rig
        {
            internal const string SignIn = "synthetic-existing-bearer", NewSignIn = "synthetic-renewed-bearer";
            private const BindingFlags Flags = BindingFlags.Instance | BindingFlags.NonPublic;
            private const string Origin = "https://localhost";
            private static readonly DateTime Epoch = new DateTime(2031, 2, 3, 4, 5, 6, DateTimeKind.Utc);
            internal readonly FakeKey KeyStore = new FakeKey();
            internal readonly List<string> Stages = new List<string>();
            internal readonly string DirectoryName;
            internal AgentState State;
            internal Worker Worker;
            internal WorkerRuntimeTestHooks Hooks;
            internal TimeSpan Elapsed = TimeSpan.FromHours(1);
            internal DateTime Now => Epoch + Elapsed;
            internal int ExchangeStatus = 200, ExchangeCount;
            internal bool ReturnToken = true;
            internal bool AuthenticatedExchange;
            internal string SentCredential, RequestRefresh;
            internal bool RejectHeartbeat;
            internal Dictionary<string,object> HeartbeatAnswer = new Dictionary<string,object> { ["ok"] = true };

            internal Rig(DirectoryInfo root, string original, bool signedIn = true)
            {
                DirectoryName = root.CreateSubdirectory(Path.GetRandomFileName()).FullName;
                AgentState.StorageDirectoryOverrideForTests = DirectoryName;
                KeyStore.Values["EnrollKey"] = original;
                State = new AgentState { AgentUid = Guid.NewGuid().ToString(), AuthToken = signedIn ? SignIn : "",
                    LastGoodEnrollKey = original, TokenRotatedForVersion = "1.28.0" };
                State.Save();
                Restart();
            }
            private Config ReadConfig() => new Config { PortalUrl = Origin, EnrollKey = KeyStore.Slot };
            internal void Restart()
            {
                Drain();
                State = AgentState.Load();
                Worker = new Worker();
                typeof(Worker).GetField("_state", Flags).SetValue(Worker, State);
                typeof(Worker).GetField("_cfg", Flags).SetValue(Worker, ReadConfig());
                typeof(Worker).GetField("_api", Flags).SetValue(Worker, new ApiClient(Origin, State.AuthToken));
                Hooks = new WorkerRuntimeTestHooks { UtcNow = () => Now, EnrollmentElapsed = () => Elapsed,
                    OpenAgentKey = () => KeyStore, ReadEnrollmentConfig = ReadConfig, PortalPost = Post,
                    InstallStageClaim = KeyStore.Claim, InstallStagePost = (t,b) => Stages.Add((string)b["stage"] + "/" + b["status"]),
                    StartRealtime = () => { }, QueueSecurityPreflight = () => { } };
                Worker.SetRuntimeTestHooksForTests(Hooks);
            }
            internal void Drain()
            {
                var funnel = Worker == null ? null : (InstallFunnel)typeof(Worker).GetField("_installFunnel", Flags).GetValue(Worker);
                if (funnel != null && !funnel.Pending.Wait(3000)) throw new TimeoutException("Fixture stage did not finish");
            }
            internal bool Start(bool alreadyChecked = false) => Worker.CheckInstallCredential(alreadyChecked);
            internal void NameInstaller(string credential) =>
                KeyStore.Values["InstallSource"] = @"C:\Downloads\Milepost-Customer-" + credential + ".msi";
            internal bool Enroll() => (bool)Call("Enroll");
            internal void Beat() => Call("Heartbeat");
            internal void Cycle() => Call("RunCoreHeartbeatPhase");
            internal object Call(string method) => typeof(Worker).GetMethod(method, Flags).Invoke(Worker, null);
            internal void Offer(string value)
            {
                HeartbeatAnswer["enroll_refresh"] = new Dictionary<string,object> { ["token"] = value };
            }
            private Dictionary<string,object> Post(string path, object body, bool auth)
            {
                var data = (Dictionary<string,object>)body;
                if (path == "/api/heartbeat.php")
                {
                    RequestRefresh = data.TryGetValue("enroll_refresh", out var fp) ? (string)fp : null;
                    if (RejectHeartbeat) throw new ApiException(401, OtherCustomer);
                    return HeartbeatAnswer;
                }
                if (path != "/api/enroll_exchange.php" && path != "/api/enroll.php") throw new InvalidOperationException("Unknown fixture route");
                ExchangeCount++;
                AuthenticatedExchange = auth;
                SentCredential = data.TryGetValue("enroll_token", out var code) ? (string)code : (string)data["enrollment_key"];
                if (ExchangeStatus == 0) throw new IOException(Replacement);
                if (ExchangeStatus != 200) throw new ApiException(ExchangeStatus, Replacement);
                var answer = new Dictionary<string,object> { ["ok"] = true };
                if (ReturnToken) answer["token"] = NewSignIn;
                return answer;
            }
        }

        private static bool Cleared(AgentState state) => state.PreviousEnrollKey == "" && state.PendingEnrollFingerprint == "";

        private static void TestSettlement(DirectoryInfo root, Action<bool,string> check)
        {
            var first = new Rig(root, EnrollKeyGuard.Placeholder, signedIn: false);
            first.State.LastGoodEnrollKey = first.State.AgentUid = "";
            first.State.Save(); first.NameInstaller(Code); first.Start();
            check(Cleared(first.State) && first.State.TokenRotationNextAttemptUtc == "" && first.KeyStore.Mask == 0
                && first.Enroll() && !first.AuthenticatedExchange && first.SentCredential == Code,
                "S5b row 11 first install has no pending record and enrolls immediately");
            first.Drain();
            foreach (var status in new[] { 403, 410, 400, 200 })
            foreach (var signedIn in new[] { true, false })
            foreach (var original in new[] { Key, Code })
            {
                var r = new Rig(root, original, signedIn) { ExchangeStatus = status, ReturnToken = false };
                r.NameInstaller(OtherCustomer);
                r.Start();
                check(r.State.PreviousEnrollKey == original && r.State.LastGoodEnrollKey == original
                    && EnrollCredential.IsPending(r.State, r.KeyStore.Slot), "S5b row 11 named installer remains pending before enrollment");
                check(!r.Enroll() && r.ExchangeCount == 1 && r.AuthenticatedExchange == signedIn && r.SentCredential == OtherCustomer
                    && r.KeyStore.Slot == original && r.KeyStore.Mask == 63 && Cleared(AgentState.Load())
                    && r.State.LastGoodEnrollKey == original && r.State.EnrollStopUntilUtc == ""
                    && r.State.AuthToken == (signedIn ? Rig.SignIn : ""), "S5b row 11 refused installer restores the working credential, HTTP " + status);
                // A computer with only a uid needs its own credential immediately, including after 410.
                if (!signedIn) {
                    r.ExchangeStatus = 200; r.ReturnToken = true;
                    check(r.Enroll() && r.SentCredential == original && !r.AuthenticatedExchange, "S5b row 11 restored sign-in retries without back-off");
                }
                r.Drain();
            }
            var twice = new Rig(root, Key);
            twice.KeyStore.Values["EnrollKey"] = EnrollKeyGuard.Placeholder;
            twice.NameInstaller(Code);
            twice.Start();
            twice.NameInstaller(OtherCustomer);
            twice.Start();
            twice.ExchangeStatus = 403;
            check(!twice.Enroll() && twice.KeyStore.Slot == Key && twice.State.LastGoodEnrollKey == Key
                && Cleared(AgentState.Load()), "S5b row 11 placeholder and second instruction retain the original last-good key");

            var accepted = new Rig(root, Key);
            accepted.NameInstaller(Code);
            accepted.Start();
            check(accepted.Enroll() && accepted.KeyStore.Slot == Code, "S5b row 11 accepted installer keeps its new slot");
            var disk = AgentState.Load();
            var backup = new JavaScriptSerializer().Deserialize<AgentState>(File.ReadAllText(Path.Combine(accepted.DirectoryName, "state.json.bak")));
            check(disk.AuthToken == Rig.NewSignIn && disk.LastGoodEnrollKey == Code && Cleared(disk)
                && backup.AuthToken == Rig.SignIn && backup.PendingEnrollFingerprint == CodeFingerprint && backup.LastGoodEnrollKey == Key,
                "S5b row 11 one state write accepts the new sign-in and clears the pending credential");
            accepted.Drain();

            foreach (var status in new[] { 429, 500, 404, 401, 0 })
            {
                var r = new Rig(root, Key) { ExchangeStatus = status };
                r.NameInstaller(Code); r.Start();
                r.Elapsed += Worker.FirstRotationSpread;
                r.Cycle();
                var next = Worker.NextRotationAttempt(r.State.TokenRotationNextAttemptUtc, r.Now);
                r.Cycle();
                check(r.ExchangeCount == 1 && r.State.PreviousEnrollKey == Key && r.State.AuthToken == Rig.SignIn
                    && r.KeyStore.Slot == Code && EnrollCredential.IsPending(AgentState.Load(), Code)
                    && next >= r.Now.AddMinutes(54) && next <= r.Now.AddMinutes(66),
                    "S5b row 11 pending transient follows the existing rotation schedule, HTTP " + status);
                r.Elapsed += next - r.Now + TimeSpan.FromSeconds(1); r.Cycle();
                check(r.ExchangeCount == 2, "S5b row 11 pending transient retries at the scheduled time");
                r.Drain();
            }
            var corrupt = new Rig(root, Code);
            corrupt.State.PendingEnrollFingerprint = CodeFingerprint;
            corrupt.State.PreviousEnrollKey = EnrollKeyGuard.Placeholder;
            corrupt.State.Save();
            corrupt.ExchangeStatus = 410;
            check(!corrupt.Enroll() && Cleared(AgentState.Load()) && corrupt.KeyStore.Slot == Code
                && EnrollmentRetry.Remaining(corrupt.State, Code, corrupt.Now) > TimeSpan.Zero,
                "S5b row 11 unusable previous credential preserves S5 stop handling");
            corrupt.Drain();

            var installerQuiet = new Rig(root, Code) { ExchangeStatus = 403 };
            installerQuiet.NameInstaller(OtherCustomer); installerQuiet.Start(); installerQuiet.Enroll();
            installerQuiet.Offer(Replacement); installerQuiet.Beat();
            check(installerQuiet.RequestRefresh == null && installerQuiet.KeyStore.Slot == Code,
                "S5b row 14 an installer refusal also silences the next heartbeat");
            installerQuiet.Restart(); installerQuiet.HeartbeatAnswer.Remove("enroll_refresh"); installerQuiet.Beat();
            check(installerQuiet.RequestRefresh == CodeFingerprint, "S5b row 14 a service restart ends the in-memory quiet time");
        }

        private static void TestWriteFailures(DirectoryInfo root, Action<bool,string> check)
        {
            var direct = new Rig(root, Code);
            var refusal = new IOException(Replacement);
            direct.KeyStore.BeforeWrite = (name,value) => { if (name == "EnrollKey") throw refusal; };
            Exception observed = null;
            try { EnrollCredential.Begin(direct.State, direct.KeyStore, Replacement, true, direct.Now, 0.5); }
            catch (IOException ex) { observed = ex; }
            check(ReferenceEquals(observed, refusal) && direct.KeyStore.Slot == Code && Cleared(AgentState.Load()),
                "S5b row 12 Begin forgets a failed offer and rethrows the registry exception");

            var deferred = new Rig(root, Key);
            deferred.NameInstaller(Code);
            deferred.KeyStore.Values["EnrollToken"] = Code;
            deferred.State.EnrollStopUntilUtc = deferred.Now.AddDays(1).ToString("o");
            deferred.State.EnrollStopFingerprint = EnrollmentRetry.Fingerprint(Key);
            deferred.State.TokenRotationRefusals = 3;
            deferred.State.TokenRotationNextAttemptUtc = deferred.Now.AddHours(2).ToString("o");
            deferred.State.Save();
            var before = AgentState.Load();
            AgentState.StorageDirectoryOverrideForTests = Path.Combine(deferred.DirectoryName, "state.json");
            bool checkedIntake;
            try { checkedIntake = deferred.Start(); }
            finally { AgentState.StorageDirectoryOverrideForTests = deferred.DirectoryName; }
            check(!checkedIntake && deferred.KeyStore.Writes.Count == 0 && (string)deferred.KeyStore.Values["EnrollToken"] == Code
                && EnrollToken.FromFileName((string)deferred.KeyStore.Values["InstallSource"]) == Code
                && Cleared(deferred.State) && deferred.State.EnrollStopUntilUtc == before.EnrollStopUntilUtc
                && deferred.State.EnrollStopFingerprint == before.EnrollStopFingerprint && deferred.State.TokenRotationRefusals == 3
                && deferred.State.TokenRotationNextAttemptUtc == before.TokenRotationNextAttemptUtc,
                "S5b row 12 failed state save defers both intake values and restores all in-memory fields");
            deferred.Restart();
            check(deferred.Start(checkedIntake) && EnrollCredential.IsPending(deferred.State, deferred.KeyStore.Slot)
                && deferred.State.PreviousEnrollKey == Key, "S5b row 12 deferred intake retries on the next start pass");
            var offerSave = new Rig(root, Code);
            offerSave.Offer(Replacement);
            AgentState.StorageDirectoryOverrideForTests = Path.Combine(offerSave.DirectoryName, "state.json");
            try { offerSave.Beat(); }
            finally { AgentState.StorageDirectoryOverrideForTests = offerSave.DirectoryName; }
            check(offerSave.KeyStore.Writes.Count == 0 && offerSave.KeyStore.Slot == Code && Cleared(offerSave.State)
                && Cleared(AgentState.Load()), "S5b row 12 a failed offer save changes neither the slot nor the mask");
            foreach (var kind in new[] { "installer", "offer", "restore" })
            foreach (var name in (kind == "installer" ? new[] { "EnrollKey", "InstallReported", "InstallSource", "EnrollToken" }
                                                       : new[] { "InstallReported", "EnrollKey" }))
            foreach (var side in new[] { "before", "after" })
            {
                var r = new Rig(root, Code);
                if (kind != "offer") {
                    r.NameInstaller(Replacement);
                    r.KeyStore.Values["EnrollToken"] = Replacement;
                }
                if (kind == "restore") { r.Start(); r.ExchangeStatus = 410; }
                r.KeyStore.FailAt = side + " " + name;
                if (kind == "installer") r.Start();
                else if (kind == "offer") { r.Offer(Replacement); r.Beat(); }
                else {
                    r.Enroll();
                    check(r.State.EnrollStopUntilUtc == "", "S5b row 12 a failed restore does not stop the refused credential");
                }
                r.KeyStore.FailAt = null;
                r.Restart(); r.Start();
                var state = AgentState.Load();
                check(state.LastGoodEnrollKey == Code && ((r.KeyStore.Slot == Code && Cleared(state))
                    || (r.KeyStore.Slot == Replacement && state.PreviousEnrollKey == Code && EnrollCredential.IsPending(state, Replacement))),
                    "S5b row 12 restart retains the original at " + kind + " " + side + " " + name);
            }
            foreach (var atStart in new[] { true, false })
            {
                var r = new Rig(root, Code);
                r.State.PendingEnrollFingerprint = EnrollCredential.Fingerprint(Replacement);
                r.State.PreviousEnrollKey = Key; r.State.Save();
                if (atStart) r.Start(); else { r.ExchangeStatus = 500; r.Enroll(); }
                check(Cleared(AgentState.Load()) && r.KeyStore.Slot == Code && r.State.LastGoodEnrollKey == Code,
                    "S5b row 12 drops a stale record " + (atStart ? "at startup" : "at the top of enrollment"));
                r.Drain();
            }
            var restored = new Rig(root, Code) { ExchangeStatus = 403 };
            restored.NameInstaller(Replacement); restored.Start();
            restored.KeyStore.BeforeWrite = (name,value) => {
                if (name == "EnrollKey") AgentState.StorageDirectoryOverrideForTests = Path.Combine(restored.DirectoryName, "state.json");
            };
            try { restored.Enroll(); }
            finally { AgentState.StorageDirectoryOverrideForTests = restored.DirectoryName; }
            check(restored.KeyStore.Slot == Code && EnrollCredential.IsPending(AgentState.Load(), Replacement),
                "S5b row 12 failed state save after restore leaves the original slot and the durable journal");
            restored.KeyStore.BeforeWrite = null;
            restored.Restart(); restored.Start();
            check(Cleared(AgentState.Load()) && restored.State.LastGoodEnrollKey == Code,
                "S5b row 12 a new start heals a failed save after restore");

            // Preserve the exact persisted bytes and slot at the boundary, before any catch
            // handler can undo the write. Restart a fresh Worker from that interrupted state.
            var second = new Rig(root, Key);
            second.NameInstaller(Code); second.Start(); second.NameInstaller(OtherCustomer);
            byte[] prepared = null;
            second.KeyStore.BeforeWrite = (name,value) => {
                if (name == "EnrollKey") {
                    prepared = File.ReadAllBytes(Path.Combine(second.DirectoryName, "state.json"));
                    throw new IOException(OtherCustomer);
                }
            };
            second.Start();
            second.KeyStore.BeforeWrite = null;
            File.WriteAllBytes(Path.Combine(second.DirectoryName, "state.json"), prepared);
            second.Restart(); second.Start();
            check(second.KeyStore.Slot == OtherCustomer && EnrollCredential.IsPending(second.State, OtherCustomer)
                && second.State.PreviousEnrollKey == Key, "S5b row 12 a second prepared instruction survives interruption before its slot write");
            second.KeyStore.FailAt = "read EnrollKey";
            second.Start(alreadyChecked: true);
            check(second.State.PreviousEnrollKey == Key && EnrollCredential.IsPending(AgentState.Load(), OtherCustomer),
                "S5b row 12 an unreadable slot does not discard its pending record");

            var overwritten = new Rig(root, Key);
            overwritten.NameInstaller(Code); overwritten.Start();
            overwritten.KeyStore.Values["EnrollKey"] = EnrollKeyGuard.Placeholder;
            overwritten.Restart(); overwritten.Start();
            check(overwritten.KeyStore.Slot == Key && Cleared(AgentState.Load()) && overwritten.State.LastGoodEnrollKey == Key,
                "S5b row 12 a stale pending slot overwritten by the placeholder restores the original");
        }

        private static void TestFunnel(DirectoryInfo root, Action<bool,string> check)
        {
            var r = new Rig(root, Key) { ExchangeStatus = 403 };
            r.NameInstaller(Code); r.Start();
            bool reportedBeforeRestore = false;
            r.KeyStore.BeforeWrite = (name,value) => {
                if (name == "EnrollKey" && Equals(value, Key)) reportedBeforeRestore = r.Stages.Contains("enroll_exchange/failed");
            };
            r.Enroll();
            check(reportedBeforeRestore && r.KeyStore.Mask == 63 && !r.KeyStore.Claim(Code, 2, 0),
                "S5b row 13 queued refusal is sent before restore and a late claim is refused");

            var stuck = new Rig(root, Key) { ExchangeStatus = 403 };
            stuck.NameInstaller(Code); stuck.Start();
            using (var entered = new ManualResetEventSlim())
            using (var release = new ManualResetEventSlim())
            {
                stuck.Hooks.InstallStageClaim = (token,bit,required) => {
                    entered.Set(); release.Wait(); return stuck.KeyStore.Claim(token,bit,required);
                };
                TimeSpan limit = TimeSpan.Zero;
                stuck.Hooks.WaitForEnrollment = interval => {
                    if (!entered.Wait(2000)) throw new TimeoutException("Fixture claim did not start");
                    limit = interval; return false;
                };
                try {
                    stuck.Enroll();
                    check(limit == TimeSpan.FromSeconds(10) && stuck.KeyStore.Slot == Key && Cleared(stuck.State),
                        "S5b row 13 stuck funnel restores at the injected ten-second deadline");
                } finally { release.Set(); stuck.Drain(); }
                check(stuck.Stages.Count == 0, "S5b row 13 queued claims that resume after restore send nothing");
            }
        }

        private static void TestHeartbeats(DirectoryInfo root, Action<bool,string> check)
        {
            foreach (var mode in new[] { "missing ok", "false ok", "string ok", "invalid", "wrong shape", "uppercase", "other link", "same", "over key",
                "pending", "signed out", "401", "quiet check-in", "slot changed", "file-only code" })
            {
                var r = new Rig(root, mode == "over key" ? Key : Code, mode != "signed out");
                if (mode == "pending") { r.NameInstaller(OtherCustomer); r.Start(); }
                r.Offer(mode == "invalid" ? "broken" : mode == "uppercase" ? Replacement.ToUpperInvariant()
                    : mode == "other link" ? OtherCustomer : mode == "same" ? Code : mode == "pending" ? OtherCustomer.Replace('c','d') : Replacement);
                if (mode == "missing ok") r.HeartbeatAnswer.Remove("ok");
                if (mode == "false ok") r.HeartbeatAnswer["ok"] = false;
                if (mode == "string ok") r.HeartbeatAnswer["ok"] = "true";
                if (mode == "wrong shape") r.HeartbeatAnswer["enroll_refresh"] = Replacement;
                if (mode == "file-only code") r.KeyStore.Values["EnrollKey"] = "";
                if (mode == "401") r.RejectHeartbeat = true;
                if (mode == "slot changed") {
                    var post = r.Hooks.PortalPost;
                    r.Hooks.PortalPost = (p,b,a) => { var response = post(p,b,a); r.KeyStore.Values["EnrollKey"] = Key; return response; };
                }
                var slot = r.KeyStore.Slot;
                var count = r.KeyStore.Writes.Count;
                bool unauthorized = false;
                try { if (mode == "quiet check-in") r.Call("PushHeartbeatQuiet"); else r.Beat(); }
                catch (TargetInvocationException ex) when (ex.InnerException is ApiException api && api.StatusCode == 401) { unauthorized = true; }
                check(r.KeyStore.Writes.Count == count && r.KeyStore.Slot == (mode == "slot changed" ? Key : slot)
                    && unauthorized == (mode == "401")
                    && (r.RequestRefresh == null) == new[] {"quiet check-in","over key","pending","signed out","file-only code"}.Contains(mode),
                    "S5b row 14 ignores the offer without a registry write for " + mode);
            }
            foreach (var accepted in new[] { true, false })
            {
                var r = new Rig(root, Code);
                r.KeyStore.Values["InstallReported"] = 1;
                r.State.EnrollStopUntilUtc = r.Now.AddDays(1).ToString("o");
                r.State.EnrollStopFingerprint = EnrollmentRetry.Fingerprint(Code);
                r.State.TokenRotationRefusals = 2; r.State.Save();
                r.Offer(Replacement);
                bool durableBeforeSlot = false;
                r.KeyStore.BeforeWrite = (name,value) => {
                    if (name == "EnrollKey" && Equals(value, Replacement)) {
                        var saved = AgentState.Load();
                        durableBeforeSlot = saved.PreviousEnrollKey == Code && EnrollCredential.IsPending(saved, Replacement)
                            && r.KeyStore.Mask == 63 && Monitor.IsEntered(InstallFunnel.RegistryGate);
                    }
                };
                r.Beat();
                var next = Worker.NextRotationAttempt(r.State.TokenRotationNextAttemptUtc, r.Now);
                check(r.RequestRefresh == CodeFingerprint && durableBeforeSlot && r.KeyStore.Writes.SequenceEqual(new[] {"InstallReported", "EnrollKey"})
                    && r.State.EnrollStopUntilUtc == "" && r.State.EnrollStopFingerprint == "" && r.State.TokenRotationRefusals == 0
                    && next >= r.Now && next <= r.Now + Worker.FirstRotationSpread,
                    "S5b row 14 offer during a stop keeps the first spread and mutes stages before the slot changes");
                r.HeartbeatAnswer.Remove("enroll_refresh");
                r.Elapsed += next - r.Now;
                r.ExchangeStatus = accepted ? 200 : 403;
                r.Cycle(); r.Drain();
                var expected = accepted ? Replacement : Code;
                check(r.ExchangeCount == 1 && r.AuthenticatedExchange && r.SentCredential == Replacement
                    && r.KeyStore.Slot == expected && r.State.LastGoodEnrollKey == expected && Cleared(AgentState.Load()),
                    "S5b row 14 scheduled authenticated exchange settles the offer");
                r.Beat(); r.Drain();
                check(r.RequestRefresh == (accepted ? EnrollCredential.Fingerprint(Replacement) : null),
                    "S5b row 14 the next heartbeat reflects the settled offer");
                if (!accepted) {
                    r.Offer(Replacement);
                    int writes = r.KeyStore.Writes.Count;
                    r.Elapsed += TimeSpan.FromHours(24) - TimeSpan.FromTicks(1); r.Beat();
                    check(r.RequestRefresh == null && r.KeyStore.Writes.Count == writes, "S5b row 14 an unsolicited offer cannot break the 24-hour quiet time");
                    r.Elapsed += TimeSpan.FromTicks(1); r.HeartbeatAnswer.Remove("enroll_refresh"); r.Beat();
                    check(r.RequestRefresh == CodeFingerprint, "S5b row 14 refused offer resumes at 24 monotonic hours");
                }
                r.Drain();
                check(r.Stages.Count == 0, "S5b row 15 an offered code posts no install stage, " + (accepted ? "accepted" : "refused"));
            }
        }
    }
}

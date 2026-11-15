using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text;
using System.Web.Script.Serialization;
using EightWest.Agent;

namespace EightWest.Agent.Tests
{
    internal static class TerminalGrantV2Tests
    {
        // PUBLIC SYNTHETIC reference vectors copied from portal/tests/terminal_grant_test.php,
        // sections A and I. These are fixtures, not credentials from any installed agent.
        private const string VKey = "4626965fce1740b91e2990556e375e666" + "a98f57ba824eed63dcbdc3216d68f42";
        private const string VLabel = "20f0a309b2086d4c";
        private const string VNonce = "AAECAwQFBgcICQoLDA0ODw";
        private const string VGrant = "v2.42.7.3.system.admin.AAECAwQFBgcICQoLDA0ODw.1767225600."
            + "2e45264d709d572a31b8ee73cbf4f590d955b862521a35e3921074421bbfe6e9";
        private const string VUser = "v2.42.7.3.user.tech.AAECAwQFBgcICQoLDA0ODw.1767225600."
            + "58c8d1cea434da0fead2063cf05b1e10a924d7b6826f14f7d2f644465dd0683c";
        private const string VProof = "0bec032c839517a274a1503fefeb1b01d6b290e113a3dab13a21ca5e5a206fc3";
        private const string V1 = "v1.42.7.3.AAECAwQFBgcICQoLDA0ODw.1767225600."
            + "d024f9bcb85a62a2827ca2fc697dbbbddb96d9763b668d31dbf9e0b24fb4bff7";
        private static readonly string VBearer = string.Concat(Enumerable.Repeat("0123456789abcdef", 4));
        private static readonly DateTime Now = new DateTime(2025, 12, 31, 23, 59, 0, DateTimeKind.Utc);

        // Independent reference implementation, matching PHP hash_hmac(..., hex2bin(term_key)).
        private static string ReferenceMac(string payload, string keyHex = VKey)
        {
            var bytes = Enumerable.Range(0, keyHex.Length / 2)
                .Select(i => Convert.ToByte(keyHex.Substring(i * 2, 2), 16)).ToArray();
            using (var hmac = new HMACSHA256(bytes))
                return BitConverter.ToString(hmac.ComputeHash(Encoding.ASCII.GetBytes(payload)))
                    .Replace("-", "").ToLowerInvariant();
        }

        private static string Mint(string payload, string keyHex = VKey) => payload + "." + ReferenceMac(payload, keyHex);

        public static void Run(Action<bool, string> check)
        {
            Console.WriteLine("== Terminal grant v2: portal vectors, downgrade, proof and heartbeat state ==");
            var credentials = new TerminalGrantCredentials(VKey, 42);
            Func<string, bool> valid = grant => TerminalManager.ValidateGrant(grant, VBearer, credentials, Now);
            var payload = VGrant.Substring(0, VGrant.LastIndexOf('.'));
            check(Mint(payload) == VGrant, "independent signer equals the portal's SYSTEM/admin grant vector");
            check(valid(VGrant), "portal v2 grant validates for its own agent");
            check(TerminalManager.TerminalKeyId(VKey) == VLabel, "key id equals PHP's domain-separated ASCII-hex label");
            check(TerminalManager.SystemAckProof(VKey, VNonce) == VProof
                && VProof == ReferenceMac("ack.v2." + VNonce + ".system.0."),
                "SYSTEM proof bytes equal the PHP reference, including the trailing empty-user field");
            check(!TerminalManager.ValidateGrant(VGrant, VBearer,
                new TerminalGrantCredentials(VKey, 43), Now), "a grant for another numeric agent is refused");
            check(!TerminalManager.ValidateGrant(VGrant, VBearer,
                new TerminalGrantCredentials(VKey, 0), Now), "missing trusted agent identity refuses v2");
            check(!TerminalManager.ValidateGrant(VGrant, VBearer,
                new TerminalGrantCredentials("", 42), Now), "v2 cannot validate without the HTTPS-delivered key");
            check(!valid(V1), "v1 is refused once a terminal key is held");
            check(TerminalManager.ValidateGrant(V1, VBearer,
                new TerminalGrantCredentials("", 0), Now), "keyless agents retain the portal's legacy v1 behavior");
            check(!TerminalManager.ValidateGrant(V1, VBearer,
                new TerminalGrantCredentials("malformed-held-key", 42), Now),
                "a malformed held key cannot enable v1 fallback");
            check(!TerminalManager.ValidateGrant(VGrant, VBearer, credentials,
                DateTimeOffset.FromUnixTimeSeconds(1767225600).UtcDateTime), "expiry is exclusive at exp");
            var nowSecs = new DateTimeOffset(Now).ToUnixTimeSeconds();
            var prefix = "v2.42.7.3.system.admin." + VNonce + ".";
            check(valid(Mint(prefix + (nowSecs + 1).ToString(CultureInfo.InvariantCulture)))
                && valid(Mint(prefix + (nowSecs + 300).ToString(CultureInfo.InvariantCulture))),
                "v2 accepts the same 1-to-300-second remaining window as PHP");
            var invalid = new Dictionary<string, string>
            {
                ["bad signature"] = VGrant.Substring(0, VGrant.Length - 1) + "0",
                ["expired"] = Mint(prefix + (nowSecs - 1).ToString(CultureInfo.InvariantCulture)),
                ["too far in future"] = Mint(prefix + (nowSecs + 301).ToString(CultureInfo.InvariantCulture)),
                ["wrong signed agent"] = Mint(payload.Replace("v2.42.", "v2.43.")),
                ["signed SYSTEM/tech"] = Mint(payload.Replace(".admin.", ".tech.")),
                ["portal user/tech vector"] = VUser,
                ["signed user/admin"] = Mint(payload.Replace(".system.", ".user.")),
                ["unknown mode"] = Mint(payload.Replace(".system.", ".root.")),
                ["unknown role"] = Mint(payload.Replace(".admin.", ".owner.")),
                ["mode is case sensitive"] = Mint(payload.Replace(".system.", ".SYSTEM.")),
                ["role is case sensitive"] = Mint(payload.Replace(".admin.", ".Admin.")),
                ["mode tampering"] = VUser.Replace(".user.tech.", ".system.admin."),
                ["missing signature"] = payload,
                ["missing field"] = VGrant.Replace(".admin", ""),
                ["extra field"] = VGrant + ".extra",
                ["empty"] = "",
                ["null"] = null,
                ["oversized"] = new string('x', TerminalManager.MaxGrantLength + 1),
                ["zero user"] = Mint(payload.Replace(".7.3.", ".0.3.")),
                ["zero tenant"] = Mint(payload.Replace(".7.3.", ".7.0.")),
                ["negative agent"] = Mint(payload.Replace("v2.42.", "v2.-42.")),
                ["signed decimal plus"] = Mint(payload.Replace("v2.42.", "v2.+42.")),
                ["unicode digits"] = Mint(payload.Replace("v2.42.", "v2.４２.")),
                ["overlong numeric field"] = Mint(payload.Replace(".7.3.", ".1234567890123456789.3.")),
                ["short nonce"] = Mint(payload.Replace(VNonce, VNonce.Substring(1))),
                ["invalid nonce alphabet"] = Mint(payload.Replace(VNonce, VNonce.Substring(0, 21) + "+")),
                ["trailing newline"] = VGrant + "\n",
                ["uppercase signature"] = payload + "." + ReferenceMac(payload).ToUpperInvariant(),
                ["non-hex signature"] = payload + "." + new string('g', 64),
                ["token-digest forgery"] = Mint(payload, BitConverter.ToString(TerminalManager.DeriveTokenHash(VBearer))
                    .Replace("-", "").ToLowerInvariant()),
                ["other terminal key"] = Mint(payload, new string('b', 64)),
            };
            foreach (var pair in invalid) check(!valid(pair.Value), "v2 refuses " + pair.Key);
            check(TerminalManager.SystemAckProof(VKey, "AAAAAAAAAAAAAAAAAAAAAA") != VProof,
                "ack proof binds the grant nonce");
            check(TerminalManager.SystemAckProof(new string('b', 64), VNonce) != VProof,
                "ack proof binds the same agent key as the grant");
            foreach (var bad in new[] { null, "", "x", VKey.ToUpperInvariant(), VKey + "\n" })
                check(TerminalManager.TerminalKeyId(bad) == "" && TerminalManager.SystemAckProof(bad, VNonce) == "",
                    "malformed key never produces a label or proof");
            check(TerminalManager.SystemAckProof(VKey, "bad") == "", "proof requires a valid nonce");
            check(valid(Mint(payload.Replace("v2.42.", "v2.042."))),
                "leading-zero decimal identity matches PHP while preserving signed payload bytes");

            foreach (var candidate in new[] { null, new TerminalGrantCredentials("", 0),
                new TerminalGrantCredentials("", 42), new TerminalGrantCredentials(VKey, 0),
                new TerminalGrantCredentials(VKey, -1), new TerminalGrantCredentials("malformed", 42),
                credentials })
            {
                var caps = Worker.BuildAdvertisedCapabilities(candidate);
                check(caps.Count(c => c == "terminal_v2_capable") == 1,
                    "every credential state advertises terminal_v2_capable exactly once");
                check(caps.Contains("terminal_v2") == ReferenceEquals(candidate, credentials),
                    "only a valid key with a trusted positive identity advertises terminal_v2");
            }

            var logs = new List<string>();
            var oldLog = Log.SinkForTests;
            var oldDiagnostics = RuntimeDiagnostics.DiagnosticSinkForTests;
            Log.SinkForTests = (level, line) => logs.Add(line);
            RuntimeDiagnostics.DiagnosticSinkForTests = logs.Add;
            try
            {
                StateTests(check);
                if (TerminalManager.IsSupported) OpenTests(check, invalid);
                else Console.WriteLine("  skip  terminal manager spawn tests: ConPTY unavailable");
                check(logs.All(line => !line.Contains(VKey) && !line.Contains(VGrant) && !line.Contains(VBearer)),
                    "state and terminal operations never log key, grant, or bearer fixture bytes");
            }
            finally
            {
                Log.SinkForTests = oldLog;
                RuntimeDiagnostics.DiagnosticSinkForTests = oldDiagnostics;
            }
        }

        private static void StateTests(Action<bool, string> check)
        {
            var root = Path.Combine(Path.GetTempPath(), "mp-term-grant-" + Guid.NewGuid().ToString("N"));
            var oldRoot = AgentState.StorageDirectoryOverrideForTests;
            AgentState.StorageDirectoryOverrideForTests = root;
            try
            {
                var json = new JavaScriptSerializer();
                // Check unbound state too: pinning an existing id must not mask type coercion.
                foreach (var badJson in new[] { "null", "\"42\"", "42.0", "4.2e1", "42.5", "true", "false",
                    "0", "-1", "-2147483649", "9223372036854775808", "[42]", "{\"id\":42}" })
                {
                    var unbound = new AgentState();
                    var malformed = json.Deserialize<Dictionary<string, object>>("{\"agent_id\":" + badJson + "}");
                    check(!unbound.ApplyTerminalHeartbeat("https://portal.invalid", malformed)
                        && unbound.TerminalAgentId == 0 && unbound.TerminalKey == "",
                        "an unbound agent ignores non-positive or non-integer JSON identity: " + badJson);
                }

                var state = AgentState.NormalizeLoaded(new AgentState { TerminalKey = null, TerminalAgentId = -1 });
                check(state.TerminalKey == "" && state.TerminalAgentId == 0, "older state loads with no terminal key or identity");
                var response = json.Deserialize<Dictionary<string, object>>(json.Serialize(
                    new Dictionary<string, object> { ["terminal_key"] = VKey, ["agent_id"] = 42, ["rotate_token"] = false }));
                check(!state.ApplyTerminalHeartbeat("http://portal.invalid", response) && state.TerminalKey == "",
                    "plain HTTP cannot provision a terminal key");
                check(!Worker.BuildAdvertisedCapabilities(state.GetTerminalCredentials()).Contains("terminal_v2"),
                    "keyless heartbeat never advertises terminal_v2");
                var bootstrap = HeartbeatBody(state);
                check(((string[])bootstrap["capabilities"]).Count(c => c == "terminal_v2_capable") == 1
                    && !((string[])bootstrap["capabilities"]).Contains("terminal_v2")
                    && (string)bootstrap["terminal_key_id"] == "",
                    "actual first heartbeat requests bootstrap with an empty key id and no readiness claim");
                check(state.ApplyTerminalHeartbeat("https://portal.invalid", response), "HTTPS heartbeat stores its key and numeric identity");
                var loaded = AgentState.Load();
                check(loaded.TerminalKey == VKey && loaded.TerminalAgentId == 42, "terminal key and identity survive a state.json reload");
                check(Worker.BuildAdvertisedCapabilities(loaded.GetTerminalCredentials()).Count(c => c == "terminal_v2") == 1,
                    "held key and trusted identity advertise terminal_v2 exactly once");
                check(!Worker.BuildAdvertisedCapabilities(new TerminalGrantCredentials(VKey, 0)).Contains("terminal_v2"),
                    "missing trusted identity never advertises an unusable verifier");
                check(!Worker.AdvertisedCapabilities.Contains("terminal_v2"), "runtime advertisement does not mutate the baseline capabilities");
                check(!state.ApplyTerminalHeartbeat("https://portal.invalid", response), "identical key receipt does not rewrite machine state");
                foreach (var bad in new object[] { null, "", new string('A', 64), new string('g', 64), new[] { VKey }, 42 })
                    check(!state.ApplyTerminalHeartbeat("https://portal.invalid", new Dictionary<string, object> { ["terminal_key"] = bad })
                        && state.TerminalKey == VKey, "malformed heartbeat key preserves the held key and downgrade refusal");
                check(!state.ApplyTerminalHeartbeat("https://portal.invalid", new Dictionary<string, object>())
                    && state.TerminalKey == VKey, "omitted heartbeat key preserves the stored key");
                foreach (var bad in new object[] { null, "43", 43.0, 43.5m, true, 0, 0L, -1, -1L, new[] { 43 } })
                    check(!state.ApplyTerminalHeartbeat("https://portal.invalid", new Dictionary<string, object> { ["agent_id"] = bad })
                        && state.TerminalAgentId == 42, "identity must be a positive JSON integer");

                var storedBytes = File.ReadAllBytes(Path.Combine(root, "state.json"));
                foreach (var conflict in new[] {
                    new Dictionary<string, object> { ["agent_id"] = 43 },
                    new Dictionary<string, object> { ["agent_id"] = 43L, ["terminal_key"] = VKey },
                    new Dictionary<string, object> { ["agent_id"] = 43, ["terminal_key"] = new string('b', 64) } })
                {
                    check(!state.ApplyTerminalHeartbeat("https://portal.invalid", conflict)
                        && state.TerminalAgentId == 42 && state.TerminalKey == VKey,
                        "a different response identity cannot replace the pinned identity or its key");
                    var persisted = AgentState.Load();
                    check(persisted.TerminalAgentId == 42 && persisted.TerminalKey == VKey
                        && storedBytes.SequenceEqual(File.ReadAllBytes(Path.Combine(root, "state.json"))),
                        "identity conflict leaves durable terminal credentials unchanged");
                    var held = state.GetTerminalCredentials();
                    check(TerminalManager.ValidateGrant(VGrant, VBearer, held, Now)
                        && !TerminalManager.ValidateGrant(Mint(VGrant.Substring(0, VGrant.LastIndexOf('.'))
                            .Replace("v2.42.", "v2.43.")), VBearer, held, Now)
                        && !TerminalManager.ValidateGrant(V1, VBearer, held, Now),
                        "identity conflict preserves own-agent validation, other-agent refusal and keyed v1 refusal");
                }
                check(!state.ApplyTerminalHeartbeat("https://portal.invalid", new Dictionary<string, object>
                    { ["agent_id"] = 42L, ["rotate_token"] = false }) && state.TerminalKey == VKey,
                    "matching identity with an omitted key preserves credentials without rewriting state");

                var body = HeartbeatBody(state);
                check((string)body["terminal_key_id"] == VLabel
                    && ((string[])body["capabilities"]).Count(c => c == "terminal_v2") == 1
                    && ((string[])body["capabilities"]).Count(c => c == "terminal_v2_capable") == 1,
                    "actual post-bootstrap heartbeat carries the portal key label and both capabilities exactly once");
                check(!new JavaScriptSerializer().Serialize(body).Contains(VKey) && !body.ContainsKey("terminal_key"),
                    "actual heartbeat request never contains the key");

                check(state.ApplyTerminalHeartbeat("https://portal.invalid", new Dictionary<string, object> { ["terminal_key"] = new string('b', 64) })
                    && state.TerminalAgentId == 42, "replacement heartbeat key keeps the trusted numeric identity");
                check(AgentState.Load().TerminalKey == new string('b', 64), "replacement key is durable before publication");
                File.WriteAllText(Path.Combine(root, "state.json"), "{truncated");
                check(AgentState.Load().TerminalKey == VKey, "atomic backup recovery retains a held key and downgrade refusal");
                check(Directory.GetFiles(root, "state.json.tmp.*").Length == 0, "no secret-bearing temporary file remains after save");

                AgentState.StorageDirectoryOverrideForTests = Path.Combine(root, "identity-first");
                var identityFirst = new AgentState();
                var idResponse = json.Deserialize<Dictionary<string, object>>("{\"agent_id\":2147483648,\"rotate_token\":true}");
                check(identityFirst.ApplyTerminalHeartbeat("https://portal.invalid", idResponse)
                    && AgentState.Load().TerminalAgentId == 2147483648L && identityFirst.TerminalKey == "",
                    "a positive 64-bit JSON integer can establish identity before key delivery");
                check(!identityFirst.ApplyTerminalHeartbeat("https://portal.invalid", response)
                    && identityFirst.TerminalAgentId == 2147483648L && identityFirst.TerminalKey == "",
                    "identity is pinned even before a key arrives; another identity's key is not adopted");
                check(identityFirst.ApplyTerminalHeartbeat("https://portal.invalid", new Dictionary<string, object>
                    { ["agent_id"] = 2147483648L, ["terminal_key"] = VKey })
                    && Worker.BuildAdvertisedCapabilities(identityFirst.GetTerminalCredentials()).Contains("terminal_v2"),
                    "a matching pinned identity can receive its first key on a later heartbeat");

                AgentState.StorageDirectoryOverrideForTests = Path.Combine(root, "key-first");
                var keyFirst = new AgentState();
                check(keyFirst.ApplyTerminalHeartbeat("https://portal.invalid", new Dictionary<string, object>
                    { ["terminal_key"] = VKey }) && keyFirst.TerminalAgentId == 0
                    && !TerminalManager.ValidateGrant(VGrant, VBearer, keyFirst.GetTerminalCredentials(), Now)
                    && keyFirst.TerminalAgentId == 0,
                    "a valid signed grant cannot supply the missing trusted identity");
                check(keyFirst.ApplyTerminalHeartbeat("https://portal.invalid", new Dictionary<string, object>
                    { ["agent_id"] = 42 }) && keyFirst.TerminalKey == VKey
                    && TerminalManager.ValidateGrant(VGrant, VBearer, keyFirst.GetTerminalCredentials(), Now),
                    "only the later HTTPS heartbeat binds a key-first agent's trusted identity");

                // Force persistence failure without touching any machine directory.
                AgentState.StorageDirectoryOverrideForTests = Path.Combine(root, "blocked");
                File.WriteAllText(AgentState.StorageDirectoryOverrideForTests, "synthetic file blocks directory creation");
                var fresh = new AgentState();
                var threw = false;
                try { fresh.ApplyTerminalHeartbeat("https://portal.invalid", response); }
                catch (IOException) { threw = true; }
                check(threw && fresh.TerminalKey == "" && fresh.TerminalAgentId == 0,
                    "failed persistence does not publish a new key or capability");

                var acl = AgentState.TerminalStateFileSecurity();
                var rules = acl.GetAccessRules(true, true, typeof(SecurityIdentifier)).Cast<FileSystemAccessRule>().ToArray();
                check(acl.AreAccessRulesProtected && rules.Length == 2
                    && rules.All(r => !r.IsInherited && r.AccessControlType == AccessControlType.Allow
                        && r.FileSystemRights == FileSystemRights.FullControl)
                    && rules.Select(r => r.IdentityReference.Value).OrderBy(s => s)
                        .SequenceEqual(new[] { "S-1-5-18", "S-1-5-32-544" }),
                    "key-bearing state, backup and staging DACL admits only SYSTEM and Administrators");
            }
            finally
            {
                AgentState.StorageDirectoryOverrideForTests = oldRoot;
                if (Directory.Exists(root)) Directory.Delete(root, true);
            }
        }

        private static Dictionary<string, object> HeartbeatBody(AgentState state)
        {
            var worker = new Worker();
            typeof(Worker).GetField("_state", BindingFlags.Instance | BindingFlags.NonPublic).SetValue(worker, state);
            return (Dictionary<string, object>)typeof(Worker)
                .GetMethod("BuildHeartbeatBody", BindingFlags.Instance | BindingFlags.NonPublic).Invoke(worker, null);
        }

        private static void OpenTests(Action<bool, string> check, Dictionary<string, string> invalid)
        {
            var held = new TerminalGrantCredentials(VKey, 42);
            var spawner = new FakeSpawner();
            var manager = new TerminalManager(() => VBearer, new NullSink(), spawner, () => Now,
                terminalCredentialsProvider: () => held);
            try
            {
                foreach (var pair in invalid)
                {
                    var denied = manager.Open("refused", 80, 24, pair.Value);
                    check(!denied.Accepted && denied.Reason == TerminalManager.ReasonGrantInvalid
                        && !denied.ToAck("refused").ContainsKey("proof"), "open refuses " + pair.Key + " before spawning or signing");
                }
                check(!manager.Open("v1-keyed", 80, 24, V1).Accepted && spawner.Calls == 0,
                    "held-key manager refuses v1 and no rejected grant spawned a shell");
                // Simulate a heartbeat racing shell startup. The proof must attest the verified key.
                spawner.OnSpawn = () => held = new TerminalGrantCredentials(new string('b', 64), 42);
                var opened = manager.Open("v2-open", 80, 24, VGrant);
                var ack = new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(
                    new JavaScriptSerializer().Serialize(opened.ToAck("v2-open")));
                check(opened.Accepted && spawner.Calls == 1 && spawner.Command == TerminalManager.ShellCommandLine,
                    "valid v2 admin grant starts only the existing SYSTEM shell");
                check((bool)ack["accepted"] && (string)ack["sid"] == "v2-open" && (string)ack["mode"] == "system"
                    && ack["session"] is int && (int)ack["session"] == 0 && (string)ack["user"] == ""
                    && (string)ack["proof"] == VProof && ack.Count == 6,
                    "wire ack retains the verified key snapshot and exact PHP SYSTEM proof fields");
                manager.CloseAll(TerminalManager.CloseSocketLost);
                held = new TerminalGrantCredentials("", 0);
                spawner.OnSpawn = null;
                var legacy = manager.Open("v1-open", 80, 24, V1);
                check(legacy.Accepted && legacy.ToAck("v1-open").Count == 2,
                    "keyless manager accepts v1 with its original unsigned ack");
                manager.CloseAll(TerminalManager.CloseSocketLost);
                held = new TerminalGrantCredentials(VKey, 42);
                spawner.OnSpawn = () => { throw new IOException("synthetic spawn failure"); };
                var failed = manager.Open("spawn-failed", 80, 24, VGrant);
                check(!failed.Accepted && failed.Reason == TerminalManager.ReasonConPtyFailed
                    && !failed.ToAck("spawn-failed").ContainsKey("proof"), "failed shell spawn never sends a signed success");
            }
            finally { manager.Shutdown(); }
        }

        private sealed class NullSink : ITerminalFrameSink
        {
            public void Send(string type, Dictionary<string, object> body, string refId) { }
        }
        private sealed class FakeSpawner : ITerminalShellSpawner
        {
            public int Calls;
            public string Command;
            public Action OnSpawn;
            public ITerminalShell Spawn(short cols, short rows, string commandLine,
                Action<byte[]> output, Action<int, bool> exit)
            {
                Calls++;
                Command = commandLine;
                OnSpawn?.Invoke();
                return new FakeShell();
            }
        }
        private sealed class FakeShell : ITerminalShell
        {
            public void Write(byte[] data) { }
            public void Resize(short cols, short rows) { }
            public void Kill() { }
            public void Dispose() { }
        }
    }
}

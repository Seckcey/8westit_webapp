using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Net;
using System.Security.Cryptography;
using System.Threading;
using System.Web.Script.Serialization;
using EightWest.Agent;

namespace EightWest.Agent.Tests
{
    internal static class LanInstallTests
    {
        private const string Portal = "https://portal.example.test:8443/milepost";
        private const string Ip = "192.0.2.7";
        private const string Mac = "02:AB:CD:00:10:FF";
        private const string User = "synthetic-operator";
        private static readonly string Pass = new string('p', 18);
        private static readonly string Token = "k1-" + new string('a', 26);
        private static readonly string Digest = new string('a', 64);

        public static void Run(Action<bool, string> check)
        {
            Console.WriteLine("== LAN install payload, package and target checks ==");
            Payload(check);
            Package(check);
            TargetChecks(check);
        }

        private static Dictionary<string, object> Target(string ip = Ip, object mac = null, object name = null)
            => new Dictionary<string, object> { ["ip"] = ip, ["mac"] = mac, ["name"] = name };

        private static Dictionary<string, object> Job(string mode = "stored")
        {
            var job = new Dictionary<string, object>
            {
                ["deployment_id"] = 1, ["targets"] = new[] { Target(Ip, Mac, "desk-7") },
                ["package"] = new Dictionary<string, object>
                {
                    ["catalog_sha256"] = new string('b', 64), ["sha256"] = Digest,
                    ["bytes"] = 8, ["version"] = "1.23.4"
                },
                ["base_url"] = Portal,
                ["account"] = new Dictionary<string, object> { ["mode"] = mode, ["cred_ref"] = mode == "stored" ? (int?)4 : null },
                ["enroll_token"] = Token
            };
            if (mode != "machine") { job["cred_user"] = User; job["cred_pass"] = Pass; }
            return job;
        }

        private static string Json(object value) => new JavaScriptSerializer().Serialize(value);

        private static void Reject(Action<bool, string> check, string label, string json)
        {
            bool accepted = LanInstallPayload.TryParse(json, Portal, out var payload, out var error);
            check(!accepted && payload == null && !string.IsNullOrWhiteSpace(error)
                && !error.Contains(User) && !error.Contains(Pass) && !error.Contains(Token)
                && (string.IsNullOrEmpty(json) || !error.Contains(json)), label);
            payload?.Clear();
        }

        private static void Payload(Action<bool, string> check)
        {
            var job = Job();
            job["unknown"] = new[] { 1, 2 };
            job["job_id"] = 44;
            job["base_url"] = "https://PORTAL.example.test:8443/milepost/";
            ((Dictionary<string, object>)job["package"])["future"] = true;
            check(LanInstallPayload.TryParse(Json(job), Portal, out var p, out _), "the portal claim accepts extra fields and its own base URL");
            if (p != null)
            {
                check(p.JobId == 0 && p.Targets.Count == 1 && p.Targets[0].Ip == Ip && p.Targets[0].Mac == Mac
                    && p.Targets[0].Name == "desk-7" && p.AccountMode == "stored", "the payload preserves target data and leaves the job ID to the envelope");
                p.JobId = 19;
                check(p.JobId == 19 && p.Package.CatalogSha256 == new string('b', 64) && p.Package.Sha256 == Digest
                    && p.Package.Bytes == 8 && p.Package.Version == "1.23.4", "the envelope ID is settable and both package digests survive parsing");
                var user = p.CredUser;
                var pass = p.CredPass;
                var token = p.EnrollToken;
                check(user.SequenceEqual(User) && pass.SequenceEqual(Pass) && token.SequenceEqual(Token), "claim secrets have working character arrays");
                p.Clear();
                p.Clear();
                check(user.All(c => c == '\0') && pass.All(c => c == '\0') && token.All(c => c == '\0')
                    && p.CredUser == null && p.CredPass == null && p.EnrollToken == null, "clearing twice wipes the original arrays and releases them");
            }

            foreach (var mode in new[] { "stored", "once", "machine" })
            {
                job = Job(mode);
                job.Remove("base_url");
                check(LanInstallPayload.TryParse(Json(job), Portal, out p, out _) && p.AccountMode == mode
                    && (p.CredUser == null) == (mode == "machine") && (p.CredPass == null) == (mode == "machine"),
                    mode + " accepts exactly its claim fields with the optional base URL absent");
                p?.Clear();
                foreach (var field in new[] { "cred_user", "cred_pass" })
                {
                    if (mode != "machine")
                    {
                        job = Job(mode);
                        job.Remove(field);
                        Reject(check, mode + " rejects a missing " + field, Json(job));
                    }
                    foreach (var value in mode == "machine" ? new object[] { null, "", User } : new object[] { null, "", 1 })
                    {
                        job = Job(mode);
                        job[field] = value;
                        Reject(check, mode + " rejects an invalid or unexpected " + field, Json(job));
                    }
                }
            }
            foreach (var mode in new[] { "Stored", "unknown", "", null })
                Reject(check, "an unknown or absent account mode is refused", Json(Job(mode)));

            string dated = Json(Job("once")).Replace(Json(Pass), @"""\/Date(0)\/""");
            check(LanInstallPayload.TryParse(dated, Portal, out p, out _) && p.CredPass.SequenceEqual("/Date(0)/"),
                "a JSON string resembling a serialized date retains its exact credential characters");
            p?.Clear();
            string metadata = Json(Job()).Insert(1, @"""__type"":{""future"":true},");
            check(LanInstallPayload.TryParse(metadata, Portal, out p, out _), "unknown serializer metadata is ordinary extra data");
            p?.Clear();
            job = Job();
            job["cred_pass"] = "__type";
            metadata = Json(job).Insert(1, @"""\u005f\u005f\u0074\u0079\u0070\u0065"":[],");
            check(LanInstallPayload.TryParse(metadata, Portal, out p, out _) && p.CredPass.SequenceEqual("__type"),
                "escaped metadata names are ignored while the same text in a credential is preserved");
            p?.Clear();

            foreach (var ip in new[] { "010.1.1.1", "1.1.1", "::1", "192.0.2.7 ", "0xC0000207", "192.0.2.256" })
            {
                job = Job(); job["targets"] = new[] { Target(), Target(ip) };
                Reject(check, "one noncanonical IP refuses the whole job", Json(job));
            }
            job = Job(); job["targets"] = new[] { Target(), Target(Ip, Mac, "another-name") };
            Reject(check, "duplicate target IPs are refused", Json(job));
            foreach (var count in new[] { 0, 32, 33 })
            {
                job = Job();
                job["targets"] = Enumerable.Range(1, count).Select(n => Target("192.0.2." + n)).ToArray();
                if (count != 32) Reject(check, "invalid target count " + count, Json(job));
                else
                {
                    check(LanInstallPayload.TryParse(Json(job), Portal, out p, out _) && p.Targets.Count == 32
                        && p.Targets[31].Ip == "192.0.2.32" && p.Targets[0].Mac == null && p.Targets[0].Name == null,
                        "32 targets retain order and optional null fields");
                    p?.Clear();
                }
            }
            foreach (var mac in new object[] { "", "02:ab:CD:00:10:FF", "02-AB-CD-00-10-FF", "02ABCD0010FF",
                "02:AB:CD:00:10", "02:AB:CD:00:10:GG", Mac + "\n", 7 })
            {
                job = Job(); job["targets"] = new[] { Target(Ip, mac) };
                Reject(check, "a noncanonical MAC is refused", Json(job));
            }
            job = Job(); job["targets"] = new[] { Target(Ip, null, new string('_', 255)) };
            check(LanInstallPayload.TryParse(Json(job), Portal, out p, out _) && p.Targets[0].Name.Length == 255,
                "a 255-character target name is retained for later address selection");
            p?.Clear();
            foreach (var name in new object[] { 5, new string('a', 256) })
            {
                job = Job(); job["targets"] = new[] { Target(Ip, null, name) };
                Reject(check, "a non-string or oversized name is refused", Json(job));
            }
            foreach (var targetList in new object[] { null, "not an array", Target(), new[] { "not an object" } })
            {
                job = Job(); job["targets"] = targetList;
                Reject(check, "malformed target collections are refused", Json(job));
            }
            foreach (var url in new object[] { null, 3, "https://elsewhere.example.test/milepost", "http://portal.example.test:8443/milepost",
                "https://portal.example.test/milepost", Portal + "/other", "https://portal.example.test:8443/other/../milepost",
                Portal + "?x=1", Portal + "#fragment",
                "https://user@portal.example.test:8443/milepost", "https://@portal.example.test:8443/milepost" })
            {
                job = Job(); job["base_url"] = url;
                Reject(check, "a base URL differing from the configured portal is refused", Json(job));
            }
            foreach (var field in new[] { "sha256", "catalog_sha256" })
                foreach (var digest in new object[] { Digest.ToUpperInvariant(), Digest.Substring(1), Digest + "\n", 1, null })
                {
                    job = Job(); ((Dictionary<string, object>)job["package"])[field] = digest;
                    Reject(check, "invalid " + field + " is refused", Json(job));
                }
            foreach (var size in new object[] { 0, -1, LanDeployer.MaxMsiBytes + 1, "8", 1.5, true, null })
            {
                job = Job(); ((Dictionary<string, object>)job["package"])["bytes"] = size;
                Reject(check, "an invalid package byte count is refused", Json(job));
            }
            foreach (var size in new long[] { 1, LanDeployer.MaxMsiBytes })
            {
                job = Job(); ((Dictionary<string, object>)job["package"])["bytes"] = size;
                check(LanInstallPayload.TryParse(Json(job), Portal, out p, out _) && p.Package.Bytes == size,
                    "both inclusive package byte limits are accepted");
                p?.Clear();
            }
            foreach (var version in new object[] { "1.2", "v1.2.3", "1.2.3.4", "1.2.3\n", null, 2 })
            {
                job = Job(); ((Dictionary<string, object>)job["package"])["version"] = version;
                Reject(check, "an invalid package version is refused", Json(job));
            }
            job = Job(); job["enroll_token"] = Pass;
            Reject(check, "an invalid enrollment token fails without leaking it", Json(job));
            job.Remove("enroll_token");
            Reject(check, "the enrollment token is required", Json(job));
            Reject(check, "malformed JSON never echoes the claim", Json(Job()).TrimEnd('}'));
            Reject(check, "a top-level array is refused", "[]");
        }

        private static void TargetChecks(Action<bool, string> check)
        {
            var address = IPAddress.Parse(Ip);
            string longest = string.Join(".", new[] { new string('a', 63), new string('b', 63), new string('c', 63), new string('d', 61) });
            foreach (var name in new[] { "a", "DESK-7.lab.example", longest })
                check(LanInstallTargetCheck.ChooseAddress(Ip, name, n => n == name ? new[] { address } : null) == name,
                    "a whitelisted name with exactly the expected address is used");
            foreach (var name in new[] { null, "", "-desk", "desk-", ".desk", "desk.", "a..b", "a.-b", "a-.b", "a_b",
                "desk/host", @"desk\host", "desk:80", "desk\n", "d\u00e9sk", new string('a', 64), longest + "x", Ip, "127.1", "::1" })
            {
                bool resolved = false;
                check(LanInstallTargetCheck.ChooseAddress(Ip, name, n => { resolved = true; return new[] { address }; }) == Ip
                    && !resolved, "malformed names and IP literals fall back without DNS");
            }
            foreach (var answers in new[] { null, new IPAddress[0], new[] { IPAddress.Parse("192.0.2.8") },
                new[] { address, address }, new[] { address, IPAddress.IPv6Loopback }, new IPAddress[] { null } })
                check(LanInstallTargetCheck.ChooseAddress(Ip, "desk", n => answers) == Ip, "DNS must yield exactly one matching address");
            check(LanInstallTargetCheck.ChooseAddress(Ip, "desk", n => throw new IOException()) == Ip, "a DNS exception falls back to the IP");
            bool arpCalled = false;
            check(LanInstallTargetCheck.MacMatches(null, ip => { arpCalled = true; return null; }, Ip) && !arpCalled,
                "no expected MAC skips ARP");
            byte[] mac = { 0x02, 0xAB, 0xCD, 0, 0x10, 0xFF };
            check(LanInstallTargetCheck.MacMatches(Mac, ip => ip == Ip ? mac : null, Ip), "all six ARP bytes match for the requested IP");
            foreach (var observed in new[] { null, new byte[0], new byte[5], new byte[7], new byte[] { 2, 0xAB, 0xCD, 0, 0x10, 0xFE } })
                check(!LanInstallTargetCheck.MacMatches(Mac, ip => observed, Ip), "missing, malformed or different ARP bytes refuse the target");
            check(!LanInstallTargetCheck.MacMatches(Mac, ip => throw new IOException(), Ip), "an ARP exception refuses a target with an expected MAC");
        }

        private static bool WriteDenied(string path)
        {
            try { using (File.Open(path, FileMode.Open, FileAccess.Write, FileShare.ReadWrite)) { } return false; }
            catch (IOException) { return true; }
        }

        private sealed class InterruptedBody : MemoryStream
        {
            private readonly Action interrupt;
            internal InterruptedBody(byte[] bytes, Action interrupt) : base(bytes, false) { this.interrupt = interrupt; }
            public override int Read(byte[] buffer, int offset, int count)
            {
                if (Position > 0) interrupt();
                return base.Read(buffer, offset, Math.Min(1, count));
            }
        }

        private static void Package(Action<bool, string> check)
        {
            check(LanInstallPackage.PackageUrl(Portal + "/", 72).AbsoluteUri == Portal + "/api/lan_install_package.php?job=72",
                "the download uses the configured portal base and the envelope ID");
            check(LanInstallPackage.ReasonForTrustStatus(0) == null, "successful WinVerifyTrust has no failure reason");
            uint[] unavailable = { 0x80092013, 0x800B010E, 0x80092012 };
            foreach (uint status in unavailable)
                check(LanInstallPackage.ReasonForTrustStatus(unchecked((int)status)) == "package_revocation_offline",
                    "revocation unavailable is distinguished for " + status.ToString("X8"));
            foreach (uint status in new uint[] { 0x800B0100, 0x80096010, 0x800B010C, 0x800B0101, 0x800B0109, 1, uint.MaxValue })
                check(LanInstallPackage.ReasonForTrustStatus(unchecked((int)status)) == "package_untrusted",
                    "other trust failures are refused for " + status.ToString("X8"));

            string directory = Path.Combine(Path.GetTempPath(), "milepost-lan-install-tests-" + Guid.NewGuid().ToString("N"));
            Directory.CreateDirectory(directory);
            string file = Path.Combine(directory, "download.msi");
            byte[] bytes = { 31, 32, 33, 34 };
            string hash;
            using (var sha = SHA256.Create()) hash = BitConverter.ToString(sha.ComputeHash(bytes)).Replace("-", "").ToLowerInvariant();
            var pin = new PackagePin(Digest, hash, bytes.Length, "1.2.3");

            void Attempt(string label, string expectedReason, byte[] body, int expectedSigner, int expectedProperty,
                SignerRoute route = SignerRoute.Identity, string layout = "core-v2", int status = 200, long length = -1,
                Exception signerError = null, bool propertyThrows = false, bool transportThrows = false)
            {
                int signerCalls = 0, propertyCalls = 0;
                bool verifiedWhileHeld = true;
                using (var source = new MemoryStream(body))
                using (var held = LanInstallPackage.FetchToFile(file, pin, CancellationToken.None,
                    () => transportThrows ? throw new IOException() : new ModuleResponse(status, length, null, null, null, source),
                    name =>
                    {
                        signerCalls++;
                        verifiedWhileHeld &= name == file && WriteDenied(name);
                        if (signerError != null) throw signerError;
                        return route;
                    },
                    (name, key) =>
                    {
                        propertyCalls++;
                        verifiedWhileHeld &= name == file && key == "MP_PACKAGE_LAYOUT" && signerCalls == 1 && WriteDenied(name);
                        if (propertyThrows) throw new InvalidDataException();
                        return layout;
                    }, out var path, out var reason))
                {
                    check(reason == expectedReason && signerCalls == expectedSigner && propertyCalls == expectedProperty
                        && verifiedWhileHeld, label + " returns the expected reason and stops at the correct stage");
                    if (expectedReason == null)
                    {
                        check(held != null && path == file && held.CanRead && !held.CanWrite && held.Position == 0
                            && held.ReadByte() == bytes[0] && WriteDenied(path) && File.ReadAllBytes(path).SequenceEqual(bytes),
                            label + " returns the readable verified file and denies a concurrent writer");
                        bool deleteDenied = false;
                        try { File.Delete(file); } catch (IOException) { deleteDenied = true; }
                        check(deleteDenied && File.Exists(file), label + " denies deletion while the caller holds the file");
                    }
                    else check(held == null && path == null && !File.Exists(file), label + " releases the handle and removes the partial file");
                }
                if (expectedReason == null) File.Delete(file);
            }

            try
            {
                Attempt("identity signer", null, bytes, 1, 1, length: bytes.Length);
                Attempt("same-agent signer", null, bytes, 1, 1, route: SignerRoute.SameSigner);
                Attempt("short stream", "package_changed", new byte[3], 0, 0);
                Attempt("oversized stream", "package_changed", new byte[5], 0, 0);
                Attempt("wrong declared length", "package_changed", bytes, 0, 0, length: 3);
                Attempt("wrong SHA-256", "package_changed", new byte[4], 0, 0);
                Attempt("HTTP 410", "package_changed", bytes, 0, 0, status: 410);
                foreach (int status in new[] { 206, 302, 401, 404, 500 })
                    Attempt("unexpected HTTP " + status, "download_failed", bytes, 0, 0, status: status);
                Attempt("transport exception", "download_failed", bytes, 0, 0, transportThrows: true);
                Attempt("unsigned file", "package_untrusted", bytes, 1, 0, route: SignerRoute.None);
                Attempt("release thumbprint", "package_untrusted", bytes, 1, 0, route: SignerRoute.ReleaseThumbprint);
                Attempt("signer exception", "package_untrusted", bytes, 1, 0, signerError: new IOException());
                foreach (uint status in unavailable)
                    Attempt("revocation check unavailable", "package_revocation_offline", bytes, 1, 0,
                        signerError: new UpdateFailure("synthetic trust failure", unchecked((int)status)));
                Attempt("revoked signer", "package_untrusted", bytes, 1, 0,
                    signerError: new UpdateFailure("synthetic trust failure", unchecked((int)0x800B010C)));
                Attempt("signer exception with a byte-check message", "package_untrusted", bytes, 1, 0,
                    signerError: new UpdateFailure(UpdateFailure.Bytes));
                Attempt("wrong layout", "package_untrusted", bytes, 1, 1, layout: "Core-v2");
                Attempt("missing layout", "package_untrusted", bytes, 1, 1, layout: null);
                Attempt("unreadable layout", "package_untrusted", bytes, 1, 1, propertyThrows: true);

                foreach (bool cancel in new[] { false, true })
                {
                    using (var stop = new CancellationTokenSource())
                    using (var source = new InterruptedBody(bytes, () => { if (cancel) stop.Cancel(); else throw new IOException(); }))
                    using (var result = LanInstallPackage.FetchToFile(file, pin, stop.Token,
                        () => new ModuleResponse(200, -1, null, null, null, source), null, null, out var path, out var reason))
                        check(result == null && path == null && reason == "download_failed" && !source.CanRead && !File.Exists(file),
                            (cancel ? "cancellation" : "a read failure") + " closes the transport and removes a partially written file");
                }
                File.WriteAllBytes(file, bytes);
                using (var result = LanInstallPackage.FetchToFile(file, pin, CancellationToken.None,
                    () => new ModuleResponse(200, -1, null, null, null, new MemoryStream(bytes)), null, null, out var existingPath, out var existingReason))
                    check(result == null && existingPath == null && existingReason == "download_failed" && File.ReadAllBytes(file).SequenceEqual(bytes),
                        "a conflicting file is neither overwritten nor removed on failure");
            }
            finally
            {
                File.Delete(file);
                Directory.Delete(directory);
            }
        }
    }
}

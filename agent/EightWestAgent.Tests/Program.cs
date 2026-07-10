using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using EightWest.Agent;

namespace EightWest.Agent.Tests
{
    /// <summary>
    /// RustDesk-reliability assertion harness. Pure seams only: nothing here starts a
    /// process, touches services, the registry, the network, or C:\ProgramData — safe to
    /// run on any machine, including one with a live agent installed.
    /// </summary>
    internal static class Program
    {
        private static int _passed, _failed;

        private static void Assert(bool cond, string name)
        {
            if (cond) { _passed++; Console.WriteLine("  ok  " + name); }
            else { _failed++; Console.WriteLine("FAIL  " + name); }
        }

        private static int Main()
        {
            Console.WriteLine("== Password generation (approved charset, length, entropy) ==");
            var pw1 = RustDeskManager.GeneratePassword();
            var pw2 = RustDeskManager.GeneratePassword();
            Assert(pw1.Length == RustDeskManager.PasswordLength && RustDeskManager.PasswordLength >= 24,
                "password is at least 24 chars (" + pw1.Length + ")");
            Assert(pw1.All(c => RustDeskManager.PasswordChars.IndexOf(c) >= 0),
                "every character is from the approved A-Za-z0-9_- set");
            Assert(RustDeskManager.PasswordChars.Length == 64,
                "charset is exactly 64 chars (no modulo bias)");
            Assert(RustDeskManager.PasswordChars.All(c =>
                    char.IsLetterOrDigit(c) || c == '_' || c == '-'),
                "charset contains no shell/URI/HTML-ambiguous characters");
            Assert(pw1 != pw2, "two generated passwords differ");
            Assert(RustDeskManager.IsPasswordSafe(pw1), "generated password passes IsPasswordSafe");
            Assert(!RustDeskManager.IsPasswordSafe("short"), "too-short password rejected");
            Assert(!RustDeskManager.IsPasswordSafe(new string('a', 23) + "$"), "shell metacharacter rejected");
            Assert(!RustDeskManager.IsPasswordSafe(new string('a', 23) + "\""), "quote character rejected");
            Assert(!RustDeskManager.IsPasswordSafe(new string('a', 23) + " "), "space rejected");

            Console.WriteLine("== Apply-result decision table (tri-state reads; success is verified, never assumed) ==");
            // before/after: null = NOT definitively read; "" = definitively no password; else value.
            Assert(RustDeskManager.EvaluateApplyResult(true, "00old", "00new").Key,
                "daemon ack + definitively changed config => applied");
            Assert(!RustDeskManager.EvaluateApplyResult(false, null, "00old").Key,
                "UNREADABLE before + readable value after + no ack => NOT applied (the value could be the OLD password)");
            Assert(RustDeskManager.EvaluateApplyResult(false, "00old", "00new").Key,
                "definitive before + definitive changed after + no ack => applied (file is ground truth)");
            Assert(RustDeskManager.EvaluateApplyResult(false, "", "00new").Key,
                "definitively-empty before + new value + no ack => applied (fresh provisioning)");
            Assert(!RustDeskManager.EvaluateApplyResult(false, "00old", "00old").Key,
                "definitive unchanged + no ack => NOT applied");
            Assert(!RustDeskManager.EvaluateApplyResult(false, "00old", "").Key,
                "after must be NON-EMPTY for the no-ack path => NOT applied");
            Assert(RustDeskManager.EvaluateApplyResult(true, null, "00x").Key,
                "ack + unreadable before => applied ONLY via the authoritative-ack rule (1.4.8 Done! = daemon IPC ack)");
            Assert(RustDeskManager.EvaluateApplyResult(true, null, null).Key,
                "ack + nothing readable => applied via the authoritative-ack rule");
            Assert(!RustDeskManager.EvaluateApplyResult(true, "00a", "00a").Key,
                "ack but DEFINITIVELY unchanged config => NOT applied (observation overrules the ack)");
            Assert(!RustDeskManager.EvaluateApplyResult(true, "00a", "").Key,
                "ack but value definitively disappeared => NOT applied (ambiguous never persists)");
            Assert(!RustDeskManager.EvaluateApplyResult(false, null, null).Key,
                "no ack + nothing readable => NOT applied (never trust a silent command)");

            Console.WriteLine("== Tri-state TOML read classification ==");
            Assert(RustDeskManager.ClassifyTomlPasswordRead("id = '123'\npassword = '00abc'\n") == "00abc",
                "well-formed password line reads its value");
            Assert(RustDeskManager.ClassifyTomlPasswordRead("id = '123'\nsalt = 'x'\n") == "",
                "config without a password line is DEFINITIVELY empty");
            Assert(RustDeskManager.ClassifyTomlPasswordRead("") == null, "empty file is NOT a definitive read");
            Assert(RustDeskManager.ClassifyTomlPasswordRead("   \r\n") == null, "whitespace-only file is NOT definitive");
            Assert(RustDeskManager.ClassifyTomlPasswordRead("garbage without equals") == null,
                "content with no key=value lines (torn/binary) is NOT definitive");
            Assert(RustDeskManager.ClassifyTomlPasswordRead("id = '123'\npassword = '00trunc") == null,
                "a torn/malformed password line is NOT definitive (guards mid-write reads)");

            Console.WriteLine("== Failed apply never stores/reports a password ==");
            var failedState = new AgentState { RustDeskPassword = "", RustDeskPasswordApplied = false };
            Assert(failedState.ReportablePassword() == "", "unprovisioned state reports empty (portal keeps prior value)");
            var sneaky = new AgentState { RustDeskPassword = "NeverAppliedValue_123456", RustDeskPasswordApplied = false };
            Assert(sneaky.ReportablePassword() == "", "a password without the applied flag is NEVER reported");
            var okState = new AgentState { RustDeskPassword = "AppliedValue_1234567890ab", RustDeskPasswordApplied = true };
            Assert(okState.ReportablePassword() == "AppliedValue_1234567890ab",
                "a verified-applied password is reported exactly as generated");
            // End-to-end negative: a failed verification verdict must leave ReportablePassword
            // returning the OLD credential, never the freshly generated one (the Worker only
            // assigns the new password on a true verdict — mirror that contract here).
            {
                var st0 = new AgentState { RustDeskPassword = "Old_Working_Credential_01", RustDeskPasswordApplied = true };
                var freshPw = RustDeskManager.GeneratePassword();
                var v = RustDeskManager.EvaluateApplyResult(false, null, "00someoldvalue");   // the race case
                if (v.Key) { st0.RustDeskPassword = freshPw; }   // (would only happen on success)
                Assert(!v.Key && st0.ReportablePassword() == "Old_Working_Credential_01",
                    "failed verification never makes ReportablePassword return the new password");
            }

            Console.WriteLine("== Check-ins / restarts / upgrades do not rotate credentials ==");
            // Pre-1.6.0 state.json (password, no flags) => grandfathered as applied/legacy,
            // so routine setup skips the password step entirely (no re-apply, no rotation).
            var legacy = AgentState.NormalizeLoaded(new AgentState
            {
                RustDeskPassword = "OldFleetPassword",
                RustDeskPasswordApplied = false,
                RustDeskProvisionStatus = null,   // field absent in old json
            });
            Assert(legacy.RustDeskPasswordApplied, "pre-1.6.0 password is grandfathered as applied");
            Assert(legacy.RustDeskProvisionStatus == "legacy", "grandfathered status is 'legacy'");
            Assert(legacy.RustDeskPassword == "OldFleetPassword", "grandfathering never changes the stored value");
            var failedNorm = AgentState.NormalizeLoaded(new AgentState
            {
                RustDeskPassword = "",
                RustDeskProvisionStatus = "failed",
            });
            Assert(!failedNorm.RustDeskPasswordApplied, "a recorded failure is NOT grandfathered into 'applied'");
            // Crash mid-apply: an "applying" marker at load means the endpoint's real
            // password is unknown — the credential must be treated as unproven.
            var interrupted = AgentState.NormalizeLoaded(new AgentState
            {
                RustDeskPassword = "MaybeAppliedMaybeNot",
                RustDeskPasswordApplied = true,
                RustDeskProvisionStatus = "applying",
            });
            Assert(!interrupted.RustDeskPasswordApplied && interrupted.RustDeskProvisionStatus == "interrupted",
                "an interrupted apply is never trusted (re-provisions with a fresh verified password)");
            Assert(interrupted.ReportablePassword() == "", "an interrupted-apply credential is never reported");

            Console.WriteLine("== Update jobs preserve credentials + backoff ==");
            var st = new AgentState
            {
                RustDeskPassword = "KeepMe_ExactValue_000001",
                RustDeskPasswordApplied = true,
                RustDeskUpdateAttemptVersion = "1.4.9",
                RustDeskUpdateAttemptAtUtc = DateTime.UtcNow.ToString("o"),
            };
            Assert(st.ShouldSkipRustDeskUpdate("1.4.9", TimeSpan.FromHours(2)),
                "same update target within the window is skipped (no re-download loop)");
            Assert(!st.ShouldSkipRustDeskUpdate("1.5.0", TimeSpan.FromHours(2)),
                "a different target gets a fresh attempt");
            Assert(st.ReportablePassword() == "KeepMe_ExactValue_000001",
                "update bookkeeping leaves the credential untouched");

            Console.WriteLine("== Update outcome (success requires version + service Running + ID) ==");
            {
                var okAll = RustDeskManager.EvaluateUpdateOutcome("1.4.8", "1.4.9", "1.4.9",
                    serviceRunning: true, serviceReason: "", idBefore: "123456789", idAfter: "123456789");
                Assert(okAll.Key && okAll.Value.Contains("service running") && okAll.Value.Contains("id preserved"),
                    "correct version + preserved ID + service Running => success");
                var svcDown = RustDeskManager.EvaluateUpdateOutcome("1.4.8", "1.4.9", "1.4.9",
                    serviceRunning: false, serviceReason: "RustDesk service did not reach Running in time",
                    idBefore: "123456789", idAfter: "123456789");
                Assert(!svcDown.Key, "correct version + preserved ID + service NOT Running => FAILURE");
                Assert(svcDown.Value.Contains("did not reach Running in time") && svcDown.Value.Contains("remote access is unavailable"),
                    "service failure detail carries only the sanitized service reason + honest impact");
                Assert(!svcDown.Value.StartsWith("updated"),
                    "a service-down outcome never reads as a successful install");
                var pwProbe = RustDeskManager.GeneratePassword();
                Assert(!okAll.Value.Contains(pwProbe) && !svcDown.Value.Contains(pwProbe),
                    "no password/token material can appear in update output (composed only from version/service/id inputs)");
                Assert(!RustDeskManager.EvaluateUpdateOutcome("1.4.8", "1.4.8", "1.4.9", true, "", "1", "1").Key,
                    "version mismatch => failure regardless of service state");
                Assert(!RustDeskManager.EvaluateUpdateOutcome("1.4.8", "1.4.9", "1.4.9", true, "", "111", "222").Key,
                    "changed device ID => failure");
                Assert(RustDeskManager.EvaluateUpdateOutcome("1.4.8", "1.4.9", "1.4.9", true, "", "111", "").Key,
                    "unreadable-yet ID after an otherwise verified update => success with a note");
            }

            Console.WriteLine("== Update target-version shape (safe for filenames) ==");
            Assert(RustDeskManager.IsValidVersionShape("1.4.9"), "plain dotted version accepted");
            Assert(RustDeskManager.IsValidVersionShape("1.4.8.1"), "four-component version accepted");
            Assert(RustDeskManager.IsValidVersionShape("10.0"), "two-component version accepted");
            Assert(!RustDeskManager.IsValidVersionShape(""), "empty rejected");
            Assert(!RustDeskManager.IsValidVersionShape("1"), "single component rejected");
            Assert(!RustDeskManager.IsValidVersionShape("..\\evil"), "traversal rejected");
            Assert(!RustDeskManager.IsValidVersionShape("1.4.9\\..\\evil"), "embedded traversal rejected");
            Assert(!RustDeskManager.IsValidVersionShape("1.4.9/evil"), "path separator rejected");
            Assert(!RustDeskManager.IsValidVersionShape("1.4.9 "), "trailing whitespace rejected (rejected, not repaired)");
            Assert(!RustDeskManager.IsValidVersionShape("1.4.9;cmd"), "shell character rejected");
            Assert(!RustDeskManager.IsValidVersionShape("v1.4.9"), "prefixed version rejected");
            Assert(!RustDeskManager.IsValidVersionShape("1.4.9\n"), "control character rejected");

            Console.WriteLine("== Version equality (upgrade verification) ==");
            Assert(RustDeskManager.VersionsEqual("1.4.8", "1.4.8"), "1.4.8 == 1.4.8");
            Assert(RustDeskManager.VersionsEqual("1.4.8", "1.4.8.0"), "1.4.8 == 1.4.8.0");
            Assert(!RustDeskManager.VersionsEqual("1.4.8", "1.4.9"), "1.4.8 != 1.4.9");
            Assert(!RustDeskManager.VersionsEqual("", "1.4.8"), "unknown installed version never matches");

            Console.WriteLine("== SHA-256 pinning (wrong hash is rejected) ==");
            var tmp = Path.Combine(Path.GetTempPath(), "ewa-test-" + Guid.NewGuid().ToString("N") + ".bin");
            try
            {
                File.WriteAllText(tmp, "milepost test payload");
                var computed = ComputeSha(tmp);
                Assert(RustDeskManager.VerifyFileSha256(tmp, computed), "correct hash verifies");
                Assert(RustDeskManager.VerifyFileSha256(tmp, computed.ToLowerInvariant()),
                    "verification is case-insensitive");
                Assert(!RustDeskManager.VerifyFileSha256(tmp, new string('0', 64)), "wrong hash is rejected");
                Assert(!RustDeskManager.VerifyFileSha256(tmp, ""), "missing hash pin is rejected (never 'trust anyway')");
                File.AppendAllText(tmp, "x");   // tampered file
                Assert(!RustDeskManager.VerifyFileSha256(tmp, computed), "tampered file fails its old hash");
            }
            finally { try { File.Delete(tmp); } catch { } }
            Assert(RustDeskManager.DefaultInstallerSha256.Length == 64,
                "built-in installer pin is a full SHA-256");

            Console.WriteLine("== Passwords never reach logs / status text ==");
            var secret = RustDeskManager.GeneratePassword();
            var noisy = "error: failed running --password " + secret + " (exit 1) " + secret;
            var red = RustDeskManager.Redact(noisy, secret);
            Assert(!red.Contains(secret), "Redact strips every occurrence of the secret");
            Assert(red.Contains("***"), "redaction leaves a visible marker");
            Assert(RustDeskManager.Redact(null, secret) == "", "null text redacts to empty");
            Assert(RustDeskManager.Redact(noisy, "") == noisy, "empty secret is a no-op (no accidental mangling)");

            Console.WriteLine("== Update session gates (nothing destructive past an active session) ==");
            var hash64 = new string('a', 64);
            // Gate 1: session active BEFORE download -> postponed, download never starts.
            {
                var m = new RustDeskManager("", "");
                int downloads = 0;
                m.SessionProbe = () => true;
                m.DownloadFunc = (u, s, dest) => { downloads++; File.WriteAllText(dest, "x"); return true; };
                string d; bool post;
                var ok2 = m.TryUpdate("https://updates.test/rd.exe", hash64, "9.9.9", out d, out post);
                Assert(!ok2 && post, "pre-download session gate postpones (not a failure)");
                Assert(downloads == 0, "postponed update never downloads");
            }
            // Gate 2: session begins DURING the download -> postponed AFTER hash verify,
            // BEFORE stop-service/kill/installer. The fake installer is a text file: if the
            // flow wrongly proceeded, executing it would throw and the result would be a
            // non-postponed failure — so postponed==true proves no destructive step ran.
            {
                var m = new RustDeskManager("", "");
                int probes = 0, downloads = 0;
                string tmpInstaller = null;
                m.SessionProbe = () => (++probes) >= 2;   // false first (pre-download), true second
                m.DownloadFunc = (u, s, dest) => { downloads++; tmpInstaller = dest; File.WriteAllText(dest, "not-an-installer"); return true; };
                string d; bool post;
                var ok2 = m.TryUpdate("https://updates.test/rd.exe", hash64, "9.9.9", out d, out post);
                Assert(!ok2 && post, "post-download session gate postpones before any destructive step");
                Assert(d.Contains("became active"), "postponement reason is actionable (session became active)");
                Assert(downloads == 1 && probes == 2, "second gate runs after exactly one download");
                Assert(tmpInstaller != null && !File.Exists(tmpInstaller), "staged installer is cleaned up on postponement");
            }
            // A failed (unverifiable) download is a FAILURE, not a postponement.
            {
                var m = new RustDeskManager("", "");
                m.SessionProbe = () => false;
                m.DownloadFunc = (u, s, dest) => false;
                string d; bool post;
                var ok2 = m.TryUpdate("https://updates.test/rd.exe", hash64, "9.9.9", out d, out post);
                Assert(!ok2 && !post, "hash/download failure is a real failure (backoff applies), not a postponement");
            }
            // A malformed target version is refused before ANYTHING runs (no probe, no download).
            {
                var m = new RustDeskManager("", "");
                int probes = 0, downloads = 0;
                m.SessionProbe = () => { probes++; return false; };
                m.DownloadFunc = (u, s, dest) => { downloads++; return true; };
                string d; bool post;
                var ok2 = m.TryUpdate("https://updates.test/rd.exe", hash64, "9.9.9\\..\\evil", out d, out post);
                Assert(!ok2 && !post && probes == 0 && downloads == 0,
                    "invalid version format is refused before any probe/download (never reaches a file path)");
            }
            // Startup service recovery (provisioned branch) never rotates credentials: the
            // load-normalize path of a provisioned state keeps the exact password and applied
            // flag — recovery only touches the SERVICE, never AgentState.
            {
                var st3 = AgentState.NormalizeLoaded(new AgentState
                {
                    RustDeskPassword = "Recovered_Endpoint_Cred_1",
                    RustDeskPasswordApplied = true,
                    RustDeskProvisionStatus = "ok",
                });
                Assert(st3.RustDeskPasswordApplied && st3.RustDeskPassword == "Recovered_Endpoint_Cred_1"
                       && st3.ReportablePassword() == "Recovered_Endpoint_Cred_1",
                    "startup recovery of a provisioned endpoint keeps the credential byte-identical (no rotation)");
            }
            // Postponed-retry semantics: an attempt record blocks the same target, and
            // clearing it (what Worker does on postponement) re-allows the retry.
            {
                var st2 = new AgentState
                {
                    RustDeskUpdateAttemptVersion = "9.9.9",
                    RustDeskUpdateAttemptAtUtc = DateTime.UtcNow.ToString("o"),
                };
                Assert(st2.ShouldSkipRustDeskUpdate("9.9.9", TimeSpan.FromHours(2)), "recorded attempt backoff-blocks the same target");
                st2.RustDeskUpdateAttemptVersion = ""; st2.RustDeskUpdateAttemptAtUtc = "";   // what ClearRustDeskUpdateAttempt does
                Assert(!st2.ShouldSkipRustDeskUpdate("9.9.9", TimeSpan.FromHours(2)), "cleared attempt allows an immediate retry after postponement");
            }

            Console.WriteLine("== --get-id output parsing (stderr-immune) ==");
            Assert(RustDeskManager.ParseIdOutput("123456789\r\n") == "123456789", "plain numeric ID parses");
            Assert(RustDeskManager.ParseIdOutput("2026-07-09 10:01:02 WARN failed to read X\n123456789\n") == "123456789",
                "diagnostic lines with digits do NOT contaminate the ID");
            Assert(RustDeskManager.ParseIdOutput("my-custom-id42\n") == "my-custom-id42", "custom alphanumeric IDs survive");
            Assert(RustDeskManager.ParseIdOutput("error: cannot connect (code 5)\n") == "", "pure diagnostics yield no ID");
            Assert(RustDeskManager.ParseIdOutput("") == "", "empty output yields no ID");

            Console.WriteLine("== TOML parsing (verification read-back) ==");
            const string toml = "id = '123456789'\r\npassword = '00AbCdEfEncrypted=='\r\nsalt = 'xyz'\r\n";
            Assert(RustDeskManager.ParseTomlValue(toml, "password") == "00AbCdEfEncrypted==",
                "password value parsed from RustDesk.toml");
            Assert(RustDeskManager.ParseTomlValue(toml, "id") == "123456789", "id value parsed");
            Assert(RustDeskManager.ParseTomlValue(toml, "missing") == "", "missing key => empty");
            Assert(RustDeskManager.ParseTomlValue("", "password") == "", "empty file => empty");
            Assert(RustDeskManager.ParseTomlValue("password = \"dq\"", "password") == "dq",
                "double-quoted values parse too");

            Console.WriteLine();
            Console.WriteLine(_failed == 0
                ? "ALL " + _passed + " ASSERTIONS PASSED"
                : _failed + " FAILED / " + _passed + " passed");
            return _failed == 0 ? 0 : 1;
        }

        private static string ComputeSha(string path)
        {
            using (var sha = System.Security.Cryptography.SHA256.Create())
            using (var fs = File.OpenRead(path))
                return BitConverter.ToString(sha.ComputeHash(fs)).Replace("-", "");
        }
    }
}

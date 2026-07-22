using System;
using System.Collections;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Management;
using System.Net;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Threading;

namespace EightWest.Agent
{
    /// <summary>
    /// LAN push-deploy (Phase 5 PR 2, job_type "lan_deploy"): silently installs the Milepost
    /// agent on peer Windows machines. The portal queues the job to an ONLINE agent on the
    /// target network; this agent downloads the portal-patched MSI ONCE (ticket-authed,
    /// SHA-256 pinned) and then, per target IPv4: TCP-445 gate → copy to \\ip\admin$\Temp →
    /// remote exec via WMI Win32_Process.Create → wait for a completion marker → report an
    /// honest per-target result line.
    ///
    /// THREAT MODEL. The payload arrives over the authenticated job channel, yet every field
    /// is still validated fail-closed: a hostile or tampered job must not turn this agent
    /// into an MSI-dropper. The msi_url is pinned to https on the portal's own host (same
    /// guard as the self-updater), so even a fully forged payload can only fetch bytes the
    /// portal itself serves; the SHA-256 pin means only the exact portal-computed bytes ever
    /// install. Admin credentials travel only agent→target over the LAN (SMB/WMI), never to
    /// the portal, never to state.json, never into logs or job output.
    ///
    /// AUTH LADDER per target (see <see cref="ResolveNextAuth"/>): (1) current identity
    /// (LocalSystem presents the machine account — works on some domains), (2) payload creds
    /// when present, (3) a ONE-TIME interactive Windows credential prompt to the console
    /// user when allow_interactive permits it and a session exists. The prompt fires at most
    /// once per job; its credentials are reused for the remaining targets.
    ///
    /// CREDENTIAL HYGIENE (hard rules): creds live as char[] working copies that are
    /// Array.Clear'ed in finally blocks; they cross into BCL APIs as immutable System.String
    /// only at the exact P/Invoke/WMI boundary (unavoidable — commented at each site) and
    /// are never copied into Log.*, JobResult.Output, or any persisted state.
    ///
    /// BUDGET: per-target 20 min, whole-job cutoff at 80 min (the portal expires this job
    /// type at 90 min). 32 targets × 20 min is arithmetically impossible to reach: remaining
    /// targets are marked "skipped (budget)". Run() never throws — the worker must not crash.
    /// </summary>
    public static class LanDeployer
    {
        /// <summary>Max targets per job (payload guard, mirrors the portal's own cap).</summary>
        public const int MaxTargets = 32;
        /// <summary>Per-target budget: copy + WMI launch + msiexec completion wait.</summary>
        public static readonly TimeSpan TargetBudget = TimeSpan.FromMinutes(20);
        /// <summary>
        /// Whole-job cutoff: when this much time has elapsed, remaining targets are marked
        /// "skipped (budget)". The portal-side expiry for lan_deploy is 90 min, so the cutoff
        /// makes a 32×20min runaway (10.7 h) arithmetically impossible. Worst case a target
        /// STARTING at 79:59 can poll until 99:59, but a real msiexec takes 1–2 min — the
        /// 10-min margin absorbs the common case. (A hung msiexec past the portal expiry is
        /// reported honestly as a timeout either way.)
        /// </summary>
        public static readonly TimeSpan JobBudget = TimeSpan.FromMinutes(80);
        /// <summary>How long the one-time credential prompt waits for the console user.</summary>
        public const int PromptTimeoutMs = 3 * 60 * 1000;

        private const int TcpGateMs = 1000;          // connectivity gate per target (spec: 1 s)
        private const int ExitPollMs = 5000;         // completion-marker poll interval
        private const int DownloadTimeoutMs = 120000; // Updater parity

        // Remote staging names (pushed to \\ip\admin$\Temp\). admin$ IS %SystemRoot%
        // (C:\Windows on every supported Windows), so the UNC path and the in-guest
        // C:\Windows\Temp\ path below denote the same directory.
        private const string RemoteMsiName = "milepost-agent-push.msi";
        private const string RemoteCmdName = "milepost-agent-push.cmd";
        private const string RemoteExitName = "milepost-agent-push.exit";
        private const string RemoteWindowsDir = @"C:\Windows\Temp\";

        // Runs ON the target (so %SystemRoot% expands there). start /wait is REQUIRED:
        // msiexec is a GUI-subsystem binary, so a bare invocation returns to cmd immediately
        // and the exit marker would capture cmd's code, not the install result.
        private const string RemoteCmdContent =
            "@echo off\r\n" +
            "start /wait \"\" msiexec /i \"%SystemRoot%\\Temp\\milepost-agent-push.msi\" /qn /norestart\r\n" +
            "echo %ERRORLEVEL%> \"%SystemRoot%\\Temp\\milepost-agent-push.exit\"\r\n";

        // Set once by Worker (after Config.Load) — the msi_url host pin is checked against it.
        private static string _portalUrl;

        /// <summary>
        /// House-init parity with LanScanner/WingetManager. tokenProvider is accepted but
        /// deliberately NOT stored: the only authenticated fetch this manager makes (the
        /// patched MSI) uses the short-lived Milepost-Install ticket, and the job result is
        /// POSTed by the Worker — the long-lived agent bearer token has no business here
        /// (least privilege; see the comment at the download).
        /// </summary>
        public static void Init(string portalUrl, Func<string> tokenProvider)
        {
            _portalUrl = portalUrl;
        }

        /* ================= public types (test seams) ================= */

        /// <summary>Validated job payload. Credentials are char[] working copies (see hygiene rules).</summary>
        public class DeployPayload
        {
            public List<string> Targets = new List<string>();   // valid IPv4 only, order preserved
            public string MsiUrl = "";
            public string MsiTicket = "";
            public string Sha256 = "";                          // normalized lowercase 64-hex
            public char[] CredUser;                             // null when the payload carried no creds
            public char[] CredPass;
            public bool AllowInteractive;

            /// <summary>Zero the credential working copies (finally-block use; never logged/persisted).</summary>
            public void ClearCreds()
            {
                if (CredUser != null) { Array.Clear(CredUser, 0, CredUser.Length); CredUser = null; }
                if (CredPass != null) { Array.Clear(CredPass, 0, CredPass.Length); CredPass = null; }
            }
        }

        /// <summary>Per-target outcome category — BuildOutput counts by this.</summary>
        public enum OutcomeKind { Installed, AuthFailed, SmbUnreachable, Invalid, Failed, Skipped }

        /// <summary>One per-target result: the IP plus a human outcome line. Never carries secrets.</summary>
        public class TargetOutcome
        {
            public string Ip;
            public OutcomeKind Kind;
            public string Detail;
            public TargetOutcome(string ip, OutcomeKind kind, string detail) { Ip = ip; Kind = kind; Detail = detail; }
        }

        /// <summary>The auth-ladder rungs, in order.</summary>
        public enum AuthMode { Identity, Creds, Interactive, GiveUp }

        /// <summary>Job-wide interactive-prompt state (prompt ONCE per job; reuse the creds after).</summary>
        private class PromptContext
        {
            public bool Attempted;    // the one-time prompt has fired (success or cancel)
            public bool Cancelled;    // the user cancelled / it timed out — never prompt again this job
            public char[] User;       // prompted creds; REPLACE payload creds for the rest of the job
            public char[] Pass;       //   (the operator typed them because the stored ones presumably failed)
            public void Clear()
            {
                if (User != null) { Array.Clear(User, 0, User.Length); User = null; }
                if (Pass != null) { Array.Clear(Pass, 0, Pass.Length); Pass = null; }
            }
        }

        /* ================= entry point ================= */

        /// <summary>
        /// Run a lan_deploy job. Validates the payload (fail closed), downloads+verifies the
        /// MSI once, then works the targets in order within the budget. NEVER throws; output
        /// is a summary line followed by one honest line per target — no credentials, ever.
        /// </summary>
        public static JobResult Run(string payloadJson)
        {
            DeployPayload payload = null;
            var prompt = new PromptContext();
            try
            {
                // 1) Parse + validate. Any structural failure = an honest job failure, no I/O.
                List<string> invalid;
                string error;
                if (!TryParsePayload(payloadJson, _portalUrl, out payload, out invalid, out error))
                {
                    Log.Warn("lan_deploy: rejected payload: " + error);
                    return Fail(error);
                }

                // 2) Download ONCE (or reuse the hash-matching cache from a previous job).
                string msiPath;
                if (!EnsureMsi(payload, out msiPath, out error))
                {
                    Log.Warn("lan_deploy: " + error);
                    return Fail(error);
                }

                // 3) Per target, in order. The 80-min cutoff marks the rest "skipped (budget)".
                var outcomes = new List<TargetOutcome>();
                var startedUtc = DateTime.UtcNow;
                var cut = false;
                foreach (var ip in payload.Targets)
                {
                    if (cut || JobBudgetExceeded(startedUtc, DateTime.UtcNow))
                    {
                        outcomes.Add(new TargetOutcome(ip, OutcomeKind.Skipped, "skipped (budget)"));
                        cut = true;
                        continue;
                    }
                    var oc = DeployToTarget(ip, payload, msiPath, prompt);
                    outcomes.Add(oc);
                    Log.Info("lan_deploy " + oc.Ip + ": " + oc.Detail);   // IPs + outcomes only — no secrets
                }
                // Format-invalid entries were rejected before any network I/O; list them last, honestly.
                foreach (var ip in invalid)
                    outcomes.Add(new TargetOutcome(ip, OutcomeKind.Invalid, "invalid target (not IPv4)"));

                var output = BuildOutput(outcomes);
                Log.Info(output.Split('\n')[0]);
                // Success = at least one target verifiably installed; 0-for-N is a real failure
                // the portal should surface as "error" so an admin looks at the per-target lines.
                var ok = outcomes.Any(o => o.Kind == OutcomeKind.Installed);
                return new JobResult { Success = ok, ExitCode = ok ? 0 : 1, Output = output };
            }
            catch (Exception ex)
            {
                // Contract: a deploy failure must NEVER crash the worker. Log + honest summary.
                Log.Warn("lan_deploy failed: " + ex.Message);
                return new JobResult { Success = false, ExitCode = -1, Output = "lan_deploy error: " + ex.Message };
            }
            finally
            {
                // Credential hygiene: zero every char[] working copy, whatever happened above.
                payload?.ClearCreds();
                prompt.Clear();
            }
        }

        private static JobResult Fail(string error) =>
            new JobResult { Success = false, ExitCode = 1, Output = "lan_deploy: " + error };

        /* ================= pure seams (unit-tested; no network/SMB/WMI) ================= */

        /// <summary>
        /// Parse + validate the payload JSON. Fails CLOSED on any structural problem: bad
        /// JSON, targets not an array of 1..<see cref="MaxTargets"/> strings (non-IPv4
        /// strings are skipped honestly into <paramref name="invalidTargets"/>, not fatal),
        /// msi_url not https on the pinned portal host (same guard as the self-updater),
        /// missing ticket, non-64-hex sha256, malformed creds. allow_interactive is strict-
        /// bool: anything else reads as FALSE because prompting a human is the sensitive
        /// rung — fail closed toward never prompting. Never throws.
        /// </summary>
        public static bool TryParsePayload(string json, string portalUrl,
            out DeployPayload payload, out List<string> invalidTargets, out string error)
        {
            payload = null;
            invalidTargets = new List<string>();
            error = "";

            Dictionary<string, object> d;
            try { d = new System.Web.Script.Serialization.JavaScriptSerializer().Deserialize<Dictionary<string, object>>(json ?? ""); }
            // NOTE: the serializer's own message is deliberately NOT echoed — it quotes the
            // offending input, and the payload may carry the ticket/creds (hygiene rules).
            catch { error = "invalid payload JSON"; return false; }
            if (d == null) { error = "payload must be a JSON object"; return false; }

            // targets — object[]/ArrayList depending on the serializer; a bare string is NOT
            // an array (string is IEnumerable, so check that first).
            var tObj = d.GetValueOrDefaultSafe("targets");
            if (tObj == null || tObj is string || !(tObj is IEnumerable))
            { error = "'targets' must be an array of 1-" + MaxTargets + " IPv4 strings"; return false; }
            var raw = new List<object>();
            foreach (var item in (IEnumerable)tObj) raw.Add(item);
            if (raw.Count < 1 || raw.Count > MaxTargets)
            { error = "'targets' must contain 1-" + MaxTargets + " entries (got " + raw.Count + ")"; return false; }
            var targets = new List<string>();
            foreach (var item in raw)
            {
                var s = item as string;
                if (s == null) { error = "'targets' entries must be strings"; return false; }
                s = s.Trim();
                if (LanScanner.IsIpv4(s)) targets.Add(s); else invalidTargets.Add(s);
            }
            if (targets.Count == 0)
            { error = "no valid IPv4 targets (all " + invalidTargets.Count + " entries invalid)"; return false; }

            // msi_url — https on the pinned portal host ONLY (fail closed; an unparseable
            // portal URL refuses everything). This is what confines a forged payload to bytes
            // the portal itself serves.
            var msiUrl = Str(d, "msi_url");
            if (msiUrl == "") { error = "'msi_url' is required"; return false; }
            if (!UpdateGuards.IsAllowedUpdateUrl(msiUrl, portalUrl))
            { error = "'msi_url' must be an https URL on the portal host"; return false; }

            var ticket = Str(d, "msi_ticket");
            if (ticket == "") { error = "'msi_ticket' is required"; return false; }

            var sha = Str(d, "sha256");
            if (!IsSha256Hex(sha)) { error = "'sha256' must be 64 hex characters"; return false; }

            // creds (optional) — {username: non-empty string, password: string}. Convert to
            // char[] working copies here; the payload JSON string itself is the portal's copy
            // (System.String is immutable — we cannot zero it; we guarantee instead: no copies
            // into logs/output/state, and every char[] we made is Array.Clear'ed in Run's finally).
            char[] cu = null, cp = null;
            var credsObj = d.GetValueOrDefaultSafe("creds");
            if (credsObj != null)
            {
                var cd = credsObj as Dictionary<string, object>;
                if (cd == null) { error = "'creds' must be an object {username,password}"; return false; }
                var u = Str(cd, "username").Trim();
                var pw = cd.GetValueOrDefaultSafe("password") as string;
                if (u == "") { error = "'creds.username' must be a non-empty string"; return false; }
                if (pw == null) { error = "'creds.password' must be a string"; return false; }
                cu = u.ToCharArray();
                cp = pw.ToCharArray();
            }

            // allow_interactive (optional) — strict bool (see the header rule above).
            var ai = d.GetValueOrDefaultSafe("allow_interactive");
            var allowInteractive = ai is bool && (bool)ai;

            payload = new DeployPayload
            {
                Targets = targets,
                MsiUrl = msiUrl,
                MsiTicket = ticket,
                Sha256 = sha.ToLowerInvariant(),
                CredUser = cu,
                CredPass = cp,
                AllowInteractive = allowInteractive,
            };
            return true;
        }

        /// <summary>64-hex SHA-256 shape (either case).</summary>
        public static bool IsSha256Hex(string s)
        {
            if (string.IsNullOrEmpty(s) || s.Length != 64) return false;
            foreach (var c in s)
                if (!((c >= '0' && c <= '9') || (c >= 'a' && c <= 'f') || (c >= 'A' && c <= 'F')))
                    return false;
            return true;
        }

        /// <summary>
        /// AuthResolver — the pure per-target auth decision table. Order: identity → creds →
        /// interactive-prompt → giveup. Inputs are the ladder state so far; the interactive
        /// rung additionally requires allow_interactive AND a console session. Prompt-once is
        /// enforced by the caller (a cancelled prompt flips allowInteractive off for the rest
        /// of the job, which drives this table to GiveUp).
        /// </summary>
        public static AuthMode ResolveNextAuth(bool identityFailed, bool hasCreds, bool credsFailed,
            bool allowInteractive, bool consoleUserPresent)
        {
            if (!identityFailed) return AuthMode.Identity;
            if (hasCreds && !credsFailed) return AuthMode.Creds;
            if (allowInteractive && consoleUserPresent) return AuthMode.Interactive;
            return AuthMode.GiveUp;
        }

        /// <summary>Whole-job cutoff: elapsed &gt;= <see cref="JobBudget"/> (pure; tests pin the boundary).</summary>
        public static bool JobBudgetExceeded(DateTime startedUtc, DateTime nowUtc) =>
            nowUtc - startedUtc >= JobBudget;

        /// <summary>0 and 3010 (success, reboot required) both count as installed.</summary>
        public static OutcomeKind KindForExitCode(int code) =>
            (code == 0 || code == 3010) ? OutcomeKind.Installed : OutcomeKind.Failed;

        /// <summary>The honest per-target line for an msiexec exit code (-1 = unreadable marker).</summary>
        public static string DetailForExitCode(int code)
        {
            if (code == 0) return "installed (exit 0)";
            if (code == 3010) return "installed (exit 3010, reboot required)";
            if (code < 0) return "completion marker unreadable";
            return "msiexec exit " + code;
        }

        /// <summary>
        /// Compose the auth-failure line from exactly which rungs were tried, e.g.
        /// "auth failed (identity+creds+prompt cancelled)". Pure — tests pin the shapes.
        /// </summary>
        public static string AuthFailedDetail(bool identity, bool creds, bool promptCreds, bool promptCancelled)
        {
            var parts = new List<string>();
            if (identity) parts.Add("identity");
            if (creds) parts.Add("creds");
            if (promptCreds) parts.Add("prompt creds");
            if (promptCancelled) parts.Add("prompt cancelled");
            return "auth failed (" + string.Join("+", parts) + ")";
        }

        /// <summary>
        /// Render the job output: one summary line, then one "ip: outcome" line per target.
        /// Composed ONLY from target IPs + outcome details — no credential can ever appear
        /// (tested with a sentinel secret in scope). Worst case 32 lines ≈ 2.5 KB, far under
        /// the 1 MB job-output cap.
        /// </summary>
        public static string BuildOutput(List<TargetOutcome> outcomes)
        {
            var list = outcomes ?? new List<TargetOutcome>();
            int installed = list.Count(o => o.Kind == OutcomeKind.Installed);
            int auth = list.Count(o => o.Kind == OutcomeKind.AuthFailed);
            int smb = list.Count(o => o.Kind == OutcomeKind.SmbUnreachable);
            int invalid = list.Count(o => o.Kind == OutcomeKind.Invalid);
            int failed = list.Count(o => o.Kind == OutcomeKind.Failed);
            int skipped = list.Count(o => o.Kind == OutcomeKind.Skipped);

            var parts = new List<string>();
            if (installed > 0) parts.Add(installed + " installed");
            if (auth > 0) parts.Add(auth + " auth-failed");
            if (smb > 0) parts.Add(smb + " smb-unreachable");
            if (invalid > 0) parts.Add(invalid + " invalid");
            if (failed > 0) parts.Add(failed + " failed");
            if (skipped > 0) parts.Add(skipped + " skipped (budget)");
            var summary = "lan_deploy: " + (parts.Count > 0 ? string.Join(", ", parts) : "0 installed")
                        + " of " + list.Count + " targets";

            var sb = new StringBuilder(summary);
            foreach (var o in list)
                sb.Append('\n').Append(o.Ip).Append(": ").Append(o.Detail);
            return sb.ToString();
        }

        /* ================= download (Updater pattern, ticket-authed) ================= */

        /// <summary>
        /// Fetch the patched MSI to %ProgramData%\8WestIT\Agent\deploy\agent-push.msi and
        /// verify it against the payload's SHA-256. A cached file from a PREVIOUS job that
        /// already matches the pin is reused (idempotent re-runs — the sha differs whenever
        /// the portal patched a different enrollment key, so reuse is exact). A hash mismatch
        /// fails the WHOLE job: the patched bytes must match what the portal computed, or
        /// something tampered in transit/server-side and installing it would be worse than
        /// doing nothing. Partials are deleted on any failure. Never throws.
        /// </summary>
        private static bool EnsureMsi(DeployPayload p, out string msiPath, out string error)
        {
            msiPath = ""; error = "";
            try
            {
                var dir = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
                                       "8WestIT", "Agent", "deploy");
                Directory.CreateDirectory(dir);
                var msi = Path.Combine(dir, "agent-push.msi");
                var partial = msi + ".partial";

                if (File.Exists(msi) && Sha256Of(msi) == p.Sha256)
                {
                    Log.Info("lan_deploy: cached MSI matches the pinned SHA-256; skipping download.");
                    msiPath = msi;
                    return true;
                }

                // Raw HttpWebRequest (ApiClient is JSON-only; HttpClient is not referenced —
                // Updater parity). AUTH HEADER: "Milepost-Install <ticket>", NEVER the agent
                // bearer token — least privilege: the ticket is the narrower credential
                // (short-lived, single-purpose), so a leaky endpoint/proxy/log cannot turn it
                // into API access. AllowAutoRedirect=false: the portal serves the bytes
                // directly, so no redirect is legitimate and a 3xx must not carry the ticket
                // header to a foreign host.
                ServicePointManager.SecurityProtocol |= SecurityProtocolType.Tls12;
                var req = (HttpWebRequest)WebRequest.Create(p.MsiUrl);
                req.Method = "GET";
                req.Timeout = DownloadTimeoutMs;
                req.ReadWriteTimeout = DownloadTimeoutMs;
                req.UserAgent = "EightWestAgent/" + Worker.Version;
                req.AllowAutoRedirect = false;   // never follow redirects on an authenticated download
                req.Headers["Authorization"] = "Milepost-Install " + p.MsiTicket;

                long declared;
                using (var resp = (HttpWebResponse)req.GetResponse())
                {
                    int code = (int)resp.StatusCode;
                    if (code >= 300 && code < 400)
                    { error = "download refused a redirect (HTTP " + code + ")"; return false; }
                    declared = resp.ContentLength;   // -1 when the server omits it
                    using (var rs = resp.GetResponseStream())
                    using (var fs = new FileStream(partial, FileMode.Create, FileAccess.Write, FileShare.None))
                    {
                        if (rs == null) { error = "download failed (empty response stream)"; return false; }
                        rs.CopyTo(fs);
                    }
                }

                // Truncation check BEFORE hashing (dropped connection / intercepting proxy).
                long onDisk;
                try { onDisk = new FileInfo(partial).Length; } catch { onDisk = -1; }
                if (declared > 0 && onDisk != declared)
                {
                    error = "truncated download (declared " + declared + " bytes, got " + onDisk + ")";
                    try { File.Delete(partial); } catch { }
                    return false;
                }

                var actual = Sha256Of(partial);
                if (actual != p.Sha256)
                {
                    error = "SHA-256 mismatch (expected " + p.Sha256 + ", got " + actual + "); refusing to install";
                    try { File.Delete(partial); } catch { }
                    return false;
                }

                try { if (File.Exists(msi)) File.Delete(msi); } catch { }
                File.Move(partial, msi);
                Log.Info("lan_deploy: MSI downloaded and verified (sha256 " + actual + ").");
                msiPath = msi;
                return true;
            }
            catch (Exception ex)
            {
                // Transport/HTTP failures land here (a 3xx is a normal response, handled above).
                // Delete any partial so a future job's cache check can never pick up torn bytes.
                error = "download failed: " + ex.Message;
                try
                {
                    var leftover = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
                                                "8WestIT", "Agent", "deploy", "agent-push.msi.partial");
                    if (File.Exists(leftover)) File.Delete(leftover);
                }
                catch { }
                return false;
            }
        }

        private static string Sha256Of(string path)
        {
            try
            {
                using (var fs = File.OpenRead(path))
                using (var sha = SHA256.Create())
                    return BitConverter.ToString(sha.ComputeHash(fs)).Replace("-", "").ToLowerInvariant();
            }
            catch { return ""; }   // unreadable => never equals a real pin => treated as absent
        }

        /* ================= per-target deploy (network-touching; untested by design) ================= */

        /// <summary>
        /// Work one target through the auth ladder: identity → payload creds → one-time
        /// interactive prompt → giveup. The prompt fires at most once per JOB (shared
        /// <see cref="PromptContext"/>); its creds are reused for later targets. Every return
        /// is an honest per-target outcome line.
        /// </summary>
        private static TargetOutcome DeployToTarget(string ip, DeployPayload payload, string msiPath, PromptContext prompt)
        {
            // (a) Connectivity gate: no SMB listener => don't burn the auth ladder at all.
            if (!TcpOpen(ip, 445, TcpGateMs))
                return new TargetOutcome(ip, OutcomeKind.SmbUnreachable, "smb unreachable");

            bool identityFailed = false, credsFailed = false;
            bool credsAttempted = false, promptCredsAttempted = false;

            while (true)
            {
                // Prompted creds (once obtained) REPLACE payload creds for the rest of the job.
                var effUser = prompt.User ?? payload.CredUser;
                var effPass = prompt.Pass ?? payload.CredPass;
                var mode = ResolveNextAuth(identityFailed, effUser != null, credsFailed,
                                           payload.AllowInteractive && !prompt.Cancelled, ConsoleUserPresent());
                if (mode == AuthMode.GiveUp)
                    return new TargetOutcome(ip, OutcomeKind.AuthFailed,
                        AuthFailedDetail(true, credsAttempted, promptCredsAttempted, prompt.Cancelled));

                if (mode == AuthMode.Interactive)
                {
                    // Prompt ONCE per job: if it already fired (success => creds would be in
                    // effUser and the Creds rung would have caught them; cancel => Cancelled
                    // gate above), this rung is exhausted.
                    if (prompt.Attempted)
                        return new TargetOutcome(ip, OutcomeKind.AuthFailed,
                            AuthFailedDetail(true, credsAttempted, promptCredsAttempted, prompt.Cancelled));
                    prompt.Attempted = true;
                    Log.Info("lan_deploy: requesting one-time admin credentials from the console user (job allows interactive).");
                    char[] pu, pp;
                    if (!TryPromptForCreds(out pu, out pp))
                    {
                        prompt.Cancelled = true;   // give up auth for the remaining targets too — no per-target nagging
                        continue;
                    }
                    prompt.User = pu; prompt.Pass = pp;
                    var pr = AttemptInstall(ip, true, pu, pp, msiPath);
                    if (pr.Kind != OutcomeKind.AuthFailed) return pr;
                    promptCredsAttempted = true; credsFailed = true;
                    continue;
                }

                bool useCreds = mode == AuthMode.Creds;
                var res = AttemptInstall(ip, useCreds, useCreds ? effUser : null, useCreds ? effPass : null, msiPath);
                if (res.Kind != OutcomeKind.AuthFailed) return res;
                if (useCreds) { credsFailed = true; credsAttempted = true; }
                else identityFailed = true;
            }
        }

        /// <summary>
        /// One install attempt under one auth context: (optionally) open an SMB session as the
        /// supplied user, stage MSI + driver .cmd in \\ip\admin$\Temp, launch via WMI, wait for
        /// the exit marker, clean up the staged files. Access-denied ANYWHERE in the chain
        /// yields AuthFailed (the ladder advances); anything else is an honest Failed line.
        /// </summary>
        private static TargetOutcome AttemptInstall(string ip, bool useCreds, char[] user, char[] pass, string localMsi)
        {
            var share = "\\\\" + ip + "\\admin$";
            var unc = share + "\\Temp\\";
            var remoteMsi = unc + RemoteMsiName;
            var remoteCmd = unc + RemoteCmdName;
            var remoteExit = unc + RemoteExitName;
            bool connected = false;
            try
            {
                if (useCreds)
                {
                    // WNetAddConnection2 chosen over WindowsIdentity.Impersonate: one API buys
                    // exactly this use case (an SMB session to the share as the supplied user)
                    // without a LogonUser(NEW_CREDENTIALS) dance, and without a process-wide
                    // impersonation context that the WMI path below would then silently inherit.
                    // WMI gets its own credential channel (ConnectionOptions), so the two
                    // transports authenticate independently. The char[] -> string conversion
                    // here is an unavoidable immutable-string API boundary; the copy is kept
                    // to these locals, never logged, and GC-collected.
                    int rc = WNetConnect(share, new string(user), new string(pass));
                    if (rc != 0)
                        return new TargetOutcome(ip,
                            IsSmbAuthError(rc) ? OutcomeKind.AuthFailed : OutcomeKind.Failed,
                            "smb connect failed (win32 " + rc + ")");
                    connected = true;
                }

                // Stage. Remove any STALE exit marker FIRST — a leftover from a previous
                // attempt would fake instant completion in the wait loop below.
                try { File.Delete(remoteExit); } catch { }
                File.Copy(localMsi, remoteMsi, overwrite: true);
                File.WriteAllText(remoteCmd, RemoteCmdContent);

                // WMI-first exec: no service binary to install/clean up on the target. The
                // schtasks fallback was considered and SKIPPED: remote schtasks traverses the
                // same RPC/DCOM auth surface as WMI (a WMI auth failure predicts a schtasks
                // failure), and /P would place the password on a local process command line —
                // a credential-hygiene regression for near-zero reachability gain.
                string wmiError;
                var wr = WmiCreateProcess(ip, "cmd.exe /c " + RemoteWindowsDir + RemoteCmdName,
                                          useCreds, user, pass, out wmiError);
                if (wr == WmiResult.AuthFailed) return new TargetOutcome(ip, OutcomeKind.AuthFailed, "");
                if (wr == WmiResult.Failed)
                    return new TargetOutcome(ip, OutcomeKind.Failed, "wmi exec failed (" + Short(wmiError) + ")");

                // Wait for the completion marker the .cmd writes when msiexec returns
                // (per-target budget). Absence at the deadline is reported honestly — the
                // portal can still correlate the machine if it enrolls late.
                var deadline = DateTime.UtcNow.Add(TargetBudget);
                while (DateTime.UtcNow < deadline && !File.Exists(remoteExit))
                    Thread.Sleep(ExitPollMs);
                if (!File.Exists(remoteExit))
                    return new TargetOutcome(ip, OutcomeKind.Failed,
                        "timeout after " + (int)TargetBudget.TotalMinutes + " min (no completion marker; check enrollment)");

                int code = ReadExitCode(remoteExit);
                return new TargetOutcome(ip, KindForExitCode(code), DetailForExitCode(code));
            }
            catch (Exception ex)
            {
                if (IsAccessDenied(ex)) return new TargetOutcome(ip, OutcomeKind.AuthFailed, "");
                return new TargetOutcome(ip, OutcomeKind.Failed, "copy/exec failed (" + Short(ex.Message) + ")");
            }
            finally
            {
                // Leave NOTHING behind on the target: the staged MSI is the PATCHED installer
                // carrying a real enrollment key — it must not linger in a temp directory.
                try { File.Delete(remoteMsi); } catch { }
                try { File.Delete(remoteCmd); } catch { }
                try { File.Delete(remoteExit); } catch { }
                if (connected) try { WNetCancelConnection2(share, 0, true); } catch { }
            }
        }

        /// <summary>Same 1-shot TCP connect primitive as LanScanner's (private copy; PR-1 file untouched).</summary>
        private static bool TcpOpen(string ip, int port, int timeoutMs)
        {
            try
            {
                using (var c = new TcpClient())
                {
                    var ar = c.BeginConnect(ip, port, null, null);
                    if (!ar.AsyncWaitHandle.WaitOne(timeoutMs))
                    {
                        try { c.Close(); } catch { }   // abort the pending connect; never leak it
                        return false;
                    }
                    c.EndConnect(ar);
                    return true;
                }
            }
            catch { return false; }
        }

        private static int ReadExitCode(string path)
        {
            try
            {
                int code;
                return int.TryParse(File.ReadAllText(path).Trim(), out code) ? code : -1;
            }
            catch { return -1; }
        }

        private static bool IsAccessDenied(Exception ex)
        {
            if (ex is UnauthorizedAccessException) return true;
            if (ex.HResult == unchecked((int)0x80070005)) return true;   // E_ACCESSDENIED (DCOM/WMI)
            return IsSmbAuthError(ex.HResult & 0xFFFF);                  // .NET wraps Win32 as 0x8007xxxx
        }

        /// <summary>Win32 codes that mean "the credentials were rejected" (vs. transport problems).</summary>
        private static bool IsSmbAuthError(int win32)
        {
            switch (win32)
            {
                case 5:     // ERROR_ACCESS_DENIED
                case 1326:  // ERROR_LOGON_FAILURE (bad user/password)
                case 1327:  // ERROR_ACCOUNT_RESTRICTION
                case 1331:  // ERROR_ACCOUNT_DISABLED
                case 1907:  // ERROR_PASSWORD_MUST_CHANGE
                case 1909:  // ERROR_ACCOUNT_LOCKED_OUT
                    return true;
                default: return false;
            }
        }

        /// <summary>One-line, length-capped exception text for honest output lines.</summary>
        private static string Short(string msg)
        {
            var s = (msg ?? "").Replace('\r', ' ').Replace('\n', ' ').Trim();
            return s.Length <= 80 ? s : s.Substring(0, 80) + "...";
        }

        private static string Str(Dictionary<string, object> r, string k) =>
            r != null && r.ContainsKey(k) && r[k] != null ? r[k].ToString() : "";

        /* ================= SMB session (WNet) ================= */

        private const int RESOURCETYPE_DISK = 0x1;

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct NETRESOURCE
        {
            public int dwScope;
            public int dwType;
            public int dwDisplayType;
            public int dwUsage;
            public string lpLocalName;
            public string lpRemoteName;
            public string lpComment;
            public string lpProvider;
        }

        [DllImport("mpr.dll", CharSet = CharSet.Unicode)]
        private static extern int WNetAddConnection2(ref NETRESOURCE lpNetResource, string lpPassword, string lpUsername, int dwFlags);

        [DllImport("mpr.dll", CharSet = CharSet.Unicode)]
        private static extern int WNetCancelConnection2(string lpName, int dwFlags, bool fForce);

        /// <summary>Open an SMB session to the share as the given user. Returns a Win32 code (0 = ok).</summary>
        private static int WNetConnect(string share, string username, string password)
        {
            var nr = new NETRESOURCE { dwType = RESOURCETYPE_DISK, lpRemoteName = share };
            int rc = WNetAddConnection2(ref nr, password, username, 0);
            if (rc == 1219)
            {
                // ERROR_SESSION_CREDENTIAL_CONFLICT: this PROCESS already holds a connection
                // to the same server under different credentials (e.g. the failed identity
                // attempt's null session). The conflict is per-process, so dropping OUR
                // connection and retrying once is safe and self-contained.
                WNetCancelConnection2(share, 0, true);
                rc = WNetAddConnection2(ref nr, password, username, 0);
            }
            return rc;
        }

        /* ================= remote exec (WMI) ================= */

        private enum WmiResult { Success, AuthFailed, Failed }

        /// <summary>
        /// Launch a process on the target via Win32_Process.Create and return once CREATED
        /// (completion is tracked separately via the exit marker file). WMI-first because it
        /// leaves no service binary or task behind on the target. With creds, ConnectionOptions
        /// carries them (the immutable-string boundary noted in AttemptInstall); without, the
        /// machine's current identity goes on the wire (LocalSystem => DOMAIN\HOST$).
        /// </summary>
        private static WmiResult WmiCreateProcess(string ip, string commandLine, bool useCreds,
            char[] user, char[] pass, out string error)
        {
            error = "";
            try
            {
                ManagementScope scope;
                if (useCreds)
                {
                    var opts = new ConnectionOptions
                    {
                        Username = new string(user),
                        Password = new string(pass),
                        Impersonation = ImpersonationLevel.Impersonate,
                        Authentication = AuthenticationLevel.PacketPrivacy,
                        EnablePrivileges = true,
                    };
                    scope = new ManagementScope("\\\\" + ip + "\\root\\cimv2", opts);
                }
                else
                {
                    scope = new ManagementScope("\\\\" + ip + "\\root\\cimv2");
                }
                scope.Connect();

                using (var cls = new ManagementClass(scope, new ManagementPath("Win32_Process"), null))
                {
                    var inParams = cls.GetMethodParameters("Create");
                    inParams["CommandLine"] = commandLine;
                    var outParams = cls.InvokeMethod("Create", inParams, null);
                    uint ret = Convert.ToUInt32(outParams["ReturnValue"]);
                    if (ret != 0) { error = "Win32_Process.Create returned " + ret; return WmiResult.Failed; }
                    return WmiResult.Success;
                }
            }
            catch (ManagementException mex)
            {
                error = mex.Message;
                return mex.ErrorCode == ManagementStatus.AccessDenied ? WmiResult.AuthFailed : WmiResult.Failed;
            }
            catch (Exception ex)
            {
                error = ex.Message;
                // E_ACCESSDENIED => the ladder advances; 0x800706BA (RPC unavailable) and
                // friends are honest transport failures, not auth.
                return IsAccessDenied(ex) ? WmiResult.AuthFailed : WmiResult.Failed;
            }
        }

        /* ================= one-time interactive credential prompt ================= */

        /// <summary>True when a user is logged in at the physical console (prompt rung possible).</summary>
        private static bool ConsoleUserPresent()
        {
            try { return WTSGetActiveConsoleSessionId() != INVALID_SESSION; } catch { return false; }
        }

        /// <summary>
        /// Raise the one-time Windows credential prompt as the console user and read
        /// "username\npassword" back over a redirected pipe (3-min cap). The flow: this
        /// service (LocalSystem) asks WTS for the console session's token, duplicates it, and
        /// CreateProcessAsUser launches OUR OWN exe in "credprompt" mode on the user's
        /// desktop — the standard supported way for a service to show UI to a user. The
        /// credentials cross only child->service through the anonymous pipe: they are never
        /// written to disk, never logged, never persisted — and the char[] copies are zeroed
        /// by the caller's finally. Cancel/timeout => false (the job gives up auth honestly).
        /// </summary>
        private static bool TryPromptForCreds(out char[] user, out char[] pass)
        {
            user = null; pass = null;
            IntPtr hToken = IntPtr.Zero, hDup = IntPtr.Zero, hRead = IntPtr.Zero, hWrite = IntPtr.Zero;
            PROCESS_INFORMATION pi = default;
            try
            {
                uint session = WTSGetActiveConsoleSessionId();
                if (session == INVALID_SESSION) return false;   // nobody at the console
                if (!WTSQueryUserToken(session, out hToken))
                { Log.Warn("lan_deploy: WTSQueryUserToken failed (win32 " + Marshal.GetLastWin32Error() + ")."); return false; }
                if (!DuplicateTokenEx(hToken, TOKEN_ALL_ACCESS, IntPtr.Zero, SecurityImpersonation, TokenPrimary, out hDup))
                { Log.Warn("lan_deploy: DuplicateTokenEx failed (win32 " + Marshal.GetLastWin32Error() + ")."); return false; }

                // Anonymous pipe: the child inherits the WRITE end as its stdout; our READ end
                // is marked non-inherited so nothing else can hold it open.
                var sa = new SECURITY_ATTRIBUTES { nLength = Marshal.SizeOf(typeof(SECURITY_ATTRIBUTES)), bInheritHandle = true };
                if (!CreatePipe(out hRead, out hWrite, ref sa, 0)) return false;
                SetHandleInformation(hRead, HANDLE_FLAG_INHERIT, 0);

                var si = new STARTUPINFO();
                si.cb = Marshal.SizeOf(typeof(STARTUPINFO));
                si.lpDesktop = "winsta0\\default";   // the prompt must render on the user's desktop
                si.dwFlags = STARTF_USESTDHANDLES;
                si.hStdInput = GetStdHandle(STD_INPUT_HANDLE);
                si.hStdOutput = hWrite;
                si.hStdError = hWrite;

                var exe = Process.GetCurrentProcess().MainModule.FileName;
                if (!CreateProcessAsUser(hDup, null, "\"" + exe + "\" credprompt", IntPtr.Zero, IntPtr.Zero,
                        true, CREATE_NO_WINDOW, IntPtr.Zero, null, ref si, out pi))
                { Log.Warn("lan_deploy: CreateProcessAsUser failed (win32 " + Marshal.GetLastWin32Error() + ")."); return false; }

                // Our copy of the write end must close so the reader sees EOF once the child exits.
                CloseHandle(hWrite); hWrite = IntPtr.Zero;

                // 3-minute cap: an ignored prompt must not stall the job. On timeout the child
                // is killed — its pipe handle then closes, so the drain below always ends.
                if (WaitForSingleObject(pi.hProcess, PromptTimeoutMs) != 0)
                {
                    TerminateProcess(pi.hProcess, 1);
                    Log.Warn("lan_deploy: credential prompt timed out after " + (PromptTimeoutMs / 60000) + " minutes.");
                    DrainPipe(hRead, 5000);
                    return false;
                }
                uint exitCode = 1;
                GetExitCodeProcess(pi.hProcess, out exitCode);
                var text = DrainPipe(hRead, 10000);
                if (exitCode != 0 || text == null)
                { Log.Info("lan_deploy: credential prompt cancelled (no credentials were captured)."); return false; }

                // "username\npassword\n" — the intermediate string is an unavoidable immutable
                // CLR boundary (GC-collected); the char[] working copies ARE zeroed downstream.
                var lines = text.Replace("\r\n", "\n").Split('\n');
                if (lines.Length < 2 || lines[0].Length == 0) return false;
                user = lines[0].ToCharArray();
                pass = lines[1].ToCharArray();
                Log.Info("lan_deploy: credentials captured from the console user (in-memory only).");
                return true;
            }
            catch (Exception ex)
            { Log.Warn("lan_deploy: credential prompt failed: " + ex.Message); return false; }
            finally
            {
                if (pi.hProcess != IntPtr.Zero) CloseHandle(pi.hProcess);
                if (pi.hThread != IntPtr.Zero) CloseHandle(pi.hThread);
                if (hWrite != IntPtr.Zero) CloseHandle(hWrite);
                if (hRead != IntPtr.Zero) CloseHandle(hRead);
                if (hDup != IntPtr.Zero) CloseHandle(hDup);
                if (hToken != IntPtr.Zero) CloseHandle(hToken);
            }
        }

        /// <summary>
        /// Read the prompt pipe to EOF with a hard cap. The child is dead (or killed) before
        /// this runs, so EOF is guaranteed once its inherited write handle closes; the helper
        /// thread + Join cap is belt-and-braces so a wedged pipe can never hang the job.
        /// </summary>
        private static string DrainPipe(IntPtr hRead, int capMs)
        {
            try
            {
                using (var fs = new FileStream(new Microsoft.Win32.SafeHandles.SafeFileHandle(hRead, ownsHandle: false), FileAccess.Read))
                using (var sr = new StreamReader(fs))
                {
                    string result = null;
                    var t = new Thread(() => { try { result = sr.ReadToEnd(); } catch { } }) { IsBackground = true };
                    t.Start();
                    return t.Join(capMs) ? result : null;
                }
            }
            catch { return null; }
        }

        /* ================= credprompt helper mode (runs as the console user) ================= */

        /// <summary>
        /// Entry point for "EightWestAgent.exe credprompt" (service-internal helper, launched
        /// by <see cref="TryPromptForCreds"/> as the console user). Shows the one-time Windows
        /// credential dialog (CredUIPromptForWindowsCredentialsW, DO_NOT_PERSIST — nothing is
        /// written to the Credential Manager) and writes "username\npassword\n" to stdout,
        /// which is a pipe only the service reads. Exit 0 on capture, 1 on cancel/failure.
        /// All credential buffers are zeroed in finally; nothing is logged or persisted here.
        /// </summary>
        public static int CredPromptMain()
        {
            IntPtr inBuf = IntPtr.Zero, outBuf = IntPtr.Zero;
            uint inSize = 0, outSize = 0;
            StringBuilder userSb = null, domainSb = null, passSb = null;
            try
            {
                // Pack an empty in-buffer (sizing call, then real call) — the modern credui flow.
                CredPackAuthenticationBuffer(0, "", "", IntPtr.Zero, ref inSize);
                if (inSize == 0 || inSize > 64 * 1024) return 1;
                inBuf = Marshal.AllocCoTaskMem((int)inSize);
                if (!CredPackAuthenticationBuffer(0, "", "", inBuf, ref inSize)) return 1;

                var info = new CREDUI_INFO
                {
                    cbSize = Marshal.SizeOf(typeof(CREDUI_INFO)),
                    hwndParent = IntPtr.Zero,
                    pszCaptionText = "Milepost agent deployment — enter an admin account for the target machines",
                    pszMessageText = "Your IT provider is installing the Milepost agent on computers on this network. " +
                                     "Enter an account with administrator rights on the target machines (DOMAIN\\user or .\\user). " +
                                     "It is used once, kept in memory only, and never saved.",
                    hbmBanner = IntPtr.Zero,
                };
                uint authPackage = 0;
                bool save = false;
                int rc = CredUIPromptForWindowsCredentials(ref info, 0, ref authPackage,
                    inBuf, inSize, out outBuf, out outSize, ref save,
                    CREDUI_FLAGS_GENERIC_CREDENTIALS | CREDUI_FLAGS_DO_NOT_PERSIST);
                if (rc != 0 || outBuf == IntPtr.Zero) return 1;   // 1223 = the user cancelled

                userSb = new StringBuilder(CREDUI_MAX_USERNAME);
                domainSb = new StringBuilder(CREDUI_MAX_DOMAIN);
                passSb = new StringBuilder(CREDUI_MAX_PASSWORD);
                int userLen = CREDUI_MAX_USERNAME, domainLen = CREDUI_MAX_DOMAIN, passLen = CREDUI_MAX_PASSWORD;
                if (!CredUnPackAuthenticationBuffer(0, outBuf, outSize,
                        userSb, ref userLen, domainSb, ref domainLen, passSb, ref passLen))
                    return 1;

                var username = domainSb.Length > 0 ? domainSb + "\\" + userSb : userSb.ToString();
                // stdout is the service's pipe — the ONLY place the credential leaves this
                // process. The immutable strings produced here are an unavoidable boundary.
                Console.Out.Write(username);
                Console.Out.Write('\n');
                Console.Out.Write(passSb.ToString());
                Console.Out.Write('\n');
                Console.Out.Flush();
                return 0;
            }
            catch { return 1; }   // a broken prompt must never hang the service-side pipe reader
            finally
            {
                Zero(userSb); Zero(domainSb); Zero(passSb);
                if (inBuf != IntPtr.Zero) { ZeroMemory(inBuf, inSize); Marshal.FreeCoTaskMem(inBuf); }
                if (outBuf != IntPtr.Zero) { ZeroMemory(outBuf, outSize); Marshal.FreeCoTaskMem(outBuf); }
            }
        }

        private static void Zero(StringBuilder sb)
        {
            if (sb == null) return;
            for (int i = 0; i < sb.Length; i++) sb[i] = '\0';
        }

        private static void ZeroMemory(IntPtr ptr, uint size)
        {
            for (uint i = 0; i < size; i++) Marshal.WriteByte(ptr, (int)i, 0);
        }

        /* ================= prompt P/Invoke ================= */

        private const uint INVALID_SESSION = 0xFFFFFFFF;
        private const uint TOKEN_ALL_ACCESS = 0xF01FF;
        private const int SecurityImpersonation = 2;
        private const int TokenPrimary = 1;
        private const uint CREATE_NO_WINDOW = 0x08000000;
        private const int STARTF_USESTDHANDLES = 0x00000100;
        private const uint HANDLE_FLAG_INHERIT = 0x00000001;
        private const int STD_INPUT_HANDLE = -10;

        private const uint CREDUI_FLAGS_GENERIC_CREDENTIALS = 0x1;
        private const uint CREDUI_FLAGS_DO_NOT_PERSIST = 0x2;
        private const int CREDUI_MAX_USERNAME = 513;
        private const int CREDUI_MAX_DOMAIN = 337;
        private const int CREDUI_MAX_PASSWORD = 256;

        [DllImport("kernel32.dll")]
        private static extern uint WTSGetActiveConsoleSessionId();

        [DllImport("wtsapi32.dll", SetLastError = true)]
        private static extern bool WTSQueryUserToken(uint sessionId, out IntPtr phToken);

        [DllImport("advapi32.dll", SetLastError = true)]
        private static extern bool DuplicateTokenEx(IntPtr hExistingToken, uint dwDesiredAccess,
            IntPtr lpTokenAttributes, int impersonationLevel, int tokenType, out IntPtr phNewToken);

        [StructLayout(LayoutKind.Sequential)]
        private struct SECURITY_ATTRIBUTES
        {
            public int nLength;
            public IntPtr lpSecurityDescriptor;
            public bool bInheritHandle;
        }

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct STARTUPINFO
        {
            public int cb;
            public string lpReserved;
            public string lpDesktop;
            public string lpTitle;
            public int dwX;
            public int dwY;
            public int dwXSize;
            public int dwYSize;
            public int dwXCountChars;
            public int dwYCountChars;
            public int dwFillAttribute;
            public int dwFlags;
            public short wShowWindow;
            public short cbReserved2;
            public IntPtr lpReserved2;
            public IntPtr hStdInput;
            public IntPtr hStdOutput;
            public IntPtr hStdError;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct PROCESS_INFORMATION
        {
            public IntPtr hProcess;
            public IntPtr hThread;
            public int dwProcessId;
            public int dwThreadId;
        }

        [DllImport("advapi32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
        private static extern bool CreateProcessAsUser(IntPtr hToken, string lpApplicationName,
            string lpCommandLine, IntPtr lpProcessAttributes, IntPtr lpThreadAttributes,
            bool bInheritHandles, uint dwCreationFlags, IntPtr lpEnvironment,
            string lpCurrentDirectory, ref STARTUPINFO lpStartupInfo, out PROCESS_INFORMATION lpProcessInformation);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool CreatePipe(out IntPtr hReadPipe, out IntPtr hWritePipe,
            ref SECURITY_ATTRIBUTES lpPipeAttributes, uint nSize);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool SetHandleInformation(IntPtr hObject, uint dwMask, uint dwFlags);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern uint WaitForSingleObject(IntPtr hHandle, uint dwMilliseconds);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool TerminateProcess(IntPtr hProcess, uint uExitCode);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GetExitCodeProcess(IntPtr hProcess, out uint lpExitCode);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool CloseHandle(IntPtr hObject);

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern IntPtr GetStdHandle(int nStdHandle);

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct CREDUI_INFO
        {
            public int cbSize;
            public IntPtr hwndParent;
            public string pszMessageText;
            public string pszCaptionText;
            public IntPtr hbmBanner;
        }

        [DllImport("credui.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern int CredUIPromptForWindowsCredentials(ref CREDUI_INFO pUiInfo,
            int dwAuthError, ref uint pulAuthPackage,
            IntPtr pvInAuthBuffer, uint ulInAuthBufferSize,
            out IntPtr ppvOutAuthBuffer, out uint pulOutAuthBufferSize,
            ref bool pfSave, uint dwFlags);

        [DllImport("credui.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CredPackAuthenticationBuffer(uint dwFlags,
            string pszUserName, string pszPassword,
            IntPtr pPackedCredentials, ref uint pcbPackedCredentials);

        [DllImport("credui.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CredUnPackAuthenticationBuffer(uint dwFlags,
            IntPtr pAuthBuffer, uint cbAuthBuffer,
            StringBuilder pszUserName, ref int pcchMaxUserName,
            StringBuilder pszDomainName, ref int pcchMaxDomainName,
            StringBuilder pszPassword, ref int pcchMaxPassword);
    }
}

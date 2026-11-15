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
using System.Security.Cryptography.X509Certificates;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;

namespace EightWest.Agent
{
    /// <summary>
    /// LAN push-deploy (Phase 5 PR 2, job_type "lan_deploy"): silently installs the Milepost
    /// agent on peer Windows machines. The portal queues the job to an ONLINE agent on the
    /// target network. This agent reads the ticket-authenticated install manifest, downloads the
    /// SIGNED, UNMODIFIED MSI once, and then, per target IPv4: TCP-445 gate → copy to
    /// \\ip\admin$\Temp → Windows Installer on the target via WMI Win32_Product.Install, with
    /// ENROLLKEY passed as an in-memory property → report an honest per-target result line.
    ///
    /// THREAT MODEL. The payload arrives over the authenticated job channel, yet every field
    /// is still validated fail-closed: a hostile or tampered job must not turn this agent
    /// into an MSI-dropper. The manifest URL must be exactly installer_manifest.php over https
    /// on the portal's own host, and the manifest may name only installer_artifact.php beside
    /// it. The downloaded bytes must match the manifest's size and SHA-256 AND carry a valid
    /// Authenticode signature from 8 West Ventures, LLC made by the SAME certificate that signed
    /// this running agent. That signer pin is compiled into the agent, not read from the
    /// portal, so a portal that served a different MSI with a matching policy still fails.
    ///
    /// ENROLLMENT KEY (CLAUDE.md rule 6). The key comes from the manifest into memory only. It
    /// is never written to a file, a log, job output or state. It reaches the target as the
    /// ENROLLKEY property of the WMI Win32_Product.Install call, which runs Windows Installer
    /// inside the target's WMI provider: it is on no process command line there. Only when that
    /// WMI class cannot be used at all on a target does the agent fall back to msiexec through
    /// Win32_Process.Create, where the key is on that one msiexec command line (approved
    /// fallback; the result line says "via command line"). No .cmd file exists any more.
    /// Admin credentials travel only agent→target over the LAN (SMB/WMI), never to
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
        private const string RemoteExitName = "milepost-agent-push.exit";   // command-line fallback only
        private const string RemoteWindowsDir = @"C:\Windows\Temp\";

        /// <summary>The signer common name every Milepost agent MSI must carry (CLAUDE.md rule 6: CN=8 West Ventures, LLC).</summary>
        public const string PinnedPublisherName = "8 West Ventures, LLC";
        /// <summary>The only manifest and artifact paths a job may point at, on the portal host.</summary>
        public const string ManifestPath = "/installer_manifest.php";
        public const string ArtifactPath = "/installer_artifact.php";
        /// <summary>Upper bound on a manifest response and on an installer, before any parsing.</summary>
        private const int MaxManifestBytes = 64 * 1024;
        private const long MaxMsiBytes = 512L * 1024 * 1024;

        // Set once by Worker (after Config.Load) — the msi_url host pin is checked against it.
        private static string _portalUrl;

        /// <summary>
        /// House-init parity with LanScanner/WingetManager. tokenProvider is accepted but
        /// deliberately NOT stored: the only authenticated fetches this manager makes (the
        /// install manifest and the signed MSI) use the short-lived Milepost-Install ticket, and the job result is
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
            public string ManifestUrl = "";                     // exactly https://<portal host>/installer_manifest.php
            public string InstallTicket = "";                   // never logged, never echoed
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
            public bool StoredRejected;  // the job's stored password was refused once: never tried again this job
            public bool PromptRejected;  // the typed password was refused once: never tried again, no new prompt
            public void Clear()
            {
                if (User != null) { Array.Clear(User, 0, User.Length); User = null; }
                if (Pass != null) { Array.Clear(Pass, 0, Pass.Length); Pass = null; }
            }
            public void RejectPrompt() { PromptRejected = true; Clear(); }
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

                // 2) Read the manifest, download the signed MSI ONCE (or reuse a verified cache),
                //    and build the in-memory property string that carries the enrollment key.
                string msiPath;
                InstallManifest manifest;
                if (!EnsureMsi(payload, out manifest, out msiPath, out error))
                {
                    Log.Warn("lan_deploy: " + error);
                    return Fail(error);
                }
                string properties;
                try { properties = BuildInstallProperties(manifest.EnrollmentKey, manifest.PortalUrl); }
                catch (ArgumentException) { return Fail("install manifest values have an unexpected shape"); }
                manifest = null;   // the key now lives only in `properties`, for this job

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
                    var oc = DeployToTarget(ip, payload, msiPath, properties, prompt);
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

            // manifest_url — exactly the install manifest, https on the pinned portal host
            // (fail closed; an unparseable portal URL refuses everything). This is what confines
            // a forged payload to what the portal's own immutable delivery endpoints serve.
            var manifestUrl = Str(d, "manifest_url");
            if (manifestUrl == "") { error = "'manifest_url' is required"; return false; }
            if (!IsManifestUrl(manifestUrl, portalUrl))
            { error = "'manifest_url' must be the portal's installer_manifest.php over https"; return false; }

            var ticket = Str(d, "install_ticket");
            if (ticket == "") { error = "'install_ticket' is required"; return false; }
            // Same alphabet the portal's header parser accepts (id_extract_install_ticket).
            if (ticket.Length > 1024 || !Regex.IsMatch(ticket, "\\A[A-Za-z0-9_.-]+\\z"))
            { error = "'install_ticket' is malformed"; return false; }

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
                ManifestUrl = manifestUrl,
                InstallTicket = ticket,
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
        /// True only for https://&lt;portal host&gt;[:port]/installer_manifest.php with no query,
        /// fragment or user info, on the agent's own portal host (case-insensitive host).
        /// </summary>
        public static bool IsManifestUrl(string url, string portalUrl)
        {
            if (!UpdateGuards.IsAllowedUpdateUrl(url, portalUrl)) return false;
            Uri u;
            if (!Uri.TryCreate(url, UriKind.Absolute, out u)) return false;
            // The raw string must already BE origin + path: Uri normalizes "/a/../x" and similar
            // forms, so comparing only the parsed path would accept them.
            return u.UserInfo == "" && u.Query == "" && u.Fragment == ""
                && string.Equals(u.AbsolutePath, ManifestPath, StringComparison.Ordinal)
                && string.Equals(url, u.GetLeftPart(UriPartial.Authority) + ManifestPath, StringComparison.OrdinalIgnoreCase)
                && url.EndsWith(ManifestPath, StringComparison.Ordinal);
        }

        /// <summary>The artifact URL a manifest at <paramref name="manifestUrl"/> may name: the same origin, installer_artifact.php.</summary>
        public static string ExpectedArtifactUrl(string manifestUrl) =>
            manifestUrl.Substring(0, manifestUrl.Length - ManifestPath.Length) + ArtifactPath;

        /// <summary>What the install manifest gave this job. The key lives only here, in memory.</summary>
        public class InstallManifest
        {
            public string EnrollmentKey = "";   // 64 lowercase hex; NEVER logged, echoed or written to disk
            public string ArtifactUrl = "";
            public string Sha256 = "";          // lowercase 64-hex
            public long Bytes;
            public string PortalUrl = "";       // the PORTAL property handed to Windows Installer
        }

        // A value placed in an MSI property string or on the fallback command line must carry no
        // spaces, quotes or command characters, so it is checked against a narrow shape rather
        // than escaped. Mirrors id_portal_url_is_cmd_safe() on the portal.
        private static readonly Regex PlainHttpsUrl =
            new Regex("\\Ahttps://[A-Za-z0-9.\\-]+(?::[0-9]{1,5})?(?:/[A-Za-z0-9._~/\\-]*)?\\z");
        private static readonly Regex LowerHex64 = new Regex("\\A[a-f0-9]{64}\\z");

        /// <summary>
        /// Parse + validate the manifest JSON (installer_manifest.php). Fails CLOSED: the key must
        /// be 64 lowercase hex, the artifact URL must be exactly installer_artifact.php beside the
        /// manifest, the SHA-256 64 hex, the size positive and bounded, and the portal URL a plain
        /// https address on the agent's own portal host. The manifest's own Authenticode policy is
        /// deliberately NOT trusted: the signer pin is compiled into the agent. Error text never
        /// quotes the input (it carries the key). Never throws.
        /// </summary>
        public static bool TryParseManifest(string json, string manifestUrl, string portalUrl,
            out InstallManifest manifest, out string error)
        {
            manifest = null; error = "";
            Dictionary<string, object> d;
            try { d = new System.Web.Script.Serialization.JavaScriptSerializer { MaxJsonLength = MaxManifestBytes }.Deserialize<Dictionary<string, object>>(json ?? ""); }
            catch { error = "install manifest is not valid JSON"; return false; }
            if (d == null) { error = "install manifest is not a JSON object"; return false; }

            var key = d.GetValueOrDefaultSafe("enrollment_key") as string;
            if (key == null || !LowerHex64.IsMatch(key)) { error = "install manifest has no valid enrollment key"; return false; }

            var artifact = d.GetValueOrDefaultSafe("artifact_url") as string;
            if (artifact == null || !IsManifestUrl(manifestUrl, portalUrl)
                || !string.Equals(artifact, ExpectedArtifactUrl(manifestUrl), StringComparison.Ordinal))
            { error = "install manifest names an unexpected installer address"; return false; }

            var sha = d.GetValueOrDefaultSafe("sha256") as string;
            if (sha == null || !LowerHex64.IsMatch(sha)) { error = "install manifest has no valid SHA-256"; return false; }

            long bytes;
            var b = d.GetValueOrDefaultSafe("bytes");
            if (!(b is int || b is long) || (bytes = Convert.ToInt64(b)) <= 0 || bytes > MaxMsiBytes)
            { error = "install manifest has no valid installer size"; return false; }

            var portal = d.GetValueOrDefaultSafe("portal_url") as string;
            if (portal == null || !PlainHttpsUrl.IsMatch(portal) || !UpdateGuards.IsAllowedUpdateUrl(portal, portalUrl))
            { error = "install manifest names an unexpected portal address"; return false; }

            manifest = new InstallManifest { EnrollmentKey = key, ArtifactUrl = artifact, Sha256 = sha, Bytes = bytes, PortalUrl = portal };
            return true;
        }

        /// <summary>
        /// The compiled-in signer pin: the installer must be signed by a certificate whose common
        /// name is exactly <see cref="PinnedPublisherName"/> AND whose thumbprint equals the
        /// certificate that signed this running agent. Unsigned or differently signed agents
        /// therefore refuse every installer (fail closed); a certificate rotation ships through the
        /// normal signed self-update first.
        /// </summary>
        public static bool SignerMatchesPin(string installerCommonName, string installerThumbprint, string ownThumbprint)
        {
            if (string.IsNullOrEmpty(installerThumbprint) || string.IsNullOrEmpty(ownThumbprint)) return false;
            return string.Equals(installerCommonName, PinnedPublisherName, StringComparison.Ordinal)
                && string.Equals(installerThumbprint, ownThumbprint, StringComparison.OrdinalIgnoreCase);
        }

        /// <summary>
        /// The Windows Installer property string. Both values are shape-checked again here so no
        /// caller can ever smuggle another property or a command character through them.
        /// </summary>
        public static string BuildInstallProperties(string enrollmentKey, string portalUrl)
        {
            if (enrollmentKey == null || !LowerHex64.IsMatch(enrollmentKey)) throw new ArgumentException("enrollment key shape");
            if (portalUrl == null || !PlainHttpsUrl.IsMatch(portalUrl)) throw new ArgumentException("portal url shape");
            return "ENROLLKEY=" + enrollmentKey + " PORTAL=" + portalUrl + " REBOOT=ReallySuppress";
        }

        /// <summary>
        /// The approved fallback, used only when Win32_Product cannot be used on a target: msiexec
        /// through cmd, waiting for it (start /wait — msiexec is a GUI-subsystem binary) and writing
        /// only its exit code to the marker. Delayed expansion (!ERRORLEVEL!) reads the code after
        /// msiexec returns. No file carries the key.
        /// </summary>
        public static string BuildFallbackCommandLine(string properties)
        {
            return "cmd.exe /v:on /s /c \"start /wait \"\" msiexec.exe /i \"" + RemoteWindowsDir + RemoteMsiName + "\" "
                 + properties + " /qn /norestart & echo !ERRORLEVEL!> \"" + RemoteWindowsDir + RemoteExitName + "\"\"";
        }

        /// <summary>
        /// WMI errors that mean "this target cannot run Win32_Product at all" — the only cases that
        /// may use the command-line fallback. Access denied and install failures never do.
        /// </summary>
        public static bool IsProductProviderUnavailable(ManagementStatus status)
        {
            switch (status)
            {
                case ManagementStatus.InvalidClass:
                case ManagementStatus.NotFound:
                case ManagementStatus.ProviderLoadFailure:
                case ManagementStatus.ProviderNotFound:
                case ManagementStatus.InvalidMethod:
                case ManagementStatus.NotSupported:
                case ManagementStatus.MethodNotImplemented:
                    return true;
                default:
                    return false;
            }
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

        /// <summary>
        /// The honest per-target line for a Windows Installer exit code (-1 = unreadable marker).
        /// The portal counts a target as installed only on these exact success lines.
        /// </summary>
        public static string DetailForExitCode(int code, bool viaCommandLine = false)
        {
            var via = viaCommandLine ? " via command line" : "";
            if (code == 0) return "installed (exit 0)" + via;
            if (code == 3010) return "installed (exit 3010, reboot required)" + via;
            if (code < 0) return "completion marker unreadable";
            return "msiexec exit " + code + via;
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

        /* ================= manifest + signed MSI (immutable delivery, ticket-authed) ================= */

        private static string DeployDir() =>
            Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "8WestIT", "Agent", "deploy");

        /// <summary>
        /// Read the install manifest, then make sure %ProgramData%\8WestIT\Agent\deploy\agent-push.msi
        /// holds exactly the signed installer it names: size and SHA-256 from the manifest, and the
        /// compiled-in signer pin. A cached file from an earlier job is reused only when it passes
        /// the same three checks. Any failure fails the WHOLE job before a single target is touched,
        /// and partials are deleted. Never throws; error text never carries the key or the ticket.
        /// </summary>
        private static bool EnsureMsi(DeployPayload p, out InstallManifest manifest, out string msiPath, out string error)
        {
            manifest = null; msiPath = ""; error = "";
            var dir = DeployDir();
            var msi = Path.Combine(dir, "agent-push.msi");
            var partial = msi + ".partial";
            try
            {
                Directory.CreateDirectory(dir);

                string manifestJson;
                if (!FetchManifest(p, out manifestJson, out error)) return false;
                if (!TryParseManifest(manifestJson, p.ManifestUrl, _portalUrl, out manifest, out error)) return false;

                if (File.Exists(msi) && InstallerVerified(msi, manifest, out error))
                {
                    Log.Info("lan_deploy: cached signed installer matches the manifest; skipping download.");
                    msiPath = msi;
                    return true;
                }

                if (!Download(manifest.ArtifactUrl, p.InstallTicket, partial, manifest.Bytes, out error))
                {
                    TryDelete(partial);
                    return false;
                }
                if (!InstallerVerified(partial, manifest, out error))
                {
                    TryDelete(partial);
                    return false;
                }

                TryDelete(msi);
                File.Move(partial, msi);
                Log.Info("lan_deploy: signed installer downloaded and verified (sha256 " + manifest.Sha256 + ").");
                msiPath = msi;
                return true;
            }
            catch (Exception ex)
            {
                // Transport/HTTP failures land here (a 3xx is a normal response, handled in the fetches).
                error = "installer download failed: " + RuntimeDiagnostics.DescribeException(ex);
                TryDelete(partial);
                manifest = null;
                return false;
            }
        }

        /// <summary>
        /// GET the manifest with the install ticket. AUTH HEADER: "Milepost-Install &lt;ticket&gt;",
        /// NEVER the agent bearer token (least privilege). No redirects: a 3xx must not carry the
        /// ticket to another host. The body is size-capped before it is parsed.
        /// </summary>
        private static bool FetchManifest(DeployPayload p, out string json, out string error)
        {
            json = ""; error = "";
            var req = TicketRequest(p.ManifestUrl, p.InstallTicket);
            try
            {
                using (var resp = (HttpWebResponse)req.GetResponse())
                {
                    int code = (int)resp.StatusCode;
                    if (code != 200) { error = "install manifest refused (HTTP " + code + ")"; return false; }
                    using (var rs = resp.GetResponseStream())
                    using (var ms = new MemoryStream())
                    {
                        if (rs == null) { error = "install manifest was empty"; return false; }
                        var buf = new byte[8192];
                        int n;
                        while ((n = rs.Read(buf, 0, buf.Length)) > 0)
                        {
                            if (ms.Length + n > MaxManifestBytes) { error = "install manifest is too large"; return false; }
                            ms.Write(buf, 0, n);
                        }
                        json = Encoding.UTF8.GetString(ms.ToArray());
                        return true;
                    }
                }
            }
            catch (WebException wex) when (wex.Response is HttpWebResponse hr)
            {
                // The portal answers every refusal with the same generic 401 by design.
                error = "install manifest refused (HTTP " + (int)hr.StatusCode + "; the install link may have expired)";
                return false;
            }
        }

        /// <summary>GET the artifact to <paramref name="path"/>, refusing more bytes than the manifest declared.</summary>
        private static bool Download(string url, string ticket, string path, long expectedBytes, out string error)
        {
            error = "";
            var req = TicketRequest(url, ticket);
            try
            {
                using (var resp = (HttpWebResponse)req.GetResponse())
                {
                    int code = (int)resp.StatusCode;
                    if (code != 200) { error = "installer download refused (HTTP " + code + ")"; return false; }
                    using (var rs = resp.GetResponseStream())
                    using (var fs = new FileStream(path, FileMode.Create, FileAccess.Write, FileShare.None))
                    {
                        if (rs == null) { error = "installer download was empty"; return false; }
                        var buf = new byte[81920];
                        long total = 0;
                        int n;
                        while ((n = rs.Read(buf, 0, buf.Length)) > 0)
                        {
                            total += n;
                            if (total > expectedBytes) { error = "installer is larger than the manifest says; refusing to install"; return false; }
                            fs.Write(buf, 0, n);
                        }
                    }
                }
                return true;
            }
            catch (WebException wex) when (wex.Response is HttpWebResponse hr)
            {
                error = "installer download refused (HTTP " + (int)hr.StatusCode + ")";
                return false;
            }
        }

        private static HttpWebRequest TicketRequest(string url, string ticket)
        {
            ServicePointManager.SecurityProtocol |= SecurityProtocolType.Tls12;
            var req = (HttpWebRequest)WebRequest.Create(url);
            req.Method = "GET";
            req.Timeout = DownloadTimeoutMs;
            req.ReadWriteTimeout = DownloadTimeoutMs;
            req.UserAgent = "EightWestAgent/" + Worker.Version;
            req.AllowAutoRedirect = false;   // never follow redirects on an authenticated request
            req.Headers["Authorization"] = "Milepost-Install " + ticket;
            return req;
        }

        /// <summary>Size, SHA-256 (from the manifest) and the compiled-in signer pin, in that order.</summary>
        private static bool InstallerVerified(string path, InstallManifest m, out string error)
        {
            error = "";
            var fi = new FileInfo(path);
            if (!fi.Exists || (fi.Attributes & FileAttributes.ReparsePoint) != 0)
            { error = "installer file is missing"; return false; }
            if (fi.Length != m.Bytes)
            { error = "installer size does not match the manifest (expected " + m.Bytes + ", got " + fi.Length + "); refusing to install"; return false; }
            var actual = Sha256Of(path);
            if (actual != m.Sha256)
            { error = "SHA-256 mismatch (expected " + m.Sha256 + ", got " + actual + "); refusing to install"; return false; }
            if (!SignatureMatchesPin(path))
            { error = "installer is not signed by the pinned 8 West Ventures, LLC certificate; refusing to install"; return false; }
            return true;
        }

        /// <summary>
        /// Authenticode chain (WinVerifyTrust, revocation checked on the whole chain) plus
        /// <see cref="SignerMatchesPin"/> against the certificate that signed THIS agent's own
        /// executable. Any failure, including an unsigned agent, is false.
        /// </summary>
        private static bool SignatureMatchesPin(string msiPath)
        {
            try
            {
                if (!WinTrustValid(msiPath)) return false;
                var own = typeof(LanDeployer).Assembly.Location;
                if (string.IsNullOrEmpty(own) || !WinTrustValid(own)) return false;
                using (var signer = new X509Certificate2(X509Certificate.CreateFromSignedFile(msiPath)))
                using (var self = new X509Certificate2(X509Certificate.CreateFromSignedFile(own)))
                    return SignerMatchesPin(signer.GetNameInfo(X509NameType.SimpleName, false), signer.Thumbprint, self.Thumbprint);
            }
            catch { return false; }
        }

        private static bool WinTrustValid(string path)
        {
            var file = new WinTrustFileInfo { Size = (uint)Marshal.SizeOf(typeof(WinTrustFileInfo)), Path = path };
            var pointer = Marshal.AllocHGlobal(Marshal.SizeOf(typeof(WinTrustFileInfo)));
            Marshal.StructureToPtr(file, pointer, false);
            // UI none, revocation on the whole chain, one file, verify then close the state.
            var data = new WinTrustData { Size = (uint)Marshal.SizeOf(typeof(WinTrustData)), UI = 2, Revocation = 1,
                Choice = 1, File = pointer, StateAction = 1, Flags = 0x80 };
            var action = new Guid("00AAC56B-CD44-11d0-8CC2-00C04FC295EE");   // WINTRUST_ACTION_GENERIC_VERIFY_V2
            try { return WinVerifyTrust(new IntPtr(-1), ref action, ref data) == 0; }
            finally
            {
                data.StateAction = 2; WinVerifyTrust(new IntPtr(-1), ref action, ref data);
                Marshal.DestroyStructure(pointer, typeof(WinTrustFileInfo)); Marshal.FreeHGlobal(pointer);
            }
        }

        [DllImport("wintrust.dll", CharSet = CharSet.Unicode, ExactSpelling = true)]
        private static extern int WinVerifyTrust(IntPtr window, ref Guid action, ref WinTrustData data);
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct WinTrustFileInfo { public uint Size; [MarshalAs(UnmanagedType.LPWStr)] public string Path; public IntPtr File, Subject; }
        [StructLayout(LayoutKind.Sequential)]
        private struct WinTrustData { public uint Size; public IntPtr Policy, Sip; public uint UI, Revocation, Choice; public IntPtr File; public uint StateAction; public IntPtr State, Url; public uint Flags, Context; public IntPtr Signature; }

        private static void TryDelete(string path)
        {
            try { if (File.Exists(path)) File.Delete(path); } catch { }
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
        /// <see cref="PromptContext"/>); its creds are reused for later targets. A stored or typed
        /// password that is REJECTED once is never tried again in this job, on any target: one
        /// wrong password must cost one failed logon, not one per computer (account lockout).
        /// A refused stored password may still be followed by the one-time prompt.
        /// Every return is an honest per-target outcome line.
        /// </summary>
        private static TargetOutcome DeployToTarget(string ip, DeployPayload payload, string msiPath, string properties, PromptContext prompt)
        {
            // (a) Connectivity gate: no SMB listener => don't burn the auth ladder at all.
            if (!TcpOpen(ip, 445, TcpGateMs))
                return new TargetOutcome(ip, OutcomeKind.SmbUnreachable, "smb unreachable");

            bool identityFailed = false, credsFailed = false;
            bool credsAttempted = false, promptCredsAttempted = false;

            while (true)
            {
                // Prompted creds (once obtained) REPLACE payload creds for the rest of the job.
                // A refused password is never offered again in this job, on any computer.
                var effUser = prompt.User ?? (prompt.StoredRejected ? null : payload.CredUser);
                var effPass = prompt.Pass ?? (prompt.StoredRejected ? null : payload.CredPass);
                var mode = ResolveNextAuth(identityFailed, effUser != null, credsFailed,
                                           payload.AllowInteractive && !prompt.Cancelled && !prompt.PromptRejected,
                                           ConsoleUserPresent());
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
                    var pr = AttemptInstall(ip, true, pu, pp, msiPath, properties);
                    if (pr.Kind != OutcomeKind.AuthFailed) return pr;
                    promptCredsAttempted = true; credsFailed = true;
                    prompt.RejectPrompt();
                    continue;
                }

                bool useCreds = mode == AuthMode.Creds;
                var res = AttemptInstall(ip, useCreds, useCreds ? effUser : null, useCreds ? effPass : null, msiPath, properties);
                if (res.Kind != OutcomeKind.AuthFailed) return res;
                if (useCreds)
                {
                    credsFailed = true;
                    if (prompt.User != null) { promptCredsAttempted = true; prompt.RejectPrompt(); }
                    else { credsAttempted = true; prompt.StoredRejected = true; }
                }
                else identityFailed = true;
            }
        }

        /// <summary>
        /// One install attempt under one auth context: (optionally) open an SMB session as the
        /// supplied user, stage the signed MSI in \\ip\admin$\Temp, run Windows Installer on the
        /// target through WMI Win32_Product.Install with the property string (the key) in the call,
        /// and clean up. Access-denied ANYWHERE in the chain yields AuthFailed (the ladder advances);
        /// anything else is an honest Failed line. Only a target where Win32_Product cannot be used
        /// at all takes the approved command-line fallback.
        /// </summary>
        private static TargetOutcome AttemptInstall(string ip, bool useCreds, char[] user, char[] pass,
            string localMsi, string properties)
        {
            var share = "\\\\" + ip + "\\admin$";
            var unc = share + "\\Temp\\";
            var remoteMsi = unc + RemoteMsiName;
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

                // Stage the signed, unmodified installer. Remove any STALE exit marker first — a
                // leftover from an earlier fallback attempt would fake instant completion.
                TryDelete(remoteExit);
                File.Copy(localMsi, remoteMsi, overwrite: true);

                string wmiError;
                int exitCode;
                var wr = WmiProductInstall(ip, RemoteWindowsDir + RemoteMsiName, properties, useCreds, user, pass,
                                           out exitCode, out wmiError);
                if (wr == WmiResult.AuthFailed) return new TargetOutcome(ip, OutcomeKind.AuthFailed, "");
                if (wr == WmiResult.Success)
                    return new TargetOutcome(ip, KindForExitCode(exitCode), DetailForExitCode(exitCode));
                if (wr == WmiResult.Failed)
                    return new TargetOutcome(ip, OutcomeKind.Failed, "wmi install failed (" + Short(wmiError) + ")");

                // WmiResult.Unavailable: this target cannot run Win32_Product at all. Approved
                // fallback: msiexec through Win32_Process.Create (the key is on that one command
                // line), then wait for the exit-code marker within the per-target budget.
                Log.Info("lan_deploy " + ip + ": Win32_Product unavailable; using the msiexec command-line fallback.");
                var cr = WmiCreateProcess(ip, BuildFallbackCommandLine(properties), useCreds, user, pass, out wmiError);
                if (cr == WmiResult.AuthFailed) return new TargetOutcome(ip, OutcomeKind.AuthFailed, "");
                if (cr != WmiResult.Success)
                    return new TargetOutcome(ip, OutcomeKind.Failed, "wmi exec failed (" + Short(wmiError) + ")");

                var deadline = DateTime.UtcNow.Add(TargetBudget);
                while (DateTime.UtcNow < deadline && !File.Exists(remoteExit))
                    Thread.Sleep(ExitPollMs);
                if (!File.Exists(remoteExit))
                    return new TargetOutcome(ip, OutcomeKind.Failed,
                        "timeout after " + (int)TargetBudget.TotalMinutes + " min (no completion marker; check enrollment)");

                int code = ReadExitCode(remoteExit);
                return new TargetOutcome(ip, KindForExitCode(code), DetailForExitCode(code, viaCommandLine: true));
            }
            catch (Exception ex)
            {
                if (IsAccessDenied(ex)) return new TargetOutcome(ip, OutcomeKind.AuthFailed, "");
                return new TargetOutcome(ip, OutcomeKind.Failed, "copy/exec failed (" + Short(ex.Message) + ")");
            }
            finally
            {
                // Leave nothing behind on the target. The staged MSI is the signed public package
                // (it carries no key), but a temp directory is no place to keep an installer.
                TryDelete(remoteMsi);
                TryDelete(remoteExit);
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

        /// <summary>Unavailable = the WMI class or method cannot be used on this target at all.</summary>
        private enum WmiResult { Success, AuthFailed, Failed, Unavailable }

        /// <summary>
        /// Connect to root\cimv2 on the target. With creds, ConnectionOptions carries them (the
        /// immutable-string boundary noted in AttemptInstall); without, the machine's current
        /// identity goes on the wire (LocalSystem => DOMAIN\HOST$). PacketPrivacy either way: the
        /// install call carries the enrollment key, so the DCOM traffic must be encrypted.
        /// </summary>
        private static ManagementScope ConnectScope(string ip, bool useCreds, char[] user, char[] pass)
        {
            var opts = new ConnectionOptions
            {
                Impersonation = ImpersonationLevel.Impersonate,
                Authentication = AuthenticationLevel.PacketPrivacy,
                EnablePrivileges = true,
                Timeout = TimeSpan.FromSeconds(60),
            };
            if (useCreds)
            {
                opts.Username = new string(user);
                opts.Password = new string(pass);
            }
            var scope = new ManagementScope("\\\\" + ip + "\\root\\cimv2", opts);
            scope.Connect();
            return scope;
        }

        /// <summary>
        /// Run Windows Installer on the target through Win32_Product.Install. The property string
        /// (with the enrollment key) is a method argument, so it appears on no process command line
        /// on the target. The call is synchronous and returns the Windows Installer exit code.
        /// </summary>
        private static WmiResult WmiProductInstall(string ip, string packagePath, string properties, bool useCreds,
            char[] user, char[] pass, out int exitCode, out string error)
        {
            exitCode = -1; error = "";
            try
            {
                var scope = ConnectScope(ip, useCreds, user, pass);
                using (var cls = new ManagementClass(scope, new ManagementPath("Win32_Product"), null))
                {
                    var inParams = cls.GetMethodParameters("Install");
                    inParams["PackageLocation"] = packagePath;
                    inParams["Options"] = properties;
                    inParams["AllUsers"] = true;
                    var outParams = cls.InvokeMethod("Install", inParams, new InvokeMethodOptions(null, TargetBudget));
                    exitCode = unchecked((int)Convert.ToUInt32(outParams["ReturnValue"]));
                    return WmiResult.Success;
                }
            }
            catch (ManagementException mex)
            {
                // Never echo the exception's parameters: only its status code is reported.
                error = mex.ErrorCode.ToString();
                if (mex.ErrorCode == ManagementStatus.AccessDenied) return WmiResult.AuthFailed;
                return IsProductProviderUnavailable(mex.ErrorCode) ? WmiResult.Unavailable : WmiResult.Failed;
            }
            catch (Exception ex)
            {
                error = ex.GetType().Name;
                // E_ACCESSDENIED => the ladder advances; 0x800706BA (RPC unavailable) and
                // friends are honest transport failures, not auth.
                return IsAccessDenied(ex) ? WmiResult.AuthFailed : WmiResult.Failed;
            }
        }

        /// <summary>
        /// Launch a process on the target via Win32_Process.Create and return once CREATED
        /// (completion is tracked separately via the exit marker file). Used only by the approved
        /// command-line fallback.
        /// </summary>
        private static WmiResult WmiCreateProcess(string ip, string commandLine, bool useCreds,
            char[] user, char[] pass, out string error)
        {
            error = "";
            try
            {
                var scope = ConnectScope(ip, useCreds, user, pass);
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
                // The command line carries the key: report the status code only, never the message.
                error = mex.ErrorCode.ToString();
                return mex.ErrorCode == ManagementStatus.AccessDenied ? WmiResult.AuthFailed : WmiResult.Failed;
            }
            catch (Exception ex)
            {
                error = ex.GetType().Name;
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
                    var t = BackgroundWork.Start("LanDeployPipeRead", () => result = sr.ReadToEnd());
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

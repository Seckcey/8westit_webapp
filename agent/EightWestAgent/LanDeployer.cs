using System;
using System.Collections;
using System.Collections.Generic;
using System.ComponentModel;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Management;
using System.Net;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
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
    /// a new SYSTEM/Admins-only folder in \\ip\admin$\Temp → WMI Win32_Product.Install, with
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
    /// inside the target's WMI provider: it is on no process command line there. There is no
    /// other install path: a target whose Windows Installer cannot be reached through WMI fails
    /// with a plain reason, and no key is ever placed on a command line or in a file.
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
        private const int DownloadTimeoutMs = 120000; // Updater parity

        // Each attempt gets a new, atomically protected directory under admin$\Temp.
        private const string RemoteMsiName = "milepost-agent-push.msi";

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
            public bool StagedFolderLeft;
            public string ResultDetail => Detail + (StagedFolderLeft ? "; staged folder left" : "");
            public TargetOutcome(string ip, OutcomeKind kind, string detail) { Ip = ip; Kind = kind; Detail = detail; }
        }

        /// <summary>The auth-ladder rungs, in order.</summary>
        public enum AuthMode { Identity, Creds, PromptCreds, Interactive, GiveUp }

        /// <summary>Non-secret job state, copied by the pure auth transitions.</summary>
        public struct AuthState
        {
            public bool StoredRejected;
            public bool PromptAttempted;
            public bool PromptCancelled;
            public bool PromptRejected;
        }

        /// <summary>Job-wide interactive-prompt state (prompt ONCE per job; reuse the creds after).</summary>
        private class PromptContext
        {
            public AuthState State;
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
            FileStream installer = null;
            string installerPath = null;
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

                // 2) A fresh protected file per job. Keep its read-only, no-write/no-delete
                // sharing handle alive from verification through every target copy.
                InstallManifest manifest;
                if (!EnsureMsi(payload, out manifest, out installer, out installerPath, out error))
                {
                    Log.Warn("lan_deploy: " + error);
                    return Fail(error);
                }
                string properties;
                try { properties = BuildInstallProperties(manifest.EnrollmentKey, manifest.PortalUrl); }
                catch (ArgumentException) { return Fail("install manifest values have an unexpected shape"); }
                var enrollmentKey = manifest.EnrollmentKey;
                manifest = null;   // key and properties remain in memory only, for this job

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
                    var oc = DeployToTarget(ip, payload, installer, properties, prompt);
                    outcomes.Add(oc);
                    Log.Info("lan_deploy " + oc.Ip + ": " + oc.ResultDetail);   // IPs + outcomes only — no secrets
                }
                // Format-invalid entries were rejected before any network I/O; list them last, honestly.
                foreach (var ip in invalid)
                    outcomes.Add(new TargetOutcome(ip, OutcomeKind.Invalid, "invalid target (not IPv4)"));

                var output = BuildOutput(outcomes, enrollmentKey, payload.InstallTicket);
                Log.Info(output.Split('\n')[0]);
                // Success = at least one target verifiably installed; 0-for-N is a real failure
                // the portal should surface as "error" so an admin looks at the per-target lines.
                var ok = outcomes.Any(o => o.Kind == OutcomeKind.Installed);
                return new JobResult { Success = ok, ExitCode = ok ? 0 : 1, Output = output };
            }
            catch (Exception ex)
            {
                // Contract: a deploy failure must NEVER crash the worker. Log + honest summary.
                Log.Warn("lan_deploy failed: " + ex.GetType().Name);
                return new JobResult { Success = false, ExitCode = -1, Output = "lan_deploy error: " + ex.GetType().Name };
            }
            finally
            {
                // Credential hygiene: zero every char[] working copy, whatever happened above.
                payload?.ClearCreds();
                prompt.Clear();
                installer?.Dispose();
                CleanupLocalInstaller(installerPath);
            }
        }

        private static JobResult Fail(string error) =>
            new JobResult { Success = false, ExitCode = 1, Output = "lan_deploy: " + error };

        /* ================= pure seams (unit-tested; no network/SMB/WMI) ================= */

        /// <summary>Only canonical, four-component decimal IPv4; never legacy/octal/hex IP syntax.</summary>
        public static bool TryNormalizeTarget(string value, out string normalized)
        {
            normalized = null;
            if (string.IsNullOrEmpty(value) || value.Length > 15) return false;
            var parts = value.Split('.');
            if (parts.Length != 4) return false;
            var octets = new byte[4];
            for (var i = 0; i < parts.Length; i++)
            {
                var part = parts[i];
                if (part.Length < 1 || part.Length > 3 || (part.Length > 1 && part[0] == '0')) return false;
                var n = 0;
                foreach (var c in part)
                {
                    if (c < '0' || c > '9') return false;
                    n = n * 10 + c - '0';
                }
                if (n > 255) return false;
                octets[i] = (byte)n;
            }
            normalized = new IPAddress(octets).ToString();
            return true;
        }

        /// <summary>Limit a target to a /24 actually present on this sender, before any target I/O.</summary>
        public static bool IsOnSenderSubnet(string target, IEnumerable<string> senderAddresses)
        {
            string normalized;
            if (!TryNormalizeTarget(target, out normalized) || senderAddresses == null) return false;
            var prefix = normalized.Substring(0, normalized.LastIndexOf('.') + 1);
            // Loopback, unspecified, link-local, multicast and reserved ranges are not LAN peers.
            var bytes = IPAddress.Parse(normalized).GetAddressBytes();
            if (bytes[0] == 0 || bytes[0] == 127 || bytes[0] >= 224
                || (bytes[0] == 169 && bytes[1] == 254)) return false;
            return senderAddresses.Any(address => TryNormalizeTarget(address, out var local)
                && local.StartsWith(prefix, StringComparison.Ordinal));
        }

        /// <summary>UNC copy and WMI install paths for the same unpredictable directory.</summary>
        public sealed class TargetStagingPaths
        {
            public readonly string Ip, Share, Root, Directory, Msi;
            private readonly string _relativePackage;
            public TargetStagingPaths(string ip)
            {
                if (!TryNormalizeTarget(ip, out var normalized)) throw new ArgumentException("Invalid target IPv4.");
                Ip = normalized;
                var folder = "milepost-" + Guid.NewGuid().ToString("N");
                Share = @"\\" + Ip + @"\admin$";
                Root = Share + @"\Temp";
                Directory = Root + @"\" + folder;
                Msi = Directory + @"\" + RemoteMsiName;
                _relativePackage = @"Temp\" + folder + @"\" + RemoteMsiName;
            }

            /// <summary>admin$ maps to the TARGET's Windows directory, read through the install's WMI scope.</summary>
            public string PackageLocation(string windowsDirectory)
            {
                // Never fall back to the sender's environment or a guessed drive. Require an
                // unambiguous drive-absolute path before appending our own relative package.
                if (string.IsNullOrEmpty(windowsDirectory) || !Regex.IsMatch(windowsDirectory, @"\A[A-Za-z]:\\"))
                    throw new ArgumentException("Invalid target Windows directory.");
                var root = windowsDirectory.TrimEnd('\\');
                if (root.Length < 4 || root.Substring(3).Split('\\').Any(part =>
                    part.Length == 0 || part.EndsWith(".", StringComparison.Ordinal)
                    || part.EndsWith(" ", StringComparison.Ordinal) || part.IndexOfAny(Path.GetInvalidFileNameChars()) >= 0))
                    throw new ArgumentException("Invalid target Windows directory.");
                return root + @"\" + _relativePackage;
            }
        }

        /// <summary>Protected DACL set at creation, with exactly SYSTEM and Administrators.</summary>
        public static DirectorySecurity TargetStagingAcl()
        {
            var acl = new DirectorySecurity();
            // Administrators can assign their group as owner over SMB, without assigning SYSTEM
            // ownership using a remote restore privilege. No individual user owns the directory.
            acl.SetSecurityDescriptorSddlForm("O:BAG:BAD:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)");
            return acl;
        }

        public static bool IsTargetStagingPolicy(FileAttributes attributes, DirectorySecurity security)
        {
            if ((attributes & FileAttributes.Directory) == 0 || (attributes & FileAttributes.ReparsePoint) != 0
                || security == null) return false;
            var descriptor = new RawSecurityDescriptor(security.GetSecurityDescriptorBinaryForm(), 0);
            if (descriptor.Owner == null || (descriptor.Owner.Value != ProtectedRuntimeStaging.LocalSystemSid
                && descriptor.Owner.Value != ProtectedRuntimeStaging.AdministratorsSid)
                || (descriptor.ControlFlags & ControlFlags.DiscretionaryAclProtected) == 0
                || descriptor.DiscretionaryAcl == null || descriptor.DiscretionaryAcl.Count != 2) return false;
            var seen = new HashSet<string>();
            foreach (GenericAce entry in descriptor.DiscretionaryAcl)
            {
                var ace = entry as CommonAce;
                if (ace == null || ace.IsCallback || ace.AceQualifier != AceQualifier.AccessAllowed
                    || ace.AceFlags != (AceFlags.ContainerInherit | AceFlags.ObjectInherit)
                    || ace.AccessMask != (int)FileSystemRights.FullControl
                    || (ace.SecurityIdentifier.Value != ProtectedRuntimeStaging.LocalSystemSid
                        && ace.SecurityIdentifier.Value != ProtectedRuntimeStaging.AdministratorsSid)
                    || !seen.Add(ace.SecurityIdentifier.Value)) return false;
            }
            return seen.Count == 2;
        }

        /// <summary>Never adopt or retry a pre-existing name, even if its ACL appears safe.</summary>
        public static void RequireNewTargetDirectory(int createError)
        {
            if (createError != 0) throw new Win32Exception(createError);
        }

        /// <summary>
        /// Parse + validate the payload JSON. Fails CLOSED on any structural problem: bad
        /// JSON, targets not an array of 1..<see cref="MaxTargets"/> strings (non-IPv4
        /// strings are skipped honestly into <paramref name="invalidTargets"/>, not fatal),
        /// manifest_url not https on the pinned portal host, missing ticket, or malformed
        /// creds. allow_interactive is strict-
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
                string normalized;
                if (TryNormalizeTarget(s, out normalized)) targets.Add(normalized); else invalidTargets.Add(s);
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

        // A value placed in the MSI property string must carry no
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
        /// WMI errors that mean "this target cannot run Win32_Product at all". Such a target fails
        /// with <see cref="InstallerUnreachableDetail"/>; there is no other install path.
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
        /// Pure job-wide ladder. A refused credential stays retired across every target.
        /// Once prompted, typed credentials replace the stored ones, even after rejection.
        /// </summary>
        public static AuthMode ResolveNextAuth(bool identityFailed, bool hasStoredCreds, bool hasPromptCreds,
            bool allowInteractive, bool consoleUserPresent, AuthState state)
        {
            if (!identityFailed) return AuthMode.Identity;
            if (state.PromptAttempted)
                return hasPromptCreds && !state.PromptRejected && !state.PromptCancelled
                    ? AuthMode.PromptCreds : AuthMode.GiveUp;
            if (hasStoredCreds && !state.StoredRejected) return AuthMode.Creds;
            if (allowInteractive && consoleUserPresent) return AuthMode.Interactive;
            return AuthMode.GiveUp;
        }

        public static AuthState RejectAuth(AuthState state, AuthMode mode)
        {
            if (mode == AuthMode.Creds) state.StoredRejected = true;
            if (mode == AuthMode.PromptCreds) state.PromptRejected = true;
            return state;
        }

        public static AuthState CompletePrompt(AuthState state, bool accepted)
        {
            state.PromptAttempted = true;
            state.PromptCancelled = !accepted;
            return state;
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
        public static string DetailForExitCode(int code)
        {
            if (code == 0) return "installed (exit 0)";
            if (code == 3010) return "installed (exit 3010, reboot required)";
            return "msiexec exit " + code;
        }

        /// <summary>The per-target line when the target's Windows Installer cannot be reached through WMI.</summary>
        public const string InstallerUnreachableDetail =
            "windows installer service can't be reached remotely; install the agent by hand";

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
        /// Known secrets are removed from both fields, including unexpected exception details.
        /// Worst case 32 lines ≈ 2.5 KB, far under
        /// the 1 MB job-output cap.
        /// </summary>
        public static string BuildOutput(List<TargetOutcome> outcomes, params string[] secrets)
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
                sb.Append('\n').Append(TryNormalizeTarget(o.Ip, out var normalized) ? normalized : "[invalid address]")
                    .Append(": ").Append(o.ResultDetail);
            var output = sb.ToString();
            foreach (var secret in secrets ?? new string[0])
                if (!string.IsNullOrEmpty(secret)) output = output.Replace(secret, "[redacted]");
            return output;
        }

        /* ================= manifest + signed MSI (immutable delivery, ticket-authed) ================= */

        /// <summary>
        /// Download to a unique file under ProtectedRuntimeStaging. Return the SAME read handle
        /// used for size/hash/signature checks; the caller holds it through all target copies.
        /// No cache survives a job. Never throws; errors never quote the key or ticket.
        /// </summary>
        private static bool EnsureMsi(DeployPayload p, out InstallManifest manifest, out FileStream installer,
            out string msiPath, out string error)
        {
            manifest = null; installer = null; msiPath = null; error = "";
            FileStream held = null;
            bool fileCreated = false;
            bool markerCreated = false;
            try
            {
                string manifestJson;
                if (!FetchManifest(p, out manifestJson, out error)) return false;
                if (!TryParseManifest(manifestJson, p.ManifestUrl, _portalUrl, out manifest, out error)) return false;
                msiPath = ProtectedRuntimeStaging.CreateFilePath("lan-deploy", ".msi");
                var stagingRoot = Path.GetDirectoryName(msiPath);
                LanDeployStaging.ReclaimOld(stagingRoot, false, DateTime.UtcNow, Log.Info);
                if (!Download(manifest.ArtifactUrl, p.InstallTicket, msiPath, manifest.Bytes, out fileCreated, out markerCreated, out error)) return false;
                held = OpenInstallerForVerification(msiPath);
                if (!ProtectedRuntimeStaging.TryValidateLaunchPathForExecution(msiPath, out var reason))
                { error = "installer staging validation failed: " + reason; return false; }
                if (!InstallerVerified(held, manifest, out error)) return false;
                Log.Info("lan_deploy: signed installer downloaded and verified (sha256 " + manifest.Sha256 + ").");
                installer = held;
                held = null; // ownership transfers to Run's finally
                return true;
            }
            catch (Exception ex)
            {
                // Transport/HTTP failures land here (a 3xx is a normal response, handled in the fetches).
                error = "installer download failed: " + RuntimeDiagnostics.DescribeException(ex);
                manifest = null;
                return false;
            }
            finally
            {
                held?.Dispose();
                if (installer == null)
                {
                    if (fileCreated) CleanupLocalInstaller(msiPath, markerCreated);
                    msiPath = null;
                }
            }
        }

        /// <summary>Deny writes and deletion until verification and every copy finish.</summary>
        public static FileStream OpenInstallerForVerification(string path) =>
            new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.Read);

        /// <summary>Rewind the held, verified stream for every target; never reopen the source path.</summary>
        public static void CopyInstaller(FileStream installer, Stream destination)
        {
            installer.Position = 0;
            installer.CopyTo(destination);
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
        private static bool Download(string url, string ticket, string path, long expectedBytes,
            out bool fileCreated, out bool markerCreated, out string error)
        {
            error = ""; fileCreated = false; markerCreated = false;
            var req = TicketRequest(url, ticket);
            try
            {
                using (var resp = (HttpWebResponse)req.GetResponse())
                {
                    int code = (int)resp.StatusCode;
                    if (code != 200) { error = "installer download refused (HTTP " + code + ")"; return false; }
                    using (var rs = resp.GetResponseStream())
                    using (var fs = new FileStream(path, FileMode.CreateNew, FileAccess.Write, FileShare.None))
                    {
                        fileCreated = true;
                        LanDeployStaging.MarkCreated(Path.GetDirectoryName(path), path, false, DateTime.UtcNow);
                        markerCreated = true;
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
        private static bool InstallerVerified(FileStream installer, InstallManifest m, out string error)
        {
            error = "";
            if (installer.Length != m.Bytes)
            { error = "installer size does not match the manifest (expected " + m.Bytes + ", got " + installer.Length + "); refusing to install"; return false; }
            var actual = Sha256Of(installer);
            if (actual != m.Sha256)
            { error = "SHA-256 mismatch (expected " + m.Sha256 + ", got " + actual + "); refusing to install"; return false; }
            return SignatureMatchesPin(installer, out error);
        }

        /// <summary>
        /// Authenticode chain (WinVerifyTrust, revocation checked on the whole chain) plus
        /// <see cref="SignerMatchesPin"/> against the certificate that signed THIS agent's own
        /// executable. Any failure, including an unsigned agent, is false.
        /// </summary>
        private static bool SignatureMatchesPin(FileStream installer, out string error)
        {
            error = "installer is not signed by the pinned 8 West Ventures, LLC certificate; refusing to install";
            try
            {
                installer.Position = 0;
                if (!WinTrustValid(installer.Name, installer.SafeFileHandle.DangerousGetHandle(), out var trustError))
                { error = "installer " + trustError; return false; }
                var own = typeof(LanDeployer).Assembly.Location;
                if (string.IsNullOrEmpty(own)) return false;
                if (!WinTrustValid(own, IntPtr.Zero, out trustError))
                { error = "running agent " + trustError; return false; }
                // This API reads by path, but the held FileShare.Read handle and protected
                // directory prevent changing or replacing that file until all copies finish.
                using (var signer = new X509Certificate2(X509Certificate.CreateFromSignedFile(installer.Name)))
                using (var self = new X509Certificate2(X509Certificate.CreateFromSignedFile(own)))
                {
                    if (!SignerMatchesPin(signer.GetNameInfo(X509NameType.SimpleName, false), signer.Thumbprint, self.Thumbprint)) return false;
                    error = "";
                    return true;
                }
            }
            catch { return false; }
        }

        private static bool WinTrustValid(string path, IntPtr heldFile, out string error)
        {
            var file = new WinTrustFileInfo { Size = (uint)Marshal.SizeOf(typeof(WinTrustFileInfo)), Path = path, File = heldFile };
            var pointer = Marshal.AllocHGlobal(Marshal.SizeOf(typeof(WinTrustFileInfo)));
            Marshal.StructureToPtr(file, pointer, false);
            // UI none, revocation on the whole chain, one file, verify then close the state.
            var data = new WinTrustData { Size = (uint)Marshal.SizeOf(typeof(WinTrustData)), UI = 2, Revocation = 1,
                Choice = 1, File = pointer, StateAction = 1, Flags = 0x80 };
            var action = new Guid("00AAC56B-CD44-11d0-8CC2-00C04FC295EE");   // WINTRUST_ACTION_GENERIC_VERIFY_V2
            try { return SignatureTrustAccepted(WinVerifyTrust(new IntPtr(-1), ref action, ref data), out error); }
            finally
            {
                data.StateAction = 2; WinVerifyTrust(new IntPtr(-1), ref action, ref data);
                Marshal.DestroyStructure(pointer, typeof(WinTrustFileInfo)); Marshal.FreeHGlobal(pointer);
            }
        }

        /// <summary>Only success is accepted. Revocation-unavailable errors change the reason, never the decision.</summary>
        public static bool SignatureTrustAccepted(int status, out string error)
        {
            error = "";
            if (status == 0) return true;
            if (status == unchecked((int)0x80092013) || status == unchecked((int)0x800B010E)
                || status == unchecked((int)0x80092012)) // offline, revocation failure, no revocation check
                error = "signature revocation could not be checked (offline or unavailable); refusing to install";
            else if (status == unchecked((int)0x800B0100))
                error = "is not signed; refusing to install";
            else
                error = "signature is invalid or untrusted; refusing to install";
            return false;
        }

        [DllImport("wintrust.dll", CharSet = CharSet.Unicode, ExactSpelling = true)]
        private static extern int WinVerifyTrust(IntPtr window, ref Guid action, ref WinTrustData data);
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct WinTrustFileInfo { public uint Size; [MarshalAs(UnmanagedType.LPWStr)] public string Path; public IntPtr File, Subject; }
        [StructLayout(LayoutKind.Sequential)]
        private struct WinTrustData { public uint Size; public IntPtr Policy, Sip; public uint UI, Revocation, Choice; public IntPtr File; public uint StateAction; public IntPtr State, Url; public uint Flags, Context; public IntPtr Signature; }

        private static void CleanupLocalInstaller(string path, bool markerCreated = true)
        {
            if (path == null) return;
            try
            {
                using (LanDeployStaging.PinDirectories(Path.GetDirectoryName(path)))
                {
                    File.Delete(path);
                    if (markerCreated) File.Delete(path + LanDeployStaging.LocalMarkerSuffix);
                }
            }
            catch { Log.Warn("lan_deploy: local staging left for later reclaim"); }
        }

        public static string Sha256Of(FileStream installer)
        {
            installer.Position = 0;
            using (var sha = SHA256.Create())
                return BitConverter.ToString(sha.ComputeHash(installer)).Replace("-", "").ToLowerInvariant();
        }

        /* ================= per-target deploy (pure decisions tested above the transport boundary) ================= */

        /// <summary>
        /// Work one target through the auth ladder: identity → payload creds → one-time
        /// interactive prompt → giveup. The prompt fires at most once per JOB (shared
        /// <see cref="PromptContext"/>); its creds are reused for later targets. A stored or typed
        /// password that is REJECTED once is never tried again in this job, on any target: one
        /// wrong password must cost one failed logon, not one per computer (account lockout).
        /// A refused stored password may still be followed by the one-time prompt.
        /// Every return is an honest per-target outcome line.
        /// </summary>
        private static TargetOutcome DeployToTarget(string ip, DeployPayload payload, FileStream installer, string properties, PromptContext prompt)
        {
            if (!TryNormalizeTarget(ip, out var normalized))
                return new TargetOutcome("[invalid address]", OutcomeKind.Invalid, "invalid target (not IPv4)");
            ip = normalized;
            if (!IsOnSenderSubnet(ip, SenderAddresses()))
                return new TargetOutcome(ip, OutcomeKind.Invalid, "invalid target (outside sender /24)");
            // (a) Connectivity gate: no SMB listener => don't burn the auth ladder at all.
            if (!TcpOpen(ip, 445, TcpGateMs))
                return new TargetOutcome(ip, OutcomeKind.SmbUnreachable, "smb unreachable");

            bool identityFailed = false;
            bool credsAttempted = false, promptCredsAttempted = false;
            bool stagedFolderLeft = false;

            while (true)
            {
                var mode = ResolveNextAuth(identityFailed, payload.CredUser != null, prompt.User != null,
                    payload.AllowInteractive, ConsoleUserPresent(), prompt.State);
                if (mode == AuthMode.GiveUp)
                    return new TargetOutcome(ip, OutcomeKind.AuthFailed,
                        AuthFailedDetail(true, credsAttempted, promptCredsAttempted, prompt.State.PromptCancelled))
                        { StagedFolderLeft = stagedFolderLeft };

                if (mode == AuthMode.Interactive)
                {
                    Log.Info("lan_deploy: requesting one-time admin credentials from the console user (job allows interactive).");
                    char[] pu, pp;
                    var accepted = TryPromptForCreds(out pu, out pp);
                    prompt.State = CompletePrompt(prompt.State, accepted);
                    prompt.User = pu; prompt.Pass = pp;
                    continue;
                }

                bool useCreds = mode == AuthMode.Creds || mode == AuthMode.PromptCreds;
                var user = mode == AuthMode.PromptCreds ? prompt.User : (useCreds ? payload.CredUser : null);
                var pass = mode == AuthMode.PromptCreds ? prompt.Pass : (useCreds ? payload.CredPass : null);
                var res = AttemptInstall(ip, useCreds, user, pass, installer, properties);
                stagedFolderLeft |= res.StagedFolderLeft;
                res.StagedFolderLeft = stagedFolderLeft;
                if (res.Kind != OutcomeKind.AuthFailed) return res;
                prompt.State = RejectAuth(prompt.State, mode);
                if (useCreds)
                {
                    if (mode == AuthMode.PromptCreds) { promptCredsAttempted = true; prompt.Clear(); }
                    else credsAttempted = true;
                }
                else identityFailed = true;
            }
        }

        private static IEnumerable<string> SenderAddresses()
        {
            try
            {
                return NetworkInterface.GetAllNetworkInterfaces()
                    .Where(n => n.OperationalStatus == OperationalStatus.Up && n.NetworkInterfaceType != NetworkInterfaceType.Loopback)
                    .SelectMany(n => n.GetIPProperties().UnicastAddresses)
                    .Where(a => a.Address.AddressFamily == AddressFamily.InterNetwork)
                    .Select(a => a.Address.ToString()).ToArray();
            }
            catch { return new string[0]; }
        }

        /// <summary>
        /// One install attempt under one auth context: (optionally) open an SMB session as the
        /// supplied user, stage the signed MSI in \\ip\admin$\Temp, run Windows Installer on the
        /// target through WMI Win32_Product.Install with the property string (the key) in the call,
        /// and clean up. Access-denied ANYWHERE in the chain yields AuthFailed (the ladder advances);
        /// anything else is an honest Failed line. A target where Win32_Product cannot be used at
        /// all fails with a plain reason; nothing else is tried.
        /// </summary>
        private static TargetOutcome AttemptInstall(string ip, bool useCreds, char[] user, char[] pass,
            FileStream installer, string properties)
        {
            var staging = new TargetStagingPaths(ip);
            ip = staging.Ip;
            var share = staging.Share;
            bool connected = false;
            bool directoryCreated = false;
            bool msiCreated = false;
            bool markerCreated = false;
            IDisposable stagingRootPins = null;
            TargetOutcome outcome = null;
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
                        return outcome = new TargetOutcome(ip,
                            IsSmbAuthError(rc) ? OutcomeKind.AuthFailed : OutcomeKind.Failed,
                            "smb connect failed (win32 " + rc + ")");
                    connected = true;
                }

                stagingRootPins = LanDeployStaging.PinDirectories(staging.Root);
                LanDeployStaging.ReclaimOld(staging.Root, true, DateTime.UtcNow, Log.Info);
                // Apply the protected DACL IN the atomic create operation, never afterwards.
                // An existing name is a failure; do not adopt it, overwrite it, or clean it up.
                RequireNewTargetDirectory(CreateTargetDirectory(staging.Directory));
                directoryCreated = true;
                if (!IsTargetStagingPolicy(File.GetAttributes(staging.Directory),
                    Directory.GetAccessControl(staging.Directory, AccessControlSections.Owner | AccessControlSections.Access)))
                    return outcome = new TargetOutcome(ip, OutcomeKind.Failed, "copy/exec failed (unsafe staging directory)");
                LanDeployStaging.MarkCreated(staging.Root, staging.Directory, true, DateTime.UtcNow);
                markerCreated = true;
                using (var destination = new FileStream(staging.Msi, FileMode.CreateNew, FileAccess.Write, FileShare.None))
                {
                    msiCreated = true;
                    CopyInstaller(installer, destination);
                }

                string wmiError;
                int exitCode;
                var wr = WmiProductInstall(staging, properties, useCreds, user, pass,
                                           out exitCode, out wmiError);
                if (wr == WmiResult.AuthFailed) return outcome = new TargetOutcome(ip, OutcomeKind.AuthFailed, "");
                if (wr == WmiResult.Success)
                    return outcome = new TargetOutcome(ip, KindForExitCode(exitCode), DetailForExitCode(exitCode));
                if (wr == WmiResult.Failed)
                    return outcome = new TargetOutcome(ip, OutcomeKind.Failed, "wmi install failed (" + Short(wmiError) + ")");

                // WmiResult.Unavailable: this target cannot run Win32_Product at all.
                return outcome = new TargetOutcome(ip, OutcomeKind.Failed, InstallerUnreachableDetail);
            }
            catch (Exception ex)
            {
                if (IsAccessDenied(ex)) return outcome = new TargetOutcome(ip, OutcomeKind.AuthFailed, "");
                return outcome = new TargetOutcome(ip, OutcomeKind.Failed, "copy/exec failed (" + ex.GetType().Name + ")");
            }
            finally
            {
                // Remove only objects created by this attempt, before disconnecting SMB.
                // A timed-out WMI call may still have the MSI open. Keep the locked ACL and
                // mark the returned object (also when returning through this finally block).
                if (directoryCreated && !TryCleanupTargetStaging(staging.Directory, staging.Msi, msiCreated, markerCreated))
                {
                    if (outcome != null) outcome.StagedFolderLeft = true;
                    Log.Warn("lan_deploy " + ip + ": staged folder left");
                }
                stagingRootPins?.Dispose();
                if (connected) try { WNetCancelConnection2(share, 0, true); } catch { }
            }
        }

        /// <summary>Only call for a directory this attempt created. Failure never relaxes its ACL.</summary>
        public static bool TryCleanupTargetStaging(string directory, string msi, bool msiCreated, bool markerCreated = false)
        {
            try
            {
                if (msiCreated) File.Delete(msi);
                if (markerCreated) File.Delete(Path.Combine(directory, LanDeployStaging.MarkerName));
                Directory.Delete(directory, recursive: false);
                return true;
            }
            catch { return false; }
        }

        // CreateDirectoryW fails with ERROR_ALREADY_EXISTS instead of returning an existing
        // directory like Directory.CreateDirectory does. The binary descriptor is carried over SMB.
        private static int CreateTargetDirectory(string path)
        {
            var descriptor = TargetStagingAcl().GetSecurityDescriptorBinaryForm();
            var pinned = GCHandle.Alloc(descriptor, GCHandleType.Pinned);
            try
            {
                var security = new SECURITY_ATTRIBUTES
                {
                    nLength = Marshal.SizeOf(typeof(SECURITY_ATTRIBUTES)),
                    lpSecurityDescriptor = pinned.AddrOfPinnedObject(),
                    bInheritHandle = false,
                };
                if (CreateDirectoryW(path, ref security)) return 0;
                var error = Marshal.GetLastWin32Error();
                return error == 0 ? -1 : error;
            }
            finally { pinned.Free(); }
        }

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true, ExactSpelling = true)]
        [return: MarshalAs(UnmanagedType.Bool)]
        private static extern bool CreateDirectoryW(string path, ref SECURITY_ATTRIBUTES security);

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

        private static bool IsAccessDenied(Exception ex)
        {
            if (ex is UnauthorizedAccessException) return true;
            if (ex is Win32Exception win32) return IsSmbAuthError(win32.NativeErrorCode);
            if (ex.HResult == unchecked((int)0x80070005)) return true;   // E_ACCESSDENIED (DCOM/WMI)
            return IsSmbAuthError(ex.HResult & 0xFFFF);                  // .NET wraps Win32 as 0x8007xxxx
        }

        /// <summary>Win32 codes that mean "the credentials were rejected" (vs. transport problems).</summary>
        public static bool IsSmbAuthError(int win32)
        {
            switch (win32)
            {
                case 5:     // ERROR_ACCESS_DENIED
                case 86:    // ERROR_INVALID_PASSWORD
                case 2202:  // ERROR_BAD_USERNAME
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
        private static WmiResult WmiProductInstall(TargetStagingPaths staging, string properties, bool useCreds,
            char[] user, char[] pass, out int exitCode, out string error)
        {
            exitCode = -1; error = "";
            try
            {
                var scope = ConnectScope(staging.Ip, useCreds, user, pass);
                string packagePath;
                // Win32_OperatingSystem is a singleton. Use the same authenticated remote
                // scope for the Windows directory and Install; admin$ is not always C:\Windows.
                using (var os = new ManagementObject(scope, new ManagementPath("Win32_OperatingSystem=@"),
                    new ObjectGetOptions { Timeout = TimeSpan.FromSeconds(60) }))
                {
                    os.Get();
                    packagePath = staging.PackageLocation(os["WindowsDirectory"] as string);
                }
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
            IntPtr hInput = IntPtr.Zero, hInputWrite = IntPtr.Zero;
            LanDeployPromptHandles inherited = null;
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
                if (!SetHandleInformation(hRead, HANDLE_FLAG_INHERIT, 0)) return false;
                // CredUI never consumes stdin. Supply an EOF pipe, never the service's own stdin.
                if (!CreatePipe(out hInput, out hInputWrite, ref sa, 0)) return false;
                CloseHandle(hInputWrite); hInputWrite = IntPtr.Zero;
                inherited = new LanDeployPromptHandles(hInput, hWrite);

                var si = new STARTUPINFOEX();
                si.StartupInfo.cb = Marshal.SizeOf(typeof(STARTUPINFOEX));
                si.StartupInfo.lpDesktop = "winsta0\\default";   // the prompt must render on the user's desktop
                si.StartupInfo.dwFlags = STARTF_USESTDHANDLES;
                si.StartupInfo.hStdInput = hInput;
                si.StartupInfo.hStdOutput = hWrite;
                si.StartupInfo.hStdError = hWrite;
                si.lpAttributeList = inherited.AttributeList;

                var exe = Process.GetCurrentProcess().MainModule.FileName;
                if (!CreateProcessAsUser(hDup, exe, new StringBuilder("\"" + exe + "\" credprompt"), IntPtr.Zero, IntPtr.Zero,
                        true, CREATE_NO_WINDOW | EXTENDED_STARTUPINFO_PRESENT, IntPtr.Zero, null, ref si, out pi))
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
            { Log.Warn("lan_deploy: credential prompt failed: " + ex.GetType().Name); return false; }
            finally
            {
                inherited?.Dispose();
                if (pi.hProcess != IntPtr.Zero) CloseHandle(pi.hProcess);
                if (pi.hThread != IntPtr.Zero) CloseHandle(pi.hThread);
                if (hWrite != IntPtr.Zero) CloseHandle(hWrite);
                if (hRead != IntPtr.Zero) CloseHandle(hRead);
                if (hInput != IntPtr.Zero) CloseHandle(hInput);
                if (hInputWrite != IntPtr.Zero) CloseHandle(hInputWrite);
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
        private const uint EXTENDED_STARTUPINFO_PRESENT = 0x00080000;
        private const int STARTF_USESTDHANDLES = 0x00000100;
        private const uint HANDLE_FLAG_INHERIT = 0x00000001;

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

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct STARTUPINFOEX
        {
            public STARTUPINFO StartupInfo;
            public IntPtr lpAttributeList;
        }

        [DllImport("advapi32.dll", SetLastError = true, CharSet = CharSet.Unicode)]
        private static extern bool CreateProcessAsUser(IntPtr hToken, string lpApplicationName,
            StringBuilder lpCommandLine, IntPtr lpProcessAttributes, IntPtr lpThreadAttributes,
            bool bInheritHandles, uint dwCreationFlags, IntPtr lpEnvironment,
            string lpCurrentDirectory, ref STARTUPINFOEX lpStartupInfo, out PROCESS_INFORMATION lpProcessInformation);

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

using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Net;
using System.Security.Cryptography.X509Certificates;
using System.Text;
using System.Text.RegularExpressions;
using System.Web.Script.Serialization;
using Microsoft.Win32;

namespace EightWest.Agent
{
    /// <summary>
    /// Sanitized Authenticode verdict for a Bitdefender installer. The certificate subject is used
    /// only while evaluating policy and is never retained or logged, and no field may ever contain
    /// the installer URL — its path carries the tenant's private package token.
    /// </summary>
    public sealed class BitdefenderAuthenticodeResult
    {
        public bool SignatureTrusted { get; set; }
        public bool SignerAllowed { get; set; }
        public int NativeStatus { get; set; }
        public string OutcomeCode { get; set; } = "not_checked";
        public bool Success => SignatureTrusted && SignerAllowed;

        public string SafeSummary()
        {
            return "signature=" + RuntimeDiagnostics.SafeToken(OutcomeCode, 80)
                 + " trusted=" + (SignatureTrusted ? "true" : "false")
                 + " publisher_allowed=" + (SignerAllowed ? "true" : "false")
                 + " trust_status=" + NativeStatus;
        }
    }

    /// <summary>
    /// Fail-closed Bitdefender vendor-signature validation.
    ///
    /// Two independent facts are required and neither substitutes for the other: WinVerifyTrust
    /// must prove the embedded Authenticode signature and the Windows trust chain, AND the signer
    /// must be on the vendor allowlist. Without the second check any validly signed executable in
    /// the world would satisfy the gate, which is precisely the risk of running a downloaded file
    /// as SYSTEM.
    ///
    /// This mirrors <see cref="RustDeskInstallerTrust"/> deliberately rather than sharing it: the
    /// two allowlists must never be able to drift into each other, and a RustDesk-signed binary
    /// must not be runnable through the Bitdefender path or the reverse.
    /// </summary>
    public static class BitdefenderInstallerTrust
    {
        /// <summary>
        /// Exact vendor identities, compared whole — never by substring. "Not Bitdefender Inc"
        /// contains the vendor name and must not be accepted.
        /// </summary>
        private static readonly HashSet<string> AllowedIdentities =
            new HashSet<string>(StringComparer.OrdinalIgnoreCase)
            {
                "BITDEFENDER",
                "BITDEFENDER SRL",
                "BITDEFENDER S.R.L.",
                "BITDEFENDER SRL.",
                "SC BITDEFENDER SRL",
            };

        public static BitdefenderAuthenticodeResult Verify(string path)
        {
            if (string.IsNullOrEmpty(path) || !File.Exists(path))
                return EvaluatePolicy(false, "", "", unchecked((int)0x80070002));

            int status;
            try { status = RustDeskInstallerTrust.VerifyEmbeddedSignature(path); }
            catch (Exception ex)
            {
                return new BitdefenderAuthenticodeResult
                {
                    NativeStatus = ex.HResult,
                    OutcomeCode = "trust_check_failed",
                };
            }
            if (status != 0) return EvaluatePolicy(false, "", "", status);

            try
            {
                using (var raw = X509Certificate.CreateFromSignedFile(path))
                using (var certificate = new X509Certificate2(raw))
                {
                    var simpleName = certificate.GetNameInfo(X509NameType.SimpleName, false) ?? "";
                    return EvaluatePolicy(true, simpleName, certificate.Subject ?? "", status);
                }
            }
            catch (Exception ex)
            {
                return new BitdefenderAuthenticodeResult
                {
                    SignatureTrusted = true,
                    NativeStatus = ex.HResult,
                    OutcomeCode = "signer_identity_unreadable",
                };
            }
        }

        /// <summary>Pure policy seam used by production validation and the assertion harness.</summary>
        public static BitdefenderAuthenticodeResult EvaluatePolicy(
            bool signatureTrusted, string signerSimpleName, string signerSubject, int nativeStatus = 0)
        {
            var allowed = signatureTrusted && IsAllowedVendorIdentity(signerSimpleName, signerSubject);
            return new BitdefenderAuthenticodeResult
            {
                SignatureTrusted = signatureTrusted,
                SignerAllowed = allowed,
                NativeStatus = nativeStatus,
                OutcomeCode = !signatureTrusted ? "signature_untrusted_or_invalid"
                    : allowed ? "trusted_vendor_signature" : "signer_not_allowed",
            };
        }

        /// <summary>
        /// Whole-value comparison against the allowlist. The simple name is checked first; the
        /// subject is only consulted for its CN, and only as an exact value.
        /// </summary>
        public static bool IsAllowedVendorIdentity(string signerSimpleName, string signerSubject)
        {
            if (!string.IsNullOrWhiteSpace(signerSimpleName)
                && AllowedIdentities.Contains(signerSimpleName.Trim()))
                return true;

            foreach (var part in (signerSubject ?? "").Split(','))
            {
                var trimmed = part.Trim();
                if (!trimmed.StartsWith("CN=", StringComparison.OrdinalIgnoreCase)) continue;
                if (AllowedIdentities.Contains(trimmed.Substring(3).Trim())) return true;
            }
            return false;
        }
    }

    /// <summary>The bounded facts an install job carries. Deliberately no URL and no command.</summary>
    public sealed class BitdefenderInstallPlan
    {
        public long DeploymentId;
        public string PackageRef = "";
        public string Ticket = "";
    }

    /// <summary>
    /// job_type bitdefender_install: download the authorized Bitdefender installer, prove it, run
    /// it silently as SYSTEM, and report a bounded outcome.
    ///
    /// The payload carries a deployment id, an opaque package reference and a one-shot ticket —
    /// never a URL and never a command line. The agent exchanges the ticket for the private
    /// installation link at run time; the link exists in memory for the length of one download and
    /// is never written to disk, to the agent log, or into any reported result. That is why every
    /// summary here is built from codes rather than from strings the caller supplied.
    ///
    /// Nothing in this file uninstalls, stops or removes anything. If a competing security product
    /// is to be removed, that is the selected GravityZone package's own approved behaviour, it
    /// happens inside the vendor's installer, and the technician was warned before confirming.
    /// </summary>
    public static class BitdefenderInstaller
    {
        /// <summary>Sentinel used when the installer had to be terminated. Never a real exit code.</summary>
        public const int TimeoutExitCode = -777;

        private const int MaxInstallerBytes = 400 * 1024 * 1024;
        private const int DownloadTimeoutMs = 10 * 60 * 1000;
        private const int InstallTimeoutMs = 30 * 60 * 1000;

        /// <summary>
        /// Parse the job payload. Closed-world: an unexpected key is a refusal, not an ignored
        /// extra. A payload that could smuggle a url, a command or an argument string would turn
        /// this dedicated job type into a general execution surface under another name.
        /// </summary>
        public static BitdefenderInstallPlan ParsePayload(string payload)
        {
            if (string.IsNullOrWhiteSpace(payload)) return null;
            Dictionary<string, object> fields;
            try { fields = new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(payload); }
            catch { return null; }
            if (fields == null) return null;

            foreach (var key in fields.Keys)
                if (key != "deployment_id" && key != "package_ref" && key != "ticket") return null;

            long deploymentId;
            try { deploymentId = Convert.ToInt64(fields.ContainsKey("deployment_id") ? fields["deployment_id"] : null); }
            catch { return null; }
            if (deploymentId <= 0) return null;

            var packageRef = fields.ContainsKey("package_ref") ? Convert.ToString(fields["package_ref"]) ?? "" : "";
            var ticket = fields.ContainsKey("ticket") ? Convert.ToString(fields["ticket"]) ?? "" : "";
            if (!IsPackageRef(packageRef) || !IsTicket(ticket)) return null;

            return new BitdefenderInstallPlan { DeploymentId = deploymentId, PackageRef = packageRef, Ticket = ticket };
        }

        private static bool IsPackageRef(string value)
        {
            if (string.IsNullOrEmpty(value) || value.Length != 36 || !value.StartsWith("pkg_", StringComparison.Ordinal))
                return false;
            for (int i = 4; i < value.Length; i++)
            {
                var c = value[i];
                if (!((c >= '0' && c <= '9') || (c >= 'a' && c <= 'f'))) return false;
            }
            return true;
        }

        private static bool IsTicket(string value)
        {
            if (string.IsNullOrEmpty(value) || value.Length < 24 || value.Length > 128) return false;
            return value.All(c => char.IsLetterOrDigit(c) || c == '-' || c == '_');
        }

        /// <summary>
        /// The only shape of link this agent will fetch. Absolute HTTPS, no embedded credentials,
        /// a real path, bounded length. The authoritative check is the signature gate after the
        /// download; this simply refuses obviously wrong destinations before any network call.
        /// </summary>
        public static bool IsAllowedInstallerUrl(string value)
        {
            if (string.IsNullOrEmpty(value) || value.Length > 2048) return false;
            Uri uri;
            if (!Uri.TryCreate(value, UriKind.Absolute, out uri)) return false;
            if (!string.Equals(uri.Scheme, "https", StringComparison.OrdinalIgnoreCase)) return false;
            if (string.IsNullOrWhiteSpace(uri.Host)) return false;
            if (!string.IsNullOrEmpty(uri.UserInfo)) return false;
            return !string.IsNullOrEmpty(uri.AbsolutePath) && uri.AbsolutePath != "/";
        }

        /// <summary>
        /// Map the installer's exit code and the machine's pending-reboot signal onto the closed
        /// outcome vocabulary the portal accepts. 3010 is ERROR_SUCCESS_REBOOT_REQUIRED: the
        /// install worked but is not finished, and reporting it as plain success would let a
        /// deployment look complete on a machine that has not yet loaded the product.
        /// </summary>
        public static string ClassifyExit(int exitCode, bool rebootPending)
        {
            if (exitCode == TimeoutExitCode) return "installer_timeout";
            if (exitCode == 3010) return "reboot_required";
            if (exitCode != 0) return "installer_exit_nonzero";
            return rebootPending ? "reboot_required" : "ok";
        }

        /// <summary>
        /// No outcome this agent can report is a claim that the endpoint is protected. Success is
        /// GravityZone's statement, reconciled by the portal; the agent only ever reports what the
        /// installer did on this machine.
        /// </summary>
        public static bool OutcomeIsSuccessClaim(string outcome) => false;

        /// <summary>
        /// The closed outcome vocabulary, mirroring the portal's bd_deploy_outcome_codes(). Anything
        /// outside it collapses to unknown_error, so no agent or vendor text can ever reach the
        /// ledger — agent output can contain the installer URL.
        /// </summary>
        private static readonly HashSet<string> OutcomeCodes =
            new HashSet<string>(StringComparer.Ordinal)
            {
                "ok", "already_installed", "link_unavailable", "download_failed", "download_too_large",
                "signature_untrusted_or_invalid", "signer_not_allowed", "installer_exit_nonzero",
                "installer_timeout", "reboot_required", "prerequisite_missing",
                "incompatible_security_software", "insufficient_disk_space",
                "another_install_in_progress", "canceled", "unknown_error",
            };

        public static string ClassifyOutcomeCode(string value)
            => value != null && OutcomeCodes.Contains(value) ? value : "unknown_error";

        /// <summary>An existing installation is reported and left alone. It is never overwritten.</summary>
        public static string EvaluateExistingInstall(bool installed, string version)
            => installed ? "already_installed" : "";

        /// <summary>Read-only detection of an existing Bitdefender Endpoint Security Tools install.</summary>
        public static bool DetectInstalled(out string version)
        {
            version = "";
            foreach (var view in new[] { RegistryView.Registry64, RegistryView.Registry32 })
            {
                try
                {
                    using (var baseKey = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, view))
                    using (var key = baseKey.OpenSubKey(@"SOFTWARE\Bitdefender\Endpoint Security"))
                    {
                        if (key == null) continue;
                        version = RuntimeDiagnostics.SafeToken(
                            Convert.ToString(key.GetValue("ProductVersion") ?? "") ?? "", 40);
                        return true;
                    }
                }
                catch { /* an unreadable hive is not proof of absence; the service check follows */ }
            }
            try
            {
                foreach (var service in System.ServiceProcess.ServiceController.GetServices())
                using (service)
                {
                    if (string.Equals(service.ServiceName, "EPSecurityService", StringComparison.OrdinalIgnoreCase)
                        || string.Equals(service.ServiceName, "EPIntegrationService", StringComparison.OrdinalIgnoreCase))
                        return true;
                }
            }
            catch { }
            return false;
        }

        /// <summary>Bounded, read-only description of other security products present. Never acted on.</summary>
        public static string DescribeCompetingSoftware(string[] productNames)
        {
            if (productNames == null || productNames.Length == 0) return "competing=none";
            var names = productNames
                .Where(n => !string.IsNullOrWhiteSpace(n))
                .Select(n => RuntimeDiagnostics.SafeToken(n.Trim(), 60))
                .Take(4)
                .ToArray();
            return names.Length == 0 ? "competing=none" : "competing=" + string.Join(",", names);
        }

        /// <summary>
        /// One-line verdict for the agent log and the job result. Built only from codes and
        /// numbers, so it cannot carry the installation link or any vendor text.
        /// </summary>
        public static string Describe(BitdefenderAuthenticodeResult trust, int exitCode, bool rebootPending)
        {
            var verdict = trust ?? new BitdefenderAuthenticodeResult();
            return "outcome=" + RuntimeDiagnostics.SafeToken(ClassifyExit(exitCode, rebootPending), 40)
                 + " exit=" + exitCode
                 + " reboot_pending=" + (rebootPending ? "true" : "false")
                 + " " + verdict.SafeSummary();
        }

        /// <summary>True when Windows reports a restart is already pending for this machine.</summary>
        public static bool RebootPending()
        {
            foreach (var probe in new[]
            {
                @"SOFTWARE\Microsoft\Windows\CurrentVersion\Component Based Servicing\RebootPending",
                @"SOFTWARE\Microsoft\Windows\CurrentVersion\WindowsUpdate\Auto Update\RebootRequired",
            })
            {
                try
                {
                    using (var baseKey = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64))
                    using (var key = baseKey.OpenSubKey(probe))
                        if (key != null) return true;
                }
                catch { }
            }
            return false;
        }

        /// <summary>
        /// Download the installer to a private scratch directory. The URL is never logged beyond
        /// its scheme and host, never written to disk, and never returned.
        /// </summary>
        public static bool Download(string url, string destinationPath, out string outcome)
        {
            outcome = "download_failed";
            if (!IsAllowedInstallerUrl(url)) { outcome = "link_unavailable"; return false; }
            try
            {
                ServicePointManager.SecurityProtocol |= SecurityProtocolType.Tls12;
                Log.Info("Downloading Bitdefender installer from " + RuntimeDiagnostics.DescribeUrl(url));
                var request = (HttpWebRequest)WebRequest.Create(url);
                request.Method = "GET";
                request.Timeout = DownloadTimeoutMs;
                request.ReadWriteTimeout = DownloadTimeoutMs;
                request.AllowAutoRedirect = false;
                using (var response = (HttpWebResponse)request.GetResponse())
                {
                    if ((int)response.StatusCode != 200) { outcome = "download_failed"; return false; }
                    if (response.ContentLength > MaxInstallerBytes) { outcome = "download_too_large"; return false; }
                    using (var input = response.GetResponseStream())
                    using (var output = new FileStream(destinationPath, FileMode.Create, FileAccess.Write, FileShare.None))
                    {
                        var buffer = new byte[81920];
                        long total = 0;
                        int read;
                        while (input != null && (read = input.Read(buffer, 0, buffer.Length)) > 0)
                        {
                            total += read;
                            if (total > MaxInstallerBytes) { outcome = "download_too_large"; return false; }
                            output.Write(buffer, 0, read);
                        }
                        if (total == 0) { outcome = "download_failed"; return false; }
                    }
                }
                outcome = "";
                return true;
            }
            catch (Exception ex)
            {
                // The exception message can echo the request URI, so it is never surfaced.
                Log.Warn("Bitdefender installer download failed: " + RuntimeDiagnostics.SafeToken(ex.GetType().Name, 80));
                outcome = "download_failed";
                return false;
            }
        }

        /// <summary>
        /// Run the verified installer silently, with a hard timeout. The only argument string
        /// passed is the one the GravityZone downloader stub (setupdownloader_*.exe) accepts for a
        /// silent install: "/bdparams /silent silent". "/silent" alone left the stub idle — no
        /// network, no kit, no log — on the first canary (2026-09-13) until the timeout killed it.
        /// No argument is ever taken from the payload, the portal, or the provider.
        /// </summary>
        public static int RunSilently(string installerPath)
        {
            var psi = new ProcessStartInfo(installerPath, "/bdparams /silent silent")
            {
                UseShellExecute = false,
                CreateNoWindow = true,
                RedirectStandardOutput = false,
                RedirectStandardError = false,
            };
            using (var process = new Process { StartInfo = psi })
            {
                process.Start();
                if (!process.WaitForExit(InstallTimeoutMs))
                {
                    try { process.Kill(); } catch { }
                    return TimeoutExitCode;
                }
                return process.ExitCode;
            }
        }

        /// <summary>
        /// The installer's own file name, taken from the link and kept unchanged on disk. The
        /// GravityZone downloader stub identifies its package from its file name
        /// (setupdownloader_[encoded-package-id].exe); renamed, it cannot find its package and
        /// exits — exactly what the first real install attempt did (2026-09-13, exit 3, saved as
        /// "bdinstaller.exe"). Bitdefender's guidance: do not alter the installer file name.
        /// Only that exact shape is accepted, decoded once, with no path separators; anything
        /// else refuses the link before download. The name is never logged (it carries the
        /// package token).
        /// </summary>
        public static string InstallerFileName(string link)
        {
            Uri uri;
            if (!IsAllowedInstallerUrl(link) || !Uri.TryCreate(link, UriKind.Absolute, out uri)) return null;
            string last = uri.AbsolutePath;
            int slash = last.LastIndexOf('/');
            if (slash >= 0) last = last.Substring(slash + 1);
            last = Uri.UnescapeDataString(last);
            return InstallerFileNamePattern.IsMatch(last) ? last : null;
        }

        private static readonly Regex InstallerFileNamePattern =
            new Regex(@"^setupdownloader_\[[A-Za-z0-9+=_-]{4,255}\]\.exe$", RegexOptions.IgnoreCase | RegexOptions.CultureInvariant);

        /// <summary>The private scratch directory for one deployment. Removed when the job ends.</summary>
        public static string ScratchDirectory(long deploymentId)
        {
            return Path.Combine(
                Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
                "8WestIT", "Agent", "bdinstall", deploymentId.ToString());
        }

        /// <summary>Best-effort removal of the downloaded installer and its directory.</summary>
        public static void Cleanup(string directory)
        {
            try { if (Directory.Exists(directory)) Directory.Delete(directory, true); }
            catch { /* a leftover scratch file is not worth failing a completed install over */ }
        }
    }
}

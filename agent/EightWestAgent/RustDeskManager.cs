using System;
using System.ComponentModel;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Net;
using System.Security.Cryptography;
using System.ServiceProcess;
using System.Text;

namespace EightWest.Agent
{
    /// <summary>Sanitized outcome of launching the vendor installer process.</summary>
    public sealed class RustDeskProcessLaunchResult
    {
        public bool LaunchAttempted { get; set; }
        public bool StartSucceeded { get; set; }
        public bool Returned { get; set; }
        public bool TimedOut { get; set; }
        public bool KillRequestedAfterTimeout { get; set; }
        public bool ExitedAfterTimeout { get; set; }
        public bool KilledAfterTimeout { get; set; }
        public int? Win32ErrorCode { get; set; }
        public int? ExitCode { get; set; }
        public string FailureType { get; set; } = "";

        public string SafeSummary()
        {
            return "start=" + (StartSucceeded ? "ok" : "failed")
                 + " returned=" + (Returned ? "true" : "false")
                 + " timeout=" + (TimedOut ? "true" : "false")
                 + " kill_requested=" + (KillRequestedAfterTimeout ? "true" : "false")
                 + " timeout_exit=" + (ExitedAfterTimeout ? "true" : "false")
                 + " exit=" + (ExitCode.HasValue ? ExitCode.Value.ToString() : "none")
                 + " win32=" + (Win32ErrorCode.HasValue ? Win32ErrorCode.Value.ToString() : "none")
                 + (string.IsNullOrEmpty(FailureType) ? "" : " failure=" + RuntimeDiagnostics.SafeToken(FailureType, 120));
        }
    }

    /// <summary>Complete postcondition receipt for one validated RustDesk install attempt.</summary>
    public sealed class RustDeskInstallResult
    {
        public bool ValidationSucceeded { get; set; }
        public RustDeskProcessLaunchResult Process { get; set; } = new RustDeskProcessLaunchResult();
        public bool ExecutableAppeared { get; set; }
        public bool ServiceDiscovered { get; set; }
        public bool ServiceRunning { get; set; }
        public string ServiceState { get; set; } = "not-installed";
        public string OutcomeCode { get; set; } = "not_attempted";
        public bool Success { get; set; }

        public string SafeSummary()
        {
            return "outcome=" + RuntimeDiagnostics.SafeToken(OutcomeCode, 80)
                 + " validation=" + (ValidationSucceeded ? "ok" : "failed")
                 + " " + (Process ?? new RustDeskProcessLaunchResult()).SafeSummary()
                 + " exe=" + (ExecutableAppeared ? "present" : "missing")
                 + " service=" + RuntimeDiagnostics.SafeToken(ServiceState, 80)
                 + " running=" + (ServiceRunning ? "true" : "false");
        }
    }

    /// <summary>
    /// Immutable-by-convention cache object. Core heartbeat/realtime code reads this object only;
    /// all live RustDesk file/process/service probes happen on optional background work.
    /// </summary>
    public sealed class RustDeskRuntimeSnapshot
    {
        public bool Installed { get; set; }
        public string ExePath { get; set; } = "";
        public string DeviceId { get; set; } = "";
        public string Version { get; set; } = "";
        public string ServiceState { get; set; } = "not-probed";
        public List<string> ConfigWarnings { get; set; } = new List<string>();

        public static RustDeskRuntimeSnapshot Unavailable()
            => new RustDeskRuntimeSnapshot { ServiceState = "not-probed" };

        public static RustDeskRuntimeSnapshot Capture(RustDeskManager manager)
        {
            if (manager == null) return Unavailable();
            var snapshot = new RustDeskRuntimeSnapshot();
            try { snapshot.Installed = manager.IsInstalled; } catch { }
            try { snapshot.ExePath = RustDeskManager.ExePath ?? ""; } catch { }
            try { snapshot.DeviceId = snapshot.Installed ? manager.GetId() : ""; } catch { }
            try { snapshot.Version = manager.InstalledVersion(); } catch { }
            try { snapshot.ServiceState = manager.ServiceState(); } catch { snapshot.ServiceState = "unavailable"; }
            try { snapshot.ConfigWarnings = manager.ConfigWarnings() ?? new List<string>(); } catch { }
            return snapshot;
        }
    }

    /// <summary>
    /// Owns the RustDesk client used for remote-support sessions:
    ///  - silently installs RustDesk if it isn't present (bundled or HTTPS download), but only
    ///    after both the pinned hash and trusted PURSLANE/RustDesk signature validate
    ///  - points it at your self-hosted relay (hbbs/hbbr on your VPS)
    ///  - sets a permanent unattended password and VERIFIES it was applied
    ///  - reads the device ID / installed version to report back to the portal
    ///  - performs pinned, vendor-signed upgrades on portal instruction
    ///
    /// Targets RustDesk 1.4.x installed as a service. Key 1.4.x facts this class is built
    /// around (verified against rustdesk 1.4.8 source):
    ///  - rustdesk.exe ALWAYS exits 0 — success/failure of --password is signalled only by
    ///    "Done!" on stdout (GUI-subsystem binary: output is visible only when redirected).
    ///  - --password is delivered by IPC to the RUNNING RustDesk service (1s connect
    ///    timeout, no file fallback) — the service must be Running before we call it.
    ///  - An elevated/SYSTEM process's RustDesk config path remaps to the LocalService
    ///    profile, so we can read the SAME RustDesk.toml the service uses to verify the
    ///    encrypted password value actually changed.
    /// The installer URL can be overridden per-machine via HKLM\SOFTWARE\8WestIT\Agent\RustDeskUrl
    /// (an override REQUIRES a matching RustDeskSha256 value — unverified downloads are refused).
    /// </summary>
    public class RustDeskManager
    {
        // Pinned, verified Windows x64 build. Override via config to bump versions.
        public const string DefaultInstallerUrl =
            "https://github.com/rustdesk/rustdesk/releases/download/1.4.8/rustdesk-1.4.8-x86_64.exe";
        // SHA-256 of the exact file above (verified against the official GitHub release asset).
        public const string DefaultInstallerSha256 =
            "F0053229FA2A2459C8B86F326C3E7423018A72F010F9758DC21BE171B112D1B2";
        public const int MaxInstallerDownloadRedirects = 5;

        public const string ServiceName = "RustDesk";

        // The service's config profile (SYSTEM-context RustDesk remaps systemprofile here).
        private const string ServiceConfigDir =
            @"C:\Windows\ServiceProfiles\LocalService\AppData\Roaming\RustDesk\config";
        private const string LegacySystemConfigDir =
            @"C:\Windows\System32\config\systemprofile\AppData\Roaming\RustDesk\config";

        private readonly string _relayHost;
        private readonly string _relayKey;
        private readonly string _installerUrl;
        private readonly string _installerSha256;

        public RustDeskInstallResult LastInstallResult { get; private set; } = new RustDeskInstallResult();

        // Test seam. Null in production; the default runs the real process with a hard timeout.
        public Func<string, string, int, RustDeskProcessLaunchResult> InstallerProcessRunner;
        // Test seam. Null in production; WinVerifyTrust + the narrow RustDesk publisher
        // allowlist is mandatory before any bundled/downloaded installer is executed.
        public Func<string, RustDeskAuthenticodeResult> InstallerTrustEvaluator;

        /// <summary>
        /// The relay hostname the portal handed us at enroll ("" when none). Read-only exposure
        /// for the 6.1c isolation allowlist — the management plane the firewall must keep alive.
        /// </summary>
        public string RelayHost => _relayHost;

        public RustDeskManager(string relayHost, string relayKey,
                               string installerUrl = null, string installerSha256 = null)
        {
            _relayHost = relayHost ?? "";
            _relayKey = relayKey ?? "";
            if (string.IsNullOrEmpty(installerUrl))
            {
                _installerUrl = DefaultInstallerUrl;
                _installerSha256 = DefaultInstallerSha256;
            }
            else
            {
                _installerUrl = installerUrl;
                _installerSha256 = installerSha256 ?? "";
            }
        }

        public static string ExePath
        {
            get
            {
                var pf = Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles);
                var candidate = Path.Combine(pf, "RustDesk", "rustdesk.exe");
                if (File.Exists(candidate)) return candidate;
                var pf86 = Environment.GetFolderPath(Environment.SpecialFolder.ProgramFilesX86);
                candidate = Path.Combine(pf86, "RustDesk", "rustdesk.exe");
                return File.Exists(candidate) ? candidate : null;
            }
        }

        public bool IsInstalled => ExePath != null;

        /* ---------- install ---------- */

        /// <summary>
        /// Make sure RustDesk is installed. If missing, run the bundled installer or a
        /// hash-pinned, trusted-vendor-signed download of the pinned version silently (which also registers
        /// RustDesk's own service for unattended access). Returns true once rustdesk.exe
        /// is present; also waits (best-effort) for the RustDesk service to come up so
        /// the password step that follows has a live IPC target.
        /// </summary>
        public bool EnsureInstalled()
        {
            if (IsInstalled)
            {
                bool discovered, running; string serviceState;
                ProbeService(out discovered, out running, out serviceState);
                LastInstallResult = new RustDeskInstallResult
                {
                    ValidationSucceeded = true,
                    Process = new RustDeskProcessLaunchResult
                    {
                        LaunchAttempted = false, StartSucceeded = true, Returned = true, ExitCode = 0,
                    },
                    ExecutableAppeared = true,
                    ServiceDiscovered = discovered,
                    ServiceRunning = running,
                    ServiceState = serviceState,
                    OutcomeCode = running ? "already_installed_running" : "already_installed_service_not_running",
                    // The caller separately attempts service recovery for an existing install.
                    Success = true,
                };
                return true;
            }

            // 1) Prefer the installer bundled in the MSI (sits next to the agent exe) —
            //    self-contained, works even on networks that block GitHub — but only when it
            //    matches the pinned SHA-256 AND has a trusted PURSLANE/RustDesk Authenticode
            //    signature. A swapped/corrupted/re-signed bundle is never executed.
            var bundled = Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "rustdesk-setup.exe");
            var bundledPresent = File.Exists(bundled);
            var bundledValidationSucceeded = false;
            var bundledExecutionAttempted = false;
            if (bundledPresent)
            {
                var validation = ValidateInstallerForExecution(bundled, _installerSha256);
                bundledValidationSucceeded = validation.Success;
                if (validation.Success)
                {
                    RuntimeDiagnostics.Phase("rustdesk_installer_validation_succeeded",
                        "source=bundled vendor=" + validation.Authenticode.SignerCode);
                    // A validated bundle owns this provisioning pass. A launch denial, timeout,
                    // bad exit, or missing postcondition is recorded and retried with backoff;
                    // it must not immediately download and execute a second installer.
                    bundledExecutionAttempted = true;
                    return RunInstaller(bundled, deleteAfter: false);
                }
                else
                {
                    RecordInstallerValidationFailure(validation);
                    Log.Warn("Bundled rustdesk-setup.exe refused — " + validation.SafeSummary());
                }
            }

            // 2) Fall back to downloading the pinned version — refused without a pinned hash.
            // Fallback is only for an absent or invalid bundle, never an execution failure.
            if (!ShouldDownloadFallback(bundledPresent, bundledValidationSucceeded,
                    bundledExecutionAttempted))
                return false;
            if (string.IsNullOrEmpty(_installerUrl))
            {
                LastInstallResult = new RustDeskInstallResult { OutcomeCode = "installer_source_missing" };
                return false;
            }
            if (string.IsNullOrEmpty(_installerSha256))
            {
                Log.Warn("RustDesk download refused: a custom RustDeskUrl is set without a RustDeskSha256 pin.");
                LastInstallResult = new RustDeskInstallResult { OutcomeCode = "hash_pin_missing" };
                return false;
            }
            string tmp = null;
            try
            {
                tmp = ProtectedRuntimeStaging.CreateFilePath("rustdesk-setup", ".exe");
                if (!DownloadVerified(_installerUrl, _installerSha256, tmp))
                {
                    LastInstallResult = new RustDeskInstallResult { OutcomeCode = "download_or_validation_failed" };
                    return false;
                }
                // DownloadVerified enforces HTTPS and checks the pin once. Re-check the exact
                // staged file and its Authenticode publisher immediately before execution.
                var validation = ValidateInstallerForExecution(tmp, _installerSha256);
                if (!validation.Success)
                {
                    RecordInstallerValidationFailure(validation);
                    Log.Warn("Downloaded RustDesk installer refused — " + validation.SafeSummary());
                    return false;
                }
                RuntimeDiagnostics.Phase("rustdesk_installer_validation_succeeded",
                    "source=download vendor=" + validation.Authenticode.SignerCode);
                return RunInstaller(tmp, deleteAfter: true);
            }
            catch (Exception ex)
            {
                LastInstallResult = new RustDeskInstallResult
                {
                    OutcomeCode = "download_exception",
                    Process = new RustDeskProcessLaunchResult
                    {
                        FailureType = ex.GetType().FullName ?? "Exception",
                    },
                };
                Log.Warn("RustDesk download/install failed: " + RuntimeDiagnostics.DescribeException(ex));
                return false;
            }
            finally
            {
                try { if (!string.IsNullOrEmpty(tmp) && File.Exists(tmp)) File.Delete(tmp); } catch { }
            }
        }

        /// <summary>Pure fallback policy seam used by production and the assertion harness.</summary>
        public static bool ShouldDownloadFallback(bool bundledPresent,
            bool bundledValidationSucceeded, bool bundledExecutionAttempted)
        {
            if (!bundledPresent) return true;
            return !bundledValidationSucceeded && !bundledExecutionAttempted;
        }

        /// <summary>
        /// HTTPS-only download with a mandatory SHA-256 pin. Redirects are followed manually so
        /// every hop is bounded and independently rejects plaintext or embedded credentials.
        /// False (and no executable launch) on any policy/hash mismatch.
        /// </summary>
        private static bool DownloadVerified(string url, string expectedSha256, string destPath)
        {
            Uri current;
            if (!TryParseAllowedInstallerDownloadUri(url, out current))
            {
                Log.Warn("RustDesk download refused: URL must be absolute HTTPS with no userinfo. endpoint="
                    + RuntimeDiagnostics.DescribeUrl(url));
                return false;
            }
            ServicePointManager.SecurityProtocol |= SecurityProtocolType.Tls12;
            Log.Info("Downloading RustDesk installer from " + RuntimeDiagnostics.DescribeUrl(url));

            var redirectsFollowed = 0;
            while (true)
            {
                var request = (HttpWebRequest)WebRequest.Create(current);
                request.Method = "GET";
                request.Timeout = 120000;
                request.ReadWriteTimeout = 120000;
                request.UserAgent = "EightWestAgent/" + Worker.Version;
                request.AllowAutoRedirect = false;

                using (var response = (HttpWebResponse)request.GetResponse())
                {
                    var statusCode = (int)response.StatusCode;
                    if (IsRedirectStatus(statusCode))
                    {
                        string next;
                        if (!TryResolveInstallerDownloadRedirect(
                                current.AbsoluteUri, response.Headers["Location"],
                                redirectsFollowed, out next))
                        {
                            Log.Warn("RustDesk download redirect refused. from="
                                + RuntimeDiagnostics.DescribeUrl(current.AbsoluteUri)
                                + " to=" + RuntimeDiagnostics.DescribeUrl(response.Headers["Location"])
                                + " redirects_followed=" + redirectsFollowed);
                            return false;
                        }

                        redirectsFollowed++;
                        current = new Uri(next, UriKind.Absolute);
                        RuntimeDiagnostics.Phase("rustdesk_download_redirect_followed",
                            "hop=" + redirectsFollowed + " endpoint="
                            + RuntimeDiagnostics.DescribeUrl(current.AbsoluteUri));
                        continue;
                    }

                    if (statusCode < 200 || statusCode >= 300)
                    {
                        Log.Warn("RustDesk download refused unexpected HTTP status=" + statusCode
                            + " endpoint=" + RuntimeDiagnostics.DescribeUrl(current.AbsoluteUri));
                        return false;
                    }

                    using (var source = response.GetResponseStream())
                    using (var destination = new FileStream(
                        destPath, FileMode.Create, FileAccess.Write, FileShare.None))
                    {
                        if (source == null)
                        {
                            Log.Warn("RustDesk download returned an empty response stream.");
                            return false;
                        }
                        source.CopyTo(destination);
                    }
                    break;
                }
            }

            if (!VerifyFileSha256(destPath, expectedSha256))
            {
                Log.Warn("RustDesk installer failed SHA-256 verification — deleted, not run.");
                try { File.Delete(destPath); } catch { }
                return false;
            }
            return true;
        }

        /// <summary>Pure initial/hop URL policy used by the downloader and assertion harness.</summary>
        public static bool IsAllowedInstallerDownloadUrl(string value)
        {
            Uri ignored;
            return TryParseAllowedInstallerDownloadUri(value, out ignored);
        }

        /// <summary>
        /// Pure redirect-policy seam. <paramref name="redirectsFollowed"/> is the count already
        /// consumed; a final response after five redirects is allowed, but a sixth redirect is not.
        /// Relative Location values resolve against the current trusted HTTPS hop.
        /// </summary>
        public static bool TryResolveInstallerDownloadRedirect(
            string currentUrl, string location, int redirectsFollowed, out string nextUrl)
        {
            nextUrl = "";
            if (redirectsFollowed < 0 || redirectsFollowed >= MaxInstallerDownloadRedirects)
                return false;

            Uri current;
            if (!TryParseAllowedInstallerDownloadUri(currentUrl, out current)
                || string.IsNullOrWhiteSpace(location))
                return false;

            Uri candidate;
            if (!Uri.TryCreate(current, location, out candidate)
                || !TryParseAllowedInstallerDownloadUri(candidate.AbsoluteUri, out candidate))
                return false;

            nextUrl = candidate.AbsoluteUri;
            return true;
        }

        private static bool TryParseAllowedInstallerDownloadUri(string value, out Uri uri)
        {
            uri = null;
            Uri parsed;
            if (!Uri.TryCreate(value, UriKind.Absolute, out parsed)
                || !string.Equals(parsed.Scheme, Uri.UriSchemeHttps, StringComparison.OrdinalIgnoreCase)
                || string.IsNullOrWhiteSpace(parsed.Host)
                || !string.IsNullOrEmpty(parsed.UserInfo))
                return false;
            uri = parsed;
            return true;
        }

        private static bool IsRedirectStatus(int statusCode)
            => statusCode == 301 || statusCode == 302 || statusCode == 303
                || statusCode == 307 || statusCode == 308;

        /// <summary>Streamed SHA-256 compare (case-insensitive hex). Public: exercised by tests.</summary>
        public static bool VerifyFileSha256(string path, string expectedHex)
        {
            if (string.IsNullOrEmpty(expectedHex)) return false;
            try
            {
                using (var sha = SHA256.Create())
                using (var fs = File.OpenRead(path))
                {
                    var hex = BitConverter.ToString(sha.ComputeHash(fs)).Replace("-", "");
                    return string.Equals(hex, expectedHex.Trim(), StringComparison.OrdinalIgnoreCase);
                }
            }
            catch { return false; }
        }

        private RustDeskInstallerValidationResult ValidateInstallerForExecution(
            string path, string expectedSha256)
        {
            var hashMatches = VerifyFileSha256(path, expectedSha256);
            RustDeskAuthenticodeResult signature;
            if (!hashMatches)
            {
                signature = new RustDeskAuthenticodeResult
                {
                    OutcomeCode = "signature_not_checked_after_hash_failure",
                };
            }
            else
            {
                try
                {
                    signature = (InstallerTrustEvaluator ?? RustDeskInstallerTrust.Verify)(path)
                        ?? new RustDeskAuthenticodeResult { OutcomeCode = "signature_check_returned_null" };
                }
                catch (Exception ex)
                {
                    signature = new RustDeskAuthenticodeResult
                    {
                        NativeStatus = ex.HResult,
                        OutcomeCode = "signature_check_failed",
                    };
                }
            }
            return RustDeskInstallerTrust.EvaluateExecutionGate(hashMatches, signature);
        }

        private void RecordInstallerValidationFailure(RustDeskInstallerValidationResult validation)
        {
            LastInstallResult = new RustDeskInstallResult
            {
                ValidationSucceeded = false,
                OutcomeCode = validation == null ? "validation_failed" : validation.OutcomeCode,
            };
            RuntimeDiagnostics.Phase("rustdesk_installer_validation_failed",
                (validation ?? new RustDeskInstallerValidationResult()).SafeSummary());
        }

        private bool RunInstaller(string installerPath, bool deleteAfter)
        {
            var validationSucceeded = false;
            try
            {
                // Re-open and revalidate the exact staged path at the launch boundary. The
                // earlier validation selects the source; this one gates Process.Start after
                // any intervening work. ProtectedRuntimeStaging prevents non-admin replacement.
                var launchValidation = ValidateInstallerForExecution(installerPath, _installerSha256);
                if (!launchValidation.Success)
                {
                    RecordInstallerValidationFailure(launchValidation);
                    Log.Warn("RustDesk installer changed or became untrusted before launch — "
                        + launchValidation.SafeSummary());
                    return false;
                }
                validationSucceeded = true;
                RuntimeDiagnostics.Phase("rustdesk_installer_launch_validation_succeeded",
                    "vendor=" + launchValidation.Authenticode.SignerCode);

                // Validate the complete ancestor chain, executable owner/type, and applicable
                // DACL at the final launch boundary. Keep Process.Start adjacent to this check;
                // no path lookup or mutable callback may intervene.
                string launchPathReason;
                if (!ProtectedRuntimeStaging.TryValidateLaunchPathForExecution(
                        installerPath, out launchPathReason))
                {
                    LastInstallResult = new RustDeskInstallResult
                    {
                        ValidationSucceeded = true,
                        Process = new RustDeskProcessLaunchResult
                        {
                            FailureType = "untrusted_launch_path",
                        },
                        OutcomeCode = "launch_path_untrusted",
                    };
                    RuntimeDiagnostics.Phase("rustdesk_installer_launch_path_refused",
                        "reason=" + RuntimeDiagnostics.SafeToken(launchPathReason, 80));
                    Log.Warn("RustDesk installer launch path became unsafe before execution. reason="
                        + RuntimeDiagnostics.SafeToken(launchPathReason, 80));
                    return false;
                }
                var process = LaunchInstallerProcessWithDiagnostics(installerPath, isUpdate: false);

                // The installer registers + starts the RustDesk service asynchronously; give it
                // time to appear (official deployment docs use a 20s sleep + service poll).
                bool serviceDiscovered, serviceRunning; string serviceState;
                if (process.StartSucceeded && process.Returned && !process.TimedOut
                    && process.ExitCode.HasValue && process.ExitCode.Value == 0)
                    WaitForService(60000, out serviceDiscovered, out serviceRunning, out serviceState);
                else
                    ProbeService(out serviceDiscovered, out serviceRunning, out serviceState);
                bool exeAppeared = IsInstalled;
                LastInstallResult = EvaluateInstallerOutcome(
                    validationSucceeded, process, exeAppeared, serviceDiscovered, serviceRunning, serviceState);
                RuntimeDiagnostics.Phase("rustdesk_installer_postconditions", LastInstallResult.SafeSummary());
                if (LastInstallResult.Success)
                {
                    Log.Info("RustDesk install verified (executable present; service Running).");
                    return true;
                }
                Log.Warn("RustDesk install degraded: " + LastInstallResult.SafeSummary());
                return false;
            }
            catch (Exception ex)
            {
                LastInstallResult = new RustDeskInstallResult
                {
                    ValidationSucceeded = validationSucceeded,
                    Process = new RustDeskProcessLaunchResult
                    {
                        LaunchAttempted = true,
                        FailureType = ex.GetType().FullName ?? "Exception",
                    },
                    OutcomeCode = "installer_exception",
                };
                Log.Warn("RustDesk install failed: " + RuntimeDiagnostics.DescribeException(ex));
                return false;
            }
            finally
            {
                if (deleteAfter) { try { if (File.Exists(installerPath)) File.Delete(installerPath); } catch { } }
            }
        }

        /// <summary>Pure postcondition decision used by production and the assertion harness.</summary>
        public static RustDeskInstallResult EvaluateInstallerOutcome(
            bool validationSucceeded,
            RustDeskProcessLaunchResult process,
            bool executableAppeared,
            bool serviceDiscovered,
            bool serviceRunning,
            string serviceState)
        {
            process = process ?? new RustDeskProcessLaunchResult { FailureType = "missing_process_result" };
            var result = new RustDeskInstallResult
            {
                ValidationSucceeded = validationSucceeded,
                Process = process,
                ExecutableAppeared = executableAppeared,
                ServiceDiscovered = serviceDiscovered,
                ServiceRunning = serviceRunning,
                ServiceState = string.IsNullOrEmpty(serviceState) ? "unknown" : serviceState,
            };

            if (!validationSucceeded) result.OutcomeCode = "validation_failed";
            else if (!process.StartSucceeded)
                result.OutcomeCode = process.Win32ErrorCode.HasValue ? "launch_denied_or_failed" : "launch_failed";
            else if (process.TimedOut) result.OutcomeCode = "installer_timeout";
            else if (!process.Returned) result.OutcomeCode = "installer_did_not_return";
            else if (!process.ExitCode.HasValue) result.OutcomeCode = "installer_exit_unknown";
            else if (process.ExitCode.Value != 0) result.OutcomeCode = "installer_bad_exit";
            else if (!executableAppeared) result.OutcomeCode = "executable_missing";
            else if (!serviceDiscovered) result.OutcomeCode = "service_missing";
            else if (!serviceRunning) result.OutcomeCode = "service_not_running";
            else
            {
                result.OutcomeCode = "installed_running";
                result.Success = true;
            }
            return result;
        }

        /// <summary>Log-safe URL origin; never includes path, query, fragment, userinfo, or tickets.</summary>
        public static string SafeUrlOriginForLog(string url)
            => RuntimeDiagnostics.DescribeUrl(url);

        /* ---------- service ---------- */

        /// <summary>"running" | "stopped" | "start-pending" | ... | "not-installed".</summary>
        public string ServiceState()
        {
            try
            {
                using (var sc = new ServiceController(ServiceName))
                    return sc.Status.ToString().ToLowerInvariant();
            }
            catch { return "not-installed"; }
        }

        /// <summary>Best-effort wait for the RustDesk service to exist and reach Running.</summary>
        private static bool WaitForService(int timeoutMs)
        {
            bool discovered, running; string state;
            WaitForService(timeoutMs, out discovered, out running, out state);
            return running;
        }

        private static void WaitForService(int timeoutMs, out bool discovered,
                                           out bool running, out string finalState)
        {
            discovered = false;
            running = false;
            finalState = "not-installed";
            var deadline = DateTime.UtcNow.AddMilliseconds(timeoutMs);
            while (DateTime.UtcNow < deadline)
            {
                ProbeService(out discovered, out running, out finalState);
                if (running) return;
                System.Threading.Thread.Sleep(3000);
            }
            ProbeService(out discovered, out running, out finalState);
        }

        private static void ProbeService(out bool discovered, out bool running, out string state)
        {
            discovered = false;
            running = false;
            state = "not-installed";
            try
            {
                using (var sc = new ServiceController(ServiceName))
                {
                    var status = sc.Status;
                    discovered = true;
                    running = status == ServiceControllerStatus.Running;
                    state = status.ToString().ToLowerInvariant();
                }
            }
            catch { }
        }

        /// <summary>
        /// Ensure the RustDesk service is Running (starting it if stopped) — the 1.4.x
        /// --password IPC call requires it. Returns false with a sanitized reason.
        /// </summary>
        public bool EnsureServiceRunning(int timeoutMs, out string reason)
        {
            reason = "";
            // Probe existence first so a start failure is never misreported as "not installed".
            ServiceControllerStatus status;
            try
            {
                using (var sc = new ServiceController(ServiceName)) status = sc.Status;
            }
            catch
            {
                reason = "RustDesk service is not installed";
                return false;
            }
            try
            {
                using (var sc = new ServiceController(ServiceName))
                {
                    // A StopPending service rejects Start — let the stop finish first.
                    if (status == ServiceControllerStatus.StopPending)
                    {
                        sc.WaitForStatus(ServiceControllerStatus.Stopped, TimeSpan.FromMilliseconds(timeoutMs / 2));
                        sc.Refresh();
                    }
                    if (sc.Status == ServiceControllerStatus.Stopped)
                        sc.Start();
                    sc.WaitForStatus(ServiceControllerStatus.Running, TimeSpan.FromMilliseconds(timeoutMs));
                }
                // Small settle so the daemon's IPC endpoint is accepting connections.
                System.Threading.Thread.Sleep(2000);
                return true;
            }
            catch (System.ServiceProcess.TimeoutException)
            {
                reason = "RustDesk service did not reach Running in time";
                return false;
            }
            catch (Exception ex)
            {
                reason = "RustDesk service could not be started: " + ex.Message;
                return false;
            }
        }

        /* ---------- relay config ---------- */

        /// <summary>
        /// Write relay settings into every account profile RustDesk's service might use.
        /// Idempotent: files are only rewritten when content differs, and the RustDesk
        /// service is restarted (to pick the change up) ONLY when something changed —
        /// a running service holds config in memory and can otherwise overwrite it.
        /// </summary>
        public void ApplyRelayConfig()
        {
            if (string.IsNullOrEmpty(_relayHost)) return;
            try
            {
                var paths = new[]
                {
                    LegacySystemConfigDir,
                    ServiceConfigDir,
                    Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData),
                                 "RustDesk", "config"),
                };
                bool changed = false;
                foreach (var p in paths) changed |= WriteToml(p);
                if (!changed) return;
                Log.Info("RustDesk relay config applied (" + _relayHost + ").");
                // Restart so the running service re-reads the file (no-op when not installed yet).
                RestartServiceQuiet();
            }
            catch (Exception ex) { Log.Warn("ApplyRelayConfig failed: " + ex.Message); }
        }

        /// <summary>Returns true when the file was created or its content changed.</summary>
        private bool WriteToml(string configDir)
        {
            Directory.CreateDirectory(configDir);
            var path = Path.Combine(configDir, "RustDesk2.toml");
            var sb = new StringBuilder();
            sb.AppendLine("rendezvous_server = '" + _relayHost + ":21116'");
            sb.AppendLine("nat_type = 1");
            sb.AppendLine("[options]");
            sb.AppendLine("custom-rendezvous-server = '" + _relayHost + "'");
            sb.AppendLine("relay-server = '" + _relayHost + "'");
            sb.AppendLine("api-server = ''");
            if (!string.IsNullOrEmpty(_relayKey))
                sb.AppendLine("key = '" + _relayKey + "'");
            var content = sb.ToString();
            try
            {
                if (File.Exists(path) && File.ReadAllText(path) == content) return false;
            }
            catch { /* unreadable — rewrite it */ }
            File.WriteAllText(path, content);
            return true;
        }

        private void RestartServiceQuiet()
        {
            try
            {
                using (var sc = new ServiceController(ServiceName))
                {
                    if (sc.Status == ServiceControllerStatus.Running)
                    {
                        sc.Stop();
                        sc.WaitForStatus(ServiceControllerStatus.Stopped, TimeSpan.FromSeconds(30));
                    }
                    sc.Start();
                    sc.WaitForStatus(ServiceControllerStatus.Running, TimeSpan.FromSeconds(30));
                }
                System.Threading.Thread.Sleep(2000);
            }
            catch (Exception ex) { Log.Warn("RustDesk service restart failed: " + ex.Message); }
        }

        /* ---------- permanent password (verified apply) ---------- */

        /// <summary>
        /// Apply <paramref name="pw"/> as the endpoint's permanent password and VERIFY it
        /// took. Success requires the RustDesk service Running, then either the daemon's
        /// "Done!" ack on stdout or an observed change of the encrypted password value in
        /// the service's RustDesk.toml (both, normally). Never logs the password;
        /// <paramref name="detail"/> is sanitized and safe to persist/report.
        /// </summary>
        public bool TryApplyPassword(string pw, out string detail)
        {
            detail = "";
            var exe = ExePath;
            if (exe == null) { detail = "rustdesk.exe not installed"; return false; }
            if (!IsPasswordSafe(pw)) { detail = "generated password failed the charset safety check"; return false; }

            string reason;
            if (!EnsureServiceRunning(45000, out reason))
            {
                detail = "service not ready: " + Redact(reason, pw);
                return false;
            }

            // DEFINITIVE-or-null snapshot (see TryReadServicePasswordValue): a transient read
            // failure here must never masquerade as "the value used to be empty".
            var before = TryReadServicePasswordValue();

            int exitCode; bool timedOut; string output; string errOut;
            try
            {
                output = RunCapture(exe, "--password " + pw, 30000, out exitCode, out timedOut, out errOut);
            }
            catch (Exception ex)
            {
                detail = "could not run rustdesk.exe: " + Redact(ex.Message, pw);
                return false;
            }
            if (timedOut) { detail = "--password command timed out"; return false; }

            bool doneSeen = output != null && output.Contains("Done!");

            // The daemon persists the new (encrypted) value to RustDesk.toml asynchronously —
            // poll briefly for the change, keeping only DEFINITIVE reads. We always set a
            // FRESH random password, so on success the stored value must differ from the
            // snapshot (RustDesk re-encrypts with a random nonce; identical ciphertext means
            // nothing was written).
            string after = null;   // last DEFINITIVE post-apply read (null = none succeeded)
            var deadline = DateTime.UtcNow.AddSeconds(20);
            while (DateTime.UtcNow < deadline)
            {
                var read = TryReadServicePasswordValue();
                if (read != null)
                {
                    after = read;
                    if (before != null && read != "" && read != before) break;   // verified change
                }
                System.Threading.Thread.Sleep(1500);
            }

            var verdict = EvaluateApplyResult(doneSeen, before, after);
            // Redact BEFORE truncating: a secret split by truncation could no longer be matched.
            var diag = doneSeen ? "" : " (no daemon ack; output: " +
                Truncate(Redact(((output ?? "") + " " + (errOut ?? "")).Trim(), pw), 120) + ")";
            detail = Redact(verdict.Value + diag, pw);
            return verdict.Key;
        }

        /// <summary>
        /// Pure decision table for a --password attempt (public: exercised by tests).
        ///   doneSeen = daemon printed "Done!" (the only success signal — exit code is always 0).
        ///   before / after = tri-state config snapshots (null = NOT definitively read;
        ///                    "" = definitively no password; else the encrypted value).
        /// Rules:
        ///   - The no-ack path succeeds ONLY on two DEFINITIVE reads showing a change to a
        ///     non-empty value. An unreadable before snapshot can never satisfy it, even if
        ///     a later read returns some value (that value could be the OLD password).
        ///   - "Done!" is authoritative on RustDesk 1.4.x (printed only after the daemon's
        ///     IPC ack), so it succeeds when the config could not be double-checked — but a
        ///     DEFINITIVELY-observed unchanged value overrules it (fail).
        /// </summary>
        public static KeyValuePair<bool, string> EvaluateApplyResult(bool doneSeen, string before, string after)
        {
            bool bothDefinitive = before != null && after != null;
            bool changed = bothDefinitive && after != "" && after != before;

            if (doneSeen && changed)
                return new KeyValuePair<bool, string>(true, "applied (daemon ack + config verified)");
            if (doneSeen && bothDefinitive)   // definitively observed NOT changed-to-a-new-value
                return new KeyValuePair<bool, string>(false, "daemon acked but the stored password value did not change");
            if (doneSeen)
                return new KeyValuePair<bool, string>(true, "applied (daemon ack; config could not be double-checked)");
            if (changed)
                return new KeyValuePair<bool, string>(true, "applied (config verified; no ack text captured)");
            return new KeyValuePair<bool, string>(false, "password was NOT applied");
        }

        /// <summary>
        /// Raw (encrypted) `password` value from the service profile's RustDesk.toml, with
        /// read-success made EXPLICIT:
        ///   null  = NOT definitively read — file missing, locked, unreadable, torn/malformed
        ///           (no `=` lines, or a `password` line whose value can't be parsed);
        ///   ""    = definitively read, and no password is set (no `password` line at all);
        ///   other = the stored encrypted value.
        /// The distinction is load-bearing: the no-ack "config changed" success path may only
        /// trust DEFINITIVE before/after snapshots — a transient read failure must never be
        /// mistaken for "the value used to be empty".
        /// The FIRST existing config file decides (the service-profile dir is authoritative;
        /// the legacy dir is consulted only when the primary file doesn't exist).
        /// </summary>
        public string TryReadServicePasswordValue()
        {
            foreach (var dir in new[] { ServiceConfigDir, LegacySystemConfigDir })
            {
                var path = Path.Combine(dir, "RustDesk.toml");
                bool exists;
                try { exists = File.Exists(path); } catch { return null; }
                if (!exists) continue;
                try
                {
                    return ClassifyTomlPasswordRead(File.ReadAllText(path));
                }
                catch { return null; }   // locked / IO error / access denied => unsuccessful read
            }
            return null;   // no config file anywhere => nothing definitive to compare against
        }

        /// <summary>
        /// Classify RustDesk.toml content into the tri-state above (public: exercised by tests).
        /// </summary>
        public static string ClassifyTomlPasswordRead(string content)
        {
            // A machine-written RustDesk.toml always carries `key = value` lines; content
            // without any (empty file, torn write, garbage) is NOT a definitive read.
            if (string.IsNullOrWhiteSpace(content) || content.IndexOf('=') < 0) return null;
            var value = ParseTomlValue(content, "password");
            if (value != "") return value;
            // A `password` line that exists but parsed to "" is torn/malformed — not definitive.
            foreach (var raw in content.Split('\n'))
            {
                var line = raw.TrimEnd('\r').TrimStart();
                if (line.StartsWith("password", StringComparison.Ordinal) &&
                    line.Substring("password".Length).TrimStart().StartsWith("="))
                    return null;
            }
            return "";   // definitively read; no password set
        }

        /// <summary>Minimal TOML line scan: first `key = 'value'` / `key = "value"` at line start.</summary>
        public static string ParseTomlValue(string content, string key)
        {
            if (string.IsNullOrEmpty(content)) return "";
            foreach (var raw in content.Split('\n'))
            {
                var line = raw.TrimEnd('\r').Trim();
                if (!line.StartsWith(key, StringComparison.Ordinal)) continue;
                var rest = line.Substring(key.Length).TrimStart();
                if (!rest.StartsWith("=")) continue;
                rest = rest.Substring(1).Trim();
                if (rest.Length >= 2 && (rest[0] == '\'' || rest[0] == '"'))
                {
                    var q = rest[0];
                    var end = rest.IndexOf(q, 1);
                    return end > 0 ? rest.Substring(1, end - 1) : "";
                }
                return rest;
            }
            return "";
        }

        /* ---------- diagnostics for the portal ---------- */

        /// <summary>
        /// Option flags in the service's RustDesk2.toml that would break permanent-password
        /// use even when the password itself is correct. Surfaced to the portal as warnings.
        /// </summary>
        public List<string> ConfigWarnings()
        {
            var warns = new List<string>();
            try
            {
                var path = Path.Combine(ServiceConfigDir, "RustDesk2.toml");
                if (!File.Exists(path)) path = Path.Combine(LegacySystemConfigDir, "RustDesk2.toml");
                if (!File.Exists(path)) return warns;
                var content = File.ReadAllText(path);
                var vm = ParseTomlValue(content, "verification-method");
                if (vm == "use-temporary-password")
                    warns.Add("verification-method=use-temporary-password (permanent password logins are rejected)");
                var am = ParseTomlValue(content, "approve-mode");
                if (am == "click")
                    warns.Add("approve-mode=click (someone must accept each connection on the endpoint)");
                var dis = ParseTomlValue(content, "disable-change-permanent-password");
                if (dis == "Y" || dis == "true")
                    warns.Add("disable-change-permanent-password is set (password changes are blocked)");
            }
            catch { /* diagnostics only */ }
            return warns;
        }

        /// <summary>Installed RustDesk version: uninstall-registry DisplayVersion, else exe file metadata. "" when absent.</summary>
        public string InstalledVersion()
        {
            try
            {
                using (var baseKey = Microsoft.Win32.RegistryKey.OpenBaseKey(
                           Microsoft.Win32.RegistryHive.LocalMachine, Microsoft.Win32.RegistryView.Registry64))
                using (var key = baseKey.OpenSubKey(@"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\RustDesk"))
                {
                    var v = key?.GetValue("DisplayVersion") as string;
                    if (!string.IsNullOrEmpty(v)) return v.Trim();
                }
            }
            catch { }
            try
            {
                var exe = ExePath;
                if (exe != null)
                {
                    var v = FileVersionInfo.GetVersionInfo(exe).ProductVersion;
                    if (!string.IsNullOrEmpty(v)) return v.Trim();
                }
            }
            catch { }
            return "";
        }

        /// <summary>
        /// True when a remote session appears active: RustDesk spawns a connection-manager
        /// process (rustdesk.exe --cm) while a peer is connected. Best-effort (WMI).
        /// </summary>
        public bool HasActiveSession()
        {
            try
            {
                using (var searcher = new System.Management.ManagementObjectSearcher(
                           "SELECT CommandLine FROM Win32_Process WHERE Name='rustdesk.exe'"))
                foreach (System.Management.ManagementObject p in searcher.Get())
                {
                    var cl = p["CommandLine"] as string;
                    if (cl != null && cl.Contains("--cm")) return true;
                }
            }
            catch { /* can't tell — treat as no session */ }
            return false;
        }

        /* ---------- controlled upgrade ---------- */

        // Test seams (leave null in production — the real probes are used). SessionProbe
        // stands in for HasActiveSession(); DownloadFunc for staging. Even when that seam
        // returns true, the real pinned-hash + vendor-signature execution gate still runs.
        // They exist so the destructive-phase gating ORDER is provable in tests without
        // touching real services or the network.
        public Func<bool> SessionProbe;
        public Func<string, string, string, bool> DownloadFunc;

        private bool SessionActive() => SessionProbe != null ? SessionProbe() : HasActiveSession();

        /// <summary>
        /// Upgrade RustDesk to a pinned, admin-approved build. Sequence: refuse during an
        /// active session → HTTPS/hash-verified download → RE-CHECK for a session that began
        /// during the download → trusted-vendor signature check → RE-CHECK after validation
        /// (all gates are BEFORE anything destructive) → stop service +
        /// kill processes (a silent install over a RUNNING RustDesk is a known no-op) →
        /// --silent-install → wait for service Running → verify installed version == target
        /// and the device ID survived. NEVER touches the permanent password (config lives
        /// outside the install dir and is preserved). Returns false with a sanitized reason
        /// on any failure; <paramref name="postponed"/> distinguishes "try again later —
        /// nothing was touched" (session gates) from a real failure, so callers don't burn
        /// the retry backoff on a postponement.
        /// </summary>
        public bool TryUpdate(string url, string sha256, string targetVersion, out string detail, out bool postponed)
        {
            detail = "";
            postponed = false;
            if (string.IsNullOrEmpty(url) || string.IsNullOrEmpty(sha256) || string.IsNullOrEmpty(targetVersion))
            { detail = "update directive incomplete (url/sha256/version required)"; return false; }
            // The version string is used in a temp FILENAME below — reject (never repair)
            // anything that isn't a plain dotted version. No separators, traversal,
            // whitespace, or shell characters can reach the path.
            if (!IsValidVersionShape(targetVersion))
            { detail = "update refused: target version has an invalid format"; return false; }

            var current = InstalledVersion();
            if (VersionsEqual(current, targetVersion))
            { detail = "already at " + targetVersion; return true; }

            if (SessionActive())
            { detail = "Update postponed because a remote session is active. Nothing was changed; retry later."; postponed = true; return false; }

            var idBefore = GetId();
            string tmp = null;
            try
            {
                tmp = ProtectedRuntimeStaging.CreateFilePath(
                    "rustdesk-update-" + targetVersion.Replace('.', '-'), ".exe");
                if (!(DownloadFunc ?? DownloadVerified)(url, sha256, tmp))
                { detail = "installer download failed SHA-256 verification (or non-https URL)"; return false; }

                // SECOND session gate: the download can take minutes and a technician may have
                // connected meanwhile. Checked AFTER hash verification and IMMEDIATELY BEFORE
                // the first destructive step — past this point the service gets stopped and
                // processes killed, so an active session must abort HERE, leaving the current
                // installation, service, and credentials untouched.
                if (SessionActive())
                { detail = "Update postponed because a remote session became active during the download. Nothing was changed; retry later."; postponed = true; return false; }

                var validation = ValidateInstallerForExecution(tmp, sha256);
                if (!validation.Success)
                {
                    detail = "update refused before service changes: " + validation.SafeSummary();
                    return false;
                }

                // THIRD session gate: Authenticode validation can itself block on Windows trust
                // infrastructure. Re-check after it completes so a session that began during
                // validation cannot be torn down by the service stop below.
                if (SessionActive())
                {
                    detail = "Update postponed because a remote session became active during installer validation. Nothing was changed; retry later.";
                    postponed = true;
                    return false;
                }

                // Stop the service + kill client processes first: silently installing over a
                // running RustDesk is a documented no-overwrite failure mode.
                try
                {
                    using (var sc = new ServiceController(ServiceName))
                    {
                        if (sc.Status == ServiceControllerStatus.Running)
                        {
                            sc.Stop();
                            sc.WaitForStatus(ServiceControllerStatus.Stopped, TimeSpan.FromSeconds(45));
                        }
                    }
                }
                catch { /* not installed / already stopped */ }
                foreach (var p in Process.GetProcessesByName("rustdesk"))
                { try { p.Kill(); p.WaitForExit(5000); } catch { } }

                // The file was trusted before destructive work and lives below a machine-only
                // ACL. Re-open it one final time at the Process.Start boundary; if AV or an
                // administrator replaced/quarantined it meanwhile, fail closed and recover the
                // existing service in the catch path.
                var launchValidation = ValidateInstallerForExecution(tmp, sha256);
                if (!launchValidation.Success)
                {
                    RuntimeDiagnostics.Phase("rustdesk_update_launch_validation_failed",
                        launchValidation.SafeSummary());
                    throw new InvalidOperationException(
                        "RustDesk update installer failed launch-boundary validation: "
                        + launchValidation.SafeSummary());
                }

                string launchPathReason;
                if (!ProtectedRuntimeStaging.TryValidateLaunchPathForExecution(
                        tmp, out launchPathReason))
                {
                    RuntimeDiagnostics.Phase("rustdesk_update_launch_path_refused",
                        "reason=" + RuntimeDiagnostics.SafeToken(launchPathReason, 80));
                    throw new InvalidOperationException(
                        "RustDesk update installer launch path became unsafe: "
                        + RuntimeDiagnostics.SafeToken(launchPathReason, 80));
                }
                var installProcess = LaunchInstallerProcessWithDiagnostics(tmp, isUpdate: true);
                if (!installProcess.StartSucceeded || installProcess.TimedOut || !installProcess.Returned
                    || !installProcess.ExitCode.HasValue || installProcess.ExitCode.Value != 0)
                    throw new InvalidOperationException("RustDesk update installer process failed: "
                        + installProcess.SafeSummary());
                WaitForService(90000);
                // The installer normally restarts the service itself; make sure — and this
                // result GATES success: version + ID alone don't prove the endpoint is
                // remotely reachable (--get-id reads config directly, service or not).
                string svcReason;
                bool svcRunning = EnsureServiceRunning(30000, out svcReason);

                var verdict = EvaluateUpdateOutcome(current, InstalledVersion(), targetVersion,
                                                    svcRunning, svcReason, idBefore, GetId());
                detail = verdict.Value;
                return verdict.Key;
            }
            catch (Exception ex)
            {
                detail = "update_failed " + RuntimeDiagnostics.DescribeException(ex);
                // Best-effort: never leave the endpoint with the service down.
                string _;
                EnsureServiceRunning(30000, out _);
                return false;
            }
            finally
            {
                try { if (!string.IsNullOrEmpty(tmp) && File.Exists(tmp)) File.Delete(tmp); } catch { }
            }
        }

        /// <summary>
        /// Final process boundary used only after the caller has completed hash, Authenticode,
        /// ancestor, and file-policy validation. The attempted checkpoint is deliberately the
        /// last managed action before the runner so an external termination at Process.Start
        /// leaves deterministic evidence; returned is written only after control comes back.
        /// </summary>
        private RustDeskProcessLaunchResult LaunchInstallerProcessWithDiagnostics(
            string installerPath, bool isUpdate)
        {
            var phasePrefix = isUpdate ? "rustdesk_update_installer" : "rustdesk_installer";
            RuntimeDiagnostics.Phase(phasePrefix + "_launch_attempted",
                "file=" + RuntimeDiagnostics.SafeToken(Path.GetFileName(installerPath), 120));
            var process = (InstallerProcessRunner ?? RunNoCapture)(
                installerPath, "--silent-install", 180000);
            RuntimeDiagnostics.Phase(phasePrefix + "_launch_returned", process.SafeSummary());
            return process;
        }

        /// <summary>
        /// Pure post-install verdict for an update attempt (public: exercised by tests).
        /// SUCCESS requires ALL THREE: installed version == target, RustDesk service Running,
        /// and the device ID preserved. A stopped service fails the update even when the
        /// version matches — the endpoint is not remotely reachable, and reporting "done"
        /// would hide exactly the outage the admin needs to see. All strings are sanitized
        /// inputs (service reasons come from ServiceController messages; no credential ever
        /// enters this flow).
        /// </summary>
        public static KeyValuePair<bool, string> EvaluateUpdateOutcome(
            string versionBefore, string versionInstalled, string targetVersion,
            bool serviceRunning, string serviceReason, string idBefore, string idAfter)
        {
            if (!VersionsEqual(versionInstalled, targetVersion))
                return new KeyValuePair<bool, string>(false,
                    "expected " + targetVersion + " but installed version is " +
                    (versionInstalled == "" ? "unknown" : versionInstalled) +
                    " (was " + (versionBefore == "" ? "unknown" : versionBefore) + ")");
            if (!serviceRunning)
                return new KeyValuePair<bool, string>(false,
                    "update did not complete: the RustDesk service did not reach Running after install" +
                    (string.IsNullOrEmpty(serviceReason) ? "" : " (" + serviceReason + ")") +
                    " — remote access is unavailable until the service starts");
            if (idBefore != "" && idAfter != "" && idAfter != idBefore)
                return new KeyValuePair<bool, string>(false,
                    "updated to " + versionInstalled + " but the device ID changed (" + idBefore + " -> " + idAfter + ")");
            return new KeyValuePair<bool, string>(true,
                "updated " + (versionBefore == "" ? "unknown" : versionBefore) + " -> " + versionInstalled +
                ", service running" + (idAfter == "" ? " (id not readable yet)" : " (id preserved)"));
        }

        /// <summary>
        /// Strict dotted-version shape (2–4 numeric components) — the only format the update
        /// configuration supports, and safe to embed in a filename. Public: exercised by tests.
        /// </summary>
        public static bool IsValidVersionShape(string v)
        {
            if (string.IsNullOrEmpty(v)) return false;
            // \z (not $): $ would match before a trailing newline, letting "1.4.9\n" through.
            return System.Text.RegularExpressions.Regex.IsMatch(v, @"^[0-9]+(\.[0-9]+){1,3}\z");
        }

        /// <summary>Version equality tolerant of "1.4.8" vs "1.4.8.0" (public: exercised by tests).</summary>
        public static bool VersionsEqual(string a, string b)
        {
            a = (a ?? "").Trim(); b = (b ?? "").Trim();
            if (a == "" || b == "") return false;
            Version va, vb;
            if (Version.TryParse(a.Contains(".") ? a : a + ".0", out va) &&
                Version.TryParse(b.Contains(".") ? b : b + ".0", out vb))
            {
                // Normalize to 4 fields so 1.4.8 == 1.4.8.0.
                Func<Version, Version> norm = v => new Version(
                    Math.Max(v.Major, 0), Math.Max(v.Minor, 0),
                    Math.Max(v.Build, 0), Math.Max(v.Revision, 0));
                return norm(va) == norm(vb);
            }
            return string.Equals(a, b, StringComparison.OrdinalIgnoreCase);
        }

        /* ---------- id ---------- */

        /// <summary>Read the RustDesk device ID (parsed from stdout only — stderr diagnostics never contaminate it).</summary>
        public string GetId()
        {
            var exe = ExePath;
            if (exe == null) return "";
            try
            {
                int exit; bool timedOut; string stderr;
                var output = RunCapture(exe, "--get-id", 8000, out exit, out timedOut, out stderr);
                return ParseIdOutput(output);
            }
            catch (Exception ex) { Log.Warn("GetId failed: " + ex.Message); return ""; }
        }

        /// <summary>
        /// Extract the device ID from --get-id stdout (public: exercised by tests). The ID
        /// is the last line that is purely digits (standard RustDesk IDs); if none matches
        /// (e.g. a custom alphanumeric ID), fall back to the last non-empty trimmed line.
        /// </summary>
        public static string ParseIdOutput(string stdout)
        {
            if (string.IsNullOrEmpty(stdout)) return "";
            string lastNonEmpty = "", lastDigits = "";
            foreach (var raw in stdout.Split('\n'))
            {
                var line = raw.TrimEnd('\r').Trim();
                if (line.Length == 0) continue;
                lastNonEmpty = line;
                if (line.All(char.IsDigit)) lastDigits = line;
            }
            if (lastDigits != "") return lastDigits;
            // Custom (renamed) IDs are alphanumeric; anything else is diagnostics, not an ID.
            return lastNonEmpty.All(c => char.IsLetterOrDigit(c) || c == '-' || c == '_')
                ? lastNonEmpty : "";
        }

        /* ---------- process helpers ---------- */

        /// <summary>
        /// Run and capture stdout (return value) + stderr (out param) with a hard timeout
        /// (the process is KILLED on timeout, never abandoned). Safe for short CLI verbs
        /// (--get-id, --password, --version) — NOT for --silent-install, which must stay
        /// uncaptured (below). Streams are kept separate so diagnostic stderr lines can
        /// never contaminate parsed stdout (e.g. the device ID).
        /// </summary>
        private static string RunCapture(string exe, string args, int timeoutMs,
                                         out int exitCode, out bool timedOut, out string stderr)
        {
            var psi = new ProcessStartInfo(exe, args)
            {
                UseShellExecute = false,
                RedirectStandardOutput = true,
                RedirectStandardError = true,
                CreateNoWindow = true,
            };
            using (var p = Process.Start(psi))
            {
                var so = new StringBuilder();
                var se = new StringBuilder();
                p.OutputDataReceived += (s, e) => SafeAppendProcessOutput(so, e.Data);
                p.ErrorDataReceived += (s, e) => SafeAppendProcessOutput(se, e.Data);
                p.BeginOutputReadLine();
                p.BeginErrorReadLine();
                if (!p.WaitForExit(timeoutMs))
                {
                    timedOut = true;
                    exitCode = -1;
                    try { p.Kill(); } catch { }
                    try { p.WaitForExit(3000); } catch { }
                }
                else
                {
                    p.WaitForExit();   // flush async output buffers
                    timedOut = false;
                    exitCode = p.ExitCode;
                }
                stderr = SnapshotProcessOutput(se);
                return SnapshotProcessOutput(so);
            }
        }

        private static void SafeAppendProcessOutput(StringBuilder buffer, string line)
        {
            if (line == null) return;
            try { lock (buffer) buffer.AppendLine(line); } catch { }
        }

        private static string SnapshotProcessOutput(StringBuilder buffer)
        {
            try { lock (buffer) return buffer.ToString(); } catch { return ""; }
        }

        /// <summary>
        /// Run without redirecting stdout/stderr. REQUIRED for the RustDesk installer:
        /// --silent-install spawns the RustDesk service which inherits the parent's stdout
        /// handle, so a captured ReadToEnd() would block until the service exits (i.e. forever).
        /// </summary>
        private static RustDeskProcessLaunchResult RunNoCapture(string exe, string args, int timeoutMs)
        {
            var result = new RustDeskProcessLaunchResult { LaunchAttempted = true };
            var psi = new ProcessStartInfo(exe, args)
            {
                UseShellExecute = false,
                CreateNoWindow = true,
            };
            try
            {
                using (var p = new Process { StartInfo = psi })
                {
                    if (!p.Start())
                    {
                        result.FailureType = "Process.Start returned false";
                        return result;
                    }
                    result.StartSucceeded = true;
                    if (!p.WaitForExit(timeoutMs))
                    {
                        result.TimedOut = true;
                        try
                        {
                            p.Kill();
                            result.KillRequestedAfterTimeout = true;
                        }
                        catch { }
                        try { result.ExitedAfterTimeout = p.WaitForExit(5000); }
                        catch { result.ExitedAfterTimeout = false; }
                        result.KilledAfterTimeout = result.KillRequestedAfterTimeout
                            && result.ExitedAfterTimeout;
                        if (!result.ExitedAfterTimeout && string.IsNullOrEmpty(result.FailureType))
                            result.FailureType = "Process remained running after timeout termination request";
                        return result;
                    }
                    result.Returned = true;
                    result.ExitCode = p.ExitCode;
                    return result;
                }
            }
            catch (Win32Exception ex)
            {
                result.Win32ErrorCode = ex.NativeErrorCode;
                result.FailureType = ex.GetType().FullName ?? "Win32Exception";
                return result;
            }
            catch (Exception ex)
            {
                result.FailureType = ex.GetType().FullName ?? "Exception";
                return result;
            }
        }

        /* ---------- password generation ---------- */

        // 64 characters (a power of two: byte % 64 has NO modulo bias), every one of them
        // safe in CMD, PowerShell, URIs, HTML and query strings.
        public const string PasswordChars =
            "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-";
        public const int PasswordLength = 24;

        /// <summary>Cryptographically random permanent password (shell- and URL-safe charset).</summary>
        public static string GeneratePassword()
        {
            var bytes = new byte[PasswordLength];
            using (var rng = new RNGCryptoServiceProvider())
                rng.GetBytes(bytes);
            var sb = new StringBuilder(PasswordLength);
            foreach (var b in bytes) sb.Append(PasswordChars[b % PasswordChars.Length]);
            return sb.ToString();
        }

        /// <summary>True when every character is from the approved safe charset (defense before shelling out).</summary>
        public static bool IsPasswordSafe(string pw)
        {
            if (string.IsNullOrEmpty(pw) || pw.Length < PasswordLength) return false;
            foreach (var c in pw)
                if (PasswordChars.IndexOf(c) < 0) return false;
            return true;
        }

        /// <summary>Strip a secret out of free text before it can reach logs/status (public: exercised by tests).</summary>
        public static string Redact(string text, string secret)
        {
            if (string.IsNullOrEmpty(text)) return "";
            if (string.IsNullOrEmpty(secret)) return text;
            return text.Replace(secret, "***");
        }

        private static string Truncate(string s, int max)
            => s.Length <= max ? s : s.Substring(0, max) + "…";
    }
}

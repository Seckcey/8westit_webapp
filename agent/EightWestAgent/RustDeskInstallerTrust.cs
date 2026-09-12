using System;
using System.Collections.Generic;
using System.IO;
using System.Runtime.InteropServices;
using System.Security.Cryptography.X509Certificates;
using System.Text.RegularExpressions;

namespace EightWest.Agent
{
    /// <summary>
    /// Sanitized Authenticode verdict for a RustDesk installer. The certificate subject is
    /// used only while evaluating policy and is never retained or logged.
    /// </summary>
    public sealed class RustDeskAuthenticodeResult
    {
        public bool SignatureTrusted { get; set; }
        public bool SignerAllowed { get; set; }
        public int NativeStatus { get; set; }
        public string SignerCode { get; set; } = "unknown";
        public string OutcomeCode { get; set; } = "not_checked";
        public bool Success => SignatureTrusted && SignerAllowed;

        public string SafeSummary()
        {
            return "outcome=" + RuntimeDiagnostics.SafeToken(OutcomeCode, 80)
                 + " trusted=" + (SignatureTrusted ? "true" : "false")
                 + " vendor=" + RuntimeDiagnostics.SafeToken(SignerCode, 40)
                 + " vendor_allowed=" + (SignerAllowed ? "true" : "false")
                 + " trust_status=" + NativeStatus;
        }
    }

    /// <summary>Combined pinned-hash and Authenticode execution gate.</summary>
    public sealed class RustDeskInstallerValidationResult
    {
        public bool HashMatches { get; set; }
        public RustDeskAuthenticodeResult Authenticode { get; set; }
            = new RustDeskAuthenticodeResult();
        public string OutcomeCode { get; set; } = "not_checked";
        public bool Success => HashMatches && Authenticode != null && Authenticode.Success;

        public string SafeSummary()
        {
            return "outcome=" + RuntimeDiagnostics.SafeToken(OutcomeCode, 80)
                 + " hash=" + (HashMatches ? "ok" : "failed")
                 + " signature={" + (Authenticode ?? new RustDeskAuthenticodeResult()).SafeSummary() + "}";
        }
    }

    /// <summary>
    /// Fail-closed RustDesk vendor-signature validation. WinVerifyTrust proves the embedded
    /// Authenticode signature and Windows trust chain; the signer allowlist then prevents a
    /// different otherwise-trusted publisher from satisfying the gate.
    /// </summary>
    public static class RustDeskInstallerTrust
    {
        private static readonly HashSet<string> AllowedIdentities =
            new HashSet<string>(StringComparer.OrdinalIgnoreCase)
            {
                "PURSLANE",
                "PURSLANE LTD",
                "PURSLANE LIMITED",
                "RUSTDESK",
                "RUSTDESK LTD",
                "RUSTDESK LIMITED",
            };

        private static readonly Guid WinTrustActionGenericVerifyV2 =
            new Guid("00AAC56B-CD44-11d0-8CC2-00C04FC295EE");

        public static RustDeskAuthenticodeResult Verify(string path)
        {
            if (string.IsNullOrEmpty(path) || !File.Exists(path))
                return EvaluatePolicy(false, "", "", unchecked((int)0x80070002));

            int status;
            try { status = VerifyEmbeddedSignature(path); }
            catch (Exception ex)
            {
                return new RustDeskAuthenticodeResult
                {
                    NativeStatus = ex.HResult,
                    OutcomeCode = "trust_check_failed",
                };
            }

            if (status != 0)
                return EvaluatePolicy(false, "", "", status);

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
                return new RustDeskAuthenticodeResult
                {
                    SignatureTrusted = true,
                    NativeStatus = ex.HResult,
                    OutcomeCode = "signer_identity_unreadable",
                };
            }
        }

        /// <summary>Pure policy seam used by production validation and the assertion harness.</summary>
        public static RustDeskAuthenticodeResult EvaluatePolicy(
            bool signatureTrusted, string signerSimpleName, string signerSubject, int nativeStatus = 0)
        {
            var signerCode = AllowedSignerCode(signerSimpleName, signerSubject);
            var allowed = signerCode != "unapproved" && signerCode != "unknown";
            return new RustDeskAuthenticodeResult
            {
                SignatureTrusted = signatureTrusted,
                SignerAllowed = signatureTrusted && allowed,
                NativeStatus = nativeStatus,
                SignerCode = signatureTrusted ? signerCode : "unknown",
                OutcomeCode = !signatureTrusted ? "signature_untrusted_or_invalid"
                    : allowed ? "trusted_vendor_signature" : "signer_not_allowed",
            };
        }

        /// <summary>Pure dual-gate decision. Neither trust mechanism substitutes for the other.</summary>
        public static RustDeskInstallerValidationResult EvaluateExecutionGate(
            bool hashMatches, RustDeskAuthenticodeResult authenticode)
        {
            authenticode = authenticode ?? new RustDeskAuthenticodeResult
            {
                OutcomeCode = "signature_not_checked",
            };
            var result = new RustDeskInstallerValidationResult
            {
                HashMatches = hashMatches,
                Authenticode = authenticode,
            };
            result.OutcomeCode = !hashMatches ? "hash_mismatch"
                : !authenticode.SignatureTrusted ? "signature_untrusted_or_invalid"
                : !authenticode.SignerAllowed ? "signer_not_allowed"
                : "hash_and_vendor_signature_valid";
            return result;
        }

        public static bool IsAllowedVendorIdentity(string signerSimpleName, string signerSubject)
        {
            var code = AllowedSignerCode(signerSimpleName, signerSubject);
            return code == "purslane" || code == "rustdesk";
        }

        private static string AllowedSignerCode(string signerSimpleName, string signerSubject)
        {
            var simple = NormalizeIdentity(signerSimpleName);
            if (AllowedIdentities.Contains(simple))
                return simple.StartsWith("PURSLANE", StringComparison.OrdinalIgnoreCase)
                    ? "purslane" : "rustdesk";

            // Subject fallback is deliberately exact on CN/O values. A publisher named
            // "Not RustDesk" or "PURSLANE Support" does not match by substring.
            foreach (Match match in Regex.Matches(signerSubject ?? "",
                @"(?:^|,\s*)(?:CN|O)\s*=\s*(?:""(?<quoted>[^""]+)""|(?<plain>[^,]+))",
                RegexOptions.IgnoreCase | RegexOptions.CultureInvariant))
            {
                var identity = NormalizeIdentity(match.Groups["quoted"].Success
                    ? match.Groups["quoted"].Value : match.Groups["plain"].Value);
                if (AllowedIdentities.Contains(identity))
                    return identity.StartsWith("PURSLANE", StringComparison.OrdinalIgnoreCase)
                        ? "purslane" : "rustdesk";
            }
            return string.IsNullOrEmpty(simple) && string.IsNullOrEmpty(signerSubject)
                ? "unknown" : "unapproved";
        }

        private static string NormalizeIdentity(string value)
            => Regex.Replace((value ?? "").Trim(), @"\s+", " ").ToUpperInvariant();

        /// <summary>
        /// The single WinVerifyTrust call in the agent. Widened from private to internal in the
        /// Phase 2D slice so <see cref="BitdefenderInstallerTrust"/> proves signatures with the
        /// SAME reviewed implementation rather than a second copy of the P/Invoke. The signer
        /// ALLOWLISTS stay separate on purpose: a RustDesk-signed binary must never be runnable
        /// through the Bitdefender path, or the reverse.
        /// </summary>
        internal static int VerifyEmbeddedSignature(string path)
        {
            var pathPtr = IntPtr.Zero;
            var filePtr = IntPtr.Zero;
            var dataPtr = IntPtr.Zero;
            try
            {
                pathPtr = Marshal.StringToCoTaskMemUni(path);
                var file = new WinTrustFileInfo
                {
                    cbStruct = (uint)Marshal.SizeOf(typeof(WinTrustFileInfo)),
                    pcwszFilePath = pathPtr,
                };
                filePtr = Marshal.AllocHGlobal(Marshal.SizeOf(typeof(WinTrustFileInfo)));
                Marshal.StructureToPtr(file, filePtr, false);

                var data = new WinTrustData
                {
                    cbStruct = (uint)Marshal.SizeOf(typeof(WinTrustData)),
                    dwUIChoice = 2,          // WTD_UI_NONE
                    fdwRevocationChecks = 0, // standard Authenticode chain validation
                    dwUnionChoice = 1,       // WTD_CHOICE_FILE
                    pFile = filePtr,
                    dwStateAction = 1,       // WTD_STATEACTION_VERIFY
                    dwUIContext = 0,
                };
                dataPtr = Marshal.AllocHGlobal(Marshal.SizeOf(typeof(WinTrustData)));
                Marshal.StructureToPtr(data, dataPtr, false);

                var status = WinVerifyTrust(IntPtr.Zero, WinTrustActionGenericVerifyV2, dataPtr);

                // Release provider state even when verification failed.
                data = (WinTrustData)Marshal.PtrToStructure(dataPtr, typeof(WinTrustData));
                data.dwStateAction = 2; // WTD_STATEACTION_CLOSE
                Marshal.StructureToPtr(data, dataPtr, true);
                WinVerifyTrust(IntPtr.Zero, WinTrustActionGenericVerifyV2, dataPtr);
                return status;
            }
            finally
            {
                if (dataPtr != IntPtr.Zero) Marshal.FreeHGlobal(dataPtr);
                if (filePtr != IntPtr.Zero) Marshal.FreeHGlobal(filePtr);
                if (pathPtr != IntPtr.Zero) Marshal.FreeCoTaskMem(pathPtr);
            }
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct WinTrustFileInfo
        {
            public uint cbStruct;
            public IntPtr pcwszFilePath;
            public IntPtr hFile;
            public IntPtr pgKnownSubject;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct WinTrustData
        {
            public uint cbStruct;
            public IntPtr pPolicyCallbackData;
            public IntPtr pSIPClientData;
            public uint dwUIChoice;
            public uint fdwRevocationChecks;
            public uint dwUnionChoice;
            public IntPtr pFile;
            public uint dwStateAction;
            public IntPtr hWVTStateData;
            public IntPtr pwszURLReference;
            public uint dwProvFlags;
            public uint dwUIContext;
        }

        [DllImport("wintrust.dll", ExactSpelling = true, SetLastError = true)]
        private static extern int WinVerifyTrust(
            IntPtr hwnd,
            [MarshalAs(UnmanagedType.LPStruct)] Guid actionId,
            IntPtr trustData);
    }
}

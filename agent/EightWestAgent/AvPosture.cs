using System;
using System.Collections.Generic;
using System.Management;

namespace EightWest.Agent
{
    /// <summary>
    /// Phase 6.1a — AV/EDR posture sensor (SENSING ONLY: no remediation, no isolation, no scan
    /// triggering, no Defender/EDR configuration changes, ever).
    ///
    /// Sources — both READ-ONLY queries, nothing else:
    ///   - root\Microsoft\Windows\Defender  MSFT_MpComputerStatus  (Defender's own CIM surface:
    ///     AMRunningMode, RealTimeProtectionEnabled, IsTamperProtected, AntivirusSignatureAge);
    ///   - root\SecurityCenter2             AntiVirusProduct.displayName  (registered-product
    ///     detection ONLY — productState byte-decoding is famously unreliable and is never used).
    ///
    /// No WMI method invocation, no Defender cmdlet that mutates, no registry writes.
    ///
    /// All decision logic is pure and unit-tested without WMI (ParseDirective /
    /// IsThirdPartyProduct / DecideSamples); Sample() is the thin impure shell and never throws.
    /// Every failure fails CLOSED: an unreadable value produces NO sample — never a fabricated
    /// "healthy", never a fabricated "broken" (spec docs/PHASE_6_1A_AV_POSTURE_SENSOR.md §4).
    /// </summary>
    public static class AvPosture
    {
        public const int DefaultIntervalMinutes = 15;
        public const int MinIntervalMinutes = 5;
        public const int MaxIntervalMinutes = 1440;

        /// <summary>
        /// The metric INSTANCE every emitted sample carries — the product identity (the
        /// ServiceWatch trick: svc_running carries the service name in its instance). Already
        /// inside the portal's accepted instance charset [A-Za-z0-9 :._-] at 28 chars, so the
        /// name -> instance round trip survives ingest byte-for-byte.
        /// </summary>
        public const string DefenderInstance = "Microsoft Defender Antivirus";

        /// <summary>The parsed heartbeat directive (absent/malformed = disabled — DEFAULT-OFF by omission).</summary>
        public sealed class Directive
        {
            public bool Enabled;
            public int IntervalMinutes = DefaultIntervalMinutes;
        }

        /// <summary>
        /// Parse the raw heartbeat "sensor_av_posture" value. Fail-closed: any shape other than
        /// {"enabled": true, "interval_minutes": N} yields disabled; the interval defaults to 15
        /// and clamps to [5, 1440] — mirroring the portal's mp_sensor_av_posture_sanitize().
        /// </summary>
        public static Directive ParseDirective(object raw)
        {
            var d = new Directive();
            var map = raw as Dictionary<string, object>;
            if (map == null) return d;
            object en;
            if (!map.TryGetValue("enabled", out en) || !(en is bool) || !(bool)en) return d;
            d.Enabled = true;
            object iv;
            if (map.TryGetValue("interval_minutes", out iv) && iv != null)
            {
                try { d.IntervalMinutes = ClampInt(Convert.ToInt32(iv), MinIntervalMinutes, MaxIntervalMinutes); }
                catch { d.IntervalMinutes = DefaultIntervalMinutes; }
            }
            return d;
        }

        /// <summary>
        /// A SecurityCenter2 AntiVirusProduct.displayName that is NOT Defender is third-party
        /// evidence. (Windows Server exposes no SecurityCenter2 namespace — that query failure
        /// simply yields no names, never a wrong answer.)
        /// </summary>
        public static bool IsThirdPartyProduct(string displayName)
        {
            if (string.IsNullOrEmpty(displayName)) return false;
            return displayName.IndexOf("defender", StringComparison.OrdinalIgnoreCase) < 0;
        }

        /// <summary>
        /// The pure honesty rule (spec §4). Given what WMI returned, decide which samples exist:
        ///   - status unreadable => NO samples (never fabricate);
        ///   - Defender not the active product (a third-party AV is registered AND Defender is not
        ///     in Normal mode) => NO samples: we cannot verify the third party's posture, and an
        ///     invented "protected" is worse than an honest blank. (Defender's own values read as
        ///     passive/off in that state and would page a FALSE critical — exactly the storm this
        ///     rule exists to prevent.)
        ///   - Defender active (AMRunningMode "Normal"; or the mode is unreadable AND no
        ///     third-party product is registered) => the three posture samples, each omitted
        ///     individually when its own value is unreadable (per-value fail-closed).
        /// Keys are exactly the spec's three — no invented metrics.
        /// </summary>
        public static List<KeyValuePair<string, double>> DecideSamples(
            bool statusReadable, string runningMode, bool thirdPartyRegistered,
            bool? rtpEnabled, bool? tamperProtected, int? signatureAgeDays)
        {
            var outList = new List<KeyValuePair<string, double>>();
            if (!statusReadable) return outList;
            bool defenderActive = !string.IsNullOrEmpty(runningMode)
                ? string.Equals(runningMode, "Normal", StringComparison.OrdinalIgnoreCase)
                : !thirdPartyRegistered;
            if (!defenderActive) return outList;
            if (rtpEnabled.HasValue)
                outList.Add(new KeyValuePair<string, double>("av_rtp_enabled", rtpEnabled.Value ? 1.0 : 0.0));
            if (tamperProtected.HasValue)
                outList.Add(new KeyValuePair<string, double>("av_tamper_protected", tamperProtected.Value ? 1.0 : 0.0));
            if (signatureAgeDays.HasValue && signatureAgeDays.Value >= 0)
                outList.Add(new KeyValuePair<string, double>("av_signature_age_days", signatureAgeDays.Value));
            return outList;
        }

        /// <summary>
        /// The impure shell: one read-only WMI round trip, decided by the pure rule above.
        /// NEVER throws; every query failure collapses to "status unreadable" (=> zero samples).
        /// An empty result is a legitimate honest state (third-party AV active / Defender surface
        /// absent), not an error.
        /// </summary>
        public static List<KeyValuePair<string, double>> Sample()
        {
            bool readable = false;
            string mode = null;
            bool? rtp = null;
            bool? tamper = null;
            int? sigAge = null;
            try
            {
                foreach (ManagementObject mo in new ManagementObjectSearcher(
                             @"root\Microsoft\Windows\Defender",
                             "SELECT AMRunningMode, RealTimeProtectionEnabled, IsTamperProtected, AntivirusSignatureAge FROM MSFT_MpComputerStatus").Get())
                {
                    readable = true;
                    mode = mo["AMRunningMode"] as string;
                    rtp = TryBool(mo["RealTimeProtectionEnabled"]);
                    tamper = TryBool(mo["IsTamperProtected"]);
                    sigAge = TryInt(mo["AntivirusSignatureAge"]);
                    break;
                }
            }
            catch { readable = false; }

            bool thirdParty = false;
            try
            {
                foreach (ManagementObject mo in new ManagementObjectSearcher(
                             @"root\SecurityCenter2", "SELECT displayName FROM AntiVirusProduct").Get())
                {
                    if (IsThirdPartyProduct(mo["displayName"] as string)) thirdParty = true;
                }
            }
            catch { /* namespace absent (Windows Server) => no third-party evidence */ }

            return DecideSamples(readable, mode, thirdParty, rtp, tamper, sigAge);
        }

        private static bool? TryBool(object v)
        {
            if (v == null) return null;
            try { return Convert.ToBoolean(v); } catch { return null; }
        }

        private static int? TryInt(object v)
        {
            if (v == null) return null;
            try { return Convert.ToInt32(v); } catch { return null; }
        }

        private static int ClampInt(int v, int lo, int hi)
            => v < lo ? lo : (v > hi ? hi : v);
    }
}

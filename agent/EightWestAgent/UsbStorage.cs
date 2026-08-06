using System;
using System.Collections.Generic;
using System.Management;
using System.Text;

namespace EightWest.Agent
{
    /// <summary>
    /// Phase 6.2b — USB / removable storage presence sensor (SENSING ONLY: no device disable, no
    /// policy enforcement, no write-blocking, ever).
    ///
    /// Source: root\CIMV2 Win32_DiskDrive — a single READ-ONLY WMI query, nothing else. No WMI
    /// method invocation, no registry writes, no device control.
    ///
    /// Classification (pure, harness-tested): a device counts as removable/external storage when
    /// InterfaceType == "USB" (case-insensitive) OR MediaType contains "Removable"
    /// (case-insensitive). This is deliberately broader than "the media itself ejects" — a
    /// USB-attached external HDD reports MediaType "Fixed hard disk media" but is still external,
    /// unmanaged storage an operator cares about, so a USB-interface FIXED disk DOES count. The
    /// signal this sensor reports is "removable/external storage present", not "the media is
    /// technically ejectable".
    ///
    /// All decision logic is pure and unit-tested without WMI (IsRemovableStorage / SanitizeModel);
    /// Sample() is the thin impure shell and never throws. Any exception anywhere in enumeration
    /// omits the sample entirely (honest blank, the AvPosture doctrine) — it never fabricates a
    /// count. Zero devices found via a SUCCESSFUL enumeration is a real answer (0), not an omission.
    /// </summary>
    public static class UsbStorage
    {
        public const int DefaultIntervalMinutes = 15;
        public const int MinIntervalMinutes = 5;
        public const int MaxIntervalMinutes = 1440;
        private const int MaxModelLength = 64;

        /// <summary>The parsed heartbeat directive (absent/malformed = disabled — DEFAULT-OFF by omission).</summary>
        public sealed class Directive
        {
            public bool Enabled;
            public int IntervalMinutes = DefaultIntervalMinutes;
        }

        /// <summary>
        /// Parse the raw heartbeat "sensor_usb_storage" value. Fail-closed: any shape other than
        /// {"enabled": true, "interval_minutes": N} yields disabled; the interval defaults to 15
        /// and clamps to [5, 1440] — mirroring the AvPosture / portal sanitize pattern.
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
        /// The pure classification rule. driveType is unused by the rule itself (kept in the
        /// signature per the brief's seam shape / for callers that want to log it) — the decision
        /// rests on interfaceType and mediaType only, per spec.
        /// </summary>
        public static bool IsRemovableStorage(string driveType, string mediaType, string interfaceType)
        {
            if (!string.IsNullOrEmpty(interfaceType)
                && interfaceType.IndexOf("USB", StringComparison.OrdinalIgnoreCase) >= 0)
                return true;
            if (!string.IsNullOrEmpty(mediaType)
                && mediaType.IndexOf("Removable", StringComparison.OrdinalIgnoreCase) >= 0)
                return true;
            return false;
        }

        /// <summary>
        /// Sanitize a raw WMI Model string for local logging: trim, strip control characters
        /// (never let a crafted device string carry a newline/escape into a log line), cap at 64
        /// chars. Never throws.
        /// </summary>
        public static string SanitizeModel(string raw)
        {
            if (string.IsNullOrEmpty(raw)) return "";
            string trimmed = raw.Trim();
            var sb = new StringBuilder(trimmed.Length);
            foreach (char c in trimmed)
                if (!char.IsControl(c)) sb.Append(c);
            string clean = sb.ToString().Trim();
            if (clean.Length > MaxModelLength) clean = clean.Substring(0, MaxModelLength);
            return clean;
        }

        /// <summary>
        /// The impure shell: one read-only WMI round trip, decided by the pure rule above. NEVER
        /// throws — any failure (WMI unavailable, query error, etc.) omits the sample entirely
        /// (returns null), never a fabricated count. A successful enumeration that finds nothing
        /// returns (0, empty array) — a real, honest answer. policyEnabled gates the entire
        /// sampling: false performs no WMI work and returns null immediately (no sample), exactly
        /// the AvPosture-style policy gate.
        /// </summary>
        public static Tuple<int, string[]> Sample(bool policyEnabled)
        {
            if (!policyEnabled) return null;
            try
            {
                int count = 0;
                var models = new List<string>();
                foreach (ManagementObject mo in new ManagementObjectSearcher(
                             "SELECT Model, MediaType, InterfaceType FROM Win32_DiskDrive").Get())
                {
                    string model = mo["Model"] as string;
                    string mediaType = mo["MediaType"] as string;
                    string interfaceType = mo["InterfaceType"] as string;
                    if (IsRemovableStorage(null, mediaType, interfaceType))
                    {
                        count++;
                        models.Add(SanitizeModel(model));
                    }
                }
                return Tuple.Create(count, models.ToArray());
            }
            catch
            {
                return null; // honest blank: exceptions anywhere in enumeration omit the sample
            }
        }

        private static int ClampInt(int v, int lo, int hi)
            => v < lo ? lo : (v > hi ? hi : v);
    }
}

using System;
using System.Collections.Generic;
using System.Threading;
using Microsoft.Win32;

namespace EightWest.Agent
{
    /// <summary>
    /// Defensive, one-way bridge for legacy/admin values that may exist in Registry32. The
    /// accidental Intel MSI retained always-64 installer components, so its installer-owned
    /// config was already Registry64; the architecture migration still reconciles both views
    /// explicitly. Existing Registry64 values win. Every known Registry32 configuration name is
    /// removed once Registry64 is verified authoritative; unknown values are preserved because
    /// they are not part of the Milepost configuration contract.
    /// </summary>
    public static class LegacyRegistryMigration
    {
        private const string AgentKeyPath = @"SOFTWARE\8WestIT\Agent";

        private static readonly string[] AllowedValueNames =
        {
            "PortalUrl",
            "EnrollKey",
            "RustDeskUrl",
            "RustDeskSha256",
            "RealtimeUrl",
            "RealtimeEnabled",
            "AutoUpdateEnabled",
        };

        public sealed class Result
        {
            public bool Applicable { get; set; }
            public bool LegacyKeyFound { get; set; }
            public int ValuesCopied { get; set; }
            public int LegacyValuesRemoved { get; set; }
            public int ConflictingValuesSuperseded { get; set; }
            public int KnownLegacyValuesRemaining { get; set; }
            public bool LegacyKeyRemoved { get; set; }
            public bool OperationSucceeded { get; set; }
            public string OutcomeCode { get; set; } = "not_attempted";

            public string SafeSummary()
            {
                // Do not include names or values: EnrollKey is deliberately in the allowlist.
                return "outcome=" + RuntimeDiagnostics.SafeToken(OutcomeCode, 80)
                     + " legacy_key=" + (LegacyKeyFound ? "present" : "absent")
                     + " values_copied=" + ValuesCopied
                     + " legacy_values_removed=" + LegacyValuesRemoved
                     + " conflicts_superseded=" + ConflictingValuesSuperseded
                     + " known_values_remaining=" + KnownLegacyValuesRemaining
                     + " legacy_key_removed=" + (LegacyKeyRemoved ? "true" : "false");
            }
        }

        public static Result TryMigrate(bool cleanupKnownValues = false, WaitHandle stop = null)
        {
            var result = new Result { Applicable = Environment.Is64BitOperatingSystem };
            if (!result.Applicable)
            {
                result.OutcomeCode = "not_64_bit_windows";
                result.OperationSucceeded = true;
                return result;
            }

            try
            {
                using (var legacyBase = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry32))
                {
                    bool removeLegacyKey = false;
                    using (var legacy = legacyBase.OpenSubKey(AgentKeyPath, writable: true))
                    {
                        if (legacy == null)
                        {
                            result.OutcomeCode = "legacy_key_absent";
                            result.OperationSucceeded = true;
                            return result;
                        }
                        result.LegacyKeyFound = true;

                        using (var canonicalBase = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64))
                        using (var canonical = canonicalBase.CreateSubKey(AgentKeyPath, writable: true))
                        {
                            if (canonical == null)
                            {
                                result.OutcomeCode = "canonical_key_unavailable";
                                return result;
                            }

                            foreach (var name in AllowedValueNames)
                            {
                                var rawLegacyValue = legacy.GetValue(name, null,
                                    RegistryValueOptions.DoNotExpandEnvironmentNames);
                                if (rawLegacyValue == null) continue;
                                var legacyValue = rawLegacyValue as string;
                                var kind = legacy.GetValueKind(name);

                                var canonicalValue = canonical.GetValue(name, null,
                                    RegistryValueOptions.DoNotExpandEnvironmentNames) as string;
                                if (string.IsNullOrEmpty(canonicalValue)
                                    && !string.IsNullOrEmpty(legacyValue)
                                    && (kind == RegistryValueKind.String || kind == RegistryValueKind.ExpandString))
                                {
                                    canonical.SetValue(name, legacyValue, RegistryValueKind.String);
                                    canonicalValue = canonical.GetValue(name, null,
                                        RegistryValueOptions.DoNotExpandEnvironmentNames) as string;
                                    if (string.Equals(canonicalValue, legacyValue, StringComparison.Ordinal))
                                        result.ValuesCopied++;
                                    else if (string.IsNullOrEmpty(canonicalValue))
                                    {
                                        result.KnownLegacyValuesRemaining = CountKnownValues(
                                            legacy.GetValueNames());
                                        result.OutcomeCode = "canonical_readback_failed";
                                        return result;
                                    }
                                }

                                // Registry64 is the only active configuration view. Once it has a
                                // verified value, remove the known Registry32 name even when it
                                // conflicts; the canonical value deterministically wins. Empty or
                                // wrong-kind known values were never valid configuration and are
                                // removed as well. Unknown names remain untouched.
                                if (cleanupKnownValues
                                    && (!string.IsNullOrEmpty(canonicalValue)
                                        || string.IsNullOrEmpty(legacyValue)
                                        || (kind != RegistryValueKind.String
                                            && kind != RegistryValueKind.ExpandString)))
                                {
                                    if (stop != null && stop.WaitOne(0))
                                    {
                                        result.KnownLegacyValuesRemaining = CountKnownValues(
                                            legacy.GetValueNames());
                                        result.OutcomeCode = "cleanup_cancelled_service_stopping";
                                        return result;
                                    }
                                    if (!string.IsNullOrEmpty(canonicalValue)
                                        && !string.Equals(canonicalValue, legacyValue, StringComparison.Ordinal))
                                        result.ConflictingValuesSuperseded++;
                                    legacy.DeleteValue(name, throwOnMissingValue: false);
                                    result.LegacyValuesRemoved++;
                                }
                            }
                        }

                        result.KnownLegacyValuesRemaining = CountKnownValues(legacy.GetValueNames());
                        removeLegacyKey = cleanupKnownValues && CanDeleteLegacyKey(
                            legacy.GetValueNames(), legacy.GetSubKeyNames());
                    }

                    if (removeLegacyKey)
                    {
                        if (stop != null && stop.WaitOne(0))
                        {
                            result.OutcomeCode = "cleanup_cancelled_service_stopping";
                            return result;
                        }
                        legacyBase.DeleteSubKey(AgentKeyPath, throwOnMissingSubKey: false);
                        result.LegacyKeyRemoved = true;
                    }
                }
                result.OperationSucceeded = true;
                result.OutcomeCode = !cleanupKnownValues && result.LegacyKeyFound
                    ? "canonicalized_cleanup_deferred"
                    : result.ConflictingValuesSuperseded > 0 ? "canonical_conflicts_superseded"
                    : result.LegacyKeyRemoved ? "legacy_key_removed"
                    : result.LegacyValuesRemoved > 0 ? "legacy_values_removed"
                    : "canonical_already_complete";
            }
            catch (Exception ex)
            {
                result.OutcomeCode = "migration_failed_" + RuntimeDiagnostics.SafeToken(ex.GetType().Name, 50);
            }
            return result;
        }

        public static Result TryFinalizeAfterCommittedUpgrade(
            string minimumVersion, WaitHandle stop = null)
        {
            if (stop != null && stop.WaitOne(0))
            {
                return new Result
                {
                    Applicable = Environment.Is64BitOperatingSystem,
                    OutcomeCode = "cleanup_cancelled_service_stopping",
                };
            }
            var evidence = LegacyConfigFileMigration.CheckCommittedUpgrade(minimumVersion);
            if (!evidence.Committed)
            {
                return new Result
                {
                    Applicable = Environment.Is64BitOperatingSystem,
                    OutcomeCode = "cleanup_waiting_for_committed_x64_product_"
                        + RuntimeDiagnostics.SafeToken(evidence.OutcomeCode, 80),
                };
            }
            return TryMigrate(cleanupKnownValues: true, stop: stop);
        }

        public static bool ShouldRetryCleanup(Result result)
        {
            if (result == null) return false;
            var outcome = result.OutcomeCode ?? "";
            return outcome.StartsWith("cleanup_waiting_for_committed_x64_product_",
                       StringComparison.Ordinal)
                || outcome.StartsWith("migration_failed_", StringComparison.Ordinal)
                || outcome == "canonical_key_unavailable"
                || outcome == "canonical_readback_failed";
        }

        /// <summary>Pure plan seam proving allowlisting and canonical-value precedence.</summary>
        public static Dictionary<string, string> BuildCopyPlan(
            IDictionary<string, string> legacy, IDictionary<string, string> canonical)
        {
            var plan = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            legacy = legacy ?? new Dictionary<string, string>();
            canonical = canonical ?? new Dictionary<string, string>();
            foreach (var name in AllowedValueNames)
            {
                string oldValue, newValue;
                if (!legacy.TryGetValue(name, out oldValue) || string.IsNullOrEmpty(oldValue)) continue;
                if (canonical.TryGetValue(name, out newValue) && !string.IsNullOrEmpty(newValue)) continue;
                plan[name] = oldValue;
            }
            return plan;
        }

        /// <summary>
        /// Pure cleanup plan: every known Registry32 name with an authoritative Registry64 value
        /// is removed, including conflicts. Unknown names are never eligible.
        /// </summary>
        public static List<string> BuildLegacyCleanupPlan(
            IDictionary<string, string> legacy, IDictionary<string, string> canonical)
        {
            var cleanup = new List<string>();
            legacy = legacy ?? new Dictionary<string, string>();
            canonical = canonical ?? new Dictionary<string, string>();
            foreach (var name in AllowedValueNames)
            {
                string oldValue, newValue;
                if (!legacy.TryGetValue(name, out oldValue) || string.IsNullOrEmpty(oldValue)) continue;
                if (!canonical.TryGetValue(name, out newValue) || string.IsNullOrEmpty(newValue)) continue;
                cleanup.Add(name);
            }
            return cleanup;
        }

        public static bool CanDeleteLegacyKey(
            IEnumerable<string> remainingValueNames, IEnumerable<string> remainingSubKeyNames)
        {
            if (remainingValueNames != null)
                foreach (var ignored in remainingValueNames) return false;
            if (remainingSubKeyNames != null)
                foreach (var ignored in remainingSubKeyNames) return false;
            return true;
        }

        public static bool IsAllowedValueName(string name)
        {
            foreach (var allowed in AllowedValueNames)
                if (string.Equals(allowed, name, StringComparison.OrdinalIgnoreCase)) return true;
            return false;
        }

        public static string[] KnownValueNames()
            => (string[])AllowedValueNames.Clone();

        private static int CountKnownValues(IEnumerable<string> valueNames)
        {
            var count = 0;
            foreach (var name in valueNames ?? new string[0])
                if (IsAllowedValueName(name)) count++;
            return count;
        }
    }
}

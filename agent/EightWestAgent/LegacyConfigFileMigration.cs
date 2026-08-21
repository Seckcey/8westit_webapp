using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Threading;
using System.Web.Script.Serialization;
using Microsoft.Win32;

namespace EightWest.Agent
{
    /// <summary>
    /// Migrates the supported legacy side-by-side config.json fallback into the canonical
    /// Registry64 configuration. The source file is not removed during service startup: Windows
    /// Installer starts services before InstallFinalize, so early deletion could make rollback
    /// lossy. A delayed finalizer removes only the verified config file and empty directories after
    /// the committed x64 product is the sole Milepost registration.
    /// </summary>
    public static class LegacyConfigFileMigration
    {
        private const string AgentKeyPath = @"SOFTWARE\8WestIT\Agent";
        private const string UninstallKeyPath = @"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall";
        private const string CommitMarkerName = "InstallCommitVersion";
        private const string PortalDefaultMarkerName = "PortalDefaultedForLegacyFile";
        private const string DefaultPortalUrl = "https://support.8westit.com";
        private const string DefaultEnrollmentPlaceholder =
            "8WESTIT-ENROLLKEY-PLACEHOLDER-0000000000000000000000000000000000";

        public sealed class CommitEvidence
        {
            public bool Committed { get; set; }
            public string OutcomeCode { get; set; } = "not_checked";

            public string SafeSummary()
                => "committed=" + (Committed ? "true" : "false")
                 + " outcome=" + RuntimeDiagnostics.SafeToken(OutcomeCode, 100);
        }

        public sealed class Result
        {
            public bool Applicable { get; set; }
            public bool LegacyFileFound { get; set; }
            public int ValuesCopied { get; set; }
            public int ConflictsSuperseded { get; set; }
            public int UnknownFields { get; set; }
            public bool ReadyForCleanup { get; set; }
            public bool LegacyFileRemoved { get; set; }
            public bool LegacyDirectoryRemoved { get; set; }
            public string OutcomeCode { get; set; } = "not_attempted";

            public string SafeSummary()
            {
                // Never include field names or values: the known set includes EnrollKey.
                return "outcome=" + RuntimeDiagnostics.SafeToken(OutcomeCode, 80)
                     + " legacy_file=" + (LegacyFileFound ? "present" : "absent")
                     + " values_copied=" + ValuesCopied
                     + " conflicts_superseded=" + ConflictsSuperseded
                     + " unknown_fields=" + UnknownFields
                     + " cleanup_ready=" + (ReadyForCleanup ? "true" : "false")
                     + " legacy_file_removed=" + (LegacyFileRemoved ? "true" : "false")
                     + " legacy_directory_removed=" + (LegacyDirectoryRemoved ? "true" : "false");
            }
        }

        public static Result TryMigrate()
        {
            var result = new Result { Applicable = Environment.Is64BitOperatingSystem };
            if (!result.Applicable)
            {
                result.OutcomeCode = "not_64_bit_windows";
                return result;
            }

            var path = LegacyConfigPath();
            var directory = string.IsNullOrEmpty(path) ? "" : Path.GetDirectoryName(path);
            result.LegacyDirectoryRemoved = string.IsNullOrEmpty(directory)
                || !Directory.Exists(directory);
            if (string.IsNullOrEmpty(path) || !File.Exists(path))
            {
                result.OutcomeCode = "legacy_config_absent";
                return result;
            }
            result.LegacyFileFound = true;

            try
            {
                if (IsReparsePoint(path) || IsReparsePoint(Path.GetDirectoryName(path)))
                {
                    result.OutcomeCode = "legacy_config_reparse_refused";
                    return result;
                }

                Dictionary<string, string> values;
                int unknownFields;
                if (!TryReadKnownValues(File.ReadAllText(path), out values, out unknownFields))
                {
                    result.OutcomeCode = "legacy_config_invalid";
                    return result;
                }
                result.UnknownFields = unknownFields;

                using (var canonicalBase = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64))
                using (var canonical = canonicalBase.CreateSubKey(AgentKeyPath, writable: true))
                {
                    if (canonical == null)
                    {
                        result.OutcomeCode = "canonical_key_unavailable";
                        return result;
                    }
                    var portalDefaultReplacementAllowed = string.Equals(
                        canonical.GetValue(PortalDefaultMarkerName, null,
                            RegistryValueOptions.DoNotExpandEnvironmentNames) as string,
                        "1", StringComparison.Ordinal);

                    foreach (var pair in values)
                    {
                        if (string.IsNullOrEmpty(pair.Value)) continue;
                        var canonicalValue = canonical.GetValue(pair.Key, null,
                            RegistryValueOptions.DoNotExpandEnvironmentNames) as string;
                        if (ShouldReplaceCanonicalValue(pair.Key, canonicalValue, pair.Value,
                                portalDefaultReplacementAllowed))
                        {
                            canonical.SetValue(pair.Key, pair.Value, RegistryValueKind.String);
                            canonicalValue = canonical.GetValue(pair.Key, null,
                                RegistryValueOptions.DoNotExpandEnvironmentNames) as string;
                            if (string.Equals(canonicalValue, pair.Value, StringComparison.Ordinal))
                                result.ValuesCopied++;
                        }
                        else if (!string.Equals(canonicalValue, pair.Value, StringComparison.Ordinal))
                        {
                            // Registry64 is authoritative. Count the conflict, never log either value.
                            result.ConflictsSuperseded++;
                        }

                        if (string.IsNullOrEmpty(canonicalValue))
                        {
                            result.OutcomeCode = "canonical_readback_failed";
                            return result;
                        }
                    }

                    // Consume the nonsecret MSI provenance flag only after every known value has
                    // a verified canonical readback. A stale preserved file can then never
                    // override a later administrator choice to use the standard portal URL.
                    if (portalDefaultReplacementAllowed)
                    {
                        canonical.SetValue(PortalDefaultMarkerName, "0", RegistryValueKind.String);
                        if (!string.Equals(canonical.GetValue(PortalDefaultMarkerName) as string,
                                "0", StringComparison.Ordinal))
                        {
                            result.OutcomeCode = "portal_default_marker_readback_failed";
                            return result;
                        }
                    }
                }

                // Unknown fields are not part of Config.Load's contract. Preserve the source file
                // rather than deleting information this hotfix does not understand.
                result.ReadyForCleanup = result.UnknownFields == 0;
                result.OutcomeCode = result.ReadyForCleanup
                    ? "legacy_config_canonicalized" : "legacy_config_unknown_fields_preserved";
            }
            catch (Exception ex)
            {
                result.OutcomeCode = "legacy_config_migration_failed_"
                    + RuntimeDiagnostics.SafeToken(ex.GetType().Name, 50);
            }
            return result;
        }

        public static Result TryFinalizeAfterCommittedUpgrade(
            string minimumVersion, WaitHandle stop = null)
        {
            var result = TryMigrate();
            if (result.LegacyFileFound && !result.ReadyForCleanup) return result;
            if (!result.LegacyFileFound && result.LegacyDirectoryRemoved) return result;
            var evidence = CheckCommittedUpgrade(minimumVersion);
            if (!evidence.Committed)
            {
                result.OutcomeCode = "cleanup_waiting_for_committed_x64_product_"
                    + RuntimeDiagnostics.SafeToken(evidence.OutcomeCode, 80);
                return result;
            }
            if (stop != null && stop.WaitOne(0))
            {
                result.OutcomeCode = "cleanup_cancelled_service_stopping";
                return result;
            }

            var path = LegacyConfigPath();
            var directory = Path.GetDirectoryName(path);
            try
            {
                if (IsReparsePoint(path) || IsReparsePoint(directory))
                {
                    result.OutcomeCode = "cleanup_reparse_refused";
                    return result;
                }
                // Recheck cancellation at the destructive boundary. The durable commit marker
                // already rules out MSI rollback; this avoids surprising cleanup during shutdown.
                if (stop != null && stop.WaitOne(0))
                {
                    result.OutcomeCode = "cleanup_cancelled_service_stopping";
                    return result;
                }
                if (File.Exists(path)) File.Delete(path);
                result.LegacyFileRemoved = !File.Exists(path);
                if (!result.LegacyFileRemoved)
                {
                    result.OutcomeCode = "cleanup_file_remove_failed";
                    return result;
                }

                if (Directory.Exists(directory) && !Directory.EnumerateFileSystemEntries(directory).Any())
                {
                    Directory.Delete(directory, recursive: false);
                    result.LegacyDirectoryRemoved = !Directory.Exists(directory);
                    var company = Path.GetDirectoryName(directory);
                    if (Directory.Exists(company) && !Directory.EnumerateFileSystemEntries(company).Any())
                        Directory.Delete(company, recursive: false);
                }
                else
                {
                    result.LegacyDirectoryRemoved = !Directory.Exists(directory);
                }
                result.OutcomeCode = result.LegacyDirectoryRemoved
                    ? "legacy_config_and_empty_tree_removed" : "legacy_config_removed_tree_not_empty";
            }
            catch (Exception ex)
            {
                result.OutcomeCode = "legacy_config_cleanup_failed_"
                    + RuntimeDiagnostics.SafeToken(ex.GetType().Name, 50);
            }
            return result;
        }

        /// <summary>
        /// The x64 MSI writes defaults before it starts the service. A real legacy value stored
        /// only in config.json must replace those known defaults; any explicit/non-default
        /// Registry64 value remains authoritative.
        /// </summary>
        public static bool ShouldReplaceCanonicalValue(
            string name, string canonicalValue, string legacyValue,
            bool portalDefaultReplacementAllowed = false)
        {
            if (string.IsNullOrEmpty(legacyValue)) return false;
            if (string.IsNullOrEmpty(canonicalValue)) return true;
            if (string.Equals(name, "EnrollKey", StringComparison.OrdinalIgnoreCase)
                && string.Equals(canonicalValue, DefaultEnrollmentPlaceholder,
                    StringComparison.Ordinal))
                return true;
            if (string.Equals(name, "PortalUrl", StringComparison.OrdinalIgnoreCase)
                && portalDefaultReplacementAllowed
                && string.Equals(canonicalValue.TrimEnd('/'), DefaultPortalUrl,
                    StringComparison.OrdinalIgnoreCase)
                && !string.Equals(legacyValue.TrimEnd('/'), DefaultPortalUrl,
                    StringComparison.OrdinalIgnoreCase))
                return true;
            return false;
        }

        public static bool CommitMarkerMatches(string markerVersion, string minimumVersion)
        {
            Version marker;
            Version minimum;
            return Version.TryParse(markerVersion, out marker)
                && Version.TryParse(minimumVersion, out minimum)
                && marker.CompareTo(minimum) >= 0;
        }

        /// <summary>Invoked only by the MSI commit custom action; never writes configuration.</summary>
        public static bool TryWriteInstallCommitMarker(string version)
        {
            try
            {
                if (!Environment.Is64BitOperatingSystem || !CommitMarkerMatches(version, version))
                    return false;
                using (var baseKey = RegistryKey.OpenBaseKey(
                    RegistryHive.LocalMachine, RegistryView.Registry64))
                using (var key = baseKey.CreateSubKey(AgentKeyPath, writable: true))
                {
                    if (key == null) return false;
                    key.SetValue(CommitMarkerName, version, RegistryValueKind.String);
                    return string.Equals(key.GetValue(CommitMarkerName) as string, version,
                        StringComparison.Ordinal);
                }
            }
            catch { return false; }
        }

        public static CommitEvidence CheckCommittedUpgrade(string minimumVersion)
        {
            try
            {
                if (!Environment.Is64BitOperatingSystem)
                    return new CommitEvidence { OutcomeCode = "not_64_bit_windows" };
                var programFiles64 = Environment.GetEnvironmentVariable("ProgramW6432");
                if (string.IsNullOrEmpty(programFiles64))
                    return new CommitEvidence { OutcomeCode = "program_files_64_unavailable" };
                var expected = Path.GetFullPath(Path.Combine(programFiles64, "8 West IT", "Agent"))
                    .TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar);
                var running = Path.GetFullPath(AppDomain.CurrentDomain.BaseDirectory)
                    .TrimEnd(Path.DirectorySeparatorChar, Path.AltDirectorySeparatorChar);
                if (!string.Equals(expected, running, StringComparison.OrdinalIgnoreCase))
                    return new CommitEvidence { OutcomeCode = "running_path_not_canonical" };

                string marker;
                using (var baseKey = RegistryKey.OpenBaseKey(
                    RegistryHive.LocalMachine, RegistryView.Registry64))
                using (var key = baseKey.OpenSubKey(AgentKeyPath))
                    marker = key == null ? "" : key.GetValue(CommitMarkerName) as string ?? "";
                if (!CommitMarkerMatches(marker, minimumVersion))
                    return new CommitEvidence { OutcomeCode = "post_finalize_marker_missing" };

                var registrations = ReadMilepostRegistrations();
                if (!RegistrationsProveCommittedUpgrade(registrations, minimumVersion))
                    return new CommitEvidence { OutcomeCode = "product_registration_not_canonical" };
                return new CommitEvidence { Committed = true, OutcomeCode = "committed_x64_product_verified" };
            }
            catch (Exception ex)
            {
                return new CommitEvidence
                {
                    OutcomeCode = "commit_check_failed_"
                        + RuntimeDiagnostics.SafeToken(ex.GetType().Name, 50),
                };
            }
        }

        public static bool ShouldRetryCleanup(Result result)
        {
            if (result == null) return false;
            var outcome = result.OutcomeCode ?? "";
            return outcome.StartsWith("cleanup_waiting_for_committed_x64_product_",
                       StringComparison.Ordinal)
                || outcome.StartsWith("legacy_config_migration_failed_", StringComparison.Ordinal)
                || outcome.StartsWith("legacy_config_cleanup_failed_", StringComparison.Ordinal)
                || outcome.StartsWith("cleanup_file_remove_failed", StringComparison.Ordinal)
                || outcome == "canonical_key_unavailable"
                || outcome == "canonical_readback_failed"
                || outcome == "portal_default_marker_readback_failed";
        }

        /// <summary>Pure parser seam: only Config.Load's seven string fields are migratable.</summary>
        public static bool TryReadKnownValues(string json, out Dictionary<string, string> values,
                                               out int unknownFields)
        {
            values = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            unknownFields = 0;
            try
            {
                var raw = new JavaScriptSerializer().DeserializeObject(json) as Dictionary<string, object>;
                if (raw == null) return false;
                foreach (var pair in raw)
                {
                    if (!LegacyRegistryMigration.IsAllowedValueName(pair.Key))
                    {
                        unknownFields++;
                        continue;
                    }
                    if (pair.Value != null && !(pair.Value is string)) return false;
                    if (values.ContainsKey(pair.Key)) return false;
                    values[pair.Key] = pair.Value as string ?? "";
                }
                return true;
            }
            catch { return false; }
        }

        public static bool RegistrationsProveCommittedUpgrade(
            IEnumerable<KeyValuePair<string, string>> registrations, string minimumVersion)
        {
            Version minimum;
            if (!Version.TryParse(minimumVersion, out minimum)) return false;
            var versions = new List<Version>();
            foreach (var item in registrations ?? Enumerable.Empty<KeyValuePair<string, string>>())
            {
                if (!string.Equals(item.Key, "Milepost Agent", StringComparison.OrdinalIgnoreCase)) continue;
                Version parsed;
                if (!Version.TryParse(item.Value, out parsed)) return false;
                versions.Add(parsed);
            }
            return versions.Count == 1 && versions[0].CompareTo(minimum) >= 0;
        }

        private static List<KeyValuePair<string, string>> ReadMilepostRegistrations()
        {
            var registrations = new List<KeyValuePair<string, string>>();
            foreach (var view in new[] { RegistryView.Registry64, RegistryView.Registry32 })
            {
                using (var baseKey = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, view))
                using (var uninstall = baseKey.OpenSubKey(UninstallKeyPath))
                {
                    if (uninstall == null) continue;
                    foreach (var subName in uninstall.GetSubKeyNames())
                    using (var product = uninstall.OpenSubKey(subName))
                    {
                        if (product == null) continue;
                        var name = product.GetValue("DisplayName") as string ?? "";
                        var version = product.GetValue("DisplayVersion") as string ?? "";
                        if (string.Equals(name, "Milepost Agent", StringComparison.OrdinalIgnoreCase))
                            registrations.Add(new KeyValuePair<string, string>(name, version));
                    }
                }
            }
            return registrations;
        }

        private static string LegacyConfigPath()
        {
            var programFilesX86 = Environment.GetEnvironmentVariable("ProgramFiles(x86)");
            if (string.IsNullOrEmpty(programFilesX86))
                programFilesX86 = Environment.GetFolderPath(Environment.SpecialFolder.ProgramFilesX86);
            return string.IsNullOrEmpty(programFilesX86) ? ""
                : Path.Combine(programFilesX86, "8 West IT", "Agent", "config.json");
        }

        private static bool IsReparsePoint(string path)
        {
            if (string.IsNullOrEmpty(path) || (!File.Exists(path) && !Directory.Exists(path))) return false;
            return (File.GetAttributes(path) & FileAttributes.ReparsePoint) != 0;
        }
    }
}

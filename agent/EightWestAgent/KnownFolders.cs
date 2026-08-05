using System;
using System.Collections.Generic;
using System.IO;
using Microsoft.Win32;

namespace EightWest.Agent
{
    /// <summary>
    /// Phase 6.1b b4 (F1) — per-user known-folder resolution for the ransomware-canary sensor.
    ///
    /// WHY THIS FILE EXISTS (founder ruling B4-R1(a), 2026-08-05): the b3 acceptance drills proved
    /// that string-building literal \Users\&lt;user&gt;\{Documents,Desktop} paths guards the WRONG
    /// folders on any OneDrive Known Folder Move machine (the Microsoft 365 default) — the canaries
    /// sat in leftover shell directories while the real documents lived unwatched (on this fleet's
    /// own dogfood desktop, on a different VOLUME entirely). Resolving the real folders requires
    /// per-user registry reads, which are forbidden inside RwCanary.cs by the 6.1b sensing-only
    /// closed-world guard. The ruling: the resolution lives HERE, in its own file, so RwCanary.cs
    /// stays genuinely registry-free and its guard keeps its exact meaning unmodified — and a
    /// MATCHING closed-world pin covers this file (tests/repo/phase6_1b_b4_agent_fixes.test.js)
    /// asserting the same forbidden list MINUS the registry tokens, and that every registry access
    /// here is READ-ONLY. Registry READS of folder locations are the single authorized exception;
    /// nothing else moved.
    ///
    /// The agent runs as LOCAL SYSTEM, so Environment.GetFolderPath / SHGetKnownFolderPath would
    /// resolve the SYSTEM profile (C:\Windows\System32\config\systemprofile) — useless and actively
    /// dangerous. Real per-user resolution:
    ///   HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList\&lt;SID S-1-5-21…&gt;
    ///     → ProfileImagePath (the user's profile directory), then
    ///   HKEY_USERS\&lt;SID&gt;\Software\Microsoft\Windows\CurrentVersion\Explorer\User Shell Folders
    ///     → "Personal" (Documents) and "Desktop", read with DoNotExpandEnvironmentNames and
    ///       expanded against THE TARGET USER'S profile path — never the service's own environment.
    /// A user who is not logged on has no HKU subtree (hive unloaded). Loading NTUSER.DAT from a
    /// service is invasive and out of scope: fall back to the literal &lt;profile&gt;\{Documents,Desktop}
    /// plus a bounded &lt;profile&gt;\OneDrive*\{Documents,Desktop} directory-NAME probe (never file
    /// enumeration) — lower-confidence, better than blind.
    ///
    /// GPO folder redirection can point at a UNC path; a non-local root is REFUSED, never watched
    /// (design §6 forbids network-share watching). Every failure swallows to fewer roots — this
    /// class never throws to its caller and never fabricates a location.
    /// </summary>
    public static class KnownFolders
    {
        /// <summary>
        /// Expand a User Shell Folders raw value against the TARGET user's profile path (pure).
        /// %USERPROFILE% (any case) maps to <paramref name="profilePath"/>. Any OTHER %VAR% makes
        /// the value unusable (null): machine-expanding a per-user value under LOCAL SYSTEM would
        /// resolve the SERVICE's environment, which is exactly the F1 bug class — never guess.
        /// </summary>
        public static string ExpandAgainstProfile(string raw, string profilePath)
        {
            if (string.IsNullOrEmpty(raw) || string.IsNullOrEmpty(profilePath)) return null;
            string expanded = raw;
            int idx = expanded.IndexOf("%USERPROFILE%", StringComparison.OrdinalIgnoreCase);
            while (idx >= 0)
            {
                expanded = expanded.Substring(0, idx) + profilePath.TrimEnd('\\')
                         + expanded.Substring(idx + "%USERPROFILE%".Length);
                idx = expanded.IndexOf("%USERPROFILE%", StringComparison.OrdinalIgnoreCase);
            }
            if (expanded.IndexOf('%') >= 0) return null;   // a foreign env var survived: unusable
            return expanded;
        }

        /// <summary>
        /// True only for an absolute LOCAL drive-rooted path ("X:\..."): rejects null/empty,
        /// UNC (\\server\share — GPO redirection targets), device-namespace (\\?\), and relative
        /// shapes. Pure; the caller separately requires the directory to exist.
        /// </summary>
        public static bool IsAcceptableLocalRoot(string path)
        {
            if (string.IsNullOrEmpty(path)) return false;
            if (path.StartsWith(@"\\")) return false;              // UNC or device namespace
            if (path.Length < 3) return false;
            if (!char.IsLetter(path[0]) || path[1] != ':' || path[2] != '\\') return false;
            return true;
        }

        /// <summary>"D:" for @"D:\Users\…"; null when the path is not local-drive-rooted (pure).</summary>
        public static string VolumeKeyOf(string path)
        {
            if (!IsAcceptableLocalRoot(path)) return null;
            return char.ToUpperInvariant(path[0]) + ":";
        }

        /// <summary>
        /// Resolve every real user's Documents + Desktop on this machine (impure shell; never
        /// throws). Registry access is READ-ONLY throughout. Only existing, local, drive-rooted
        /// directories are returned; failures yield fewer roots.
        /// </summary>
        public static List<string> ResolveUserDocumentRoots()
        {
            var roots = new List<string>();
            var seen = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
            try
            {
                using (var profileList = Registry.LocalMachine.OpenSubKey(
                    @"SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList"))
                {
                    if (profileList == null) return roots;
                    foreach (var sid in profileList.GetSubKeyNames())
                    {
                        // Real interactive users only: S-1-5-21-… (never SYSTEM/LocalService/NetworkService).
                        if (!sid.StartsWith("S-1-5-21", StringComparison.Ordinal)) continue;
                        string profilePath = null;
                        try
                        {
                            using (var pk = profileList.OpenSubKey(sid))
                            {
                                var raw = pk == null ? null : pk.GetValue("ProfileImagePath") as string;
                                // ProfileImagePath may carry machine-level vars (%systemdrive%) — those
                                // ARE the service's machine environment, safe to expand normally.
                                if (!string.IsNullOrEmpty(raw))
                                    profilePath = Environment.ExpandEnvironmentVariables(raw);
                            }
                        }
                        catch { profilePath = null; }
                        if (string.IsNullOrEmpty(profilePath) || !IsAcceptableLocalRoot(profilePath)) continue;

                        var candidates = new List<string>();
                        bool hiveRead = false;
                        try
                        {
                            using (var usf = Registry.Users.OpenSubKey(
                                sid + @"\Software\Microsoft\Windows\CurrentVersion\Explorer\User Shell Folders"))
                            {
                                if (usf != null)
                                {
                                    hiveRead = true;
                                    foreach (var valueName in new[] { "Personal", "Desktop" })
                                    {
                                        try
                                        {
                                            var raw = usf.GetValue(valueName, null,
                                                RegistryValueOptions.DoNotExpandEnvironmentNames) as string;
                                            var p = ExpandAgainstProfile(raw, profilePath);
                                            if (p != null) candidates.Add(p);
                                        }
                                        catch { }
                                    }
                                }
                            }
                        }
                        catch { hiveRead = false; }

                        if (!hiveRead || candidates.Count == 0)
                        {
                            // Hive unloaded (user not logged on): literal fallback + a bounded
                            // OneDrive* directory-NAME probe. Lower confidence, better than blind.
                            candidates.Add(Path.Combine(profilePath, "Documents"));
                            candidates.Add(Path.Combine(profilePath, "Desktop"));
                            try
                            {
                                foreach (var od in Directory.GetDirectories(profilePath, "OneDrive*"))
                                {
                                    candidates.Add(Path.Combine(od, "Documents"));
                                    candidates.Add(Path.Combine(od, "Desktop"));
                                }
                            }
                            catch { }
                        }

                        foreach (var c in candidates)
                        {
                            try
                            {
                                if (!IsAcceptableLocalRoot(c)) continue;   // UNC/relative: refused
                                if (!Directory.Exists(c)) continue;
                                if (seen.Add(c)) roots.Add(c);
                            }
                            catch { }
                        }
                    }
                }
            }
            catch { }
            return roots;
        }
    }
}

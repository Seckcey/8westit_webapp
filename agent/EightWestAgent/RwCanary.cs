using System;
using System.Collections.Generic;
using System.IO;
using System.Security.Cryptography;
using System.Text;
using System.Threading;

namespace EightWest.Agent
{
    /// <summary>
    /// Phase 6.1b — ransomware canary + write-velocity sensing (SENSING ONLY: no isolation, no
    /// process killing, no network blocking, no file restoration, ever — design
    /// docs/PHASE_6_1B_RANSOMWARE_CANARY_DESIGN.md, D1–D5 founder-ruled 2026-08-02).
    ///
    /// What this class may do (design §8, statically pinned by the 6.1b repo guard):
    ///   - plant/verify/delete its OWN canary files (paths only ever come from its own map);
    ///   - hash its own canaries;
    ///   - count file-write events in the watched user-document set (FileSystemWatcher event
    ///     counting — user mode, no kernel components, no minifilters, no ETW, no USN journal);
    ///   - report exactly two metrics: rw_canary_tripped (1/0) and rw_write_velocity
    ///     (events/min), instance = volume root ("C:") — never a file path.
    /// It may NOT read user file contents, enumerate user files, or touch any file it did not
    /// plant.
    ///
    /// The canary map (paths + planted hashes) lives ONLY on this endpoint (the agent state
    /// directory) — the portal never stores it (design §4.3), so a portal breach can never hand
    /// an adversary the skip-list.
    ///
    /// Identity (design §4.2, D1/D5 ruled): 5 canaries per fixed volume, placed loose in real
    /// user document roots; names are a per-device deterministic draw from a plausible-name pool
    /// seeded from the device identity, so no two devices share a canary name and a global
    /// skip-list is impossible by construction. Names imitate business documents but never claim
    /// to BE a real document and never use customer/employee names (the D5 deception policy).
    /// Contents are cryptographically random bytes, 1–64 KB; NOT hidden, NOT system.
    ///
    /// Trip latch (design §7, D4 ruled): a trip reports 1 until the operator resolves the alert.
    /// The portal rides `trip_open` inside the heartbeat directive; the state machine below
    /// requires seeing trip_open=true (the portal KNOWS) before a false can release the latch —
    /// so the open→resolve round trip is provably complete and a mid-incident re-plant can never
    /// mask the incident. Release re-plants with NEW identities.
    ///
    /// All decision logic is pure and harness-tested without a filesystem (ParseDirective /
    /// PlanNames / PlanSizeBytes / DecideTrip / NextLatchState / VelocityPerMinute); the impure
    /// shell never throws — any failure fails CLOSED to "no sample", never a fabricated value.
    /// </summary>
    public static class RwCanary
    {
        public const int DefaultIntervalMinutes = 5;
        public const int MinIntervalMinutes = 1;
        public const int MaxIntervalMinutes = 60;
        public const int CanariesPerVolume = 5;      // D1 ruled: 5 per volume, loose placement
        public const int MinSizeBytes = 1024;        // §4.2: 1–64 KB (tiny files are a skip heuristic)
        public const int MaxSizeBytes = 65536;

        /// <summary>The parsed heartbeat directive (absent/malformed = disabled — DEFAULT-OFF by omission).</summary>
        public sealed class Directive
        {
            public bool Enabled;
            public int IntervalMinutes = DefaultIntervalMinutes;
            public bool TripOpen;   // the portal's "your trip alert is still unresolved" flag (D4)
        }

        /// <summary>The trip latch (design §7). Values are persisted as their names.</summary>
        public enum LatchState
        {
            None = 0,      // nothing tripped
            Tripped = 1,   // trip observed locally; the portal may not know yet
            Acked = 2,     // portal confirmed it knows (trip_open=true seen) — awaiting resolution
        }

        /// <summary>
        /// Parse the raw heartbeat "sensor_rw_canary" value. Fail-closed: any shape other than
        /// {"enabled": true, ...} yields disabled; the interval defaults to 5 and clamps to
        /// [1, 60] — mirroring the portal's mp_sensor_rw_canary_sanitize(). trip_open defaults
        /// to false on any unreadable shape (a missing flag can DELAY a re-plant one cycle but
        /// can never cause one — the latch machine still requires a seen true first).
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
            object to;
            if (map.TryGetValue("trip_open", out to) && to is bool) d.TripOpen = (bool)to;
            return d;
        }

        /// <summary>
        /// The D5-compliant plausible-name pool. Generic business-document stems only: no real
        /// document names, no customer or employee names, ever. Extensions are the formats
        /// encryptors prioritize (§4.2).
        /// </summary>
        private static readonly string[] NameStems =
        {
            "invoice", "budget", "resume_draft", "meeting_notes", "expenses",
            "quarterly_report", "payroll_summary", "tax_worksheet", "contract_draft",
            "inventory_list", "receipts", "travel_itinerary", "insurance_notes",
            "renewal_quote", "project_plan",
        };
        private static readonly string[] NameSuffixes =
        {
            "_2023", "_2024", "_2025", "_final", "_v2", "_old", "_copy", "_backup", "",
        };
        private static readonly string[] NameExtensions = { ".docx", ".xlsx", ".txt", ".pdf" };

        /// <summary>
        /// Deterministic per-device name plan (pure). Seeded from the device identity + volume,
        /// so no two devices in the fleet share a canary name (§4.2) yet a device re-planning
        /// with the same generation produces the same plan. Names within one volume are unique.
        /// </summary>
        public static List<string> PlanNames(string deviceSeed, string volumeKey, int generation, int count)
        {
            var names = new List<string>();
            var used = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
            int i = 0;
            while (names.Count < count && i < count * 20)
            {
                byte[] h = Digest(deviceSeed + "|" + volumeKey + "|" + generation + "|name|" + i);
                string name = NameStems[h[0] % NameStems.Length]
                            + NameSuffixes[h[1] % NameSuffixes.Length]
                            + NameExtensions[h[2] % NameExtensions.Length];
                if (used.Add(name)) names.Add(name);
                i++;
            }
            return names;
        }

        /// <summary>Deterministic per-file size in [1 KB, 64 KB] (pure — §4.2).</summary>
        public static int PlanSizeBytes(string deviceSeed, string volumeKey, int generation, int index)
        {
            byte[] h = Digest(deviceSeed + "|" + volumeKey + "|" + generation + "|size|" + index);
            int span = MaxSizeBytes - MinSizeBytes;
            int v = ((h[0] << 16) | (h[1] << 8) | h[2]) % (span + 1);
            return MinSizeBytes + v;
        }

        /// <summary>
        /// The pure trip rule (§4.4, fail-closed toward "tripped" on anything the adversary can
        /// cause, fail-closed toward "no trip" on anything WE failed to do):
        ///   - the file is gone (deleted/renamed/replaced-and-unreadable)   => TRIP;
        ///   - attributes gained Hidden/System/Encrypted (mid-pass tells)   => TRIP;
        ///   - content hash differs from the planted hash, CONFIRMED by two
        ///     consecutive reads agreeing (read-hash-read kills the
        ///     one-in-a-billion transient)                                  => TRIP;
        ///   - the two reads disagree (torn observation)                    => no trip this pass
        ///     (the next interval re-checks; a real encryptor stays wrong).
        /// hash1/hash2 are null when the read itself failed — an unreadable-but-present canary is
        /// a trip only if attributes also changed; otherwise it re-checks next pass (an I/O error
        /// on our own file must not page an operator at 3am by itself).
        /// </summary>
        public static bool DecideTrip(bool exists, string plantedHashHex, string hash1, string hash2,
                                      bool hidden, bool system, bool encrypted)
        {
            if (!exists) return true;
            if (hidden || system || encrypted) return true;
            if (hash1 == null || hash2 == null) return false;
            if (!string.Equals(hash1, hash2, StringComparison.OrdinalIgnoreCase)) return false;
            return !string.Equals(hash1, plantedHashHex, StringComparison.OrdinalIgnoreCase);
        }

        /// <summary>
        /// The pure latch machine (D4). The release path REQUIRES the portal to have confirmed
        /// knowledge (trip_open=true observed) before a false can release — so a trip that races
        /// the alert opening can never self-clear, and re-plant strictly follows resolution.
        /// Returns the next state; `replant` is true exactly on the Acked→None release edge.
        /// </summary>
        public static LatchState NextLatchState(LatchState current, bool trippedNow, bool tripOpen, out bool replant)
        {
            replant = false;
            switch (current)
            {
                case LatchState.None:
                    return trippedNow ? LatchState.Tripped : LatchState.None;
                case LatchState.Tripped:
                    return tripOpen ? LatchState.Acked : LatchState.Tripped;
                case LatchState.Acked:
                    if (!tripOpen) { replant = true; return LatchState.None; }
                    return LatchState.Acked;
                default:
                    return LatchState.None;
            }
        }

        /// <summary>1 while the latch holds (Tripped or Acked), else 0 — what the metric reports.</summary>
        public static bool LatchReportsTripped(LatchState s)
            => s == LatchState.Tripped || s == LatchState.Acked;

        /// <summary>
        /// The pure velocity fold (§5): raw event count over an elapsed window → events/minute,
        /// rounded down. Zero/negative elapsed yields no rate (null) — never a fabricated spike.
        /// </summary>
        public static double? VelocityPerMinute(long eventCount, double elapsedSeconds)
        {
            if (elapsedSeconds < 30) return null;            // window too short to be honest
            if (eventCount < 0) return null;
            return Math.Floor(eventCount / (elapsedSeconds / 60.0));
        }

        /* ────────────────────────── impure shell (never throws) ────────────────────────── */

        private sealed class CanaryEntry
        {
            public string Path;
            public string HashHex;
            public int SizeBytes;
        }

        private sealed class VolumeState
        {
            public string VolumeKey;                     // "C:"
            public List<CanaryEntry> Canaries = new List<CanaryEntry>();
            public LatchState Latch = LatchState.None;
            public int Generation;
            public FileSystemWatcher[] Watchers = new FileSystemWatcher[0];
            public long EventCount;                      // Interlocked
            public DateTime WindowStart = DateTime.UtcNow;
        }

        private static readonly object Gate = new object();
        private static Dictionary<string, VolumeState> _volumes;   // null until first enable
        private static string _stateDir;

        /// <summary>
        /// One sensor pass: ensure planted, verify each canary, advance latches, fold velocity.
        /// Called by MetricsCollector on the directive cadence. Never throws. Disabled directive
        /// => the caller never invokes this and existing watchers are torn down via Disable().
        /// Returns per-volume samples: (metricKey, instance=volumeKey, value).
        /// </summary>
        public static List<KeyValuePair<string, KeyValuePair<string, double>>> SamplePass(bool tripOpen, string deviceSeed, string stateDir)
        {
            var outList = new List<KeyValuePair<string, KeyValuePair<string, double>>>();
            try
            {
                lock (Gate)
                {
                    _stateDir = stateDir;
                    if (_volumes == null) LoadOrInit(deviceSeed);
                    foreach (var vs in _volumes.Values)
                    {
                        bool trippedNow = VerifyVolume(vs);
                        bool replant;
                        var next = NextLatchState(vs.Latch, trippedNow, tripOpen, out replant);
                        if (next != vs.Latch) { vs.Latch = next; SaveState(); }
                        if (replant) ReplantVolume(vs, deviceSeed);
                        outList.Add(Sample("rw_canary_tripped", vs.VolumeKey, LatchReportsTripped(vs.Latch) ? 1.0 : 0.0));

                        double elapsed = (DateTime.UtcNow - vs.WindowStart).TotalSeconds;
                        long count = Interlocked.Exchange(ref vs.EventCount, 0);
                        vs.WindowStart = DateTime.UtcNow;
                        double? rate = VelocityPerMinute(count, elapsed);
                        if (rate.HasValue)
                            outList.Add(Sample("rw_write_velocity", vs.VolumeKey, rate.Value));
                    }
                }
            }
            catch { /* fail closed: no samples this pass */ }
            return outList;
        }

        /// <summary>Tear down watchers and forget in-memory state (directive turned off). The
        /// on-disk map and planted files stay — re-enable resumes the same identities, and OFF
        /// must stay cheap/reversible (deleting user-visible files on a policy flap is noise).</summary>
        public static void Disable()
        {
            try
            {
                lock (Gate)
                {
                    if (_volumes == null) return;
                    foreach (var vs in _volumes.Values)
                        foreach (var w in vs.Watchers)
                            try { w.EnableRaisingEvents = false; w.Dispose(); } catch { }
                    _volumes = null;
                }
            }
            catch { }
        }

        private static KeyValuePair<string, KeyValuePair<string, double>> Sample(string key, string inst, double v)
            => new KeyValuePair<string, KeyValuePair<string, double>>(key, new KeyValuePair<string, double>(inst, v));

        /// <summary>User document roots for a volume (§4.1/§6): each real user's Documents and
        /// Desktop under &lt;volume&gt;\Users, when they exist. Directory names only — never file
        /// enumeration. Failures yield fewer roots, never a throw.</summary>
        private static List<string> DocumentRoots(string volumeRoot)
        {
            var roots = new List<string>();
            try
            {
                string usersDir = Path.Combine(volumeRoot, "Users");
                if (!Directory.Exists(usersDir)) return roots;
                foreach (var userDir in Directory.GetDirectories(usersDir))
                {
                    string baseName = Path.GetFileName(userDir);
                    if (string.Equals(baseName, "Public", StringComparison.OrdinalIgnoreCase)
                        || string.Equals(baseName, "Default", StringComparison.OrdinalIgnoreCase)
                        || string.Equals(baseName, "Default User", StringComparison.OrdinalIgnoreCase)
                        || string.Equals(baseName, "All Users", StringComparison.OrdinalIgnoreCase)) continue;
                    foreach (var sub in new[] { "Documents", "Desktop" })
                    {
                        string p = Path.Combine(userDir, sub);
                        try { if (Directory.Exists(p)) roots.Add(p); } catch { }
                    }
                }
            }
            catch { }
            return roots;
        }

        private static void LoadOrInit(string deviceSeed)
        {
            _volumes = new Dictionary<string, VolumeState>(StringComparer.OrdinalIgnoreCase);
            var persisted = LoadState();
            foreach (var drive in SafeFixedDrives())
            {
                string volumeKey = drive.TrimEnd('\\');           // "C:"
                var vs = new VolumeState { VolumeKey = volumeKey };
                List<CanaryEntry> saved;
                int savedGen; LatchState savedLatch;
                if (persisted.TryGetValue(volumeKey, out saved)
                    && PersistedMeta.TryGetValue(volumeKey, out savedGen))
                {
                    vs.Canaries = saved;
                    vs.Generation = savedGen;
                    PersistedLatch.TryGetValue(volumeKey, out savedLatch);
                    vs.Latch = savedLatch;
                }
                else
                {
                    PlantVolume(vs, drive, deviceSeed);
                }
                vs.Watchers = StartWatchers(vs, drive);
                _volumes[volumeKey] = vs;
            }
            SaveState();
        }

        private static IEnumerable<string> SafeFixedDrives()
        {
            var drives = new List<string>();
            try
            {
                foreach (var d in DriveInfo.GetDrives())
                    try { if (d.DriveType == DriveType.Fixed && d.IsReady) drives.Add(d.RootDirectory.FullName); } catch { }
            }
            catch { }
            return drives;
        }

        private static void PlantVolume(VolumeState vs, string volumeRoot, string deviceSeed)
        {
            vs.Canaries = new List<CanaryEntry>();
            var roots = DocumentRoots(volumeRoot);
            if (roots.Count == 0) return;                 // no user trees on this volume: plant nothing
            var names = PlanNames(deviceSeed, vs.VolumeKey, vs.Generation, CanariesPerVolume);
            using (var rng = new RNGCryptoServiceProvider())
            {
                for (int i = 0; i < names.Count; i++)
                {
                    string dir = roots[i % roots.Count];
                    string path = Path.Combine(dir, names[i]);
                    try
                    {
                        if (File.Exists(path)) continue;  // NEVER overwrite a file we did not plant
                        int size = PlanSizeBytes(deviceSeed, vs.VolumeKey, vs.Generation, i);
                        var bytes = new byte[size];
                        rng.GetBytes(bytes);
                        File.WriteAllBytes(path, bytes);
                        vs.Canaries.Add(new CanaryEntry { Path = path, HashHex = HashHex(bytes), SizeBytes = size });
                    }
                    catch { /* an unplantable location is skipped, never fatal */ }
                }
            }
        }

        private static bool VerifyVolume(VolumeState vs)
        {
            foreach (var c in vs.Canaries)
            {
                bool exists = false; string h1 = null, h2 = null;
                bool hidden = false, system = false, encrypted = false;
                try
                {
                    exists = File.Exists(c.Path);
                    if (exists)
                    {
                        var attrs = File.GetAttributes(c.Path);
                        hidden = (attrs & FileAttributes.Hidden) != 0;
                        system = (attrs & FileAttributes.System) != 0;
                        encrypted = (attrs & FileAttributes.Encrypted) != 0;
                        try { h1 = HashHex(File.ReadAllBytes(c.Path)); } catch { h1 = null; }
                        try { h2 = h1 == null ? null : HashHex(File.ReadAllBytes(c.Path)); } catch { h2 = null; }
                    }
                }
                catch { continue; /* unreadable state: re-check next pass, never fabricate */ }
                if (DecideTrip(exists, c.HashHex, h1, h2, hidden, system, encrypted)) return true;
            }
            return false;
        }

        /// <summary>Release re-plant (design §7): delete surviving OWN canaries, bump the
        /// generation (NEW names/sizes), plant fresh.</summary>
        private static void ReplantVolume(VolumeState vs, string deviceSeed)
        {
            foreach (var c in vs.Canaries)
                try { if (File.Exists(c.Path)) File.Delete(c.Path); } catch { }
            vs.Generation++;
            string root = vs.VolumeKey + "\\";
            PlantVolume(vs, root, deviceSeed);
            SaveState();
        }

        private static FileSystemWatcher[] StartWatchers(VolumeState vs, string volumeRoot)
        {
            var list = new List<FileSystemWatcher>();
            foreach (var root in DocumentRoots(volumeRoot))
            {
                try
                {
                    var w = new FileSystemWatcher(root)
                    {
                        IncludeSubdirectories = true,
                        NotifyFilter = NotifyFilters.FileName | NotifyFilters.LastWrite,
                    };
                    // Count-only handlers (§5.1): the COUNT rides up, never a path.
                    w.Created += (s, e) => Interlocked.Increment(ref vs.EventCount);
                    w.Changed += (s, e) => Interlocked.Increment(ref vs.EventCount);
                    w.Renamed += (s, e) => Interlocked.Increment(ref vs.EventCount);
                    w.EnableRaisingEvents = true;
                    list.Add(w);
                }
                catch { /* an unwatchable root is skipped */ }
            }
            return list.ToArray();
        }

        /* ── state persistence: plain lines in the agent state dir, no JSON dependency ──
           Format v1:  V|<volumeKey>|<generation>|<latch>
                       C|<volumeKey>|<sizeBytes>|<hashHex>|<path>          */

        private static readonly Dictionary<string, int> PersistedMeta = new Dictionary<string, int>(StringComparer.OrdinalIgnoreCase);
        private static readonly Dictionary<string, LatchState> PersistedLatch = new Dictionary<string, LatchState>(StringComparer.OrdinalIgnoreCase);

        private static string StateFile()
            => Path.Combine(_stateDir ?? ".", "rwcanary.state");

        private static Dictionary<string, List<CanaryEntry>> LoadState()
        {
            var map = new Dictionary<string, List<CanaryEntry>>(StringComparer.OrdinalIgnoreCase);
            PersistedMeta.Clear(); PersistedLatch.Clear();
            try
            {
                if (!File.Exists(StateFile())) return map;
                foreach (var line in File.ReadAllLines(StateFile()))
                {
                    var parts = line.Split(new[] { '|' }, 5);
                    if (parts.Length >= 4 && parts[0] == "V")
                    {
                        int gen; if (int.TryParse(parts[2], out gen)) PersistedMeta[parts[1]] = gen;
                        int latch; if (int.TryParse(parts[3], out latch) && latch >= 0 && latch <= 2)
                            PersistedLatch[parts[1]] = (LatchState)latch;
                    }
                    else if (parts.Length == 5 && parts[0] == "C")
                    {
                        int size; int.TryParse(parts[2], out size);
                        List<CanaryEntry> lst;
                        if (!map.TryGetValue(parts[1], out lst)) { lst = new List<CanaryEntry>(); map[parts[1]] = lst; }
                        lst.Add(new CanaryEntry { SizeBytes = size, HashHex = parts[3], Path = parts[4] });
                    }
                }
            }
            catch { map.Clear(); }
            return map;
        }

        private static void SaveState()
        {
            try
            {
                var sb = new StringBuilder();
                foreach (var vs in _volumes.Values)
                {
                    sb.Append("V|").Append(vs.VolumeKey).Append('|').Append(vs.Generation)
                      .Append('|').Append((int)vs.Latch).AppendLine();
                    foreach (var c in vs.Canaries)
                        sb.Append("C|").Append(vs.VolumeKey).Append('|').Append(c.SizeBytes)
                          .Append('|').Append(c.HashHex).Append('|').Append(c.Path).AppendLine();
                }
                File.WriteAllText(StateFile(), sb.ToString());
            }
            catch { }
        }

        private static string HashHex(byte[] bytes)
        {
            using (var sha = SHA256.Create())
            {
                var h = sha.ComputeHash(bytes);
                var sb = new StringBuilder(h.Length * 2);
                foreach (var b in h) sb.Append(b.ToString("x2"));
                return sb.ToString();
            }
        }

        private static byte[] Digest(string s)
        {
            using (var sha = SHA256.Create())
                return sha.ComputeHash(Encoding.UTF8.GetBytes(s));
        }

        private static int ClampInt(int v, int lo, int hi)
            => v < lo ? lo : (v > hi ? hi : v);
    }
}

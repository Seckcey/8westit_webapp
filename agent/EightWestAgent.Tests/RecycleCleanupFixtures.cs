using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Threading;
using System.Threading.Tasks;
using EightWest.Agent;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Agent.Tests
{
    // The Windows agent job runs these arrangements and expectations against the catalog body too.
    public sealed class RecycleCleanupFixtures : IDisposable
    {
        private const long GB = 1L << 30;
        private const long MaxBytes = 1L << 53;
        private const string Unreadable = "The drive or its Recycle Bin could not be checked. Nothing was changed.";
        private static readonly DateTime Clock = new DateTime(2026, 11, 15, 12, 0, 0, DateTimeKind.Utc);
        private readonly string root;
        public string Volume => Path.Combine(root, "volume");
        private string Bin => Path.Combine(Volume, "$RECYCLE.BIN");
        private string Sid => Path.Combine(Bin, "S-1-5-21-1-2-3-1001");
        private string OtherSid => Path.Combine(Bin, "S-1-12-1-11-22-33-44");
        private string Outside => Path.Combine(root, "outside");
        private string Canary => Path.Combine(Outside, "keep");
        public char Letter { get; }
        public string SystemDrive { get; private set; } = "C:";
        private int product = 1;
        public int ProductType => diskMode == "noOS" ? throw new IOException() : product;
        public string VolumeToken { get; } = Guid.NewGuid().ToString("N");
        private long size = 32 * GB, free = 2 * GB, after = 2 * GB + 1572864;
        private string diskMode;
        private int diskReads;
        private int pinnedAncestors;
        private double elapsed;
        private Func<DateTime> now = () => Clock;
        private Action markerAction, infoAction;
        private bool marker, markerIntact;
        private string[] before;
        private readonly HashSet<string> gone = new HashSet<string>(StringComparer.Ordinal);
        private readonly List<IDisposable> holds = new List<IDisposable>();

        private RecycleCleanupFixtures(char letter)
        {
            Letter = letter;
            root = Path.Combine(Path.GetTempPath(), "recycle-" + Guid.NewGuid().ToString("N"));
            Directory.CreateDirectory(Sid);
            Directory.CreateDirectory(Outside);
            File.WriteAllText(Canary, "outside contents");
            File.WriteAllText(Path.Combine(Volume, "fixture-id"), VolumeToken);
        }

        public object ReadDisk()
        {
            diskReads++;
            if (diskMode == "missing") return null;
            if (diskMode == "error" || (diskMode == "finalError" && diskReads > 1)) throw new IOException();
            return new RecycleCleanup.DiskReading {
                DeviceID = diskMode == "other" ? "A:" : Letter + ":",
                DriveType = diskMode == "removable" ? 2 : 3, FileSystem = diskMode == "fat" ? "FAT32" : "NTFS",
                Size = diskMode == "nullSize" ? (long?)null : size,
                FreeSpace = diskMode == "nullFree" ? (long?)null : diskReads == 1 ? free : after
            };
        }

        public DateTime UtcNow() => now();
        public void ObserveMarker(string line)
        {
            marker = true;
            markerIntact = line.StartsWith("MP-PRESTATE-V1 ", StringComparison.Ordinal) && before.SequenceEqual(Tree());
            markerAction?.Invoke();
        }

        public bool HasMetadataRace => infoAction != null;
        public void BeforeMetadataReopen() => infoAction?.Invoke();

        private class FixtureHost : RecycleCleanup.Host
        {
            private readonly RecycleCleanupFixtures f;
            internal FixtureHost(RecycleCleanupFixtures fixture) { f = fixture; }
            internal override string SystemDrive => f.SystemDrive;
            internal override string RootPath(char letter) => @"\DosDevices\" + f.Volume;
            internal override long TotalFreeSpace(char letter) => new DriveInfo(Path.GetPathRoot(f.Volume)).TotalFreeSpace;
            internal override RecycleCleanup.DiskReading ReadDisk(char letter, Action checkActive) => (RecycleCleanup.DiskReading)f.ReadDisk();
            internal override int ReadProductType(Action checkActive) => f.ProductType;
            internal override DateTime UtcNow => f.UtcNow();
            internal override double ElapsedSeconds => f.elapsed;
            internal override void BeforeMetadataReopen() => f.BeforeMetadataReopen();
            internal override void ReportExit(string message) => Log.Info(message);
        }

        private static IEnumerable<string> Entries(string dir)
        {
            foreach (string path in Directory.GetFileSystemEntries(dir))
            {
                yield return path;
                if ((File.GetAttributes(path) & (FileAttributes.Directory | FileAttributes.ReparsePoint)) == FileAttributes.Directory)
                    foreach (string nested in Entries(path)) yield return nested;
            }
        }

        private string[] Tree() => Entries(root).Select(p => p.Substring(root.Length + 1))
            .OrderBy(p => p, StringComparer.Ordinal).ToArray();

        private static void DeleteFixtureEntry(string path, string boundary)
        {
            string full = Path.GetFullPath(path);
            if (full != boundary && !full.StartsWith(boundary + "\\", StringComparison.Ordinal))
                throw new IOException("Unexpected fixture location.");
            var attrs = File.GetAttributes(full);
            if ((attrs & FileAttributes.Directory) != 0)
            {
                if ((attrs & FileAttributes.ReparsePoint) == 0)
                    foreach (string child in Directory.GetFileSystemEntries(full)) DeleteFixtureEntry(child, boundary);
                Directory.Delete(full, false);
            }
            else
            {
                if ((attrs & (FileAttributes.ReadOnly | FileAttributes.ReparsePoint)) == FileAttributes.ReadOnly)
                    File.SetAttributes(full, attrs & ~FileAttributes.ReadOnly);
                File.Delete(full);
            }
        }

        public void Dispose()
        {
            foreach (var hold in holds) hold.Dispose();
            DeleteFixtureEntry(root, Path.GetFullPath(root));
        }

        private string Pair(string id, long bytes = GB, string parent = null, int age = 31, int written = 31,
            long version = 2, int length = 24, bool tree = false, bool remove = false, long? deleted = null)
        {
            parent = parent ?? Sid;
            Directory.CreateDirectory(parent);
            string info = Path.Combine(parent, "$I" + id), data = Path.Combine(parent, "$R" + id);
            byte[] header = new byte[Math.Max(length, 24)];
            BitConverter.GetBytes(version).CopyTo(header, 0);
            BitConverter.GetBytes(bytes).CopyTo(header, 8);
            BitConverter.GetBytes(deleted ?? Clock.AddDays(-age).ToFileTimeUtc()).CopyTo(header, 16);
            File.WriteAllBytes(info, header.Take(length).ToArray());
            File.SetLastWriteTimeUtc(info, Clock.AddDays(-written));
            if (tree) Directory.CreateDirectory(data);
            else File.WriteAllText(data, "data");
            if (remove) { Removed(info); Removed(data); }
            return data;
        }

        private void Removed(string path) => gone.Add(path.Substring(root.Length + 1));
        private void ExternalChange(Action change)
        {
            var prior = Tree();
            change();
            var current = Tree();
            before = before.Except(prior.Except(current)).Union(current.Except(prior))
                .OrderBy(p => p, StringComparer.Ordinal).ToArray();
        }

        private void Junction(string path, string target) => LanDeployLowTests.Junction(path, target, new List<string>());

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CreateHardLink(string link, string existing, IntPtr security);

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, ExactSpelling = true, SetLastError = true)]
        private static extern SafeFileHandle CreateFileW(string path, uint access, uint share, IntPtr security,
            uint disposition, uint flags, IntPtr template);

        private static void HardLink(string path, string target)
        {
            if (!CreateHardLink(path, target, IntPtr.Zero)) throw new Win32Exception();
        }

        private static string Lines(params string[] lines) => string.Join(Environment.NewLine, lines) + Environment.NewLine;

        private string Expected(string outcome, int items, long bytes, int skipped)
        {
            if (outcome == "unreadable") return Lines(Unreadable);
            string drive = Letter + ":";
            string receipt = FormattableString.Invariant(
                $"MP-PRESTATE-V1 {{\"drive\":\"{drive}\",\"free_bytes\":{free},\"size_bytes\":{size},\"candidate_items\":{items},\"candidate_bytes\":{bytes},\"workstation\":{(ProductType == 1 ? "true" : "false")}}}");
            switch (outcome)
            {
                case "small": return Lines(receipt, $"Recycle Bin items older than 30 days on drive {drive} total less than 1 GB. Nothing was changed.");
                case "server": return Lines(receipt, "This computer is a server. Nothing was changed.");
                case "locked": return Lines(receipt, $"No Recycle Bin item on drive {drive} could be removed.");
                case "success":
                    string mb = (Math.Max(0, after - free) / 1048576d).ToString("F1", CultureInfo.InvariantCulture);
                    return Lines(receipt, $"Old Recycle Bin items removed from drive {drive}.", $"Items removed: {items - skipped}",
                        $"Items skipped (in use, locked or out of time): {skipped}", $"Space reclaimed: {mb} MB");
                default: throw new ArgumentException("Unknown fixture outcome.");
            }
        }

        internal static void Run(Action<bool, string> assert) => Cases('D', assert, null);

        private sealed class BlockedHost : FixtureHost, IDisposable
        {
            private readonly ManualResetEventSlim entered = new ManualResetEventSlim();
            private readonly ManualResetEventSlim release = new ManualResetEventSlim();
            internal Task Worker;
            internal int Limit, RootReads, ProductReads;
            internal bool BlockDisk;

            internal BlockedHost(RecycleCleanupFixtures fixture) : base(fixture) { }

            internal void Block()
            {
                entered.Set();
                if (!release.Wait(TimeSpan.FromSeconds(10))) throw new TimeoutException("Fixture was never released.");
            }

            internal override string RootPath(char letter)
            {
                Interlocked.Increment(ref RootReads);
                return base.RootPath(letter);
            }

            internal override RecycleCleanup.DiskReading ReadDisk(char letter, Action checkActive)
            {
                var reading = base.ReadDisk(letter, checkActive);
                if (BlockDisk) Block();
                return reading;
            }

            internal override int ReadProductType(Action checkActive)
            {
                Interlocked.Increment(ref ProductReads);
                return base.ReadProductType(checkActive);
            }

            internal override bool WaitForCompletion(Task worker, int milliseconds)
            {
                Worker = worker;
                Limit = milliseconds;
                if (!entered.Wait(TimeSpan.FromSeconds(8))) throw new TimeoutException("Cleanup missed the fixture block.");
                return base.WaitForCompletion(worker, 20);
            }

            internal void ReleaseAndJoin()
            {
                release.Set();
                if (Worker != null && !Worker.Wait(TimeSpan.FromSeconds(5))) throw new TimeoutException("Cleanup did not unwind.");
            }

            public void Dispose()
            {
                ReleaseAndJoin();
                entered.Dispose();
                release.Dispose();
            }
        }

        internal static void Timeouts(string pinned, string secondPinned, Action<bool, string> assert)
        {
            foreach (bool midRemoval in new[] { false, true })
            using (var f = new RecycleCleanupFixtures('D'))
            using (var host = new BlockedHost(f))
            {
                string tree = f.Pair("held", tree: true);
                File.WriteAllText(Path.Combine(tree, "one"), "one");
                File.WriteAllText(Path.Combine(tree, "two"), "two");
                f.before = f.Tree();
                host.BlockDisk = !midRemoval;
                f.now = () => {
                    if (midRemoval && f.marker && Directory.GetFiles(tree).Length == 1) host.Block();
                    return Clock;
                };
                string marker = midRemoval ? f.Expected("locked", 1, GB, 0).Split(new[] { Environment.NewLine }, StringSplitOptions.None)[0]
                    + Environment.NewLine : "";
                var saved = Log.SinkForTests;
                var log = new List<string>();
                try
                {
                    Log.SinkForTests = (_, msg) => log.Add(msg);
                    if (!JobRunner.ExecGate.Wait(0)) throw new Exception("Fixture needs the normal job gate.");
                    JobResult result;
                    try
                    {
                        result = JobRunner.Execute("powershell", pinned, l => RecycleCleanup.Run(l, host, f.ObserveMarker),
                            _ => throw new Exception("Timed-out built-in reached the script runner."));
                    }
                    finally { JobRunner.ExecGate.Release(); }
                    assert(!result.Success && result.ExitCode == -2 && result.Output == marker + "\n[timed out after 5 minutes]",
                        midRemoval ? "timeout retains exactly the pre-state line" : "timeout before pre-state has no marker");
                    assert(host.Limit == 300000 && !host.Worker.IsCompleted, "caller returns on the shell's timeout while the native call is blocked");
                    string[] atTimeout = f.Tree();
                    assert(Directory.GetFiles(tree).Length == (midRemoval ? 1 : 2), "timeout occurs at the intended removal boundary");
                    int rootReads = host.RootReads;
                    if (!JobRunner.ExecGate.Wait(0)) throw new Exception("Timed-out cleanup retained the job gate.");
                    try
                    {
                        var other = JobRunner.Execute("powershell", "unmatched", _ => throw new Exception("Wrong route."),
                            _ => new JobResult { Success = true });
                        assert(other.Success, "another ordinary job runs while the abandoned worker is blocked");
                        using (var next = new RecycleCleanupFixtures('E'))
                        {
                            var refused = JobRunner.Execute("powershell", secondPinned,
                                l => RecycleCleanup.Run(l, new FixtureHost(next)), _ => throw new Exception("Wrong route."));
                            assert(!refused.Success && refused.ExitCode == 1 && refused.Output == Lines(Unreadable) && next.diskReads == 0,
                                "another matched drive refuses before starting a second native run");
                        }
                    }
                    finally { JobRunner.ExecGate.Release(); }
                    host.ReleaseAndJoin();
                    assert(atTimeout.SequenceEqual(f.Tree()) && rootReads == host.RootReads && (midRemoval || (f.diskReads == 1 && host.ProductReads == 0)),
                        "unblocking a timed-out worker leaves surviving entries untouched and starts no new drive check");
                    foreach (string path in new[] { f.Volume, f.Bin, f.Sid, tree, Path.Combine(f.Sid, "$Iheld") })
                    using (var handle = CreateFileW(path, 1, 0, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero))
                        assert(!handle.IsInvalid, "abandoned worker closes its fixture handles");
                    assert(log.SequenceEqual(new[] { "Recycle cleanup drive=D exit=-2", "Recycle cleanup drive=E exit=1" }),
                        "each call logs just its returned exit code, including after the abandoned run exits");
                    f.now = () => Clock;
                    assert(RecycleCleanup.Run('D', new FixtureHost(f)).Success, "native work is admitted again after the worker unwinds");
                }
                finally { Log.SinkForTests = saved; }
            }
            StalledLog(assert);
        }

        private sealed class SystemDriveHost : RecycleCleanup.Host
        {
            internal override string SystemDrive => "D:";
            internal override string RootPath(char letter) => throw new Exception("A system-drive refusal must never open a real root.");
        }

        private static void StalledLog(Action<bool, string> assert)
        {
            var saved = Log.SinkForTests;
            using (var entered = new ManualResetEventSlim())
            using (var release = new ManualResetEventSlim())
            using (var written = new ManualResetEventSlim())
            {
                Log.SinkForTests = (_, message) => { entered.Set(); release.Wait(TimeSpan.FromSeconds(8)); written.Set(); };
                var caller = Task.Run(() => RecycleCleanup.Run('D', new SystemDriveHost()));
                try
                {
                    if (!entered.Wait(TimeSpan.FromSeconds(5))) throw new TimeoutException("Missing fixture log.");
                    assert(caller.Wait(TimeSpan.FromMilliseconds(500)), "a stalled diagnostic write cannot retain the job gate");
                }
                finally
                {
                    release.Set();
                    try
                    {
                        if (!caller.Wait(TimeSpan.FromSeconds(5)) || !written.Wait(TimeSpan.FromSeconds(5)))
                            throw new TimeoutException("Stalled diagnostic did not finish.");
                    }
                    finally { Log.SinkForTests = saved; }
                }
            }
        }

        public static int CompareWithCatalog(char letter, Func<RecycleCleanupFixtures, JobResult> reference)
        {
            return Cases(letter, (ok, name) => { if (!ok) throw new Exception(name); }, reference);
        }

        private static int Cases(char letter, Action<bool, string> assert, Func<RecycleCleanupFixtures, JobResult> reference)
        {
            int compared = 0;
            void Check(string label, Action<RecycleCleanupFixtures> arrange, string outcome, int items = 0,
                long bytes = 0, int skipped = 0, Action<RecycleCleanupFixtures> verify = null, bool nativeOnly = false)
            {
                string[] firstTree = null;
                JobResult first = null;
                for (int engine = 0; engine < (reference != null && !nativeOnly ? 2 : 1); engine++)
                {
                    using (var f = new RecycleCleanupFixtures(letter))
                    {
                        arrange(f);
                        f.before = f.Tree();
                        JobResult result;
                        if (engine == 0)
                        {
                            var saved = Log.SinkForTests;
                            var log = new List<string>();
                            try
                            {
                                Log.SinkForTests = (_, msg) => log.Add(msg);
                                result = RecycleCleanup.Run(letter, new FixtureHost(f), f.ObserveMarker);
                            }
                            finally { Log.SinkForTests = saved; }
                            assert(log.SequenceEqual(new[] { $"Recycle cleanup drive={letter} exit={result.ExitCode}" }), label + " bounded log");
                        }
                        else result = reference(f);
                        verify?.Invoke(f);
                        var tree = f.Tree();
                        bool success = outcome == "success";
                        string expected = f.Expected(outcome, items, bytes, skipped);
                        assert(result.Output == expected && result.ExitCode == (success ? 0 : 1) && result.Success == success,
                            label + " exact receipt, output and exit" + (result.Output == expected ? "" : Environment.NewLine + result.Output));
                        assert(outcome == "unreadable" ? !f.marker : f.markerIntact, label + " original tree at pre-state");
                        assert(f.before.Where(p => !f.gone.Contains(p)).SequenceEqual(tree) && File.ReadAllText(f.Canary) == "outside contents",
                            label + " surviving names and outside contents");
                        var signature = tree.Select(p => p + "|" + (int)(File.GetAttributes(Path.Combine(f.root, p)) &
                            (FileAttributes.Directory | FileAttributes.ReparsePoint | FileAttributes.ReadOnly))).ToArray();
                        if (engine == 0) { firstTree = signature; first = result; }
                        else
                        {
                            assert(first.Output == result.Output && first.ExitCode == result.ExitCode && firstTree.SequenceEqual(signature),
                                label + " catalog and native outputs, exit codes and file trees agree");
                            compared++;
                        }
                    }
                }
            }

            Check("empty bin", f => { }, "small");
            foreach (string mode in new[] { "missing", "error", "other", "removable", "fat", "nullSize", "nullFree", "noOS" })
                Check(mode, f => { f.Pair("keep"); f.diskMode = mode; }, "unreadable");
            Check("bad free", f => { f.Pair("keep"); f.free = f.size + 1; }, "unreadable");
            Check("negative free", f => { f.Pair("keep"); f.free = -1; }, "unreadable");
            Check("oversize drive", f => { f.Pair("keep"); f.size = MaxBytes + 1; }, "unreadable");
            Check("system drive", f => { f.Pair("keep"); f.SystemDrive = char.ToLowerInvariant(letter) + ":"; }, "unreadable",
                verify: f => assert(f.diskReads == 0, "system drive refuses before disk query"));
            Check("missing system drive", f => { f.Pair("keep"); f.SystemDrive = ""; }, "unreadable");
            Check("unknown computer type", f => { f.Pair("keep"); f.product = 0; }, "unreadable");
            foreach (int product in new[] { 2, 3 })
                Check("server " + product, f => { f.Pair("keep"); f.product = product; }, "server", 1, GB);
            Check("server before size refusal", f => f.product = 3, "server");
            Check("under 1 GB", f => f.Pair("small", GB - 1), "small", 1, GB - 1);
            Check("one eligible item", f => f.Pair("old", remove: true), "success", 1, GB);
            Check("candidate filters and both SID formats", f =>
            {
                f.Pair("old", version: 1, remove: true);
                string dir = f.Pair("tree", parent: f.OtherSid, tree: true, length: 1048, remove: true);
                string nested = Directory.CreateDirectory(Path.Combine(dir, "nested")).FullName;
                string leaf = Path.Combine(nested, "readonly");
                File.WriteAllText(leaf, "nested");
                File.SetAttributes(leaf, FileAttributes.ReadOnly);
                f.Removed(nested); f.Removed(leaf);
                f.Pair("freshWrite", written: 0); f.Pair("freshHeader", age: 1); f.Pair("future", age: -1);
                f.Pair("cutoffDeleted", age: 30); f.Pair("cutoffWritten", written: 30);
                f.Pair("short", length: 23); f.Pair("long", length: 1049); f.Pair("version", version: 3);
                f.Pair("negativeSize", -1); f.Pair("negativeDate", deleted: -1);
                File.Delete(f.Pair("orphanI")); f.Pair("orphanR"); File.Delete(Path.Combine(f.Sid, "$IorphanR"));
                f.Pair("wrongCase"); File.Move(Path.Combine(f.Sid, "$RwrongCase"), Path.Combine(f.Sid, "hold"));
                File.Move(Path.Combine(f.Sid, "hold"), Path.Combine(f.Sid, "$RWrongCase"));
                foreach (string bad in new[] { "S-1-5-21-no-user", "S-1-5-21-9999999999-2-3-1", "S-1-5-21-01-2-3-4" })
                    f.Pair("keep", parent: Path.Combine(f.Bin, bad));
            }, "success", 2, 2 * GB);
            Check("header total overflow", f => { f.Pair("one", MaxBytes); f.Pair("two", 1); }, "unreadable");
            Check("exact largest header total", f => f.Pair("limit", MaxBytes, remove: true), "success", 1, MaxBytes);
            foreach (string kind in new[] { "absent", "file", "junction" })
                Check("bin " + kind, f =>
                {
                    DeleteFixtureEntry(f.Bin, f.root);
                    if (kind == "file") File.WriteAllText(f.Bin, "file");
                    if (kind == "junction") f.Junction(f.Bin, f.Outside);
                }, "unreadable");
            Check("metadata links and SID junction", f =>
            {
                f.Pair("eligible", remove: true);
                f.Pair("outside", parent: f.Outside);
                f.Junction(f.OtherSid, f.Outside);
                f.Junction(Path.Combine(f.Sid, "$Idir"), f.Outside);
                HardLink(Path.Combine(f.Sid, "$Ilinked"), Path.Combine(f.Outside, "$Ioutside"));
                foreach (string id in new[] { "dir", "linked" }) File.WriteAllText(Path.Combine(f.Sid, "$R" + id), "keep");
            }, "success", 1, GB);
            Check("data links never change their targets", f =>
            {
                string dir = f.Pair("tree", tree: true, remove: true);
                string link = Path.Combine(dir, "link"), hard = Path.Combine(dir, "hard");
                f.Junction(link, f.Outside); HardLink(hard, f.Canary);
                File.SetAttributes(f.Canary, File.GetAttributes(f.Canary) | FileAttributes.ReadOnly);
                f.Removed(link); f.Removed(hard);
                string direct = f.Pair("direct", tree: true, remove: true);
                Directory.Delete(direct, false); f.Junction(direct, f.Outside);
            }, "success", 2, 2 * GB, verify: f =>
                assert((File.GetAttributes(f.Canary) & FileAttributes.ReadOnly) != 0, "outside hard link stays read-only"));
            Check("locked data", f => f.holds.Add(File.Open(f.Pair("busy"), FileMode.Open, FileAccess.Read, FileShare.None)), "locked", 1, GB);
            foreach (bool holdInfo in new[] { false, true })
                Check(holdInfo ? "pending metadata does not count" : "pending data preserves metadata", f =>
                {
                    string data = f.Pair("pending"), info = Path.Combine(f.Sid, "$Ipending");
                    var hold = CreateFileW(holdInfo ? info : data, 0x80, 7, IntPtr.Zero, 3, 0x00200000, IntPtr.Zero);
                    if (hold.IsInvalid) throw new Win32Exception();
                    f.holds.Add(hold);
                    f.Removed(data);
                    if (holdInfo) f.Removed(info);
                }, "locked", 1, GB, verify: f => f.holds[0].Dispose());
            Check("locked child", f =>
            {
                string path = Path.Combine(f.Pair("tree", tree: true), "busy");
                f.holds.Add(File.Open(path, FileMode.CreateNew, FileAccess.Write, FileShare.None));
            }, "locked", 1, GB);
            Check("undecodable child name", f =>
            {
                string dir = f.Pair("tree", tree: true);
                File.WriteAllText(Path.Combine(dir, "child\ud800"), "keep");
            }, "locked", 1, GB);
            Check("locked pair alongside a successful pair", f =>
            {
                f.holds.Add(File.Open(f.Pair("busy"), FileMode.Open, FileAccess.Read, FileShare.None));
                f.Pair("available", remove: true); f.after = f.free - 1048576;
            }, "success", 2, 2 * GB, 1);
            Check("final disk query fails", f =>
            {
                f.Pair("measured", remove: true); f.diskMode = "finalError";
                f.size = f.free = f.after = new DriveInfo(Path.GetPathRoot(f.Volume)).TotalSize;
            }, "success", 1, GB);
            Check("shared directory watchers", f =>
            {
                f.Pair("old", remove: true);
                foreach (string dir in new[] { f.Sid, f.Bin })
                {
                    var watch = CreateFileW(dir, 0x10003, 7, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero);
                    if (watch.IsInvalid) throw new Win32Exception();
                    f.holds.Add(watch);
                }
            }, "success", 1, GB);
            Check("arrivals during nested removal", f =>
            {
                string dir = f.Pair("busy", tree: true, remove: true);
                foreach (string name in new[] { "one", "two" })
                {
                    string path = Path.Combine(dir, name);
                    File.WriteAllText(path, "child"); f.Removed(path);
                }
                string[] parents = { f.Bin, f.Sid };
                foreach (string parent in parents)
                    File.WriteAllText(Path.Combine(f.Outside, Path.GetFileName(parent)), "incoming");
                bool injected = false;
                f.now = () => {
                    if (!injected && Directory.Exists(dir) && Directory.GetFiles(dir).Length == 1)
                    {
                        injected = true;
                        f.ExternalChange(() => {
                            foreach (string parent in parents)
                            {
                                File.Move(Path.Combine(f.Outside, Path.GetFileName(parent)), Path.Combine(parent, "incoming"));
                                File.WriteAllText(Path.Combine(parent, "new"), "created");
                            }
                            foreach (string parent in parents)
                            {
                                try { Directory.Move(parent, Path.Combine(f.Outside, "renamed")); }
                                catch (IOException ex) when ((ex.HResult & 65535) == 32 || (ex.HResult & 65535) == 5)
                                { f.pinnedAncestors++; continue; }
                                catch (UnauthorizedAccessException) { f.pinnedAncestors++; continue; }
                                throw new IOException("Open metadata allowed an ancestor rename.");
                            }
                        });
                    }
                    return Clock;
                };
            }, "success", 1, GB, verify: f =>
            {
                assert(f.pinnedAncestors == 2, "metadata pins both ancestors during deletion");
                foreach (string parent in new[] { f.Bin, f.Sid })
                    assert(File.Exists(Path.Combine(parent, "incoming")) && File.ReadAllText(Path.Combine(parent, "new")) == "created"
                        && File.ReadAllText(Path.Combine(parent, "incoming")) == "incoming", "incoming entries survive");
            });
            Check("replacement data after pre-state", f =>
            {
                f.Pair("ok", remove: true);
                string data = f.Pair("swap", tree: true), link = Path.Combine(f.Sid, "replacement");
                f.Junction(link, f.Outside);
                f.markerAction = () => {
                    string hold = Path.Combine(f.Sid, "hold");
                    Directory.Move(data, hold); Directory.Move(link, data); Directory.Move(hold, link);
                };
            }, "success", 2, 2 * GB, 1, f => assert((File.GetAttributes(Path.Combine(f.Sid, "$Rswap")) &
                FileAttributes.ReparsePoint) != 0, "replacement junction survives"));
            foreach (bool moveSid in new[] { false, true })
                Check(moveSid ? "SID moved just before metadata reopen" : "bin moved after pre-state", f =>
                {
                    f.Pair("same");
                    Action move = () => f.ExternalChange(() => {
                        Directory.Move(moveSid ? f.Sid : f.Bin, Path.Combine(f.Outside, "moved"));
                        f.Pair("same");
                    });
                    if (moveSid) f.infoAction = move;
                    else f.markerAction = move;
                }, "locked", 1, GB, verify: f => assert(Directory.Exists(Path.Combine(f.Outside, "moved")), "ancestor actually moved"));
            foreach (string field in new[] { "size", "version", "written", "deleted", "links", "identity" })
                Check("metadata changed " + field, f =>
                {
                    f.Pair("keep");
                    string path = Path.Combine(f.Sid, "$Ikeep");
                    f.markerAction = () => f.ExternalChange(() => {
                        if (field == "links") { HardLink(Path.Combine(f.Outside, "linked"), path); return; }
                        if (field == "identity") File.Move(path, Path.Combine(f.Outside, "original"));
                        f.Pair("keep", bytes: field == "size" ? GB + 1 : GB, written: field == "written" ? 33 : 31,
                            age: field == "deleted" ? 33 : 31, version: field == "version" ? 1 : 2);
                    });
                }, "locked", 1, GB);
            Check("one complete pair before wall-clock deadline", f =>
            {
                f.Pair("one"); f.Pair("two");
                f.now = () => File.Exists(Path.Combine(f.Sid, "$Ione")) && File.Exists(Path.Combine(f.Sid, "$Itwo"))
                    ? Clock : Clock.AddSeconds(210);
            }, "success", 2, 2 * GB, 1, f =>
            {
                var removed = new[] { "one", "two" }.Where(id => !File.Exists(Path.Combine(f.Sid, "$I" + id))).ToArray();
                assert(removed.Length == 1, "deadline leaves one complete pair");
                foreach (string id in removed) { f.Removed(Path.Combine(f.Sid, "$I" + id)); f.Removed(Path.Combine(f.Sid, "$R" + id)); }
            });
            Check("listing deadline", f => { f.Pair("keep"); f.elapsed = 240; }, "unreadable", nativeOnly: true);
            Check("monotonic removal deadline", f => { f.Pair("keep"); f.elapsed = 210; }, "locked", 1, GB, nativeOnly: true);
            Check("deadline inside a data directory preserves metadata", f =>
            {
                string dir = f.Pair("partial", tree: true);
                foreach (string name in new[] { "one", "two" }) File.WriteAllText(Path.Combine(dir, name), "child");
                f.now = () => Directory.GetFiles(dir).Length == 1 ? Clock.AddSeconds(210) : Clock;
            }, "locked", 1, GB, verify: f =>
            {
                string dir = Path.Combine(f.Sid, "$Rpartial");
                var missing = new[] { "one", "two" }.Select(p => Path.Combine(dir, p)).Where(p => !File.Exists(p)).ToArray();
                assert(missing.Length == 1, "mid-tree deadline removes only the completed child");
                foreach (string path in missing) f.Removed(path);
            });
            return compared;
        }
    }
}

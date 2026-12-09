using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Management;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;
using System.Threading.Tasks;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Agent
{
    internal static class RecycleCleanup
    {
        private const string BinName = "$RECYCLE.BIN";
        private const string Unreadable = "The drive or its Recycle Bin could not be checked. Nothing was changed.";
        private const long MaxBytes = 1L << 53;
        private const int DirectoryBit = 0x10, ReparseBit = 0x400;
        private static readonly Regex SidName = new Regex(@"\AS-1-(?:5-21|12-1)(?:-[0-9]{1,10}){4}\z",
            RegexOptions.CultureInvariant);
        private static readonly Encoding NtNames = new UnicodeEncoding(false, false, true);
        private static readonly object WorkerLock = new object();
        private static Task<JobResult> activeWorker;
        private static Task pendingLog = Task.CompletedTask;
        private static readonly Dictionary<string, char> Pins = new Dictionary<string, char>(StringComparer.Ordinal)
        {
            ["eeb8b6ddccbaf5d1f4d772c5b7cfd5cbf720a55defd031a481eb275bb017815f"] = 'D',
            ["1c4e589d170f8ea0d640e8483ae5c2f5adb8cbadcb1ef85241f1ba7528b6ed80"] = 'E',
            ["1ccd7257244f7551f9e048773c6f9a63136d009631a41e05d8f81709b1873d28"] = 'F',
            ["47b89b69a1b9b644cc457587a09e60495ef9b9ab56662c91a3bc863e784b582e"] = 'G',
            ["7628202c5de498616810585df4cb564b384b8c685300fe337fe3ba6df8cb9bb8"] = 'H',
        };

        internal static bool TryMatch(string payload, out char letter)
        {
            letter = default;
            if (string.IsNullOrEmpty(payload)) return false;
            using (var sha = SHA256.Create())
            {
                byte[] hash = sha.ComputeHash(Encoding.UTF8.GetBytes(payload));
                return Pins.TryGetValue(BitConverter.ToString(hash).Replace("-", "").ToLowerInvariant(), out letter);
            }
        }

        internal sealed class DiskReading
        {
            public string DeviceID, FileSystem;
            public int DriveType;
            public long? Size, FreeSpace;
        }

        // A replacement character could name a different NTFS entry. Keep an undecodable child
        // in directory listings so its parent cannot be treated as empty, but never open a guessed name.
        internal static string DecodeEntryName(byte[] buffer, int offset, int length)
        {
            try { return NtNames.GetString(buffer, offset, length); }
            catch (DecoderFallbackException) { return null; }
        }

        internal class Host
        {
            private readonly Stopwatch timer = Stopwatch.StartNew();
            internal virtual DateTime UtcNow => DateTime.UtcNow;
            internal virtual double ElapsedSeconds => timer.Elapsed.TotalSeconds;
            internal virtual bool WaitForCompletion(Task worker, int milliseconds) => worker.Wait(milliseconds);
            // A stalled log volume must not keep the job caller waiting. Preserve submission order.
            internal virtual void ReportExit(string message)
            {
                lock (WorkerLock)
                    pendingLog = pendingLog.ContinueWith(_ => Log.Info(message), TaskScheduler.Default);
            }
            internal virtual string SystemDrive => Environment.GetEnvironmentVariable("SystemDrive");
            internal virtual string RootPath(char letter) => @"\DosDevices\" + letter + @":\";
            internal virtual long TotalFreeSpace(char letter) => new DriveInfo(letter + ":").TotalFreeSpace;
            // The NTFS fixture can move the shared SID at this exact race boundary.
            internal virtual void BeforeMetadataReopen() { }

            internal virtual DiskReading ReadDisk(char letter, Action checkActive) => QueryOne(
                $"SELECT DeviceID, DriveType, FileSystem, Size, FreeSpace FROM Win32_LogicalDisk WHERE DeviceID='{letter}:'",
                checkActive, field => new DiskReading {
                    DeviceID = field("DeviceID") as string, FileSystem = field("FileSystem") as string,
                    DriveType = Convert.ToInt32(field("DriveType"), CultureInfo.InvariantCulture),
                    Size = Bytes(field("Size")), FreeSpace = Bytes(field("FreeSpace"))
                });

            internal virtual int ReadProductType(Action checkActive) => QueryOne("SELECT ProductType FROM Win32_OperatingSystem", checkActive,
                field => Convert.ToInt32(field("ProductType"), CultureInfo.InvariantCulture));

            private static long? Bytes(object value) => value == null ? (long?)null : Convert.ToInt64(value, CultureInfo.InvariantCulture);

            private static T QueryOne<T>(string query, Action checkActive, Func<Func<string, object>, T> read)
            {
                using (var searcher = new ManagementObjectSearcher(query))
                {
                    searcher.Options.Timeout = TimeSpan.FromSeconds(8);
                    checkActive();
                    using (var rows = searcher.Get())
                    {
                        checkActive();
                        using (var it = rows.GetEnumerator())
                        {
                            checkActive();
                            if (!it.MoveNext()) throw new IOException();
                            checkActive();
                            T result;
                            using (var row = (ManagementObject)it.Current)
                                result = read(name => { checkActive(); return row[name]; });
                            checkActive();
                            if (it.MoveNext()) throw new IOException();
                            return result;
                        }
                    }
                }
            }
        }

        internal static JobResult Run(char letter) => Run(letter, new Host());

        internal static JobResult Run(char letter, Host host, Action<string> onPrestate = null)
        {
            var result = new CleanupRun(letter, host).RunBounded(onPrestate);
            host.ReportExit($"Recycle cleanup drive={letter} exit={result.ExitCode}");
            return result;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct IoStatus
        {
            public IntPtr Status;
            public UIntPtr Information;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct UnicodeString
        {
            public ushort Length, MaximumLength;
            public IntPtr Buffer;
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct ObjectAttributes
        {
            public int Length;
            public IntPtr RootDirectory, ObjectName;
            public uint Attributes;
            public IntPtr SecurityDescriptor, SecurityQualityOfService;
        }

        [DllImport("ntdll.dll", ExactSpelling = true)]
        private static extern int NtOpenFile(out SafeFileHandle handle, uint access, ref ObjectAttributes attributes,
            out IoStatus io, uint share, uint options);
        [DllImport("ntdll.dll", ExactSpelling = true)]
        private static extern int NtQueryInformationFile(SafeFileHandle handle, out IoStatus io, [Out] byte[] buffer,
            int length, int infoClass);
        [DllImport("ntdll.dll", ExactSpelling = true)]
        private static extern int NtQueryVolumeInformationFile(SafeFileHandle handle, out IoStatus io, [Out] byte[] buffer,
            int length, int infoClass);
        [DllImport("ntdll.dll", ExactSpelling = true)]
        private static extern int NtQueryDirectoryFile(SafeFileHandle handle, IntPtr evt, IntPtr apc, IntPtr context,
            out IoStatus io, [Out] byte[] buffer, int length, int infoClass, byte singleEntry, IntPtr name, byte restart);
        [DllImport("ntdll.dll", ExactSpelling = true)]
        private static extern int NtReadFile(SafeFileHandle handle, IntPtr evt, IntPtr apc, IntPtr context,
            out IoStatus io, [Out] byte[] buffer, int length, IntPtr offset, IntPtr key);
        [DllImport("ntdll.dll", ExactSpelling = true)]
        private static extern int NtSetInformationFile(SafeFileHandle handle, out IoStatus io, [In] byte[] buffer,
            int length, int infoClass);

        private sealed class Entry
        {
            internal string Name;
            internal long Id;
            internal int Attributes;
        }

        private sealed class Header
        {
            internal long Size, Deleted, Written, Version;
            internal bool Matches(Header other) => other != null && Size == other.Size && Deleted == other.Deleted
                && Written == other.Written && Version == other.Version;
        }

        private sealed class Pair
        {
            internal Entry Sid, Info, Data;
            internal Header Header;
        }

        private sealed class CleanupRun
        {
            private readonly char letter;
            private readonly string drive;
            private readonly Host host;
            private readonly StringBuilder output = new StringBuilder();
            // One worker owns the handles. Timeout may close admission even while a call is stuck.
            private const int Idle = 0, InCall = 1, Abandoned = 2;
            private int callState;
            private DateTime deadline;
            private long cutoff, binId;
            private SafeFileHandle root, bin;
            private static readonly IntPtr Zero = IntPtr.Zero;
            private static readonly char[] InvalidChildChars = { '\\', '/', ':', '\0' };

            internal CleanupRun(char letter, Host host)
            {
                this.letter = letter;
                this.host = host;
                drive = letter + ":";
            }

            internal JobResult RunBounded(Action<string> onPrestate)
            {
                Task<JobResult> worker;
                lock (WorkerLock)
                {
                    if (activeWorker != null && !activeWorker.IsCompleted) return Finish(1, Unreadable);
                    try
                    {
                        worker = Task.Factory.StartNew(() => {
                            try { return Execute(onPrestate); }
                            catch (Exception) when (IsAbandoned) { return null; }
                        }, CancellationToken.None, TaskCreationOptions.LongRunning, TaskScheduler.Default);
                        activeWorker = worker;
                    }
                    catch { return Finish(1, Unreadable); }
                }
                if (host.WaitForCompletion(worker, JobRunner.ExecutionTimeoutMilliseconds)) return worker.GetAwaiter().GetResult();
                lock (output)
                {
                    Interlocked.Exchange(ref callState, Abandoned);
                    return JobRunner.TimedOut(output.ToString());
                }
            }

            private bool IsAbandoned => Volatile.Read(ref callState) == Abandoned;

            private void CheckActive()
            {
                if (IsAbandoned) throw new OperationCanceledException();
            }

            // Admission and timeout are ordered atomically. Never hold the output lock across I/O.
            // An admitted request can finish in the kernel. On return it can only unwind its handles.
            private T Call<T>(Func<T> operation)
            {
                if (Interlocked.CompareExchange(ref callState, InCall, Idle) != Idle) throw new OperationCanceledException();
                try { return operation(); }
                finally
                {
                    if (Interlocked.CompareExchange(ref callState, Idle, InCall) == Abandoned)
                        throw new OperationCanceledException();
                }
            }

            private void Call(Action operation) => Call(() => { operation(); return true; });

            private void WriteLine(string line)
            {
                lock (output) { CheckActive(); output.AppendLine(line); }
            }

            private JobResult Finish(int code, string line)
            {
                lock (output)
                {
                    CheckActive();
                    output.AppendLine(line);
                    return new JobResult { Success = code == 0, ExitCode = code, Output = output.ToString() };
                }
            }

            private DiskReading ReadDisk()
            {
                var disk = Call(() => host.ReadDisk(letter, CheckActive));
                if (disk == null || !string.Equals(disk.DeviceID, drive, StringComparison.OrdinalIgnoreCase)
                    || disk.DriveType != 3 || !string.Equals(disk.FileSystem, "NTFS", StringComparison.OrdinalIgnoreCase)
                    || !disk.FreeSpace.HasValue || !disk.Size.HasValue || disk.FreeSpace < 0
                    || disk.FreeSpace > disk.Size || disk.Size > MaxBytes) throw new IOException();
                return disk;
            }

            // Only the drive root is absolute. Every later open names a single entry on a live parent handle.
            private SafeFileHandle Open(SafeFileHandle parent, string name, uint access, bool shared = false, bool allowMissing = false)
            {
                bool fixedName = parent == null || parent == root;
                if (parent == null)
                {
                    if (name != Call(() => host.RootPath(letter))) throw new IOException();
                }
                else if (string.IsNullOrEmpty(name) || name == "." || name == ".." || name.IndexOfAny(InvalidChildChars) >= 0
                    || (parent == root && name != BinName)) throw new IOException();

                var unicode = new UnicodeString {
                    Length = checked((ushort)(name.Length * 2)), MaximumLength = checked((ushort)(name.Length * 2 + 2))
                };
                IntPtr descriptor = Zero;
                SafeFileHandle file = null;
                bool held = false;
                try
                {
                    unicode.Buffer = Marshal.StringToHGlobalUni(name);
                    descriptor = Marshal.AllocHGlobal(Marshal.SizeOf<UnicodeString>());
                    Marshal.StructureToPtr(unicode, descriptor, false);
                    if (parent != null) parent.DangerousAddRef(ref held);
                    var attributes = new ObjectAttributes {
                        Length = Marshal.SizeOf<ObjectAttributes>(), RootDirectory = parent?.DangerousGetHandle() ?? Zero,
                        ObjectName = descriptor, Attributes = fixedName ? 0x40u : 0u
                    };
                    // SYNCHRONIZE | READ_ATTRIBUTES; synchronous, backup intent, open the reparse point itself.
                    int status = Call(() => NtOpenFile(out file, 0x100080 | access, ref attributes, out _, shared ? 7u : 1u, 0x204020));
                    if (status == 0 && !file.IsInvalid)
                    {
                        var opened = file;
                        file = null;
                        return opened;
                    }
                    if (allowMissing && (status == unchecked((int)0xc0000034) || status == unchecked((int)0xc000000f))) return null;
                    throw new IOException();
                }
                finally
                {
                    file?.Dispose(); // Also closes a handle returned by a call that outlived the timeout.
                    if (held) parent.DangerousRelease();
                    Marshal.FreeHGlobal(descriptor);
                    Marshal.FreeHGlobal(unicode.Buffer);
                }
            }

            private byte[] ReadInfo(SafeFileHandle handle, int infoClass, int length)
            {
                var buffer = new byte[length];
                IoStatus io = default;
                if (Call(() => NtQueryInformationFile(handle, out io, buffer, length, infoClass)) != 0
                    || io.Information.ToUInt64() != (ulong)length) throw new IOException();
                return buffer;
            }

            private bool RealDirectory(SafeFileHandle handle) =>
                (BitConverter.ToInt32(ReadInfo(handle, 4, 40), 32) & (DirectoryBit | ReparseBit)) == DirectoryBit;

            private long Identity(SafeFileHandle handle) => BitConverter.ToInt64(ReadInfo(handle, 6, 8), 0);

            private void ConfirmParent(Entry sid)
            {
                // With the metadata pinned against deletion, reopen both shared names from the root.
                using (var currentBin = Open(root, BinName, 1, shared: true))
                {
                    if (!RealDirectory(currentBin) || Identity(currentBin) != binId) throw new IOException();
                    using (var currentSid = Open(currentBin, sid.Name, 1, shared: true))
                        if (!RealDirectory(currentSid) || Identity(currentSid) != sid.Id) throw new IOException();
                }
            }

            private List<Entry> ReadChildren(SafeFileHandle directory)
            {
                var entries = new List<Entry>();
                var buffer = new byte[32768];
                byte restart = 1;
                while (true)
                {
                    if (Call(() => host.ElapsedSeconds) >= 240) throw new IOException();
                    // FILE_ID_BOTH_DIR_INFORMATION includes locked names and their NTFS file IDs.
                    IoStatus io = default;
                    int status = Call(() => NtQueryDirectoryFile(directory, Zero, Zero, Zero, out io, buffer, buffer.Length,
                        37, 0, Zero, restart));
                    if (status == unchecked((int)0x80000006)) return entries; // STATUS_NO_MORE_FILES
                    if (status != 0 || io.Information.ToUInt64() > (ulong)buffer.Length) throw new IOException();
                    int used = (int)io.Information.ToUInt64();
                    restart = 0;
                    for (int at = 0; ; )
                    {
                        CheckActive();
                        if (used - at < 104) throw new IOException();
                        int next = BitConverter.ToInt32(buffer, at), length = BitConverter.ToInt32(buffer, at + 60);
                        int recordSize = next == 0 ? used - at : next;
                        if (recordSize < 104 || recordSize > used - at || length <= 0 || (length & 1) != 0
                            || length > recordSize - 104) throw new IOException();
                        string name = DecodeEntryName(buffer, at + 104, length);
                        if (name != "." && name != "..")
                            entries.Add(new Entry { Name = name, Id = BitConverter.ToInt64(buffer, at + 96),
                                Attributes = BitConverter.ToInt32(buffer, at + 56) });
                        if (next == 0) break;
                        at += next;
                    }
                }
            }

            private Header ReadHeader(SafeFileHandle file)
            {
                byte[] basic = ReadInfo(file, 4, 40), standard = ReadInfo(file, 5, 24);
                long written = BitConverter.ToInt64(basic, 16), length = BitConverter.ToInt64(standard, 8);
                if ((BitConverter.ToInt32(basic, 32) & (DirectoryBit | ReparseBit)) != 0 || written >= cutoff
                    || length < 24 || length > 1048 || BitConverter.ToInt32(standard, 16) != 1) return null;
                var bytes = new byte[24];
                IoStatus io = default;
                if (Call(() => NtReadFile(file, Zero, Zero, Zero, out io, bytes, bytes.Length, Zero, Zero)) != 0
                    || io.Information.ToUInt64() != 24) return null;
                long version = BitConverter.ToInt64(bytes, 0), size = BitConverter.ToInt64(bytes, 8), deleted = BitConverter.ToInt64(bytes, 16);
                if ((version != 1 && version != 2) || size < 0 || deleted < 0 || deleted >= cutoff) return null;
                return new Header { Version = version, Size = size, Deleted = deleted, Written = written };
            }

            private List<Pair> FindPairs()
            {
                var pairs = new List<Pair>();
                foreach (var sid in ReadChildren(bin))
                {
                    CheckActive();
                    if ((sid.Attributes & (DirectoryBit | ReparseBit)) != DirectoryBit || sid.Name == null || !SidName.IsMatch(sid.Name)) continue;
                    SafeFileHandle folder;
                    try
                    {
                        if (new SecurityIdentifier(sid.Name).Value != sid.Name) continue;
                        folder = Open(bin, sid.Name, 1, shared: true);
                    }
                    catch when (!IsAbandoned) { continue; }
                    using (folder)
                    {
                        if (!RealDirectory(folder) || Identity(folder) != sid.Id) continue;
                        var entries = new Dictionary<string, Entry>(StringComparer.Ordinal);
                        foreach (var entry in ReadChildren(folder))
                        {
                            CheckActive();
                            if (entry.Name != null) entries[entry.Name] = entry;
                        }
                        foreach (var info in entries.Values)
                        {
                            if (Call(() => host.ElapsedSeconds) >= 240) throw new IOException();
                            if ((info.Attributes & (DirectoryBit | ReparseBit)) != 0 || info.Name.Length <= 2
                                || !info.Name.StartsWith("$I", StringComparison.Ordinal)
                                || !entries.TryGetValue("$R" + info.Name.Substring(2), out var data)) continue;
                            try
                            {
                                using (var file = Open(folder, info.Name, 1))
                                {
                                    if (Identity(file) != info.Id) continue;
                                    ConfirmParent(sid);
                                    var header = ReadHeader(file);
                                    if (header != null) pairs.Add(new Pair { Sid = sid, Info = info, Data = data, Header = header });
                                }
                            }
                            catch when (!IsAbandoned) { continue; }
                        }
                    }
                }
                return pairs;
            }

            private bool AtDeadline() => Call(() => host.ElapsedSeconds) >= 210 || Call(() => host.UtcNow) >= deadline;

            private long VolumeFree(SafeFileHandle handle)
            {
                var buffer = new byte[32];
                // FILE_FS_FULL_SIZE_INFORMATION: actual free units, sectors per unit, bytes per sector.
                IoStatus io = default;
                if (Call(() => NtQueryVolumeInformationFile(handle, out io, buffer, buffer.Length, 7)) != 0
                    || io.Information.ToUInt64() != 32) throw new IOException();
                return checked(BitConverter.ToInt64(buffer, 16) * BitConverter.ToUInt32(buffer, 24) * BitConverter.ToUInt32(buffer, 28));
            }

            private void Unlink(SafeFileHandle file)
            {
                var disposition = new byte[] { 1 };
                if (Call(() => NtSetInformationFile(file, out _, disposition, 1, 13)) == 0) return;
                if ((BitConverter.ToInt32(ReadInfo(file, 4, 40), 32) & 1) == 0) throw new IOException();
                // Delete this read-only name without changing attributes shared by its other links.
                var flags = BitConverter.GetBytes(0x13);
                if (Call(() => NtSetInformationFile(file, out _, flags, 4, 64)) != 0) throw new IOException();
            }

            private sealed class RemovalFrame
            {
                internal SafeFileHandle Handle;
                internal List<Entry> Children;
                internal int Next;
            }

            private RemovalFrame OpenForRemoval(SafeFileHandle parent, Entry entry)
            {
                if (AtDeadline()) throw new IOException();
                var handle = Open(parent, entry.Name, 0x10001);
                try
                {
                    if (Identity(handle) != entry.Id) throw new IOException();
                    return new RemovalFrame { Handle = handle, Children = RealDirectory(handle) ? ReadChildren(handle) : null };
                }
                catch { handle.Dispose(); throw; }
            }

            private void RemoveDataEntry(SafeFileHandle folder, Entry data)
            {
                // Keep every ancestor handle until its children are gone, without consuming the service thread's call stack.
                var stack = new Stack<RemovalFrame>();
                try
                {
                    stack.Push(OpenForRemoval(folder, data));
                    while (stack.Count != 0)
                    {
                        var frame = stack.Peek();
                        if (frame.Children != null && frame.Next < frame.Children.Count)
                        {
                            stack.Push(OpenForRemoval(frame.Handle, frame.Children[frame.Next++]));
                            continue;
                        }
                        Unlink(frame.Handle);
                        stack.Pop().Handle.Dispose();
                    }
                }
                finally { while (stack.Count != 0) stack.Pop().Handle.Dispose(); }
            }

            private bool RemovePair(Pair pair, ref long? freeAfter)
            {
                using (var folder = Open(bin, pair.Sid.Name, 1, shared: true))
                {
                    if (!RealDirectory(folder) || Identity(folder) != pair.Sid.Id) return false;
                    Call(host.BeforeMetadataReopen);
                    using (var info = Open(folder, pair.Info.Name, 0x10001))
                    {
                        if (Identity(info) != pair.Info.Id) return false;
                        ConfirmParent(pair.Sid);
                        if (!pair.Header.Matches(ReadHeader(info))) return false;
                        RemoveDataEntry(folder, pair.Data);
                        using (var remaining = Open(folder, pair.Data.Name, 0, allowMissing: true))
                            if (remaining != null) return false;
                        try { freeAfter = VolumeFree(bin); }
                        catch when (!IsAbandoned) { if (!freeAfter.HasValue) freeAfter = Call(() => host.TotalFreeSpace(letter)); }
                        Unlink(info);
                    }
                    using (var remaining = Open(folder, pair.Info.Name, 0, allowMissing: true)) return remaining == null;
                }
            }

            private JobResult RemovePairs(List<Pair> pairs, long before)
            {
                int removed = 0;
                long? freeAfter = null;
                foreach (var pair in pairs)
                {
                    try { if (AtDeadline()) break; } catch when (!IsAbandoned) { break; }
                    try { if (RemovePair(pair, ref freeAfter)) removed++; }
                    catch when (!IsAbandoned) { continue; }
                }
                if (removed == 0) return Finish(1, $"No Recycle Bin item on drive {drive} could be removed.");
                try { freeAfter = ReadDisk().FreeSpace.Value; }
                catch when (!IsAbandoned)
                {
                    try { freeAfter = VolumeFree(bin); }
                    catch when (!IsAbandoned) { /* Keep the last post-removal measurement. */ }
                }
                WriteLine($"Old Recycle Bin items removed from drive {drive}.");
                WriteLine(FormattableString.Invariant($"Items removed: {removed}"));
                WriteLine(FormattableString.Invariant($"Items skipped (in use, locked or out of time): {pairs.Count - removed}"));
                double mb = Math.Max(0L, freeAfter.Value - before) / 1048576d;
                return Finish(0, "Space reclaimed: " + mb.ToString("F1", CultureInfo.InvariantCulture) + " MB");
            }

            private JobResult Execute(Action<string> onPrestate)
            {
                try
                {
                    List<Pair> pairs;
                    long bytes = 0, before;
                    bool workstation;
                    string marker;
                    try
                    {
                        var started = Call(() => host.UtcNow);
                        cutoff = started.AddHours(-720).ToFileTimeUtc();
                        deadline = started.AddSeconds(210);
                        string systemDrive = Call(() => host.SystemDrive);
                        if (letter < 'D' || letter > 'H' || string.IsNullOrEmpty(systemDrive)
                            || string.Equals(systemDrive, drive, StringComparison.OrdinalIgnoreCase)) throw new IOException();
                        var disk = ReadDisk();
                        int product = Call(() => host.ReadProductType(CheckActive));
                        if (product < 1 || product > 3) throw new IOException();
                        workstation = product == 1;
                        root = Open(null, Call(() => host.RootPath(letter)), 0, shared: true);
                        if (!RealDirectory(root)) throw new IOException();
                        bin = Open(root, BinName, 1, shared: true);
                        if (!RealDirectory(bin)) throw new IOException();
                        binId = Identity(bin);
                        pairs = FindPairs();
                        foreach (var pair in pairs)
                        {
                            CheckActive();
                            if (pair.Header.Size > MaxBytes - bytes) throw new IOException();
                            bytes += pair.Header.Size;
                        }
                        before = disk.FreeSpace.Value;
                        marker = FormattableString.Invariant(
                            $"MP-PRESTATE-V1 {{\"drive\":\"{drive}\",\"free_bytes\":{before},\"size_bytes\":{disk.Size.Value},\"candidate_items\":{pairs.Count},\"candidate_bytes\":{bytes},\"workstation\":{(workstation ? "true" : "false")}}}");
                    }
                    catch when (!IsAbandoned) { return Finish(1, Unreadable); }

                    WriteLine(marker);
                    if (onPrestate != null) Call(() => onPrestate(marker));
                    if (!workstation) return Finish(1, "This computer is a server. Nothing was changed.");
                    if (bytes < (1L << 30))
                        return Finish(1, $"Recycle Bin items older than 30 days on drive {drive} total less than 1 GB. Nothing was changed.");
                    return RemovePairs(pairs, before);
                }
                finally
                {
                    bin?.Dispose();
                    root?.Dispose();
                }
            }
        }
    }
}

using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Text;
using System.Text.RegularExpressions;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Agent
{
    /// <summary>
    /// Reclaims only marked LAN-deploy artifacts. Local staging is a file in a shared protected
    /// root; remote staging is a private folder in admin$\Temp. Never recursively deletes.
    /// Directory handles deny rename/deletion throughout inspection; OPEN_REPARSE_POINT and
    /// handle-based deletion prevent a junction/symlink swap from redirecting cleanup.
    /// </summary>
    public static class LanDeployStaging
    {
        public const string MarkerName = ".milepost-lan-deploy";
        public const string LocalMarkerSuffix = ".owner";
        public const string PackageName = "milepost-agent-push.msi";
        public static readonly TimeSpan MinimumAge = TimeSpan.FromDays(1);
        public const int MaxInspected = 128, MaxReclaimed = 16;
        private const string MarkerVersion = "Milepost LAN deploy v1\n";
        private const uint DeleteAccess = 0x10000, ReadAttributes = 0x80, GenericRead = 0x80000000, GenericWrite = 0x40000000;
        private const uint OpenReparsePoint = 0x00200000, BackupSemantics = 0x02000000;

        private static bool IsOwnedName(string path, bool remoteFolder) => Regex.IsMatch(Path.GetFileName(path),
            remoteFolder ? @"\Amilepost-[a-f0-9]{32}\z" : @"\Alan-deploy-[a-f0-9]{32}\.msi\z");

        private static bool IsDirectChild(string root, string path) =>
            string.Equals(path, Path.GetFullPath(path), StringComparison.OrdinalIgnoreCase)
            && ProtectedRuntimeStaging.IsPathContained(root, path, false)
            && string.Equals(Path.GetDirectoryName(Path.GetFullPath(path)), Path.GetFullPath(root).TrimEnd('\\'),
                StringComparison.OrdinalIgnoreCase);

        private static string MarkerPath(string path, bool remoteFolder) =>
            remoteFolder ? Path.Combine(path, MarkerName) : path + LocalMarkerSuffix;

        /// <summary>Called only after this attempt created its protected folder or fresh local MSI.</summary>
        public static void MarkCreated(string root, string path, bool remoteFolder, DateTime nowUtc)
        {
            CreateMarker(root, path, remoteFolder, nowUtc, (file, bytes) =>
            {
                file.Write(bytes, 0, bytes.Length);
                file.Flush(true);
            });
        }

        // The writer seam lets the harness fail after a real partial write or flush. Keep ownership
        // of the native handle outside FileStream so even a failed Dispose can be cleaned up.
        private static void CreateMarker(string root, string path, bool remoteFolder, DateTime nowUtc,
            Action<FileStream, byte[]> write)
        {
            if (!IsDirectChild(root, path) || !IsOwnedName(path, remoteFolder))
                throw new InvalidOperationException("Invalid LAN staging path.");
            using (PinDirectories(remoteFolder ? path : root))
            using (var marker = CreateFileW(MarkerPath(path, remoteFolder), GenericWrite | DeleteAccess,
                0, IntPtr.Zero, 1, OpenReparsePoint, IntPtr.Zero)) // CREATE_NEW; never adopt an existing marker.
            {
                if (marker.IsInvalid) throw new Win32Exception(Marshal.GetLastWin32Error());
                try
                {
                    using (var streamHandle = new SafeFileHandle(marker.DangerousGetHandle(), ownsHandle: false))
                    using (var file = new FileStream(streamHandle, FileAccess.Write))
                    {
                        var bytes = Encoding.UTF8.GetBytes(MarkerVersion + Path.GetFileName(path) + "\n"
                            + nowUtc.ToUniversalTime().Ticks.ToString(CultureInfo.InvariantCulture));
                        write(file, bytes);
                    }
                }
                catch
                {
                    // Remove precisely the file just created, including a partial marker. A path
                    // reopen after closing it could delete a replacement belonging to someone else.
                    DeleteByHandle(marker);
                    throw;
                }
            }
        }

        /// <summary>Best effort, once before a new local download or a connected target attempt.</summary>
        public static int ReclaimOld(string root, bool remoteFolders, DateTime nowUtc, Action<string> log)
        {
            var reclaimed = 0;
            var timer = Stopwatch.StartNew();
            try
            {
                using (PinDirectories(root))
                {
                    var pattern = remoteFolders ? "milepost-*" : "lan-deploy-*.msi" + LocalMarkerSuffix;
                    foreach (var entry in Directory.EnumerateFileSystemEntries(root, pattern).Take(MaxInspected))
                    {
                        if (reclaimed >= MaxReclaimed || timer.Elapsed >= TimeSpan.FromSeconds(2)) break;
                        var path = remoteFolders ? entry : entry.Substring(0, entry.Length - LocalMarkerSuffix.Length);
                        if (TryReclaim(root, path, remoteFolders, nowUtc, log))
                        {
                            reclaimed++;
                            log?.Invoke("lan_deploy: reclaimed stale " + (remoteFolders ? "target folder " : "local installer ")
                                + Path.GetFileName(path));
                        }
                    }
                }
            }
            catch (Exception ex) { log?.Invoke("lan_deploy: staging reclaim deferred (" + ex.GetType().Name + ")"); }
            return reclaimed;
        }

        /// <summary>Testable filesystem boundary; the root is supplied by the existing staging-path builders.</summary>
        public static bool TryReclaim(string root, string path, bool remoteFolder, DateTime nowUtc, Action<string> log = null)
        {
            var deletionStarted = false;
            try
            {
                if (!IsDirectChild(root, path) || !IsOwnedName(path, remoteFolder)) return false;
                var cutoff = nowUtc.ToUniversalTime() - MinimumAge;
                using (PinDirectories(root))
                using (var directory = remoteFolder ? OpenChecked(path, true, true) : null)
                using (var marker = OpenChecked(MarkerPath(path, remoteFolder), false, true))
                {
                    var markerInfo = Info(marker);
                    if (!OldEnough(markerInfo, cutoff) || markerInfo.SizeHigh != 0 || markerInfo.SizeLow > 160) return false;
                    var bytes = new byte[markerInfo.SizeLow];
                    if (!ReadFile(marker, bytes, bytes.Length, out var read, IntPtr.Zero) || read != bytes.Length) return false;
                    var prefix = MarkerVersion + Path.GetFileName(path) + "\n";
                    var text = Encoding.UTF8.GetString(bytes);
                    if (!text.StartsWith(prefix, StringComparison.Ordinal)
                        || !long.TryParse(text.Substring(prefix.Length), NumberStyles.None, CultureInfo.InvariantCulture, out var ticks)
                        || ticks <= 621355968000000000L || ticks > cutoff.Ticks) return false;

                    if (remoteFolder)
                    {
                        if (!OldEnough(Info(directory), cutoff)) return false;
                        // Unknown files and ALL subdirectories retain the whole folder, even if marked.
                        var entries = Directory.EnumerateFileSystemEntries(path).Take(3).ToArray();
                        if (entries.Length > 2 || entries.Any(e => Path.GetFileName(e) != MarkerName
                            && Path.GetFileName(e) != PackageName)) return false;
                    }
                    var package = remoteFolder ? Path.Combine(path, PackageName) : path;
                    // Open directly: File.Exists hides access failures. Only FILE_NOT_FOUND is safe to treat as absent.
                    using (var payload = OpenChecked(package, false, true, allowMissing: true))
                    {
                        if (payload != null)
                        {
                            if (!OldEnough(Info(payload), cutoff)) return false;
                            deletionStarted = true;
                            DeleteByHandle(payload);
                        }
                    }
                    deletionStarted = true;
                    DeleteByHandle(marker);
                    // The marker must actually close before deleting its containing folder.
                    marker.Dispose();
                    if (directory != null) DeleteByHandle(directory);
                    return true;
                }
            }
            catch (Exception ex)
            {
                if (deletionStarted) log?.Invoke("lan_deploy: stale staging reclaim incomplete (" + ex.GetType().Name + ")");
                return false; // Locked, changed, inaccessible or unrecognised: retain what remains.
            }
        }

        private static bool OldEnough(FileInfoNative info, DateTime cutoff) =>
            FileTime(info.Created) <= cutoff && FileTime(info.Written) <= cutoff;

        private static DateTime FileTime(System.Runtime.InteropServices.ComTypes.FILETIME time) =>
            DateTime.FromFileTimeUtc(((long)time.dwHighDateTime << 32) | (uint)time.dwLowDateTime);

        /// <summary>Pin every component, including the drive/share root, without following reparse points.</summary>
        public static IDisposable PinDirectories(string path)
        {
            var pins = new DirectoryPins();
            try
            {
                var full = Path.GetFullPath(path);
                var root = Path.GetPathRoot(full);
                if (string.IsNullOrEmpty(root) || full.StartsWith(@"\\?\", StringComparison.Ordinal)
                    || full.StartsWith(@"\\.\", StringComparison.Ordinal)) throw new IOException("Invalid staging root.");
                var current = root;
                pins.Handles.Add(OpenChecked(current, true, false));
                foreach (var part in full.Substring(root.Length).Split(new[] { '\\', '/' }, StringSplitOptions.RemoveEmptyEntries))
                {
                    current = Path.Combine(current, part);
                    pins.Handles.Add(OpenChecked(current, true, false));
                }
                return pins;
            }
            catch { pins.Dispose(); throw; }
        }

        private sealed class DirectoryPins : IDisposable
        {
            public readonly List<SafeFileHandle> Handles = new List<SafeFileHandle>();
            public void Dispose() { for (var i = Handles.Count - 1; i >= 0; i--) Handles[i].Dispose(); }
        }

        private static SafeFileHandle OpenChecked(string path, bool directory, bool delete, bool allowMissing = false)
        {
            // No FILE_SHARE_WRITE or FILE_SHARE_DELETE: entries cannot be rewritten as
            // reparse points or swapped while inspected. Creating a child file still works.
            // FILE_LIST_DIRECTORY counts as read access for Windows sharing checks; an
            // attributes-only handle does NOT reliably prevent an ancestor rename.
            var handle = CreateFileW(path, (directory ? ReadAttributes | 1U : GenericRead) | (delete ? DeleteAccess : 0),
                1, IntPtr.Zero, 3, OpenReparsePoint | BackupSemantics, IntPtr.Zero);
            if (handle.IsInvalid)
            {
                var error = Marshal.GetLastWin32Error();
                handle.Dispose();
                if (allowMissing && error == 2) return null;
                throw new Win32Exception(error);
            }
            try
            {
                var info = Info(handle);
                if ((info.Attributes & (uint)FileAttributes.ReparsePoint) != 0
                    || ((info.Attributes & (uint)FileAttributes.Directory) != 0) != directory
                    || (!directory && info.Links != 1)) throw new IOException("Unsafe staging entry.");
                return handle;
            }
            catch { handle.Dispose(); throw; }
        }

        private static FileInfoNative Info(SafeFileHandle handle)
        {
            if (!GetFileInformationByHandle(handle, out var info)) throw new Win32Exception(Marshal.GetLastWin32Error());
            return info;
        }

        private static void DeleteByHandle(SafeFileHandle handle)
        {
            var disposition = 1; // FILE_DISPOSITION_INFO.DeleteFile is a Win32 BOOL.
            if (!SetFileInformationByHandle(handle, 4, ref disposition, sizeof(int)))
                throw new Win32Exception(Marshal.GetLastWin32Error());
        }

        [StructLayout(LayoutKind.Sequential)]
        private struct FileInfoNative
        {
            public uint Attributes;
            public System.Runtime.InteropServices.ComTypes.FILETIME Created, Accessed, Written;
            public uint Volume, SizeHigh, SizeLow, Links, IndexHigh, IndexLow;
        }
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true, ExactSpelling = true)]
        private static extern SafeFileHandle CreateFileW(string name, uint access, uint share, IntPtr security,
            uint disposition, uint flags, IntPtr template);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GetFileInformationByHandle(SafeFileHandle file, out FileInfoNative info);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool SetFileInformationByHandle(SafeFileHandle file, int kind, ref int info, int size);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool ReadFile(SafeFileHandle file, byte[] buffer, int count, out int read, IntPtr overlapped);
    }
}

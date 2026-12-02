using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.IO;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Cryptography;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Endpoint
{
    // Keep the directory entries stable and open the leaf itself, never its reparse target.
    internal sealed class ModuleImage : IDisposable
    {
        private readonly ModuleDirectories directories;
        private ModuleImage(ModuleDirectories directories) { this.directories = directories; }
        internal FileStream Stream { get; private set; }
        internal static SafeFileHandle OpenEntry(string path, bool directory, uint access, uint share, uint disposition = 3)
        {
            var handle = CreateFile(path, access, share, IntPtr.Zero, disposition,
                0x00200000u | (directory ? 0x02000000u : 0u), IntPtr.Zero);
            if (handle.IsInvalid)
            {
                int error = Marshal.GetLastWin32Error();
                handle.Dispose();
                if (error == 2) throw new FileNotFoundException("module_file_missing", path);
                if (error == 3) throw new DirectoryNotFoundException("module_directory_missing");
                throw new IOException("module_open_" + error, new Win32Exception(error));
            }
            return handle;
        }

        internal static Information Inspect(SafeFileHandle handle)
        {
            if (!GetFileInformationByHandle(handle, out var info)) throw new IOException("module_file_information");
            return info;
        }

        internal static SafeFileHandle HoldDirectory(string path, bool protectStore = false)
        {
            // LIST_DIRECTORY participates in delete sharing. READ_CONTROL lets the
            // store check the owner and DACL of this same directory object.
            var handle = OpenEntry(path, true, protectStore ? 0x00020081u : 0u, 3);
            try
            {
                if ((Inspect(handle).Attributes & (FileAttributes.ReparsePoint | FileAttributes.Directory)) != FileAttributes.Directory)
                    throw new IOException("runtime_reparse_path");
                return handle;
            }
            catch { handle.Dispose(); throw; }
        }

        internal static RawSecurityDescriptor ReadSecurity(SafeFileHandle handle)
        {
            const uint ownerAndDacl = 5;
            GetKernelObjectSecurity(handle, ownerAndDacl, null, 0, out var length);
            if (length < 20 || length > 65536) throw new IOException("module_security_descriptor");
            var bytes = new byte[length];
            if (!GetKernelObjectSecurity(handle, ownerAndDacl, bytes, length, out _))
                throw new IOException("module_security_descriptor", new Win32Exception(Marshal.GetLastWin32Error()));
            return new RawSecurityDescriptor(bytes, 0);
        }

        internal static ModuleImage OpenVerified(string path, long? size, string sha256, bool codex = false,
            ModuleDirectories checkedDirectories = null)
        {
            var image = new ModuleImage(checkedDirectories ?? new ModuleDirectories());
            try
            {
                path = Path.GetFullPath(path);
                if (checkedDirectories == null)
                {
                    var parents = new Stack<string>();
                    for (var parent = Directory.GetParent(path); parent != null; parent = parent.Parent) parents.Push(parent.FullName);
                    while (parents.Count != 0) image.directories.Handles.Add(HoldDirectory(parents.Pop()));
                }
                var handle = OpenEntry(path, false, 0x80000000, 1);
                try
                {
                    if ((Inspect(handle).Attributes & (FileAttributes.ReparsePoint | FileAttributes.Directory | FileAttributes.Device)) != 0)
                        throw new IOException("runtime_reparse_image");
                    image.Stream = new FileStream(handle, FileAccess.Read);
                }
                catch { handle.Dispose(); throw; }
                VerifyStream(image.Stream, size, sha256, codex);
                return image;
            }
            catch { image.Dispose(); throw; }
        }

        internal static void VerifyStream(FileStream stream, long? size, string sha256, bool codex = false)
        {
            if (size.HasValue && stream.Length != size.Value) throw new InvalidDataException("size_mismatch");
            stream.Position = 0;
            using (var sha = SHA256.Create())
            {
                var digest = BitConverter.ToString(sha.ComputeHash(stream)).Replace("-", "").ToLowerInvariant();
                if (digest != sha256)
                {
                    if (codex) throw new InvalidOperationException("runtime_digest_mismatch");
                    throw new InvalidDataException("hash_mismatch");
                }
            }
            stream.Position = 0;
        }

        internal static bool SameFile(SafeFileHandle a, SafeFileHandle b)
        {
            var left = Inspect(a); var right = Inspect(b);
            return left.Volume == right.Volume && left.IndexHigh == right.IndexHigh && left.IndexLow == right.IndexLow;
        }
        public void Dispose()
        {
            Stream?.Dispose();
            directories.Dispose();
        }
        [StructLayout(LayoutKind.Sequential)]
        internal struct Information
        {
            internal FileAttributes Attributes;
            internal System.Runtime.InteropServices.ComTypes.FILETIME Creation, Access, Write;
            internal uint Volume, SizeHigh, SizeLow, Links, IndexHigh, IndexLow;
        }
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern SafeFileHandle CreateFile(string path, uint access, uint share, IntPtr security, uint disposition, uint flags, IntPtr template);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GetFileInformationByHandle(SafeFileHandle file, out Information info);
        [DllImport("advapi32.dll", SetLastError = true)]
        private static extern bool GetKernelObjectSecurity(SafeFileHandle handle, uint information, [Out] byte[] descriptor, uint length, out uint needed);
    }
}

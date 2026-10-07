using Microsoft.Win32.SafeHandles;
using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.IO;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;

namespace EightWest.Endpoint
{
    // A lease, not a path check: each ancestor remains open without delete sharing
    // until the caller has finished execution, its final receipt and Stop.
    public sealed class TerminalStorage : IDisposable
    {
        private const string SystemSid = "S-1-5-18", AdministratorsSid = "S-1-5-32-544";
        private const string TrustedInstallerSid = "S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464";
        private readonly List<SafeFileHandle> handles = new List<SafeFileHandle>();
        private readonly SecurityIdentifier identity;
        private readonly string actionId, receipts;
        private bool disposed;
        public string RuntimeDirectory { get; }

        private TerminalStorage(string path, string id)
        {
            if (!TerminalGrant.IsId(id)) throw new InvalidOperationException("terminal_storage_invalid");
            using (var token = WindowsIdentity.GetCurrent()) identity = token.User;
            actionId = id;
            try
            {
                if (path == null || path.Length < 3 || !char.IsLetter(path[0]) || path[1] != ':'
                    || (path[2] != '\\' && path[2] != '/') || path.IndexOf(':', 2) >= 0)
                    throw new InvalidOperationException("terminal_storage_invalid");
                var full = Path.GetFullPath(path).TrimEnd(Path.DirectorySeparatorChar);
                var drive = Path.GetPathRoot(full);
                if (drive == null || drive.Length != 3 || drive[1] != ':' || !char.IsLetter(drive[0])
                    || full.Length <= drive.Length || full.Substring(drive.Length).Contains(":")
                    || new DriveInfo(drive).DriveType != DriveType.Fixed)
                    throw new InvalidOperationException("terminal_storage_invalid");
                var parts = full.Substring(drive.Length).Split(Path.DirectorySeparatorChar);
                var current = drive;
                Hold(current, false);
                // Startup already creates the app parents (AgentState/Log or the
                // companion profile). Never adopt or rewrite those existing ACLs.
                for (var index = 0; index < parts.Length - 1; index++)
                {
                    current = Path.Combine(current, parts[index]);
                    Hold(current, false);
                }
                CreatePrivate(full);
                receipts = Path.Combine(full, "Receipts"); CreatePrivate(receipts);
                var runtime = Path.Combine(full, "Runtime"); CreatePrivate(runtime);
                RuntimeDirectory = Path.Combine(runtime, id); CreatePrivate(RuntimeDirectory);
            }
            catch { Dispose(); throw; }
        }

        public static TerminalStorage Open(string path, string actionId) => new TerminalStorage(path, actionId);

        internal static bool IsTrustedPrincipal(string sid, string current)
            => sid == current || sid == SystemSid || sid == AdministratorsSid || sid == TrustedInstallerSid;

        internal static bool AcceptsPolicy(RawSecurityDescriptor security, string current, bool privateChild)
        {
            if (security?.Owner == null || security.DiscretionaryAcl == null
                || (security.ControlFlags & ControlFlags.DiscretionaryAclPresent) == 0) return false;
            var owner = security.Owner.Value;
            if (privateChild)
            {
                if (owner != current || (security.ControlFlags & ControlFlags.DiscretionaryAclProtected) == 0
                    || security.DiscretionaryAcl.Count != 1) return false;
            }
            else if (!IsTrustedPrincipal(owner, current)) return false;
            foreach (GenericAce entry in security.DiscretionaryAcl)
            {
                // Conditional, object and unknown ACE forms are not interpreted as
                // permission to trust a directory. Denies never cancel unsafe allows.
                var ace = entry as CommonAce;
                if (ace == null || ace.IsCallback
                    || (ace.AceQualifier != AceQualifier.AccessAllowed && ace.AceQualifier != AceQualifier.AccessDenied)) return false;
                if (privateChild)
                {
                    if (ace.AceQualifier != AceQualifier.AccessAllowed || ace.SecurityIdentifier.Value != current
                        || ace.AccessMask != (int)FileSystemRights.FullControl
                        || ace.AceFlags != (AceFlags.ContainerInherit | AceFlags.ObjectInherit)) return false;
                    continue;
                }
                if (ace.AceQualifier == AceQualifier.AccessDenied || (ace.AceFlags & AceFlags.InheritOnly) != 0) continue;
                var sid = ace.SecurityIdentifier.Value == "S-1-3-4" ? owner : ace.SecurityIdentifier.Value;
                if (IsTrustedPrincipal(sid, current)) continue;
                const uint unsafeRights = 0x10000000U | 0x40000000U // GENERIC_ALL / GENERIC_WRITE
                    | (uint)(FileSystemRights.Delete | FileSystemRights.DeleteSubdirectoriesAndFiles
                        | FileSystemRights.ChangePermissions | FileSystemRights.TakeOwnership
                        | FileSystemRights.WriteAttributes | FileSystemRights.WriteExtendedAttributes);
                if ((unchecked((uint)ace.AccessMask) & unsafeRights) != 0) return false;
            }
            return true;
        }

        private void Hold(string path, bool privateChild)
        {
            // FILE_LIST_DIRECTORY + READ_CONTROL + FILE_READ_ATTRIBUTES. A
            // metadata-only open does not fence an empty directory's rename.
            // Handles are never inherited.
            // Sharing write permits normal child creation; ACL checks independently
            // reject metadata mutation, which sharing flags do not fence.
            var handle = CreateFile(path, 0x00020081, 3, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero);
            if (handle.IsInvalid) { var error = Marshal.GetLastWin32Error(); handle.Dispose(); throw Failure(error); }
            try
            {
                if (!GetFileInformationByHandle(handle, out var info)) throw Failure(Marshal.GetLastWin32Error());
                if ((info.Attributes & 0x10) == 0 || (info.Attributes & 0x400) != 0)
                    throw new InvalidOperationException("terminal_storage_redirected");
                GetKernelObjectSecurity(handle, 5, null, 0, out var length); // OWNER + DACL
                if (length < 20 || length > 65536) throw new InvalidOperationException("terminal_storage_security_invalid");
                var descriptor = new byte[length];
                if (!GetKernelObjectSecurity(handle, 5, descriptor, length, out length)) throw Failure(Marshal.GetLastWin32Error());
                if (!AcceptsPolicy(new RawSecurityDescriptor(descriptor, 0), identity.Value, privateChild))
                    throw new InvalidOperationException("terminal_storage_untrusted");
                handles.Add(handle); handle = null;
            }
            finally { handle?.Dispose(); }
        }

        private void CreatePrivate(string path)
        {
            var security = new DirectorySecurity(); security.SetAccessRuleProtection(true, false);
            security.SetOwner(identity);
            security.AddAccessRule(new FileSystemAccessRule(identity, FileSystemRights.FullControl,
                InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit, PropagationFlags.None, AccessControlType.Allow));
            var bytes = security.GetSecurityDescriptorBinaryForm();
            var descriptor = Marshal.AllocHGlobal(bytes.Length);
            try
            {
                Marshal.Copy(bytes, 0, descriptor, bytes.Length);
                var attributes = new SecurityAttributes { Length = Marshal.SizeOf(typeof(SecurityAttributes)), Descriptor = descriptor };
                // One child only. Its private ACL exists at creation; an existing
                // object is opened and verified without any SetAccessControl call.
                if (!CreateDirectory(path, ref attributes))
                {
                    var error = Marshal.GetLastWin32Error();
                    if (error != 183) throw Failure(error);
                }
            }
            finally { Marshal.FreeHGlobal(descriptor); }
            Hold(path, true);
        }

        public void Claim(TerminalGrant grant)
        {
            if (disposed) throw new ObjectDisposedException(nameof(TerminalStorage));
            grant.Validate();
            if (grant.action_id != actionId) throw new InvalidOperationException("terminal_storage_action_changed");
            using (var stream = new FileStream(Path.Combine(receipts, actionId + ".receipt"), FileMode.CreateNew,
                FileAccess.Write, FileShare.None, 4096, FileOptions.WriteThrough))
            {
                var bytes = Encoding.UTF8.GetBytes(grant.fingerprint + "\n" + grant.expires_at + "\n");
                stream.Write(bytes, 0, bytes.Length); stream.Flush(true);
            }
        }

        public void Dispose()
        {
            if (disposed) return;
            disposed = true;
            for (var index = handles.Count - 1; index >= 0; index--) handles[index].Dispose();
            handles.Clear();
        }

        private static IOException Failure(int error) => new IOException("terminal_storage_unavailable", new Win32Exception(error));
        [StructLayout(LayoutKind.Sequential)] private struct SecurityAttributes { public int Length; public IntPtr Descriptor; [MarshalAs(UnmanagedType.Bool)] public bool Inherit; }
        [StructLayout(LayoutKind.Sequential)] private struct FileInformation
        {
            public uint Attributes;
            public System.Runtime.InteropServices.ComTypes.FILETIME Creation, Access, Write;
            public uint Volume, SizeHigh, SizeLow, Links, IndexHigh, IndexLow;
        }
        [DllImport("kernel32.dll", EntryPoint = "CreateFileW", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern SafeFileHandle CreateFile(string path, uint access, uint sharing, IntPtr security, uint disposition, uint flags, IntPtr template);
        [DllImport("kernel32.dll", EntryPoint = "CreateDirectoryW", CharSet = CharSet.Unicode, SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)] private static extern bool CreateDirectory(string path, ref SecurityAttributes security);
        [DllImport("kernel32.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)] private static extern bool GetFileInformationByHandle(SafeFileHandle file, out FileInformation info);
        [DllImport("advapi32.dll", SetLastError = true)]
        [return: MarshalAs(UnmanagedType.Bool)] private static extern bool GetKernelObjectSecurity(SafeFileHandle handle, uint information, [Out] byte[] descriptor, uint size, out uint needed);
    }
}

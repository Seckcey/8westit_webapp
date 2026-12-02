using System;
using System.Globalization;
using System.IO;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Principal;

namespace EightWest.Agent
{
    // An installer exit is a separate fact from the Agent or loaded Companion version.
    internal static class CompanionUpdateResult
    {
        internal enum Status { Unknown, Completed, RestartRequired, Failed }
        internal sealed class Receipt
        {
            internal readonly Status State;
            internal readonly int? Code;
            internal Receipt(Status state, int? code) { State = state; Code = code; }
        }
        private static readonly SecurityIdentifier SystemSid = new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null);
        private static readonly SecurityIdentifier AdminSid = new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null);
        private static string Root => Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "8WestIT", "Agent", "UpdateResults");

        internal static string Name(string target, string attemptedAt)
        {
            Version version; DateTime attempted;
            if (!Version.TryParse(target, out version) || !DateTime.TryParseExact(attemptedAt, "o", CultureInfo.InvariantCulture,
                DateTimeStyles.RoundtripKind, out attempted) || attempted.Kind != DateTimeKind.Utc) return null;
            return "msi-" + version + "-" + attempted.Ticks.ToString(CultureInfo.InvariantCulture) + ".exit";
        }
        internal static Receipt Parse(string text)
        {
            int code;
            var value = (text ?? "").Trim();
            if (value.Length == 0 || value.Length > 12) return new Receipt(Status.Unknown, null);
            for (var i = 0; i < value.Length; i++)
                if ((value[i] < '0' || value[i] > '9') && !(i == 0 && value[i] == '-')) return new Receipt(Status.Unknown, null);
            if (!Int32.TryParse(value, NumberStyles.AllowLeadingSign, CultureInfo.InvariantCulture, out code)) return new Receipt(Status.Unknown, null);
            return new Receipt(code == 0 ? Status.Completed : code == 3010 ? Status.RestartRequired : Status.Failed, code);
        }
        internal static bool Write(string target, string attemptedAt, int code)
        {
            try
            {
                var name = Name(target, attemptedAt);
                if (name == null) return false;
                var common = Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData);
                if (string.IsNullOrEmpty(common) || HasReparseAncestor(common)) return false;
                foreach (var directory in new[] { Path.Combine(common, "8WestIT"), Path.Combine(common, "8WestIT", "Agent"), Root })
                    if (!CreateOrVerify(directory)) return false;
                return WriteOnce(Path.Combine(Root, name), code, TrustedFile);
            }
            catch { return false; }
        }

        internal static bool WriteOnce(string path, int code, Func<string, bool> trustedFile)
        {
            string pending = null;
            try
            {
                if (File.Exists(path)) return false;
                pending = path + "." + Guid.NewGuid().ToString("N") + ".pending";
                using (var stream = new FileStream(pending, FileMode.CreateNew, FileAccess.Write, FileShare.None))
                {
                    var bytes = System.Text.Encoding.ASCII.GetBytes(code.ToString(CultureInfo.InvariantCulture) + "\r\n");
                    stream.Write(bytes, 0, bytes.Length);
                    stream.Flush(true);
                }
                if (!trustedFile(pending)) return false;
                File.Move(pending, path);
                return true;
            }
            catch { return false; }
            finally { if (pending != null) try { File.Delete(pending); } catch { } }
        }
        internal static Receipt ReadLatest(string target, string attemptedAt)
        {
            try
            {
                var name = Name(target, attemptedAt);
                if (name == null || !TrustedPath()) return new Receipt(Status.Unknown, null);
                var path = Path.Combine(Root, name);
                if (!TrustedFile(path)) return new Receipt(Status.Unknown, null);
                using (var stream = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.Read))
                {
                    if (stream.Length == 0 || stream.Length > 32) return new Receipt(Status.Unknown, null);
                    using (var reader = new StreamReader(stream)) return Parse(reader.ReadToEnd());
                }
            }
            catch { return new Receipt(Status.Unknown, null); }
        }
        private static bool TrustedPath()
        {
            var common = Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData);
            if (String.IsNullOrEmpty(common) || HasReparseAncestor(Root)) return false;
            foreach (var directory in new[] { Path.Combine(common, "8WestIT"), Path.Combine(common, "8WestIT", "Agent"), Root })
                if (!TrustedDirectory(directory)) return false;
            return true;
        }
        private static bool CreateOrVerify(string path)
        {
            IntPtr descriptor;
            if (!ConvertStringSecurityDescriptorToSecurityDescriptor("O:SYG:SYD:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)", 1, out descriptor, IntPtr.Zero)) return false;
            try
            {
                var attributes = new SecurityAttributes { Length = Marshal.SizeOf(typeof(SecurityAttributes)), Descriptor = descriptor };
                if (!CreateDirectory(path, ref attributes) && Marshal.GetLastWin32Error() != 183) return false;
                return !HasReparseAncestor(path) && TrustedDirectory(path);
            }
            finally { LocalFree(descriptor); }
        }
        private static bool HasReparseAncestor(string path)
        {
            for (var current = path; !String.IsNullOrEmpty(current); current = Path.GetDirectoryName(current))
                if ((File.GetAttributes(current) & FileAttributes.ReparsePoint) != 0) return true;
            return false;
        }
        private static bool TrustedDirectory(string path) => Directory.Exists(path) && Trusted(Directory.GetAccessControl(path));
        private static bool TrustedFile(string path) => File.Exists(path) && !HasReparseAncestor(path) && Trusted(File.GetAccessControl(path));
        internal static bool Trusted(FileSystemSecurity security)
        {
            var owner = security.GetOwner(typeof(SecurityIdentifier));
            if (!owner.Equals(SystemSid) && !owner.Equals(AdminSid)) return false;
            // Readers may be inherited on existing Agent directories; only SYSTEM/admin
            // may change any part of a receipt or the directory containing it.
            const FileSystemRights write = FileSystemRights.WriteData | FileSystemRights.AppendData | FileSystemRights.WriteExtendedAttributes
                | FileSystemRights.WriteAttributes | FileSystemRights.Delete | FileSystemRights.DeleteSubdirectoriesAndFiles
                | FileSystemRights.ChangePermissions | FileSystemRights.TakeOwnership;
            foreach (FileSystemAccessRule rule in security.GetAccessRules(true, true, typeof(SecurityIdentifier)))
                if (rule.AccessControlType == AccessControlType.Allow &&
                    ((unchecked((uint)rule.FileSystemRights) & (unchecked((uint)write) | 0x50000000u)) != 0) &&
                    !rule.IdentityReference.Equals(SystemSid) && !rule.IdentityReference.Equals(AdminSid)) return false;
            return true;
        }
        [StructLayout(LayoutKind.Sequential)] private struct SecurityAttributes
        { internal int Length; internal IntPtr Descriptor; internal int Inherit; }
        [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)] private static extern bool ConvertStringSecurityDescriptorToSecurityDescriptor(string text, uint revision, out IntPtr descriptor, IntPtr size);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)] private static extern bool CreateDirectory(string path, ref SecurityAttributes attributes);
        [DllImport("kernel32.dll")] private static extern IntPtr LocalFree(IntPtr memory);
    }
}

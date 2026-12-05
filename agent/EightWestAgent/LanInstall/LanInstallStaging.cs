using System;
using System.ComponentModel;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Text.RegularExpressions;

namespace EightWest.Agent
{
    internal sealed class LanInstallShare : IShareIo
    {
        public ShareSession Open(string address, char[] user, char[] pass)
        {
            if (string.IsNullOrEmpty(address) || address.IndexOfAny(new[] { '\\', '/' }) >= 0)
                throw new ShareException(LanReason.SmbUnreachable, "smb win32 53", 53);

            string share = @"\\" + address + @"\admin$";
            bool explicitAccount = user != null;
            bool localForm = explicitAccount && LanInstallStaging.IsLocalAccountForm(new string(user), address);
            int rc = LanDeployer.WNetConnect(share, explicitAccount ? new string(user) : null, pass != null ? new string(pass) : null);
            if (rc != 0)
            {
                bool rejected = explicitAccount && LanInstallStaging.IsCredentialRejected(rc);
                string reason = LanInstallStaging.ReasonForSmbError(rc, localForm);
                string detail = "smb win32 " + unchecked((uint)rc).ToString(CultureInfo.InvariantCulture);
                throw new ShareException(reason, detail, rc, rejected);
            }
            return new ConnectedShareSession(address, share);
        }

        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct SHARE_INFO_2
        {
            public string NetName;
            public uint Type;
            public string Remark;
            public uint Permissions;
            public uint MaxUses;
            public uint CurrentUses;
            public string Path;
            public string Password;
        }

        [DllImport("netapi32.dll", CharSet = CharSet.Unicode, ExactSpelling = true)]
        private static extern int NetShareGetInfo(string servername, string netname, int level, out IntPtr bufptr);

        [DllImport("netapi32.dll", ExactSpelling = true)]
        private static extern int NetApiBufferFree(IntPtr buffer);

        private sealed class ConnectedShareSession : ShareSession
        {
            private readonly string _address;
            private readonly string _share;
            private bool _connected = true;

            internal ConnectedShareSession(string address, string share)
            {
                _address = address;
                _share = share;
            }

            internal override string AdminShareLocalPath()
            {
                IntPtr buffer = IntPtr.Zero;
                int status = NetShareGetInfo(@"\\" + _address, "ADMIN$", 2, out buffer);
                if (status != 0)
                {
                    if (buffer != IntPtr.Zero) NetApiBufferFree(buffer);
                    throw new ShareException(LanReason.CopyFailed,
                        "share path win32 " + unchecked((uint)status).ToString(CultureInfo.InvariantCulture), status);
                }

                string localPath;
                try
                {
                    var info = (SHARE_INFO_2)Marshal.PtrToStructure(buffer, typeof(SHARE_INFO_2));
                    localPath = info.Path;
                }
                finally
                {
                    if (buffer != IntPtr.Zero) NetApiBufferFree(buffer);
                }

                try
                {
                    LanInstallStaging.SystemMsiexecPath(localPath);
                    return localPath.TrimEnd('\\');
                }
                catch (ArgumentException)
                {
                    throw new ShareException(LanReason.CopyFailed, "share path win32 161", 161);
                }
            }

            internal override StagedInstaller Stage(string sourcePath, string sha256, long bytes, Func<bool> giveUp)
            {
                if (giveUp != null && giveUp()) throw new StageCanceledException("none");

                string root = _share + @"\Temp";
                string folder = "milepost-" + Guid.NewGuid().ToString("N");
                string dir = root + @"\" + folder;
                string msi = dir + @"\" + LanDeployStaging.PackageName;
                string relative = @"Temp\" + folder + @"\" + LanDeployStaging.PackageName;

                LanDeployStaging.ReclaimOld(root, true, DateTime.UtcNow, Log.Info);
                if (giveUp != null && giveUp()) throw new StageCanceledException("none");

                var staged = new StagedInstaller
                {
                    UncDirectory = dir,
                    UncMsi = msi,
                    RelativePath = relative
                };

                try
                {
                    LanDeployer.RequireNewTargetDirectory(LanDeployer.CreateTargetDirectory(dir));
                    staged.DirectoryCreated = true;

                    var attributes = File.GetAttributes(dir);
                    var security = Directory.GetAccessControl(dir, AccessControlSections.Owner | AccessControlSections.Access);
                    if (!LanDeployer.IsTargetStagingPolicy(attributes, security))
                        throw new ShareException(LanReason.CopyFailed, "stage policy", 0);

                    LanDeployStaging.MarkCreated(root, dir, true, DateTime.UtcNow);
                    staged.MarkerCreated = true;

                    using (var source = new FileStream(sourcePath, FileMode.Open, FileAccess.Read, FileShare.Read))
                    using (var destination = new FileStream(msi, FileMode.CreateNew, FileAccess.Write, FileShare.None))
                    {
                        staged.MsiCreated = true;
                        var buffer = new byte[65536];
                        long total = 0;
                        int read;
                        while ((read = source.Read(buffer, 0, buffer.Length)) > 0)
                        {
                            if (giveUp != null && giveUp()) throw new OperationCanceledException();
                            total += read;
                            if (total > bytes) throw new ShareException(LanReason.CopyFailed, "staged hash mismatch", 0);
                            destination.Write(buffer, 0, read);
                        }
                        destination.Flush(true);
                    }

                    using (var verified = new FileStream(msi, FileMode.Open, FileAccess.Read, FileShare.Read))
                    {
                        if (verified.Length != bytes || !string.Equals(LanDeployer.Sha256Of(verified), sha256, StringComparison.Ordinal))
                            throw new ShareException(LanReason.CopyFailed, "staged hash mismatch", 0);
                    }

                    return staged;
                }
                catch (OperationCanceledException)
                {
                    string cancelCleanup = "none";
                    if (staged.DirectoryCreated)
                    {
                        bool cleaned = LanDeployer.TryCleanupTargetStaging(dir, msi, staged.MsiCreated, staged.MarkerCreated);
                        cancelCleanup = cleaned ? "done" : "left";
                    }
                    throw new StageCanceledException(cancelCleanup);
                }
                catch (ShareException ex)
                {
                    if (staged.DirectoryCreated && ex.CleanupResult == null)
                    {
                        bool cleaned = LanDeployer.TryCleanupTargetStaging(dir, msi, staged.MsiCreated, staged.MarkerCreated);
                        ex.CleanupResult = cleaned ? "done" : "left";
                    }
                    throw;
                }
                catch (Exception ex)
                {
                    int win32 = 0;
                    if (ex is Win32Exception native && native.NativeErrorCode > 0)
                        win32 = native.NativeErrorCode;
                    else if (ex is UnauthorizedAccessException)
                        win32 = 5;
                    else if ((unchecked((uint)ex.HResult) & 0xFFFF0000u) == 0x80070000u && (ex.HResult & 0xFFFF) != 0)
                        win32 = ex.HResult & 0xFFFF;

                    string cleanup = "none";
                    if (staged.DirectoryCreated)
                    {
                        bool cleaned = LanDeployer.TryCleanupTargetStaging(dir, msi, staged.MsiCreated, staged.MarkerCreated);
                        cleanup = cleaned ? "done" : "left";
                    }
                    string detail = win32 > 0
                        ? "stage win32 " + unchecked((uint)win32).ToString(CultureInfo.InvariantCulture)
                        : "stage policy";
                    throw new ShareException(LanReason.CopyFailed, detail, win32)
                    {
                        CleanupResult = cleanup
                    };
                }
            }

            internal override bool Cleanup(StagedInstaller staged) =>
                staged != null && (!staged.DirectoryCreated ||
                    LanDeployer.TryCleanupTargetStaging(staged.UncDirectory, staged.UncMsi, staged.MsiCreated, staged.MarkerCreated));

            public override void Dispose()
            {
                if (!_connected) return;
                _connected = false;
                try { LanDeployer.WNetCancelConnection2(_share, 0, true); }
                catch { }
                try { LanDeployer.WNetCancelConnection2(@"\\" + _address + @"\IPC$", 0, true); }
                catch { }
            }
        }
    }

    internal static class LanInstallStaging
    {
        private static readonly Regex RelativeMsi = new Regex(@"\ATemp\\milepost-[a-f0-9]{32}\\" + Regex.Escape(LanDeployStaging.PackageName) + @"\z");

        private static string AdminDirectory(string path)
        {
            string root = path?.TrimEnd('\\');
            if (root == null || !Regex.IsMatch(root, @"\A[A-Za-z]:\\") || root.Length < 4 ||
                root.Substring(3).Split('\\').Any(part => part.Length == 0 || part.EndsWith(".", StringComparison.Ordinal) ||
                    part.EndsWith(" ", StringComparison.Ordinal) || part.IndexOfAny(Path.GetInvalidFileNameChars()) >= 0))
                throw new ArgumentException("Invalid administrative share path.");
            return root;
        }

        internal static string LocalMsiPath(string adminSharePath, string relativePath)
        {
            if (relativePath == null || !RelativeMsi.IsMatch(relativePath)) throw new ArgumentException("Invalid relative installer path.");
            return AdminDirectory(adminSharePath) + @"\" + relativePath;
        }

        internal static string SystemMsiexecPath(string adminSharePath) => AdminDirectory(adminSharePath) + @"\System32\msiexec.exe";

        internal static bool IsLocalAccountForm(string user, string address)
        {
            if (string.IsNullOrEmpty(user)) return false;
            int slash = user.IndexOf('\\');
            if (slash < 0) return user.IndexOf('@') < 0;
            if (slash == 0 || slash == user.Length - 1 || user.IndexOf('\\', slash + 1) >= 0) return false;
            string prefix = user.Substring(0, slash);
            return prefix == "." || string.Equals(prefix, address, StringComparison.OrdinalIgnoreCase);
        }

        internal static string ReasonForSmbError(int win32, bool localAccountForm)
        {
            if (win32 == 5 || win32 == 1327) return localAccountForm ? LanReason.AuthLocalAccountFiltered : LanReason.AuthFailed;
            return IsCredentialRejected(win32) ? LanReason.AuthFailed : LanReason.SmbUnreachable;
        }

        internal static bool IsCredentialRejected(int win32) =>
            win32 == 86 || win32 == 1326 || win32 == 1331 || win32 == 1907 || win32 == 1909 || win32 == 2202;

        internal static int CleanStaleLocal(string tempRoot, DateTime nowUtc) =>
            LanDeployStaging.ReclaimOld(tempRoot, true, nowUtc, Log.Info);
    }
}

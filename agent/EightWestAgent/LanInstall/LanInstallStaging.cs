using System;
using System.IO;
using System.Linq;
using System.Text.RegularExpressions;

namespace EightWest.Agent
{
    internal sealed class LanInstallShare : IShareIo
    {
        public ShareSession Open(string address, char[] user, char[] pass) => throw new NotImplementedException();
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

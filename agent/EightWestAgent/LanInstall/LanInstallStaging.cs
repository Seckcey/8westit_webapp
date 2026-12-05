using System;

namespace EightWest.Agent
{
    internal sealed class LanInstallShare : IShareIo
    {
        public ShareSession Open(string address, char[] user, char[] pass) => throw new NotImplementedException();
    }

    internal static class LanInstallStaging
    {
        internal static string LocalMsiPath(string adminSharePath, string relativePath) => throw new NotImplementedException();
        internal static string SystemMsiexecPath(string adminSharePath) => throw new NotImplementedException();
        internal static bool IsLocalAccountForm(string user, string address) => throw new NotImplementedException();
        internal static string ReasonForSmbError(int win32, bool localAccountForm) => throw new NotImplementedException();
        internal static bool IsCredentialRejected(int win32) => throw new NotImplementedException();
        internal static int CleanStaleLocal(string tempRoot, DateTime nowUtc) => throw new NotImplementedException();
    }
}

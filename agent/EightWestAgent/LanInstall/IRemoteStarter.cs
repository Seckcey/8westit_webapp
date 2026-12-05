using System;
using System.Collections.Generic;
using System.Net;
using System.Threading;

namespace EightWest.Agent
{
    internal static class LanReason
    {
        internal const string SmbUnreachable = "smb_unreachable";
        internal const string MacChanged = "mac_changed";
        internal const string OutsideSubnet = "outside_subnet";
        internal const string AuthFailed = "auth_failed";
        internal const string AuthLocalAccountFiltered = "auth_local_account_filtered";
        internal const string TaskServiceBlocked = "task_service_blocked";
        internal const string TaskCreateFailed = "task_create_failed";
        internal const string CopyFailed = "copy_failed";
        internal const string MsiExit = "msi_exit";
        internal const string MsiBusy = "msi_busy";
        internal const string Timeout = "timeout";
        internal const string Budget = "budget";
        internal const string PackageUntrusted = "package_untrusted";
        internal const string PackageRevocationOffline = "package_revocation_offline";
        internal const string PackageChanged = "package_changed";
    }

    internal static class LanState
    {
        internal const string Queued = "queued";
        internal const string Checking = "checking";
        internal const string Copying = "copying";
        internal const string Starting = "starting";
        internal const string Installing = "installing";
        internal const string Installed = "installed";
        internal const string Failed = "failed";
        internal const string Skipped = "skipped";
    }

    internal sealed class TargetResult
    {
        internal string Ip, State, Reason;
        internal int? MsiExit;
        internal string Cleanup = "none", Detail = "";
    }

    internal enum StartState { Pending, Running, Finished, Missing }
    internal enum StartStage { Connect, Register, Run, Query }

    internal sealed class RemoteStartException : Exception
    {
        internal readonly string Reason, Detail;
        internal readonly int HResultCode;
        internal readonly bool TaskRemoved;

        internal RemoteStartException(string reason, string detail, int hr, bool taskRemoved = true)
            : base("Scheduled task operation failed.")
        {
            Reason = reason;
            Detail = detail;
            HResultCode = HResult = hr;
            TaskRemoved = taskRemoved;
        }
    }

    internal sealed class StageCanceledException : OperationCanceledException
    {
        internal readonly string CleanupResult;

        internal StageCanceledException(string cleanupResult) : base("Staging cancelled.")
        {
            CleanupResult = cleanupResult ?? "none";
        }
    }

    internal sealed class ShareException : Exception
    {
        internal readonly string Reason, Detail;
        internal readonly int Win32;
        internal readonly bool CredentialRejected;
        internal string CleanupResult;

        internal ShareException(string reason, string detail, int win32, bool credentialRejected = false)
            : base("Share operation failed.")
        {
            Reason = reason;
            Detail = detail;
            Win32 = win32;
            CredentialRejected = credentialRejected;
        }
    }

    internal interface IRemoteStarter
    {
        RemoteSession Connect(string address, char[] user, char[] pass);
    }

    internal abstract class RemoteSession : IDisposable
    {
        internal abstract string StartInstall(string msiexecPath, string arguments, DateTime endUtc);
        internal abstract StartState Poll(string taskId, out int taskResult);
        internal abstract bool Remove(string taskId, bool stopFirst);
        public abstract void Dispose();
    }

    internal interface IShareIo
    {
        ShareSession Open(string address, char[] user, char[] pass);
    }

    internal abstract class ShareSession : IDisposable
    {
        internal abstract string AdminShareLocalPath();
        internal abstract StagedInstaller Stage(string sourcePath, string sha256, long bytes, Func<bool> giveUp);
        internal abstract bool Cleanup(StagedInstaller staged);
        public abstract void Dispose();
    }

    internal sealed class StagedInstaller
    {
        internal string UncDirectory, UncMsi, RelativePath;
        internal bool DirectoryCreated, MarkerCreated, MsiCreated;
    }

    internal interface IProgressSink
    {
        void Report(int jobId, TargetResult r);
    }

    internal sealed class LanInstallDeps
    {
        internal IRemoteStarter Starter;
        internal IShareIo Share;
        internal IProgressSink Sink;
        internal Action<Action> StartFinalPost = post => BackgroundWork.Start("LanInstallFinalise", post);
        internal Func<DateTime> UtcNow;
        // True when the interval elapsed, false when the stop token was signalled.
        internal Func<TimeSpan, CancellationToken, bool> Wait;
        internal Func<IEnumerable<string>> SenderAddresses;
        internal Func<string, byte[]> Arp;
        internal Func<string, IPAddress[]> Resolve;
        internal Func<string, bool> Smb445Open;
        internal string PortalUrl;
    }
}

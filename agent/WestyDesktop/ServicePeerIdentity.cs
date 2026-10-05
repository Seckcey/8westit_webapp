using System;
using System.Runtime.InteropServices;
using Microsoft.Win32.SafeHandles;
using EightWest.DesktopSecurity;

namespace EightWest.Desktop
{
    // SCM is the authority for the fixed service's PID/configuration. No process
    // handle, elevation, impersonation, extra pipe operation or ACL change is needed.
    internal sealed class ServicePeerIdentity : IDisposable
    {
        private readonly SafeServiceHandle service;
        private readonly uint processId, sessionId;

        [StructLayout(LayoutKind.Sequential)]
        internal struct Status
        {
            internal uint Type, State, Controls, Win32Exit, ServiceExit, Checkpoint, WaitHint, ProcessId, Flags;
        }
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct Config
        {
            internal uint Type, Start, Error;
            internal IntPtr Command, Group;
            internal uint Tag;
            internal IntPtr Dependencies, Account, Display;
        }
        private sealed class SafeServiceHandle : SafeHandleZeroOrMinusOneIsInvalid
        {
            public SafeServiceHandle() : base(true) { }
            protected override bool ReleaseHandle() => CloseServiceHandle(handle);
        }
        [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern SafeServiceHandle OpenSCManager(string machine, string database, uint access);
        [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern SafeServiceHandle OpenService(SafeServiceHandle manager, string name, uint access);
        [DllImport("advapi32.dll", SetLastError = true)]
        private static extern bool CloseServiceHandle(IntPtr handle);
        [DllImport("advapi32.dll", SetLastError = true)]
        private static extern bool QueryServiceStatusEx(SafeServiceHandle service, int level, out Status status, int size, out int needed);
        [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool QueryServiceConfig(SafeServiceHandle service, IntPtr config, int size, out int needed);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GetNamedPipeServerProcessId(SafePipeHandle pipe, out uint pid);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GetNamedPipeServerSessionId(SafePipeHandle pipe, out uint session);

        private ServicePeerIdentity(SafeServiceHandle service, uint pid, uint session)
        { this.service = service; processId = pid; sessionId = session; }

        // This is also exercised by an unsigned SCM fixture in hosted Windows CI.
        // It verifies identity only; BrokerIdentity additionally requires signed files.
        internal static ServicePeerIdentity Open(SafePipeHandle pipe)
        {
            // Pin the kernel identity while connected. The broker normally closes
            // its end after writing one reply; that must not invalidate a reply
            // already read from this same client handle. The client never reconnects it.
            if (!GetNamedPipeServerProcessId(pipe, out var pid)
                || !GetNamedPipeServerSessionId(pipe, out var session))
                throw new InvalidOperationException("broker_unverified");
            using (var manager = OpenSCManager(null, null, 0x0001)) // SC_MANAGER_CONNECT, local only
            {
                if (manager.IsInvalid) throw new InvalidOperationException("peer_service");
                var service = OpenService(manager, "EightWestAgent", 0x0001 | 0x0004); // QUERY_CONFIG | QUERY_STATUS
                if (service.IsInvalid) { service.Dispose(); throw new InvalidOperationException("peer_service"); }
                var identity = new ServicePeerIdentity(service, pid, session);
                try { identity.Recheck(); return identity; }
                catch { identity.Dispose(); throw; }
            }
        }

        internal void Recheck()
        {
            var before = ReadStatus();
            if (QueryServiceConfig(service, IntPtr.Zero, 0, out var needed)
                || Marshal.GetLastWin32Error() != 122 || needed < Marshal.SizeOf(typeof(Config)) || needed > 8192)
                throw new InvalidOperationException("peer_service");
            var buffer = Marshal.AllocHGlobal(needed);
            try
            {
                if (!QueryServiceConfig(service, buffer, needed, out _)) throw new InvalidOperationException("peer_service");
                var config = (Config)Marshal.PtrToStructure(buffer, typeof(Config));
                var command = Marshal.PtrToStringUni(config.Command);
                var account = Marshal.PtrToStringUni(config.Account);
                RequireExpected(processId, sessionId, before, config.Type, command, account);
                // Reject a stopped/restarted service or PID change during the config query.
                RequireExpected(processId, sessionId, ReadStatus(), config.Type, command, account);
            }
            finally { Marshal.FreeHGlobal(buffer); }
        }

        private Status ReadStatus()
        {
            if (!QueryServiceStatusEx(service, 0, out var status, Marshal.SizeOf(typeof(Status)), out _))
                throw new InvalidOperationException("peer_service");
            return status;
        }

        internal static void RequireExpected(uint pid, uint session, Status status, uint configType, string command, string account)
        {
            if (session != 0) throw new InvalidOperationException("peer_session");
            // RUNNING + WIN32_OWN_PROCESS only. No shared/interactive service, aliases,
            // environment expansion, arguments, or arbitrary caller-selected service.
            if (pid == 0 || status.ProcessId != pid || status.State != 4 || status.Type != 0x10 || configType != 0x10
                || !string.Equals(account, "LocalSystem", StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException("peer_service");
            if (!string.Equals(command, "\"" + DesktopCompanionTrust.AgentPath + "\"", StringComparison.OrdinalIgnoreCase))
                throw new InvalidOperationException("peer_path");
        }

        public void Dispose() { service.Dispose(); }
    }

    internal static class BrokerIdentity
    {
        internal static ServicePeerIdentity RequireAgent(System.IO.Pipes.NamedPipeClientStream pipe)
        {
            var identity = ServicePeerIdentity.Open(pipe.SafePipeHandle);
            try
            {
                DesktopCompanionTrust.RequirePath(typeof(BrokerIdentity).Assembly.Location, DesktopCompanionTrust.CompanionPath);
                DesktopCompanionTrust.RequireSignedFiles(DesktopCompanionTrust.AgentPath, DesktopCompanionTrust.CompanionPath);
                identity.Recheck(); // Signature verification can take time; never trust a stale SCM snapshot.
                return identity;
            }
            catch { identity.Dispose(); throw; }
        }
    }
}

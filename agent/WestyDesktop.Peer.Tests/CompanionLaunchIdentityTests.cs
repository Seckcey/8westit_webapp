using System;
using System.Diagnostics;
using System.Linq;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security.Principal;
using EightWest.DesktopSecurity;

internal static class CompanionLaunchIdentityTests
{
    [DllImport("kernel32.dll", SetLastError = true)] private static extern IntPtr OpenProcess(uint access, bool inherit, uint pid);
    [DllImport("advapi32.dll", SetLastError = true)] private static extern bool OpenProcessToken(IntPtr process, uint access, out IntPtr token);
    [DllImport("kernel32.dll")] private static extern bool CloseHandle(IntPtr handle);

    private static void LogonWitness(int pid, WindowsIdentity current, int session)
    {
        var process = OpenProcess(0x1000, false, (uint)pid);
        if (process == IntPtr.Zero) throw new Exception("fixture_process_unavailable");
        try
        {
            if (!OpenProcessToken(process, 8, out var token)) throw new Exception("fixture_token_unavailable");
            try
            {
                using (var target = new WindowsIdentity(token))
                using (var targetProcess = Process.GetProcessById(pid))
                    Console.WriteLine("IDENTITY witness sameUser=" + (current.User == target.User)
                        + " sameLogon=" + (DesktopPairingIdentity.ReadLogonSid(current) == DesktopPairingIdentity.ReadLogonSid(target))
                        + " sameSession=" + (session == targetProcess.SessionId));
            }
            finally { CloseHandle(token); }
        }
        finally { CloseHandle(process); }
    }

    // Load the built production assembly and invoke only its token predicate.
    // Never run its entry point, construct a window, pair or start an app service.
    private static Type Observer(string companion)
        => Assembly.LoadFrom(companion).GetType("EightWest.Desktop.DesktopObserver", true);

    private static bool Allows(Type observer, int pid)
        => (bool)observer.GetMethod("IsOrdinaryProcess", BindingFlags.Public | BindingFlags.Static)
            .Invoke(null, new object[] { pid });

    internal static void Elevated(string companion)
    {
        using (var identity = WindowsIdentity.GetCurrent())
        {
            Program.Check(new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator), "actual elevated fixture context");
            Program.Check(!Allows(Observer(companion), Process.GetCurrentProcess().Id), "compiled guard rejects actual elevated caller");
        }
    }

    internal static void Ordinary(string companion, int differentUserPid, int differentLogonPid)
    {
        var observer = Observer(companion);
        using (var identity = WindowsIdentity.GetCurrent())
        using (var self = Process.GetCurrentProcess())
        {
            Program.Check(!identity.IsSystem && !new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator), "actual ordinary fixture context");
            Program.Check(!identity.Groups.Cast<IdentityReference>().Any(g => g.Value.StartsWith("S-1-5-5-", StringComparison.Ordinal)),
                "real .NET Framework reproduces missing managed logon SID");
            var logon = DesktopPairingIdentity.ReadLogonSid(identity);
            Program.Check(new SecurityIdentifier(logon).IsWellKnown(WellKnownSidType.LogonIdsSid), "same real identity has valid native logon SID");
            Program.Check(Allows(observer, self.Id), "compiled production guard accepts actual ordinary identity despite managed SID omission");
            Program.Check(!Allows(observer, 0) && !Allows(observer, -1) && !Allows(observer, int.MaxValue), "invalid or unavailable process is refused");
            Program.Check(!Allows(observer, differentUserPid), "actual other-user elevated process is refused");
            LogonWitness(differentLogonPid, identity, self.SessionId);
            Program.Check(!Allows(observer, differentLogonPid), "actual same-user process from another logon is refused");

            // A child started without alternate credentials inherits this logon.
            using (var child = Process.Start(new ProcessStartInfo(Assembly.GetExecutingAssembly().Location, "--ordinary-identity-hold")
                { UseShellExecute = false, CreateNoWindow = true }))
            {
                try
                {
                    Program.Check(!child.HasExited && Allows(observer, child.Id), "compiled guard accepts another process in the same user/logon/session");
                }
                finally { if (!child.HasExited) { child.Kill(); child.WaitForExit(); } }
            }

            var matches = observer.GetMethod("SameLogon", BindingFlags.NonPublic | BindingFlags.Static);
            Func<SecurityIdentifier, string, int, bool> match = (user, sid, session) => (bool)matches.Invoke(null,
                new object[] { identity.User, logon, self.SessionId, user, sid, session });
            Program.Check(match(identity.User, logon, self.SessionId), "same validated identity tuple accepted");
            Program.Check(!match(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null), logon, self.SessionId), "different user with matching logon/session refused");
            Program.Check(!match(identity.User, logon, self.SessionId + 1), "different Windows session with matching user/logon refused");
            Program.Check(!match(identity.User, null, self.SessionId) && !match(null, logon, self.SessionId), "missing identity refused");
            Program.Check(!match(identity.User, logon + "-different", self.SessionId), "different logon with matching user/session refused");
        }
        // The runner can host this token test in session zero. Main separately
        // rejects session zero/noninteractive launches; this proves no UI acceptance.
    }
}

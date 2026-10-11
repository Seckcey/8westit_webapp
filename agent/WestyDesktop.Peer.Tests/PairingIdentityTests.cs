using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO.Pipes;
using System.Runtime.InteropServices;
using System.Security.Principal;
using System.Threading;
using System.Threading.Tasks;
using EightWest.Agent;
using EightWest.DesktopSecurity;

internal static class PairingIdentityTests
{
    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern bool GetNamedPipeClientProcessId(Microsoft.Win32.SafeHandles.SafePipeHandle pipe, out uint pid);
    [DllImport("kernel32.dll", SetLastError = true)] private static extern IntPtr OpenProcess(uint access, bool inherit, uint pid);
    [DllImport("advapi32.dll", SetLastError = true)] private static extern bool OpenProcessToken(IntPtr process, uint access, out IntPtr token);
    [DllImport("kernel32.dll")] private static extern bool CloseHandle(IntPtr handle);

    // Isolated user-to-user OS regression; never connects to an installed broker.
    // The hosted SYSTEM fixture calls VerifyClient on the real standard-user pipe.
    internal static void Run()
    {
        ReportShape();
        BufferPolicy();
        Diagnostics();
        WithPipe(TokenImpersonationLevel.Identification, server => VerifyClient(server));
        WithPipe(TokenImpersonationLevel.Anonymous, server =>
        {
            var refused = false;
            try { DesktopPairingIdentity.Read(server, Process.GetCurrentProcess().SessionId); }
            catch (Exception error) when (error is InvalidOperationException || error is UnauthorizedAccessException || error is System.Security.SecurityException)
            { refused = true; }
            Program.Check(refused, "anonymous token refused without identity fallback");
        });
    }

    private static void ReportShape()
    {
        var report = new Dictionary<string, object> { ["contract"] = "westy-desktop-v1",
            ["action"] = "companion_report", ["version"] = "0.1.15.0" };
        Program.Check(DesktopPairingProtocol.AllowsReport(report) && DesktopPairingProtocol.Allows(report), "actual Companion report has a strict separate shape");
        foreach (object version in new object[] { "0.1.15\n", "offered", "", null, 15, new[] { "0.1.15" } })
        { report["version"] = version; Program.Check(!DesktopPairingProtocol.Allows(report), "invalid loaded version report refused"); }
        report["version"] = "0.1.15.0"; report["windows_sid"] = "caller-provided";
        Program.Check(!DesktopPairingProtocol.Allows(report), "report cannot supply a Windows identity");
        report.Remove("windows_sid"); report["action"] = "pair";
        Program.Check(!DesktopPairingProtocol.Allows(report), "pairing still refuses version/extra fields");
        report.Remove("version"); Program.Check(DesktopPairingProtocol.Allows(report), "original exact pair shape remains valid");
    }

    private static void WithPipe(TokenImpersonationLevel level, Action<NamedPipeServerStream> check)
    {
        var name = "Westy.Identity.Test." + Guid.NewGuid().ToString("N");
        using (var deadline = new CancellationTokenSource(10000))
        using (var server = new NamedPipeServerStream(name, PipeDirection.InOut, 1, PipeTransmissionMode.Byte, PipeOptions.Asynchronous))
        using (var client = new NamedPipeClientStream(".", name, PipeDirection.InOut, PipeOptions.Asynchronous, level))
        {
            var serve = Task.Run(async () =>
            {
                await server.WaitForConnectionAsync(deadline.Token);
                Program.Check(await server.ReadAsync(new byte[1], 0, 1, deadline.Token) == 1, "request read before token lookup");
                check(server);
            });
            client.Connect(5000);
            client.WriteByte(1); client.Flush();
            serve.GetAwaiter().GetResult();
        }
    }

    internal static void VerifyClient(NamedPipeServerStream server)
    {
        Program.Check(GetNamedPipeClientProcessId(server.SafePipeHandle, out var pid), "kernel client PID available");
        int session;
        using (var process = Process.GetProcessById((int)pid)) session = process.SessionId;
        // Test-only independent process-token comparison. Production identity is
        // obtained solely from the pipe token, never from a caller-supplied SID.
        var handle = OpenProcess(0x1000, false, pid);
        Program.Check(handle != IntPtr.Zero, "test can query client process");
        try
        {
            Program.Check(OpenProcessToken(handle, 8, out var token), "test can query client token");
            try
            {
                using (var expected = new WindowsIdentity(token))
                {
                    var actual = DesktopPairingIdentity.Read(server, session);
                    Program.Check(actual.UserSid == expected.User.Value, "pipe user matches actual connected process token");
                    Program.Check(actual.LogonSid == DesktopPairingIdentity.ReadLogonSid(expected), "pipe logon matches actual connected process token");
                }
            }
            finally { CloseHandle(token); }
        }
        finally { CloseHandle(handle); }
        server.RunAsClient(() =>
        {
            using (var identity = WindowsIdentity.GetCurrent(true))
            {
                Program.Check(identity.ImpersonationLevel == TokenImpersonationLevel.Identification, "identification SQOS is unchanged");
                var managedLogon = false;
                foreach (var group in identity.Groups)
                    if (group is SecurityIdentifier sid && sid.IsWellKnown(WellKnownSidType.LogonIdsSid)) managedLogon = true;
                Program.Check(!managedLogon, "old managed Groups lookup cannot retrieve the logon SID");
            }
        });
        Program.Refuses(() => DesktopPairingIdentity.Read(server, session + 1), "pairing_identity_unavailable");
        using (var lingering = WindowsIdentity.GetCurrent(true))
            Program.Check(lingering == null, "pipe impersonation is reverted after success and refusal");
    }

    [StructLayout(LayoutKind.Sequential)] private struct SidAndAttributes { internal IntPtr Sid; internal uint Attributes; }
    [StructLayout(LayoutKind.Sequential)] private struct Groups { internal uint Count; internal SidAndAttributes Group; }
    private static void BufferPolicy()
    {
        var header = Marshal.SizeOf(typeof(Groups));
        var length = header + 20;
        var buffer = Marshal.AllocHGlobal(length);
        Action<uint, uint, int, byte, byte, byte> set = (count, flags, offset, revision, subAuthorities, authority) =>
        {
            Marshal.Copy(new byte[length], 0, buffer, length);
            Marshal.StructureToPtr(new Groups { Count = count, Group = new SidAndAttributes { Sid = IntPtr.Add(buffer, offset), Attributes = flags } }, buffer, false);
            // Synthetic SID only; neither actual identities nor pairing material leave memory.
            var sid = IntPtr.Add(buffer, header);
            Marshal.WriteByte(sid, revision); Marshal.WriteByte(sid, 1, subAuthorities);
            Marshal.WriteByte(sid, 7, authority); Marshal.WriteInt32(sid, 8, 5);
            Marshal.WriteInt32(sid, 12, 123); Marshal.WriteInt32(sid, 16, 456);
        };
        try
        {
            set(1, 0xC0000004, header, 1, 3, 5);
            Program.Check(new SecurityIdentifier(DesktopPairingIdentity.DecodeLogonSid(buffer, length)).IsWellKnown(WellKnownSidType.LogonIdsSid), "dedicated enabled logon record accepted");
            foreach (var badLength in new[] { 0, header - 1, length - 1, 65537 })
                Program.Refuses(() => DesktopPairingIdentity.DecodeLogonSid(buffer, badLength), "pairing_identity_unavailable");
            Program.Refuses(() => DesktopPairingIdentity.DecodeLogonSid(IntPtr.Zero, length), "pairing_identity_unavailable");
            foreach (uint count in new uint[] { 0, 2, uint.MaxValue })
            { set(count, 0xC0000004, header, 1, 3, 5); Program.Refuses(() => DesktopPairingIdentity.DecodeLogonSid(buffer, length), "pairing_identity_unavailable"); }
            foreach (uint flags in new uint[] { 0, 4, 0xC0000000, 0xC0000014, 0x80000004, 0x40000004 })
            { set(1, flags, header, 1, 3, 5); Program.Refuses(() => DesktopPairingIdentity.DecodeLogonSid(buffer, length), "pairing_identity_unavailable"); }
            foreach (var offset in new[] { -1, 0, header - 1, header + 1, length, int.MaxValue })
            { set(1, 0xC0000004, offset, 1, 3, 5); Program.Refuses(() => DesktopPairingIdentity.DecodeLogonSid(buffer, length), "pairing_identity_unavailable"); }
            foreach (var shape in new[] { new byte[] { 2, 3, 5 }, new byte[] { 1, 2, 5 }, new byte[] { 1, 255, 5 }, new byte[] { 1, 3, 1 } })
            { set(1, 0xC0000004, header, shape[0], shape[1], shape[2]); Program.Refuses(() => DesktopPairingIdentity.DecodeLogonSid(buffer, length), "pairing_identity_unavailable"); }
            Program.Refuses(() => DesktopPairingIdentity.ReadLogonSid(null), "pairing_identity_unavailable");
        }
        finally { Marshal.FreeHGlobal(buffer); }
    }

    private static void Diagnostics()
    {
        const string secret = "<diagnostic-redaction-fixture>";
        var lines = new List<string>();
        var previous = RuntimeDiagnostics.DiagnosticSinkForTests;
        try
        {
            RuntimeDiagnostics.DiagnosticSinkForTests = lines.Add;
            var error = new InvalidOperationException(secret, new Exception(secret)); error.Data["token"] = secret;
            DesktopPairingDiagnostics.Record(DesktopPairingDiagnostics.Stage.Identity, DesktopPairingDiagnostics.Outcome.Failed, 42, error);
            DesktopPairingDiagnostics.Record(DesktopPairingDiagnostics.Stage.Api, DesktopPairingDiagnostics.Outcome.Failed, 80, error, 503);
            Program.Check(lines.Count == 2 && lines[0].Contains("stage=identity outcome=failed elapsed_ms=42") && lines[1].Contains("http_status=503"), "failure stage timing and HTTP code retained");
            Program.Check(lines.TrueForAll(line => !line.Contains(secret) && !line.Contains("token") && line.Length < 350), "exception message data and inner message excluded");
        }
        finally { RuntimeDiagnostics.DiagnosticSinkForTests = previous; }
    }
}

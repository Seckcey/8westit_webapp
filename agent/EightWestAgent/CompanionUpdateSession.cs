using Microsoft.Win32.SafeHandles;
using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text;

namespace EightWest.Agent
{
    // Maintenance delivery only. No credential, linked-token, session-policy or
    // privilege changes; the child keeps the retained Companion's primary token.
    internal static class CompanionUpdateSession
    {
        internal sealed class Identity
        {
            internal string User, Logon;
            internal uint Session, Integrity;
            internal long Authentication;
            internal bool Elevated;
            internal bool Ordinary => User != "S-1-5-18" && !Elevated && Session != 0 && !String.IsNullOrEmpty(Logon);
            internal bool Same(Identity other) => other != null && User == other.User && Logon == other.Logon
                && Authentication == other.Authentication && Session == other.Session
                && Integrity == other.Integrity && Elevated == other.Elevated;
        }

        internal sealed class Target : IDisposable
        {
            internal readonly int Pid;
            internal readonly IntPtr Handle;
            internal readonly long Creation;
            internal readonly string Path;
            internal readonly Identity User;
            private Target(int pid, IntPtr handle, long creation, string path, Identity user)
            { Pid = pid; Handle = handle; Creation = creation; Path = path; User = user; }
            internal bool Exited => WaitForSingleObject(Handle, 0) == 0;
            internal static Target Open(int pid)
            {
                var handle = OpenProcess(0x00101000, false, pid); // query-limited + synchronize
                if (handle == IntPtr.Zero) throw Error("query Companion process");
                try
                {
                    var path = new StringBuilder(32768); uint size = (uint)path.Capacity;
                    if (!QueryFullProcessImageName(handle, 0, path, ref size)) throw Error("query Companion path");
                    long creation, exit, kernel, user;
                    if (!GetProcessTimes(handle, out creation, out exit, out kernel, out user)) throw Error("query Companion creation");
                    var identity = ReadIdentity(handle);
                    return new Target(pid, handle, creation, path.ToString(), identity);
                }
                catch { CloseHandle(handle); throw; }
            }
            internal bool StillOwned()
            {
                if (Exited) return false;
                long creation, exit, kernel, user;
                return GetProcessTimes(Handle, out creation, out exit, out kernel, out user)
                    && creation == Creation && ReadIdentity(Handle).Same(User);
            }
            public void Dispose() { CloseHandle(Handle); }
        }

        internal sealed class Child : IDisposable
        {
            internal readonly IntPtr Handle;
            internal readonly int Pid;
            internal Child(IntPtr handle, int pid) { Handle = handle; Pid = pid; }
            internal bool Exited => WaitForSingleObject(Handle, 0) == 0;
            internal int ExitCode
            {
                get { uint code; if (!GetExitCodeProcess(Handle, out code)) throw Error("read lifecycle helper result"); return unchecked((int)code); }
            }
            public void Dispose() { CloseHandle(Handle); }
        }

        internal sealed class ImageStage : IDisposable
        {
            internal readonly string DirectoryPath, ExePath;
            private FileStream retainedImage;
            private bool disposed;
            private readonly List<Child> children = new List<Child>();
            internal ImageStage(IEnumerable<Identity> users)
            {
                var root = Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData);
                if (String.IsNullOrEmpty(root) || IsReparse(root)) throw new IOException("Maintenance image root is unavailable.");
                DirectoryPath = System.IO.Path.Combine(root, "EightWestCompanionMaintenance-" + Guid.NewGuid().ToString("N"));
                var security = new DirectorySecurity(); security.SetAccessRuleProtection(true, false);
                security.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null),
                    FileSystemRights.FullControl, InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit,
                    PropagationFlags.None, AccessControlType.Allow));
                security.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null),
                    FileSystemRights.FullControl, InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit,
                    PropagationFlags.None, AccessControlType.Allow));
                foreach (var sid in users.Select(u => u.User).Distinct(StringComparer.Ordinal))
                    security.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(sid),
                        FileSystemRights.ReadAndExecute | FileSystemRights.Synchronize,
                        InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit, PropagationFlags.None, AccessControlType.Allow));
                if (Directory.Exists(DirectoryPath)) throw new IOException("Maintenance stage already exists.");
                Directory.CreateDirectory(DirectoryPath, security);
                ExePath = System.IO.Path.Combine(DirectoryPath, "EightWestAgent.exe");
                try
                {
                    using (var self = Process.GetCurrentProcess())
                    using (var source = new FileStream(self.MainModule.FileName, FileMode.Open, FileAccess.Read, FileShare.Read))
                    using (var copy = new FileStream(ExePath, FileMode.CreateNew, FileAccess.Write, FileShare.None))
                        source.CopyTo(copy);
                    retainedImage = new FileStream(ExePath, FileMode.Open, FileAccess.Read, FileShare.Read);
                    using (var self = Process.GetCurrentProcess())
                    using (var source = new FileStream(self.MainModule.FileName, FileMode.Open, FileAccess.Read, FileShare.Read))
                    using (var sha = SHA256.Create())
                    {
                        var expected = sha.ComputeHash(source); var actual = sha.ComputeHash(retainedImage);
                        if (!expected.SequenceEqual(actual)) throw new IOException("Maintenance image copy does not match incoming executable.");
                    }
                }
                catch { Dispose(); throw; }
            }
            internal Child Launch(Target target, long deadlineUtcTicks)
            {
                if (!target.StillOwned() || !target.User.Ordinary) throw new InvalidOperationException("Companion identity changed before user delivery.");
                var child = LaunchUser(ExePath, target, deadlineUtcTicks);
                children.Add(child);
                if (!ReadIdentity(child.Handle).Same(target.User))
                    throw new InvalidOperationException("Spawned lifecycle helper identity differs.");
                return child;
            }
            public void Dispose()
            {
                if (disposed) return;
                disposed = true;
                retainedImage?.Dispose(); retainedImage = null;
                // Preserve an in-use image after an uncertain helper outcome. Never
                // kill a child or delete another task's stage to make cleanup pass.
                try
                {
                    if (children.Any(c => !c.Exited))
                    { Console.Error.WriteLine("Lifecycle helper still running; retained owned stage: " + DirectoryPath); return; }
                    if (!IsReparse(DirectoryPath) && System.IO.Path.GetDirectoryName(ExePath) == DirectoryPath)
                    { File.Delete(ExePath); Directory.Delete(DirectoryPath, false); }
                }
                catch (IOException) { Console.Error.WriteLine("Owned maintenance stage cleanup pending: " + DirectoryPath); }
                catch (UnauthorizedAccessException) { Console.Error.WriteLine("Owned maintenance stage cleanup pending: " + DirectoryPath); }
                finally { foreach (var child in children) child.Dispose(); }
            }
        }

        internal static bool IsReparse(string path) => (File.GetAttributes(path) & FileAttributes.ReparsePoint) != 0;
        internal static Identity CurrentIdentity() => ReadIdentity(GetCurrentProcess());
        internal static bool CurrentIsAdministrator()
        {
            IntPtr token;
            // Framework membership checking duplicates this primary token internally.
            if (!OpenProcessToken(GetCurrentProcess(), 10, out token)) throw Error("query installer caller membership"); // QUERY | DUPLICATE
            try { using (var identity = new WindowsIdentity(token)) return new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator); }
            finally { CloseHandle(token); }
        }
        internal static Identity ReadIdentity(IntPtr process)
        {
            IntPtr token;
            if (!OpenProcessToken(process, 8, out token)) throw Error("query lifecycle token");
            try { return ReadToken(token); } finally { CloseHandle(token); }
        }
        private static Identity ReadToken(IntPtr token)
        {
            var result = new Identity();
            WithToken(token, 1, p => result.User = new SecurityIdentifier(Marshal.ReadIntPtr(p)).Value);
            WithToken(token, 2, p =>
            {
                var count = Marshal.ReadInt32(p); var first = IntPtr.Size == 8 ? 8 : 4; var stride = IntPtr.Size == 8 ? 16 : 8;
                for (var i = 0; i < count; i++)
                {
                    var entry = IntPtr.Add(p, first + i * stride);
                    if ((unchecked((uint)Marshal.ReadInt32(entry, IntPtr.Size)) & 0xC0000000) == 0xC0000000)
                        result.Logon = new SecurityIdentifier(Marshal.ReadIntPtr(entry)).Value;
                }
            });
            WithToken(token, 10, p => result.Authentication = Marshal.ReadInt64(p, 8));
            WithToken(token, 12, p => result.Session = unchecked((uint)Marshal.ReadInt32(p)));
            WithToken(token, 20, p => result.Elevated = Marshal.ReadInt32(p) != 0);
            WithToken(token, 25, p =>
            {
                var sid = Marshal.ReadIntPtr(p); var count = Marshal.ReadByte(GetSidSubAuthorityCount(sid));
                if (count == 0) throw new InvalidOperationException("Lifecycle token has no integrity SID.");
                result.Integrity = unchecked((uint)Marshal.ReadInt32(GetSidSubAuthority(sid, (uint)(count - 1))));
            });
            return result;
        }
        private static void WithToken(IntPtr token, int kind, Action<IntPtr> read)
        {
            uint size; GetTokenInformation(token, kind, IntPtr.Zero, 0, out size);
            if (size == 0 || size > 65536) throw Error("size lifecycle token information");
            var buffer = Marshal.AllocHGlobal((int)size);
            try
            {
                if (!GetTokenInformation(token, kind, buffer, size, out size)) throw Error("read lifecycle token information");
                read(buffer);
            }
            finally { Marshal.FreeHGlobal(buffer); }
        }
        internal static Child LaunchCurrentImage(string executable, Target target, long deadline, string imageHash, Identity caller, bool administrator)
        {
            if (!target.StillOwned() || !CompanionUpdatePreflight.HasTime(deadline) || !CompanionUpdatePreflight.Admits(caller, administrator, target.User))
                throw new InvalidOperationException("Pre-cost target/deadline changed before exact token delivery.");
            return LaunchUser(executable, target, deadline, imageHash, caller, administrator);
        }
        internal static bool CanFallbackAfterCreationFailure(bool creationFailed, int error, Identity caller, bool administrator, Identity target, long deadline) =>
            creationFailed && error == 1314 && caller != null && caller.Elevated && administrator && caller.User != "S-1-5-18"
            && target != null && caller.Session == target.Session && CompanionUpdatePreflight.HasTime(deadline);
        private static Child LaunchUser(string executable, Target target, long deadline, string imageHash = null, Identity caller = null, bool administrator = false)
        {
            IntPtr token = IntPtr.Zero, primary = IntPtr.Zero;
            try
            {
                if (!OpenProcessToken(target.Handle, 8 | 2, out token)) throw Error("open exact Companion primary token");
                if (!ReadToken(token).Same(target.User)) throw new InvalidOperationException("Companion logon changed before token duplication.");
                if (!DuplicateTokenEx(token, 8 | 2 | 1, IntPtr.Zero, 2, 1, out primary)) throw Error("duplicate exact Companion token");
                if (!ReadToken(primary).Same(target.User)) throw new InvalidOperationException("Duplicated token changed Companion identity.");
                var startup = new StartupInfo { cb = Marshal.SizeOf(typeof(StartupInfo)), desktop = @"winsta0\default" };
                ProcessInformation process;
                var command = new StringBuilder("\"" + executable + "\" --close-companion-user "
                    + target.Pid.ToString(System.Globalization.CultureInfo.InvariantCulture) + " "
                    + target.Creation.ToString(System.Globalization.CultureInfo.InvariantCulture) + " "
                    + deadline.ToString(System.Globalization.CultureInfo.InvariantCulture)
                    + (imageHash == null ? "" : " monotonic " + imageHash));
                if (imageHash != null && !CompanionUpdatePreflight.HasTime(deadline)) throw new TimeoutException("Pre-cost deadline expired before process creation.");
                if (!CreateProcessAsUser(primary, executable, command, IntPtr.Zero, IntPtr.Zero, false,
                    0x08000000, IntPtr.Zero, System.IO.Path.GetDirectoryName(executable), ref startup, out process))
                {
                    var failure = Marshal.GetLastWin32Error();
                    // Only a DEFINITE creation failure can take this same-session
                    // path. No token/profile/session/privilege changes are made.
                    if (imageHash == null || !CanFallbackAfterCreationFailure(true, failure, caller, administrator, target.User, deadline))
                        throw new Win32Exception(failure, "launch exact ordinary-user lifecycle helper");
                    command = new StringBuilder("\"" + executable + "\" --close-companion-user "
                        + target.Pid.ToString(System.Globalization.CultureInfo.InvariantCulture) + " "
                        + target.Creation.ToString(System.Globalization.CultureInfo.InvariantCulture) + " "
                        + deadline.ToString(System.Globalization.CultureInfo.InvariantCulture) + " monotonic " + imageHash);
                    if (!CreateProcessWithToken(primary, 0, executable, command, 0x08000000, IntPtr.Zero,
                        System.IO.Path.GetDirectoryName(executable), ref startup, out process)) throw Error("launch exact same-session lifecycle helper");
                }
                CloseHandle(process.thread);
                return new Child(process.process, unchecked((int)process.pid));
            }
            finally { if (primary != IntPtr.Zero) CloseHandle(primary); if (token != IntPtr.Zero) CloseHandle(token); }
        }
        private static Win32Exception Error(string operation) => new Win32Exception(Marshal.GetLastWin32Error(), operation);
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)] private struct StartupInfo
        {
            internal int cb; internal string reserved, desktop, title;
            internal int x, y, cx, cy, charsX, charsY, fill, flags;
            internal short show, reservedSize; internal IntPtr reservedData, input, output, error;
        }
        [StructLayout(LayoutKind.Sequential)] private struct ProcessInformation
        { internal IntPtr process, thread; internal uint pid, threadId; }
        [DllImport("kernel32.dll", SetLastError = true)] private static extern IntPtr OpenProcess(uint access, bool inherit, int pid);
        [DllImport("kernel32.dll", SetLastError = true)] internal static extern bool CloseHandle(IntPtr handle);
        [DllImport("kernel32.dll")] private static extern IntPtr GetCurrentProcess();
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)] private static extern bool QueryFullProcessImageName(IntPtr process, int flags, StringBuilder path, ref uint length);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool GetProcessTimes(IntPtr process, out long creation, out long exit, out long kernel, out long user);
        [DllImport("kernel32.dll")] private static extern uint WaitForSingleObject(IntPtr handle, uint milliseconds);
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool GetExitCodeProcess(IntPtr process, out uint code);
        [DllImport("advapi32.dll", SetLastError = true)] private static extern bool OpenProcessToken(IntPtr process, uint access, out IntPtr token);
        [DllImport("advapi32.dll", SetLastError = true)] private static extern bool GetTokenInformation(IntPtr token, int kind, IntPtr buffer, uint length, out uint needed);
        [DllImport("advapi32.dll")] private static extern IntPtr GetSidSubAuthorityCount(IntPtr sid);
        [DllImport("advapi32.dll")] private static extern IntPtr GetSidSubAuthority(IntPtr sid, uint index);
        [DllImport("advapi32.dll", SetLastError = true)] private static extern bool DuplicateTokenEx(IntPtr existing, uint access, IntPtr security, int impersonation, int type, out IntPtr primary);
        [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true)] private static extern bool CreateProcessAsUser(IntPtr token, string application, StringBuilder command, IntPtr processSecurity, IntPtr threadSecurity, bool inherit, uint flags, IntPtr environment, string directory, ref StartupInfo startup, out ProcessInformation process);
        [DllImport("advapi32.dll", EntryPoint = "CreateProcessWithTokenW", CharSet = CharSet.Unicode, SetLastError = true)] private static extern bool CreateProcessWithToken(IntPtr token, uint logonFlags, string application, StringBuilder command, uint flags, IntPtr environment, string directory, ref StartupInfo startup, out ProcessInformation process);
    }
}

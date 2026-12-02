using System;
using System.ComponentModel;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Text;
using EightWest.Agent;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Agent.Tests
{
    internal static class LanDeployLowTests
    {
        public static void Run(Action<bool, string> check)
        {
            Console.WriteLine("== lan_deploy: bounded reclaim, prompt handles and trust failures ==");
            Reclaim(check);
            PromptHandles(check);
            check(LanDeployer.SignatureTrustAccepted(0, out var reason) && reason == "", "trust success is still accepted");
            foreach (var status in new[] { 0x80092013U, 0x800B010EU, 0x80092012U })
                check(!LanDeployer.SignatureTrustAccepted(unchecked((int)status), out reason)
                    && reason.Contains("revocation could not be checked") && reason.Contains("refusing to install")
                    && !reason.Contains("not signed"), "unavailable revocation is still refused with its distinct reason: " + status.ToString("X8"));
            check(!LanDeployer.SignatureTrustAccepted(unchecked((int)0x800B0100), out reason)
                && reason.Contains("not signed"), "an unsigned file retains an unsigned refusal");
            foreach (var status in new[] { 0x80096010U, 0x800B010CU, 0x800B0101U, 0x800B0109U, 1U, 0xffffffffU })
                check(!LanDeployer.SignatureTrustAccepted(unchecked((int)status), out reason)
                    && reason.Contains("invalid or untrusted") && !reason.Contains("offline"),
                    "bad digest, revoked, expired, untrusted and unknown statuses never become success/offline: " + status.ToString("X8"));
        }

        private static void Reclaim(Action<bool, string> check)
        {
            var temp = Path.GetFullPath(Path.GetTempPath());
            var scratch = Path.Combine(temp, "milepost-reclaim-tests-" + Guid.NewGuid().ToString("N"));
            var root = Path.Combine(scratch, "managed");
            var outside = Path.Combine(scratch, "managed-other");
            var links = new System.Collections.Generic.List<string>();
            var now = DateTime.UtcNow;
            var old = now - LanDeployStaging.MinimumAge - TimeSpan.FromHours(1);
            Directory.CreateDirectory(root);
            Directory.CreateDirectory(outside);
            try
            {
                ReclaimFailure(scratch, now, check);
                MarkerFailure(root, now, check);
                var unmarked = Stage(root, true, old);
                File.Delete(Path.Combine(unmarked, LanDeployStaging.MarkerName));
                Age(unmarked, true, old);
                var unrelated = Path.Combine(root, "someone-elses-folder");
                Directory.CreateDirectory(unrelated);
                var stale = Stage(root, true, old);
                var recent = Stage(root, true, now);
                var log = new System.Collections.Generic.List<string>();
                check(LanDeployStaging.ReclaimOld(root, true, now, log.Add) == 1 && !Directory.Exists(stale)
                    && log.Count == 1 && log[0].Contains(Path.GetFileName(stale)), "old marked folder is reclaimed and logged");
                check(Directory.Exists(unmarked) && File.Exists(Package(unmarked)) && Directory.Exists(unrelated),
                    "reclaim never adopts an unmarked GUID folder or an unrelated folder");
                check(Directory.Exists(recent), "a recent marked folder is retained");

                var local = Stage(root, false, old);
                var localRecent = Stage(root, false, now);
                var localUnmarked = Path.Combine(root, "lan-deploy-" + Guid.NewGuid().ToString("N") + ".msi");
                File.WriteAllText(localUnmarked, "not ours");
                File.SetCreationTimeUtc(localUnmarked, old);
                File.SetLastWriteTimeUtc(localUnmarked, old);
                check(LanDeployStaging.ReclaimOld(root, false, now, log.Add) == 1 && !File.Exists(local)
                    && !File.Exists(local + LanDeployStaging.LocalMarkerSuffix), "local marked MSI and sidecar are reclaimed together");
                check(Directory.Exists(root) && File.Exists(localRecent) && File.Exists(localUnmarked),
                    "local reclaim preserves the shared root, recent MSI and unmarked MSI");
                var partial = Stage(root, false, old);
                File.Delete(partial);
                check(LanDeployStaging.TryReclaim(root, partial, false, now)
                    && !File.Exists(partial + LanDeployStaging.LocalMarkerSuffix), "an orphan ownership sidecar can be reclaimed");

                var outsideStage = Stage(outside, true, old);
                check(!LanDeployStaging.TryReclaim(root, outsideStage, true, now) && Directory.Exists(outsideStage),
                    "a sibling root with a matching path prefix is outside the cleanup boundary");
                check(!LanDeployStaging.TryReclaim(root, Path.Combine(root, "..", Path.GetFileName(outside), Path.GetFileName(outsideStage)), true, now),
                    "parent traversal cannot redirect reclaim outside the expected root");
                var nested = Stage(unmarked, true, old);
                check(!LanDeployStaging.TryReclaim(root, nested, true, now) && Directory.Exists(nested),
                    "reclaim is shallow and never enters a nested folder");
                check(!LanDeployStaging.TryReclaim(root, root, true, now), "the expected root itself is never a cleanup candidate");

                var badMarker = Stage(root, true, old);
                File.WriteAllText(Path.Combine(badMarker, LanDeployStaging.MarkerName), "not a deploy marker");
                Age(badMarker, true, old);
                check(!LanDeployStaging.TryReclaim(root, badMarker, true, now) && File.Exists(Package(badMarker)),
                    "malformed ownership leaves every payload untouched");
                var copiedMarker = Stage(root, true, old);
                File.Copy(Path.Combine(outsideStage, LanDeployStaging.MarkerName), Path.Combine(copiedMarker, LanDeployStaging.MarkerName), true);
                Age(copiedMarker, true, old);
                check(!LanDeployStaging.TryReclaim(root, copiedMarker, true, now), "a marker is bound to its exact artifact name");
                var future = Stage(root, true, now.AddDays(2));
                Age(future, true, old);
                check(!LanDeployStaging.TryReclaim(root, future, true, now), "future marker timestamps cannot qualify as stale");
                var oversized = Stage(root, true, old);
                File.WriteAllText(Path.Combine(oversized, LanDeployStaging.MarkerName), new string('x', 1024));
                Age(oversized, true, old);
                check(!LanDeployStaging.TryReclaim(root, oversized, true, now), "marker reads are size bounded");

                var boundary = Stage(root, true, now - LanDeployStaging.MinimumAge);
                check(LanDeployStaging.TryReclaim(root, boundary, true, now), "the exact minimum age is eligible");
                var touched = Stage(root, true, old);
                File.SetLastWriteTimeUtc(Package(touched), now);
                check(!LanDeployStaging.TryReclaim(root, touched, true, now) && File.Exists(Package(touched)),
                    "a newly written MSI is retained even when its folder and marker are old");
                var busy = Stage(root, true, old);
                using (var held = LanDeployer.OpenInstallerForVerification(Package(busy)))
                    check(!LanDeployStaging.TryReclaim(root, busy, true, now)
                        && File.Exists(Path.Combine(busy, LanDeployStaging.MarkerName)), "an installer still in use retains its ownership marker");
                check(LanDeployStaging.TryReclaim(root, busy, true, now), "a stale installer can be reclaimed after its handle is released");

                var extra = Stage(root, true, old);
                File.WriteAllText(Path.Combine(extra, "unrelated.txt"), "keep");
                Age(extra, true, old);
                check(!LanDeployStaging.TryReclaim(root, extra, true, now) && File.Exists(Package(extra))
                    && File.Exists(Path.Combine(extra, "unrelated.txt")), "a marked folder with an unknown file is left entirely alone");
                var subdir = Stage(root, true, old);
                Directory.CreateDirectory(Path.Combine(subdir, "child"));
                Age(subdir, true, old);
                check(!LanDeployStaging.TryReclaim(root, subdir, true, now) && Directory.Exists(Path.Combine(subdir, "child")),
                    "reclaim never recursively deletes subdirectories");

                var pinned = Stage(root, true, old);
                var moved = false;
                using (LanDeployStaging.PinDirectories(pinned))
                {
                    using (var writableDirectory = CreateFileW(pinned, 0x40000000, 7, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero))
                        check(writableDirectory.IsInvalid, "a pinned ancestor cannot be reopened for a reparse-point rewrite");
                    try { Directory.Move(pinned, pinned + "-moved"); moved = true; }
                    catch (IOException) { }
                    catch (UnauthorizedAccessException) { }
                }
                check(!moved && Directory.Exists(pinned), "pinned directory handles prevent rename/swap during cleanup checks");

                var rootLink = Path.Combine(scratch, "root-link");
                Junction(rootLink, root, links);
                check(!LanDeployStaging.TryReclaim(rootLink, Path.Combine(rootLink, Path.GetFileName(pinned)), true, now)
                    && Directory.Exists(pinned), "a reparse-point root is refused without touching its target");
                var ancestorLink = Path.Combine(scratch, "ancestor-link");
                Junction(ancestorLink, scratch, links);
                var aliasedRoot = Path.Combine(ancestorLink, "managed");
                check(!LanDeployStaging.TryReclaim(aliasedRoot, Path.Combine(aliasedRoot, Path.GetFileName(pinned)), true, now),
                    "a reparse point above the root is also refused");
                var folderLink = Path.Combine(root, "milepost-" + Guid.NewGuid().ToString("N"));
                Junction(folderLink, outsideStage, links);
                check(!LanDeployStaging.TryReclaim(root, folderLink, true, now) && File.Exists(Package(outsideStage)),
                    "a candidate junction never redirects cleanup outside the root");
                var payloadLink = Stage(root, true, old);
                File.Delete(Package(payloadLink));
                Junction(Package(payloadLink), outsideStage, links);
                Directory.SetLastWriteTimeUtc(payloadLink, old);
                check(!LanDeployStaging.TryReclaim(root, payloadLink, true, now) && File.Exists(Package(outsideStage)),
                    "a payload reparse point is refused before any deletion");
                var markerLink = Stage(root, true, old);
                File.Delete(Path.Combine(markerLink, LanDeployStaging.MarkerName));
                Junction(Path.Combine(markerLink, LanDeployStaging.MarkerName), outsideStage, links);
                Directory.SetLastWriteTimeUtc(markerLink, old);
                check(!LanDeployStaging.TryReclaim(root, markerLink, true, now) && File.Exists(Package(markerLink)),
                    "a marker reparse point is never read through");
                var hardLinked = Stage(root, false, old);
                File.Delete(hardLinked);
                if (!CreateHardLinkW(hardLinked, Package(outsideStage), IntPtr.Zero)) throw new Win32Exception(Marshal.GetLastWin32Error());
                check(!LanDeployStaging.TryReclaim(root, hardLinked, false, now) && File.Exists(Package(outsideStage)),
                    "a hard-linked payload is retained, including its outside-root link");

                var boundedRoot = Path.Combine(scratch, "bounded");
                Directory.CreateDirectory(boundedRoot);
                for (var i = 0; i < LanDeployStaging.MaxReclaimed + 2; i++) Stage(boundedRoot, true, old);
                check(LanDeployStaging.ReclaimOld(boundedRoot, true, now, log.Add) == LanDeployStaging.MaxReclaimed
                    && Directory.GetDirectories(boundedRoot).Length == 2, "one pass reclaims at most the fixed folder budget");
            }
            finally
            {
                // Remove only the fixture links themselves before recursive deletion of this verified scratch root.
                foreach (var link in links.AsEnumerable().Reverse()) if (Directory.Exists(link)) Directory.Delete(link, false);
                if (!Path.GetFullPath(scratch).StartsWith(temp.TrimEnd('\\') + "\\milepost-reclaim-tests-", StringComparison.OrdinalIgnoreCase))
                    throw new InvalidOperationException("Unexpected test cleanup root.");
                Directory.Delete(scratch, true);
            }
        }

        private static string Package(string folder) => Path.Combine(folder, LanDeployStaging.PackageName);

        private static void ReclaimFailure(string scratch, DateTime now, Action<bool, string> check)
        {
            var root = Path.Combine(scratch, "sharing-failure");
            Directory.CreateDirectory(root);
            var log = new System.Collections.Generic.List<string>();
            using (var busyRoot = CreateFileW(root, 0x81, 0, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero))
            {
                if (busyRoot.IsInvalid) throw new Win32Exception(Marshal.GetLastWin32Error());
                foreach (var remote in new[] { false, true })
                    check(LanDeployStaging.ReclaimOld(root, remote, now, log.Add) == 0
                        && log.Last().Contains("staging reclaim deferred"),
                        "a real root-pin sharing failure is contained before " + (remote ? "target" : "local") + " staging");
            }

            // Continue the staging/copy boundary after the failed best-effort pass. No SMB or WMI
            // is invoked; the repo guard also keeps an outer pin out of the real AttemptInstall.
            var source = Stage(root, false, now);
            var target = Path.Combine(root, "milepost-" + Guid.NewGuid().ToString("N"));
            Directory.CreateDirectory(target);
            LanDeployStaging.MarkCreated(root, target, true, now);
            using (var writableRoot = CreateFileW(root, 0x40000000, 7, IntPtr.Zero, 3, 0x02200000, IntPtr.Zero))
                check(!writableRoot.IsInvalid, "reclaim and marker creation leave no system-folder pins across copy/install");
            using (var installer = LanDeployer.OpenInstallerForVerification(source))
            using (var destination = new FileStream(Package(target), FileMode.CreateNew, FileAccess.Write, FileShare.None))
                LanDeployer.CopyInstaller(installer, destination);
            check(File.ReadAllText(Package(target)) == "synthetic installer"
                && LanDeployer.TryCleanupTargetStaging(target, Package(target), true, true),
                "a failed reclaim still permits new staging, verified-stream copy and attempt cleanup");
        }

        private static void MarkerFailure(string root, DateTime now, Action<bool, string> check)
        {
            var createMarker = typeof(LanDeployStaging).GetMethod("CreateMarker", BindingFlags.Static | BindingFlags.NonPublic);
            var cleanupLocal = typeof(LanDeployer).GetMethod("CleanupLocalInstaller", BindingFlags.Static | BindingFlags.NonPublic);
            foreach (var folder in new[] { false, true })
            {
                foreach (var failAfterFlush in new[] { false, true })
                {
                    var path = Stage(root, folder, now);
                    var marker = folder ? Path.Combine(path, LanDeployStaging.MarkerName) : path + LanDeployStaging.LocalMarkerSuffix;
                    File.Delete(marker);
                    var failed = false;
                    Action<FileStream, byte[]> write = (file, bytes) =>
                    {
                        file.Write(bytes, 0, failAfterFlush ? bytes.Length : 1);
                        file.Flush(true);
                        throw new IOException(failAfterFlush ? "injected flush failure" : "injected partial write failure");
                    };
                    try { createMarker.Invoke(null, new object[] { root, path, folder, now, write }); }
                    catch (TargetInvocationException ex) when (ex.InnerException is IOException) { failed = true; }
                    check(failed && !File.Exists(marker) && File.Exists(folder ? Package(path) : path),
                        "a failed " + (failAfterFlush ? "flush" : "partial write") + " removes only the new "
                        + (folder ? "target marker" : "local sidecar") + " through its original handle");
                    if (folder)
                        check(LanDeployer.TryCleanupTargetStaging(path, Package(path), true, false) && !Directory.Exists(path),
                            "target failure cleanup removes the folder even though markerCreated stayed false");
                    else
                    {
                        cleanupLocal.Invoke(null, new object[] { path, false });
                        check(!File.Exists(path) && !File.Exists(marker),
                            "local failure cleanup leaves no MSI or partial sidecar when markerCreated stayed false");
                    }
                }

                var collision = Stage(root, folder, now);
                var existing = folder ? Path.Combine(collision, LanDeployStaging.MarkerName) : collision + LanDeployStaging.LocalMarkerSuffix;
                File.WriteAllText(existing, "pre-existing marker: keep");
                var refused = false;
                try { LanDeployStaging.MarkCreated(root, collision, folder, now); }
                catch (Win32Exception) { refused = true; }
                check(refused && File.ReadAllText(existing) == "pre-existing marker: keep",
                    "failed CREATE_NEW never deletes or overwrites a pre-existing " + (folder ? "target marker" : "local sidecar"));
            }
        }

        private static string Stage(string root, bool folder, DateTime created)
        {
            var path = Path.Combine(root, (folder ? "milepost-" : "lan-deploy-") + Guid.NewGuid().ToString("N") + (folder ? "" : ".msi"));
            if (folder) Directory.CreateDirectory(path);
            File.WriteAllText(folder ? Package(path) : path, "synthetic installer");
            LanDeployStaging.MarkCreated(root, path, folder, created);
            Age(path, folder, created);
            return path;
        }

        private static void Age(string path, bool folder, DateTime created)
        {
            foreach (var file in folder ? Directory.GetFiles(path) : new[] { path, path + LanDeployStaging.LocalMarkerSuffix })
            {
                File.SetCreationTimeUtc(file, created);
                File.SetLastWriteTimeUtc(file, created);
            }
            if (folder) { Directory.SetCreationTimeUtc(path, created); Directory.SetLastWriteTimeUtc(path, created); }
        }

        internal static void Junction(string link, string target, System.Collections.Generic.List<string> links)
        {
            // Only task-created absolute fixture paths are passed to mklink; deletion stays in this process.
            var start = new ProcessStartInfo(Environment.GetEnvironmentVariable("COMSPEC"), "/c mklink /J \"" + link + "\" \"" + target + "\"")
            { UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true, RedirectStandardError = true };
            using (var process = Process.Start(start))
            {
                if (!process.WaitForExit(10000)) { process.Kill(); throw new IOException("Fixture junction timed out."); }
                if (process.ExitCode != 0) throw new IOException("Fixture junction failed: " + process.StandardError.ReadToEnd());
            }
            links.Add(link);
            if ((File.GetAttributes(link) & FileAttributes.ReparsePoint) == 0) throw new IOException("Fixture is not a junction.");
        }

        private static void PromptHandles(Action<bool, string> check)
        {
            IntPtr input = IntPtr.Zero, inputWrite = IntPtr.Zero, outputRead = IntPtr.Zero, output = IntPtr.Zero, sentinel = IntPtr.Zero;
            ProcessInfo process = default;
            var security = new SecurityAttributes { Size = Marshal.SizeOf(typeof(SecurityAttributes)), Inherit = true };
            try
            {
                LanDeployPromptHandles.CreatePipe(out input, out inputWrite);
                LanDeployPromptHandles.CreatePipe(out outputRead, out output);
                check(new[] { input, inputWrite, outputRead, output }.All(h => !IsInheritable(h)),
                    "the real prompt pipe factory creates every end non-inheritable, including both parent ends");
                sentinel = CreateEventW(ref security, true, false, null);
                if (sentinel == IntPtr.Zero) throw new Win32Exception(Marshal.GetLastWin32Error());
                var rejected = false;
                try { using (new LanDeployPromptHandles(IntPtr.Zero, output)) { } }
                catch (ArgumentException) { rejected = true; }
                check(rejected, "the prompt handle list rejects absent standard handles");
                rejected = false;
                try { using (new LanDeployPromptHandles(new IntPtr(-1), output)) { } }
                catch (ArgumentException) { rejected = true; }
                check(rejected, "the prompt handle list rejects pseudo handles");
                using (var inherited = new LanDeployPromptHandles(input, output))
                {
                    var startup = new StartupInfoEx { Info = new StartupInfo {
                        Size = Marshal.SizeOf(typeof(StartupInfoEx)), Flags = 0x100, Input = input, Output = output, Error = output },
                        Attributes = inherited.AttributeList };
                    var exe = Assembly.GetExecutingAssembly().Location;
                    var command = new StringBuilder("\"" + exe + "\" --lan-prompt-handles-child " + sentinel.ToInt64().ToString(CultureInfo.InvariantCulture));
                    check(!IsInheritable(input) && !IsInheritable(output),
                        "building the handle list does not expose even the child ends before launch");
                    inherited.EnableInheritance();
                    check(IsInheritable(input) && IsInheritable(output) && !IsInheritable(inputWrite) && !IsInheritable(outputRead),
                        "launch enables only the two child ends; the parent's credential reader and stdin writer never inherit");
                    CloseHandle(inputWrite); inputWrite = IntPtr.Zero;
                    check(!CreateProcessW(exe + ".missing", new StringBuilder("missing"), IntPtr.Zero, IntPtr.Zero,
                        true, 0x08080000, IntPtr.Zero, null, ref startup, out process)
                        && process.Process == IntPtr.Zero && process.Thread == IntPtr.Zero,
                        "a failed child launch leaves no child handles and the attribute list can still be disposed");
                    if (!CreateProcessW(exe, command, IntPtr.Zero, IntPtr.Zero, true, 0x08080000,
                        IntPtr.Zero, null, ref startup, out process)) throw new Win32Exception(Marshal.GetLastWin32Error());
                    CloseHandle(output); output = IntPtr.Zero;
                    CloseHandle(input); input = IntPtr.Zero;
                    check(inherited.AttributeList != IntPtr.Zero, "the initialized handle list remains alive through child creation");
                    inherited.Dispose();
                    inherited.Dispose();
                    check(inherited.AttributeList == IntPtr.Zero, "handle-list disposal releases its buffers and is idempotent");
                }
                var exited = WaitForSingleObject(process.Process, 10000) == 0;
                if (!exited) { TerminateProcess(process.Process, 99); WaitForSingleObject(process.Process, 5000); }
                check(exited, "a local child using the prompt handle list exits within its deadline");
                if (!exited) return;
                GetExitCodeProcess(process.Process, out var code);
                string text;
                using (var stream = new FileStream(new SafeFileHandle(outputRead, false), FileAccess.Read))
                using (var reader = new StreamReader(stream)) text = reader.ReadToEnd();
                check(code == 0 && text.Contains("stdin-eof") && text.Contains("stdout-ok") && text.Contains("stderr-ok"),
                    "the child receives only usable standard pipes, with stdin at EOF");
                check(WaitForSingleObject(sentinel, 0) == 258, "an unrelated inheritable event handle is absent from the child");
            }
            finally
            {
                foreach (var handle in new[] { process.Thread, process.Process, sentinel, inputWrite, input, outputRead, output })
                    if (handle != IntPtr.Zero) CloseHandle(handle);
            }
        }

        public static int PromptChild(string sentinel)
        {
            // If inheritance is ever broadened, this changes the parent's event and fails the assertion.
            SetEvent(new IntPtr(long.Parse(sentinel, CultureInfo.InvariantCulture)));
            if (Console.ReadLine() != null) return 3;
            Console.WriteLine("stdin-eof stdout-ok");
            Console.Error.WriteLine("stderr-ok");
            return 0;
        }

        private static bool IsInheritable(IntPtr handle)
        {
            if (!GetHandleInformation(handle, out var flags)) throw new Win32Exception(Marshal.GetLastWin32Error());
            return (flags & 1) != 0;
        }

        [StructLayout(LayoutKind.Sequential)] private struct SecurityAttributes { public int Size; public IntPtr Descriptor; public bool Inherit; }
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)]
        private struct StartupInfo
        {
            public int Size; public string Reserved, Desktop, Title;
            public int X, Y, XSize, YSize, XChars, YChars, Fill, Flags;
            public short Show, ReservedCount; public IntPtr ReservedBytes, Input, Output, Error;
        }
        [StructLayout(LayoutKind.Sequential)] private struct StartupInfoEx { public StartupInfo Info; public IntPtr Attributes; }
        [StructLayout(LayoutKind.Sequential)] private struct ProcessInfo { public IntPtr Process, Thread; public uint ProcessId, ThreadId; }
        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool GetHandleInformation(IntPtr handle, out uint flags);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)] private static extern IntPtr CreateEventW(ref SecurityAttributes security, bool manual, bool initial, string name);
        [DllImport("kernel32.dll")] private static extern bool SetEvent(IntPtr handle);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CreateProcessW(string application, StringBuilder command, IntPtr processAttributes, IntPtr threadAttributes,
            bool inherit, uint flags, IntPtr environment, string directory, ref StartupInfoEx startup, out ProcessInfo process);
        [DllImport("kernel32.dll")] private static extern uint WaitForSingleObject(IntPtr handle, uint timeout);
        [DllImport("kernel32.dll")] private static extern bool TerminateProcess(IntPtr handle, uint code);
        [DllImport("kernel32.dll")] private static extern bool GetExitCodeProcess(IntPtr handle, out uint code);
        [DllImport("kernel32.dll")] private static extern bool CloseHandle(IntPtr handle);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)] private static extern bool CreateHardLinkW(string link, string target, IntPtr security);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern SafeFileHandle CreateFileW(string path, uint access, uint share, IntPtr security, uint creation, uint flags, IntPtr template);
    }
}

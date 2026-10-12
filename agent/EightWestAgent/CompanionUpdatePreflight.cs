using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Threading;

namespace EightWest.Agent
{
    // Graceful application lifecycle only. No stage, task, service, ACL, profile or
    // privilege changes before Windows Installer costing.
    internal static class CompanionUpdatePreflight
    {
        internal static long Now => unchecked((long)GetTickCount64());
        internal static bool HasTime(long deadline) => deadline > Now;
        internal static bool Admits(CompanionUpdateSession.Identity caller, bool administrator, CompanionUpdateSession.Identity target) =>
            target != null && target.Ordinary && (caller.User == "S-1-5-18"
            || (caller.Elevated && administrator) || (caller.Ordinary && caller.Same(target)));
        internal static int Run()
        {
            var deadline = Now + 45000;
            var targets = new Dictionary<string, CompanionUpdateSession.Target>(StringComparer.Ordinal);
            var children = new List<CompanionUpdateSession.Child>();
            string imagePath = null;
            try
            {
                var caller = CompanionUpdateSession.CurrentIdentity();
                var administrator = CompanionUpdateSession.CurrentIsAdministrator();
                using (var self = Process.GetCurrentProcess()) imagePath = Path.GetFullPath(self.MainModule.FileName);
                for (var path = imagePath; !String.IsNullOrEmpty(path); path = Path.GetDirectoryName(path))
                    if (CompanionUpdateSession.IsReparse(path)) throw new IOException("Installer helper image has a reparse path.");
                // MSI owns this image. Our lease prevents write/delete only while
                // this process/handle lives; it does not control later MSI cleanup.
                using (var image = new FileStream(imagePath, FileMode.Open, FileAccess.Read, FileShare.Read))
                {
                    var imageHash = Hash(image);
                    while (HasTime(deadline))
                    {
                        foreach (var process in Process.GetProcessesByName("WestyDesktop"))
                        using (process)
                        {
                            CompanionUpdateSession.Target target;
                            try { target = CompanionUpdateSession.Target.Open(process.Id); }
                            catch (System.ComponentModel.Win32Exception) { if (process.HasExited) continue; throw; }
                            if (!CompanionUpdateShutdown.IsInstalled(target.Path) || target.Exited) { target.Dispose(); continue; }
                            var key = target.Pid + ":" + target.Creation;
                            if (targets.ContainsKey(key)) { target.Dispose(); continue; }
                            if (targets.Count >= 32 || !Admits(caller, administrator, target.User))
                            { target.Dispose(); throw new InvalidOperationException("Installer caller cannot deliver exact Companion-user lifecycle exit."); }
                            targets.Add(key, target);
                            if (!HasTime(deadline)) throw new TimeoutException("Pre-cost exit deadline expired before delivery.");
                            if (CompanionUpdateShutdown.TrySignal(target, () => HasTime(deadline))) continue;
                            if (caller.Same(target.User))
                            {
                                if (!CompanionUpdateTray.Close(target, deadline, true)) throw new InvalidOperationException("Exact caller tray exit was not confirmed.");
                            }
                            else
                            {
                                if (!HasTime(deadline) || Hash(image) != imageHash) throw new InvalidOperationException("Installer helper image/deadline changed before delivery.");
                                // The target token must already be able to read/execute
                                // MSI's image. A denial is an actual dependency failure.
                                var child = CompanionUpdateSession.LaunchCurrentImage(imagePath, target, deadline, imageHash, caller, administrator);
                                children.Add(child); // retain any created process BEFORE inspecting its result
                                if (!CompanionUpdateSession.ReadIdentity(child.Handle).Same(target.User))
                                    throw new InvalidOperationException("Created pre-cost helper identity differs from retained Companion.");
                            }
                        }
                        foreach (var child in children)
                            if (child.Exited && child.ExitCode != 0) throw new InvalidOperationException("Exact-user pre-cost helper failed (" + child.ExitCode + ").");
                        if (targets.Values.All(t => t.Exited) && children.All(c => c.Exited))
                        {
                            Thread.Sleep(100);
                            if (HasTime(deadline) && !CompanionUpdateShutdown.HasInstalledProcess())
                            { Console.WriteLine("Companion pre-cost exit confirmed."); return 0; }
                        }
                        Thread.Sleep(50);
                    }
                    throw new TimeoutException("Companion pre-cost exit is unconfirmed after the shared deadline.");
                }
            }
            catch (Exception error)
            { Console.Error.WriteLine("Companion pre-cost exit failed: " + error.Message); return 41; }
            finally
            {
                foreach (var child in children)
                {
                    if (!child.Exited) Console.Error.WriteLine("Pre-cost helper outcome UNKNOWN; retained process " + child.Pid + ", MSI-owned image " + imagePath + ". No termination or MSI image cleanup requested.");
                    child.Dispose();
                }
                foreach (var target in targets.Values) target.Dispose();
            }
        }
        internal static string Hash(Stream image)
        {
            image.Position = 0;
            using (var sha = SHA256.Create()) return BitConverter.ToString(sha.ComputeHash(image)).Replace("-", "").ToLowerInvariant();
        }
        internal static bool MatchesOwnImage(string expected)
        {
            if (expected == null || expected.Length != 64 || expected.Any(c => !((c >= '0' && c <= '9') || (c >= 'a' && c <= 'f')))) return false;
            using (var self = Process.GetCurrentProcess())
            using (var image = new FileStream(self.MainModule.FileName, FileMode.Open, FileAccess.Read, FileShare.Read)) return Hash(image) == expected;
        }
        [DllImport("kernel32.dll")] private static extern ulong GetTickCount64();
    }
}

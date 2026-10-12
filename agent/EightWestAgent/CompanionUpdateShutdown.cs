using EightWest.Desktop;
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Threading;

namespace EightWest.Agent
{
    internal static class CompanionUpdateShutdown
    {
        internal static string[] InstalledPaths() => new[] {
            Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles),
            Environment.GetFolderPath(Environment.SpecialFolder.ProgramFilesX86)
        }.Where(p => !String.IsNullOrEmpty(p)).Select(p => Path.Combine(p, "8 West IT", "Agent", "Westy", "WestyDesktop.exe"))
          .Distinct(StringComparer.OrdinalIgnoreCase).ToArray();

        internal static bool IsInstalled(string path) => InstalledPaths().Contains(path, StringComparer.OrdinalIgnoreCase)
            && !HasReparseAncestor(path);
        private static bool HasReparseAncestor(string path)
        {
            for (var current = path; !String.IsNullOrEmpty(current); current = Path.GetDirectoryName(current))
                if (CompanionUpdateSession.IsReparse(current)) return true;
            return false;
        }
        internal static int Run()
        {
            var clock = Stopwatch.StartNew();
            var targets = new Dictionary<string, CompanionUpdateSession.Target>(StringComparer.Ordinal);
            var children = new List<CompanionUpdateSession.Child>();
            var stages = new List<CompanionUpdateSession.ImageStage>();
            try
            {
                if (CompanionUpdateSession.CurrentIdentity().User != "S-1-5-18")
                    throw new InvalidOperationException("Installer lifecycle orchestration requires its SYSTEM custom action.");
                var deadline = DateTime.UtcNow.AddSeconds(45).Ticks;
                while (clock.ElapsedMilliseconds < 45000)
                {
                    foreach (var process in Process.GetProcessesByName("WestyDesktop"))
                    using (process)
                    {
                        CompanionUpdateSession.Target target;
                        try { target = CompanionUpdateSession.Target.Open(process.Id); }
                        catch (System.ComponentModel.Win32Exception) { if (process.HasExited) continue; throw; }
                        if (!IsInstalled(target.Path)) { target.Dispose(); continue; }
                        var key = target.Pid + ":" + target.Creation;
                        if (targets.ContainsKey(key)) { target.Dispose(); continue; }
                        if (targets.Count >= 32 || !target.User.Ordinary) { target.Dispose(); throw new InvalidOperationException("Installed Companion session cannot be admitted for ordinary-user exit."); }
                        targets.Add(key, target);
                        if (TrySignal(target)) continue;
                        // A separate protected copy allows the exact user to execute
                        // the incoming MSI helper without installed dependencies.
                        var stage = new CompanionUpdateSession.ImageStage(new[] { target.User });
                        stages.Add(stage);
                        children.Add(stage.Launch(target, deadline));
                    }
                    foreach (var child in children)
                        if (child.Exited && child.ExitCode != 0)
                            throw new InvalidOperationException("Ordinary-user Companion exit helper failed (" + child.ExitCode + ").");
                    if (targets.Values.All(t => t.Exited) && children.All(c => c.Exited))
                    {
                        // Rescan after confirmed exits; an instance launched during
                        // maintenance must also finish before files can be replaced.
                        Thread.Sleep(100);
                        if (!HasInstalledProcess()) { Console.WriteLine("Installed Companion exit confirmed."); return 0; }
                    }
                    Thread.Sleep(50);
                }
                throw new TimeoutException("Companion exit could not be confirmed within 45 seconds; installed files have not been changed by this helper.");
            }
            catch (Exception error)
            { Console.Error.WriteLine("Companion maintenance close failed: " + error.Message); return 41; }
            finally
            {
                foreach (var stage in stages) stage.Dispose();
                foreach (var target in targets.Values) target.Dispose();
            }
        }
        internal static bool HasInstalledProcess()
        {
            foreach (var process in Process.GetProcessesByName("WestyDesktop"))
            using (process)
            {
                CompanionUpdateSession.Target target;
                try { target = CompanionUpdateSession.Target.Open(process.Id); }
                catch (System.ComponentModel.Win32Exception) { if (process.HasExited) continue; throw; }
                using (target) if (IsInstalled(target.Path) && !target.Exited) return true;
            }
            return false;
        }
        internal static bool TrySignal(CompanionUpdateSession.Target target, Func<bool> available = null)
        {
            try
            {
                using (var signal = EventWaitHandle.OpenExisting(CompanionUpdateSignal.Name(target.Pid, target.Creation),
                    EventWaitHandleRights.Modify | EventWaitHandleRights.ReadPermissions | EventWaitHandleRights.Synchronize))
                {
                    if (!target.StillOwned() || !CompanionUpdateSignal.HasExactAccess(signal, new SecurityIdentifier(target.User.User))) return false;
                    if (available != null && !available()) return false;
                    signal.Set(); return true;
                }
            }
            catch (WaitHandleCannotBeOpenedException) { return false; }
            catch (UnauthorizedAccessException) { return false; }
        }
    }
}

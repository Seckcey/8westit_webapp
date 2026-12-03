using System;
using System.IO;
using System.Linq;
using System.Xml;

namespace EightWest.Agent.Tests
{
    internal static class UpdateTaskTests
    {
        internal static void Run(Action<bool, string> check)
        {
            var msi = Path.Combine(WindowsPackageUpdate.CacheRoot, "milepost-package-" + new string('a', 64) + "-" + new string('b', 32), "download.msi");
            check(SystemTask.KnownName("EightWestAgentUpdate") && SystemTask.KnownName("EightWestAgentSelfHeal")
                && !SystemTask.KnownName(null) && !SystemTask.KnownName("other") && !SystemTask.KnownName(@"\EightWestAgentUpdate"), "H3 only the two task names");
            var when = DateTime.UtcNow;
            var info = new TaskInfo { Exists = true, State = SchedulerState.Ready, LastRunUtc = when, LastResult = 1603 };
            check(Updater.HasFinishedResult(info, true, when) && !Updater.HasFinishedResult(info, false, when)
                && !Updater.HasFinishedResult(info, true, when.AddTicks(1)), "H3 receipt needs the matching definition and a fresh run");
            info.State = SchedulerState.Running;
            check(!Updater.HasFinishedResult(info, true, when), "H3 running task has no exit receipt");
            info.State = SchedulerState.Ready; info.LastResult = 0x41303;
            check(!Updater.HasFinishedResult(info, true, when), "H3 never-run task has no exit receipt");
            foreach (bool update in new[] { true, false })
            {
                var doc = new XmlDocument();
                doc.LoadXml(update ? Updater.BuildUpgradeTaskXml(msi) : SelfHeal.BuildTaskXml());
                var names = new XmlNamespaceManager(doc.NameTable);
                names.AddNamespace("t", "http://schemas.microsoft.com/windows/2004/02/mit/task");
                string Value(string xpath) => doc.SelectSingleNode("/t:Task/" + xpath, names)?.InnerText;
                var actions = doc.SelectNodes("/t:Task/t:Actions/*", names).Cast<XmlElement>().ToArray();
                var commands = update ? new[] { "msiexec.exe" } : new[] { "net.exe", "net.exe" };
                var arguments = update ? new[] { "/i \"" + msi + "\" /qn /norestart" } : new[] { "stop EightWestAgent", "start EightWestAgent" };
                check(actions.Length == commands.Length && actions.All(x => x.LocalName == "Exec")
                    && actions.Select(x => x["Command"].InnerText).SequenceEqual(commands.Select(c => Path.Combine(Environment.SystemDirectory, c)))
                    && actions.Select(x => x["Arguments"].InnerText).SequenceEqual(arguments), "H3 exact ordered actions");
                check(new[] { "DisallowStartIfOnBatteries", "StopIfGoingOnBatteries", "RunOnlyIfIdle", "RunOnlyIfNetworkAvailable" }
                    .All(k => Value("t:Settings/t:" + k) == "false"), "H3 runs on battery, when busy or offline");
                check(Value("t:Principals/t:Principal/t:UserId") == "S-1-5-18" && Value("t:Principals/t:Principal/t:RunLevel") == "HighestAvailable"
                    && Value("t:Settings/t:AllowStartOnDemand") == "true" && Value("t:Settings/t:ExecutionTimeLimit") == "PT1H"
                    && Value("t:Triggers") == null, "H3 on-demand SYSTEM task");
            }
            foreach (var invalid in new[] { msi.Replace("download", "\"download"), Path.Combine(Path.GetTempPath(), "download.msi"),
                msi.Replace("InstallerCache", "InstallerCacheOther"), Path.Combine(WindowsPackageUpdate.CacheRoot, "..", "download.msi") })
            {
                try { Updater.BuildUpgradeTaskXml(invalid); check(false, "H3 refused path"); }
                catch (ArgumentException) { check(true, "H3 refused path"); }
            }
            foreach (var name in new[] { SystemTask.Heal, SystemTask.Update })
            foreach (var state in new[] { SchedulerState.Queued, SchedulerState.Running, SchedulerState.Ready })
            foreach (bool system in new[] { true, false })
            {
                var definition = Updater.BuildUpgradeTaskXml(msi).Replace("msiexec.exe", "cmd.exe");
                var previous = new TaskInfo { Exists = true, State = state,
                    Definition = system ? definition : definition.Replace("S-1-5-18", "S-1-5-21-1-2-3-1001") };
                bool busy = state != SchedulerState.Ready;
                var calls = new System.Collections.Generic.List<string>();
                bool allowed = SystemTask.MakeRoom(name, previous, () => calls.Add("stop"), () => calls.Add("delete"), out var reason);
                check(allowed == !(busy && system) && previous.ActiveSystemTask == (busy && system)
                    && string.Join(",", calls) == (busy && system ? "" : busy ? "stop,delete" : "delete"),
                    "H3 registration respects the principal and state: " + name + " " + state + " SYSTEM=" + system);
                if (!system)
                {
                    check(!SystemTask.MakeRoom(name, previous, () => {}, () => throw new IOException(), out reason)
                        && reason.Contains("could not be removed"), "H3 failed foreign task removal refuses registration");
                    int deletes = 0;
                    previous.LastRunUtc = when;
                    PackageCache.RemoveFinishedTask(name, _ => previous, _ => { deletes++; return true; });
                    check(deletes == 0, "H3 foreign history cannot count as a finished service task");
                }
            }
            var temp = Path.GetTempFileName();
            try
            {
                using (WindowsPackageUpdate.HoldFile(temp))
                {
                    try { using (File.Open(temp, FileMode.Open, FileAccess.Write, FileShare.ReadWrite | FileShare.Delete)) { } check(false, "H3 refused writer"); }
                    catch (IOException) { check(true, "H3 refused writer"); }
                    try { File.Delete(temp); check(false, "H3 refused deletion"); }
                    catch (IOException) { check(true, "H3 refused deletion"); }
                }
            }
            finally { File.Delete(temp); }
        }
    }
}

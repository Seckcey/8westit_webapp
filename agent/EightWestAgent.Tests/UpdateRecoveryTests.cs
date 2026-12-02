using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Runtime.InteropServices;

namespace EightWest.Agent.Tests
{
    internal static class UpdateRecoveryTests
    {
        internal static void Run(Action<bool, string> check)
        {
            var now = DateTime.UtcNow;
            var dir = Path.Combine(WindowsPackageUpdate.CacheRoot, "milepost-package-" + new string('a', 64) + "-" + new string('b', 32));
            var definition = Updater.BuildUpgradeTaskXml(Path.Combine(dir, "download.msi"));
            foreach (var scenario in new[] { "receipt unavailable", "different receipt", "rollback", "requires restart", "no launch",
                "old task", "bad definition", "wrong directory", "bad time", "future time", "bad target", "no task", "never ran",
                "older run", "queued", "running", "unknown state", "expired running", "expired queued", "query error", "expired query error", "cannot delete task" })
            {
                bool expired = scenario.StartsWith("expired");
                var when = expired ? now.AddDays(-1) : now.AddDays(-1).AddTicks(1);
                var state = new AgentState { LastUpdateAttemptVersion = Worker.Version, LastUpdateAttemptAtUtc = when.ToString("o"),
                    LaunchedUpdateDirectory = dir, RepairSourceDirectory = "previous" };
                int writes = 0, removed = 0, queried = 0, mediaRemoved = 0;
                var info = new TaskInfo { Exists = true, State = SchedulerState.Ready, LastRunUtc = when, Definition = definition };
                switch (scenario)
                {
                    case "no launch": state.LaunchedUpdateDirectory = ""; break;
                    case "wrong directory":
                        state.LaunchedUpdateDirectory = Path.GetTempPath().TrimEnd(Path.DirectorySeparatorChar);
                        info.Definition = definition.Replace(dir, state.LaunchedUpdateDirectory);
                        break;
                    case "bad time": state.LastUpdateAttemptAtUtc = "yesterday"; break;
                    case "future time": state.LastUpdateAttemptAtUtc = now.AddDays(2).ToString("o"); break;
                    case "bad target": state.LastUpdateAttemptVersion = "unreadable"; break;
                    case "old task": info.Definition = definition.Replace("msiexec.exe", "cmd.exe"); break;
                    case "bad definition": info.Definition = "<unexpected"; break;
                    case "no task": info.Exists = false; break;
                    case "never ran": info.LastResult = 0x41303; break;
                    case "older run": info.LastRunUtc = when.AddSeconds(-1); break;
                    case "queued": case "expired queued": info.State = SchedulerState.Queued; break;
                    case "running": case "expired running": info.State = SchedulerState.Running; break;
                    case "unknown state": info.State = SchedulerState.Unknown; break;
                    case "rollback": case "requires restart":
                        state.LastUpdateAttemptVersion = "99.9.9";
                        info.LastResult = scenario == "rollback" ? 1603 : 3010;
                        break;
                }
                var logs = new List<string>();
                var sink = Log.SinkForTests;
                Log.SinkForTests = (level, message) => logs.Add(message);
                bool pending;
                try
                {
                    pending = Updater.Reconcile(state, now, _ => {
                        queried++;
                        if (scenario.EndsWith("query error")) throw new COMException();
                        return info;
                    }, (target, stamp, code) => { writes++; return scenario != "receipt unavailable" && scenario != "different receipt"; },
                    _ => { removed++; return scenario != "cannot delete task"; }, path => {
                        if (path != dir) throw new InvalidOperationException("Unexpected media path");
                        mediaRemoved++;
                    });
                }
                finally { Log.SinkForTests = sink; }
                bool wait = scenario == "queued" || scenario == "running" || scenario == "query error";
                bool finished = scenario == "receipt unavailable" || scenario == "different receipt" || scenario == "rollback"
                    || scenario == "requires restart" || scenario == "cannot delete task";
                bool promoted = finished && scenario != "rollback" && scenario != "requires restart";
                check(pending == wait && state.LaunchedUpdateDirectory == (wait ? dir : "") && writes == (finished ? 1 : 0)
                    && removed == (finished ? 1 : 0) && mediaRemoved == (scenario == "rollback" ? 1 : 0)
                    && state.RepairSourceDirectory == (promoted ? dir : "previous")
                    && (!(scenario == "no launch" || scenario == "wrong directory" || scenario == "bad time" || scenario == "bad target" || scenario == "future time") || queried == 0)
                    && (!(scenario == "wrong directory" || scenario.StartsWith("bad ") || scenario == "future time" || expired) || logs.Count > 0),
                    "H3 reconcile " + scenario + " (pending=" + pending + ", receipts=" + writes + ", task deletes=" + removed + ")");
            }
            var receipt = Path.Combine(AgentState.StorageDirectoryOverrideForTests, "immutable.exit");
            check(CompanionUpdateResult.WriteOnce(receipt, 0, _ => true), "H3 first receipt is published");
            var stampUtc = DateTime.UtcNow.AddDays(-2);
            File.SetLastWriteTimeUtc(receipt, stampUtc);
            var originalTime = File.GetLastWriteTimeUtc(receipt);
            foreach (var code in new[] { 1603, 0 })
                CompanionUpdateResult.WriteOnce(receipt, code, _ => true);
            check(File.ReadAllText(receipt) == "0\r\n" && File.GetLastWriteTimeUtc(receipt) == originalTime
                && Directory.GetFiles(Path.GetDirectoryName(receipt), "immutable.exit*").Length == 1, "H3 existing receipt is never rewritten or duplicated");
            var storage = AgentState.StorageDirectoryOverrideForTests;
            try
            {
                AgentState.StorageDirectoryOverrideForTests = receipt;
                var broken = new AgentState { LaunchedUpdateDirectory = "bad path" };
                check(!Updater.Reconcile(broken, now) && broken.LaunchedUpdateDirectory == "", "H3 clears a corrupt launch in memory when state storage also fails");
            }
            finally { AgentState.StorageDirectoryOverrideForTests = storage; }
            File.Delete(receipt);
            var publications = new[] { 0, 1603 }.AsParallel().WithDegreeOfParallelism(2)
                .Select(code => CompanionUpdateResult.WriteOnce(receipt, code, _ => true)).ToArray();
            check(publications.Count(won => won) == 1 && new[] { "0\r\n", "1603\r\n" }.Contains(File.ReadAllText(receipt))
                && Directory.GetFiles(storage, "immutable.exit*").Length == 1, "H3 concurrent writers publish one complete receipt");
            File.Delete(receipt);
            StartDeadline(check);
            CheckReplacedImage(check);
            foreach (int length in new[] { 65535, 65536, 65537 })
            {
                using (var output = new MemoryStream())
                using (var input = new MemoryStream(new byte[length]))
                {
                    bool accepted = true;
                    try { WindowsPackageUpdate.CopyDownload(input, output, 65536, System.Threading.CancellationToken.None); }
                    catch (UpdateFailure failure) when (failure.Message == UpdateFailure.Bytes) { accepted = false; }
                    check(accepted == (length == 65536) && output.Length == Math.Min(length, 65536),
                        "H2 headerless download checks the declared byte limit before writing, length " + length);
                }
            }
            check(!UpdateFailure.Explain(new System.Net.WebException("https://example.invalid/?credential=private")).Contains("private"),
                "H2 download diagnostics exclude the URL and its query");
            foreach (var state in new[] { SchedulerState.Running, SchedulerState.Ready, SchedulerState.Queued })
            {
                int removed = 0;
                PackageCache.RemoveFinishedTask(SystemTask.Heal, _ => new TaskInfo { Exists = true, State = state,
                    LastRunUtc = now, Definition = SelfHeal.BuildTaskXml() }, _ => { removed++; return true; });
                check(removed == (state == SchedulerState.Ready ? 1 : 0), "H3 finished self-heal cleanup in state " + state);
            }
        }

        private static void CheckReplacedImage(Action<bool, string> check)
        {
            var scratch = Directory.CreateDirectory(Path.Combine(AgentState.StorageDirectoryOverrideForTests, "image"));
            try
            {
                var image = Path.Combine(scratch.FullName, "probe.exe");
                File.Copy(Assembly.GetExecutingAssembly().Location, image);
                foreach (var name in new[] { "EightWestAgent.exe", "SharpSnmpLib.dll" })
                    File.Copy(Path.Combine(AppDomain.CurrentDomain.BaseDirectory, name), Path.Combine(scratch.FullName, name));
                using (var child = Process.Start(new ProcessStartInfo(image, "--replaced-service-image") {
                    UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true }))
                {
                    if (!child.WaitForExit(10000)) { child.Kill(); child.WaitForExit(); throw new TimeoutException("Version probe"); }
                    check(child.ExitCode == 0, "H3 self-heal reads the replacement of its own running image. " + child.StandardOutput.ReadToEnd().Trim());
                }
            }
            finally { scratch.Delete(true); }
        }

        internal static int ReplacedImageChild()
        {
            var path = Assembly.GetExecutingAssembly().Location;
            var original = SelfHeal.OnDiskVersion(path);
            var replacement = typeof(Worker).Assembly.Location;
            var expected = AssemblyName.GetAssemblyName(replacement).Version;
            File.Move(path, path + ".running");
            File.Copy(replacement, path);
            var actual = SelfHeal.OnDiskVersion(path);
            Console.WriteLine("Before=" + original + ", after=" + actual + ", expected=" + expected);
            return original != expected && actual == expected ? 0 : 1;
        }

        private static void StartDeadline(Action<bool, string> check)
        {
            var submitted = DateTime.UtcNow;
            foreach (string scenario in new[] { "always queued", "cancelled in queue", "running at deadline", "running on recheck", "finished at deadline", "started before cancellation",
                "stale run", "never ran", "query unavailable", "recovered query" })
            {
                var elapsed = TimeSpan.Zero;
                int stops = 0, deletes = 0, finalReads = 0;
                var info = new TaskInfo { Exists = true, State = SchedulerState.Queued, LastResult = 0x41303 };
                TaskInfo Read()
                {
                    if (scenario == "query unavailable" || (scenario == "recovered query" && elapsed < TimeSpan.FromMinutes(2))) throw new COMException();
                    if (elapsed >= TimeSpan.FromMinutes(2))
                    {
                        finalReads++;
                        if (scenario == "running on recheck" && finalReads == 2) info.State = SchedulerState.Running;
                        if (scenario == "running at deadline" || scenario == "recovered query") info.State = SchedulerState.Running;
                        if (scenario == "finished at deadline" || scenario == "stale run" || scenario == "never ran")
                        {
                            info.State = SchedulerState.Ready;
                            info.LastResult = scenario == "never ran" ? 0x41303 : 0;
                            info.LastRunUtc = scenario == "stale run" ? submitted.AddMinutes(-1) : submitted;
                        }
                    }
                    return info;
                }
                bool started = SystemTask.WaitForStart(submitted, Read, () => {
                    stops++;
                    info.State = scenario == "started before cancellation" ? SchedulerState.Running : SchedulerState.Ready;
                    if (scenario == "cancelled in queue") { info.LastRunUtc = submitted; info.LastResult = 0x41306; }
                }, () => deletes++, () => elapsed, delay => elapsed += delay);
                bool expected = scenario == "running at deadline" || scenario == "running on recheck" || scenario == "finished at deadline"
                    || scenario == "started before cancellation" || scenario == "recovered query";
                check(started == expected && elapsed == TimeSpan.FromMinutes(2) && (expected || scenario == "query unavailable" ? deletes == 0 : deletes == 1)
                    && stops == (scenario == "always queued" || scenario == "cancelled in queue" || scenario == "started before cancellation" ? 1 : 0),
                    "H3 Scheduler " + scenario + " (elapsed=" + elapsed + ", stopped=" + stops + ", deleted=" + deletes + ")");
            }
        }
    }
}

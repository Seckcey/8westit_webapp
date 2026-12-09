using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Reflection;
using System.Threading;
using System.Web.Script.Serialization;

namespace EightWest.Agent.Tests
{
    internal static class RustDeskInboundWatchTests
    {
        private static readonly (int Pid, long StartedUtcTicks) Service = (10, 100L);
        private static readonly (int Pid, long StartedUtcTicks) Connection = (20, 200L);

        private sealed class Fixture
        {
            internal readonly DateTime Start = new DateTime(2026, 1, 1, 0, 0, 0, DateTimeKind.Utc);
            internal DateTime Now;
            internal TimeSpan Elapsed;
            internal readonly HashSet<(int Pid, long StartedUtcTicks)> Processes =
                new HashSet<(int, long)> { Service };
            internal Func<HashSet<(int Pid, long StartedUtcTicks)>> Snapshot;
            internal int Probes, Saves;
            internal Func<RustDeskSessionObservation> Probe = () => RustDeskSessionObservation.Clear;
            internal AgentState State = new AgentState();
            internal RustDeskInboundWatch Watch;

            internal Fixture()
            {
                Now = Start;
                Snapshot = () => new HashSet<(int, long)>(Processes);
                Restart();
            }

            internal void Restart(Action<RustDeskInboundLedger> save = null)
            {
                Watch = new RustDeskInboundWatch(State, () => Now, () => Elapsed, () => Snapshot(), pids =>
                {
                    Probes++;
                    foreach (var process in Processes) pids.Add(process.Pid);
                    return Probe();
                }, save ?? (_ => Saves++));
            }

            internal void Advance(int seconds = 5)
            {
                Now = Now.AddSeconds(seconds);
                Elapsed += TimeSpan.FromSeconds(seconds);
            }

            internal void Next(RustDeskSessionObservation result)
            {
                Advance();
                if (result == RustDeskSessionObservation.Session) Processes.Add(Connection);
                else Processes.Remove(Connection);
                Probe = () => result;
                Watch.Tick();
            }
        }

        internal static void Run(Action<bool, string> check)
        {
            check(RustDeskManager.ClassifySessionCommandLine("rustdesk.exe --CM") == RustDeskSessionObservation.Session,
                "an inbound connection manager is a session observation");
            check(RustDeskManager.ClassifySessionCommandLine("rustdesk.exe --service") == RustDeskSessionObservation.Clear,
                "the unattended service alone is clear");
            check(RustDeskManager.ClassifySessionCommandLine(null) == RustDeskSessionObservation.Unknown
                && RustDeskManager.ClassifySessionCommandLine("  ") == RustDeskSessionObservation.Unknown,
                "an unreadable command line is unknown");

            var f = new Fixture();
            f.Processes.Clear();
            f.Watch.Tick();
            check(f.Probes == 0 && f.State.RustDeskInbound.Intervals.Count == 0,
                "an absent installation skips the session probe and leaves the watch clean");
            f.Processes.Add(Service);
            f.Next(RustDeskSessionObservation.Session);
            var session = f.State.RustDeskInbound.Intervals.Single();
            check(session.Kind == "session" && session.StartUtcTicks == f.Start.Ticks && session.EndUtcTicks == null,
                "a detected session covers the time since the last clear sample");
            f.Next(RustDeskSessionObservation.Session);
            f.Next(RustDeskSessionObservation.Clear);
            check(f.State.RustDeskInbound.Intervals.Count == 1 && session.EndUtcTicks == f.Now.Ticks,
                "successive positive samples stay in one session until a clear sample closes it");
            var lastGood = f.Now;
            f.Advance();
            f.Processes.Add(Connection);
            f.Probe = () => throw new IOException();
            f.Watch.Tick();
            var failed = f.State.RustDeskInbound.Intervals.First();
            check(failed.Kind == "unknown" && failed.StartUtcTicks == lastGood.Ticks && failed.EndUtcTicks == null,
                "a failed probe leaves uncertainty open from the last completed observation");
            f.Next(RustDeskSessionObservation.Clear);
            check(failed.EndUtcTicks == f.Now.Ticks, "a successful probe closes the unknown interval");

            var bounded = new Fixture();
            for (int n = 0; n < 20; n++)
            {
                bounded.Next(RustDeskSessionObservation.Clear);
                bounded.Next(RustDeskSessionObservation.Session);
                bounded.Next(RustDeskSessionObservation.Clear);
            }
            var history = bounded.State.RustDeskInbound;
            check(history.Intervals.Count == 20 && !history.Truncated, "twenty distinct sessions fit without truncation");
            bounded.Next(RustDeskSessionObservation.Clear);
            var beforeSession = bounded.Now;
            bounded.Next(RustDeskSessionObservation.Session);
            check(history.Intervals.Count == 20 && history.Truncated
                && history.Intervals.First().StartUtcTicks == beforeSession.Ticks
                && history.Intervals.Last().StartUtcTicks == bounded.Start.AddSeconds(20).Ticks
                && history.Intervals.SequenceEqual(history.Intervals.OrderByDescending(i => i.StartUtcTicks)),
                "the twenty-first session evicts the oldest and keeps newest-first order");
            var truncated = Report(bounded);
            check((bool)truncated["truncated"] && Intervals(truncated).Length == 20,
                "the bounded list and truncation flag reach the wire together");
            history.Add("gap", bounded.Start.Ticks, bounded.Now.Ticks);
            check(history.WatchStartUtcTicks > bounded.Now.Ticks && (int)Report(bounded)["watch_age_secs"] == 0,
                "a discarded gap that spans newer sessions cannot turn into clean coverage");

            var stable = new Fixture();
            for (int n = 0; n < 11; n++) stable.Next(RustDeskSessionObservation.Clear);
            check(stable.Saves == 1 && stable.State.RustDeskInbound.LastAliveUtcTicks == stable.Start.Ticks,
                "a stable watch makes no extra writes during the first minute");
            stable.Next(RustDeskSessionObservation.Clear);
            check(stable.Saves == 2 && stable.State.RustDeskInbound.LastAliveUtcTicks == stable.Now.Ticks,
                "one minute of observation advances the durable liveness stamp");

            RestartFromDisk(check);
            ProcessIdentityCache(check);
            ClockAndCadence(check);
            ServiceLoop(check);
            TimedOutProbe(check);
            Heartbeat(check);
            HeartbeatDuringProbe(check);
        }

        private static void ServiceLoop(Action<bool, string> check)
        {
            var f = new Fixture();
            f.Watch.Tick();
            var samples = new List<TimeSpan>();
            f.Snapshot = () =>
            {
                samples.Add(f.Elapsed);
                f.Advance(2);
                return new HashSet<(int, long)>(f.Processes);
            };
            f.Watch.Run(delay =>
            {
                f.Elapsed += delay;
                f.Now += delay;
                return samples.Count >= 3;
            });
            check(samples.SequenceEqual(new[] { TimeSpan.Zero, TimeSpan.FromSeconds(5), TimeSpan.FromSeconds(10) })
                && f.Probes == 1,
                "the service loop samples identities immediately and every five seconds including snapshot time, then honors stop");
        }

        private static void ProcessIdentityCache(Action<bool, string> check)
        {
            var f = new Fixture();
            f.Watch.Tick();
            f.Next(RustDeskSessionObservation.Clear);
            check(f.Probes == 1 && f.Watch.Ledger.OpenInterval() == null,
                "an unchanged clear process set reuses its answer without another WMI query");
            f.Next(RustDeskSessionObservation.Session);
            check(f.Probes == 2 && f.Watch.Ledger.OpenInterval()?.Kind == "session",
                "a new process triggers a WMI query and records the detected session");
            f.Processes.Clear();
            f.Processes.Add(Connection);
            f.Processes.Add(Service);
            f.Next(RustDeskSessionObservation.Session);
            check(f.Probes == 2 && f.Watch.Ledger.OpenInterval()?.Kind == "session",
                "the same session process set reuses its answer regardless of enumeration order");
            f.Next(RustDeskSessionObservation.Clear);
            check(f.Probes == 3 && f.Watch.Ledger.OpenInterval() == null,
                "a vanished connection manager triggers a fresh classification of the remaining process");
            f.Processes.Remove(Service);
            f.Processes.Add((Service.Pid, Service.StartedUtcTicks + 1));
            f.Advance();
            f.Probe = () => RustDeskSessionObservation.Session;
            f.Watch.Tick();
            check(f.Probes == 4 && f.Watch.Ledger.OpenInterval()?.Kind == "session",
                "a reused PID with a different creation time invalidates the cached clear answer");

            var read = f.Snapshot;
            f.Snapshot = () => throw new UnauthorizedAccessException();
            f.Next(RustDeskSessionObservation.Clear);
            check(f.Probes == 4 && f.Watch.Ledger.OpenInterval()?.Kind == "unknown",
                "an unreadable process identity produces unknown");
            f.Snapshot = read;
            f.Next(RustDeskSessionObservation.Clear);
            check(f.Probes == 5 && f.Watch.Ledger.OpenInterval() == null,
                "the first readable snapshot after an identity failure must query WMI again");

            f.Processes.Add(Connection);
            f.Probe = () => RustDeskSessionObservation.Unknown;
            f.Watch.Tick();
            check(f.Watch.Ledger.OpenInterval()?.Kind == "unknown", "an inconclusive WMI answer stays unknown");
            f.Next(RustDeskSessionObservation.Session);
            check(f.Probes == 7 && f.Watch.Ledger.OpenInterval()?.Kind == "session",
                "an inconclusive WMI answer is retried even when the identities are unchanged");
            f.Processes.Clear();
            f.Next(RustDeskSessionObservation.Clear);
            check(f.Probes == 7 && f.Watch.Ledger.OpenInterval() == null,
                "a confirmed empty process table closes the session without WMI");

            var churn = new Fixture();
            churn.Probe = () =>
            {
                churn.Processes.Remove(Service);
                churn.Processes.Add((Service.Pid, Service.StartedUtcTicks + 1));
                return RustDeskSessionObservation.Clear;
            };
            churn.Watch.Tick();
            check(churn.Watch.Ledger.OpenInterval()?.Kind == "unknown",
                "replacement during a WMI query cannot attach a definite answer to the wrong process");
            churn.Next(RustDeskSessionObservation.Clear);
            check(churn.Probes == 2 && churn.Watch.Ledger.OpenInterval() == null,
                "the replacement gets its own fresh WMI answer on the next sample");

            var missingRow = new Fixture();
            missingRow.Snapshot = () => new HashSet<(int, long)> { Service, Connection };
            missingRow.Watch.Tick();
            check(missingRow.Watch.Ledger.OpenInterval()?.Kind == "unknown",
                "a WMI query that omits a snapshotted PID cannot establish clear");
            var extraRow = new Fixture();
            extraRow.Snapshot = () => new HashSet<(int, long)> { Service };
            extraRow.Processes.Add(Connection);
            extraRow.Probe = () => RustDeskSessionObservation.Session;
            extraRow.Watch.Tick();
            check(extraRow.Watch.Ledger.OpenInterval()?.Kind == "unknown",
                "a session from a transient extra WMI row cannot be cached for the remaining process");
        }

        private static void ClockAndCadence(Action<bool, string> check)
        {
            var f = new Fixture();
            f.Watch.Tick();
            f.Advance();
            f.Now = f.Now.AddSeconds(30);
            f.Watch.Tick();
            check(f.State.RustDeskInbound.Intervals.Count == 0, "a disagreement of exactly 30 seconds is within tolerance");
            var before = f.Now;
            f.Advance();
            f.Now = f.Now.AddMinutes(5);
            f.Watch.Tick();
            var jump = f.State.RustDeskInbound.Intervals.FirstOrDefault();
            check(jump != null && jump.Kind == "unknown" && jump.StartUtcTicks == before.Ticks && jump.EndUtcTicks == f.Now.Ticks,
                "a forward jump covers the whole uncertain span");
            check(f.State.RustDeskInbound.WatchStartUtcTicks >= f.Now.Ticks,
                "a forward correction cannot invent clean observation time");
            f.Advance();
            f.Now = f.Now.AddSeconds(20);
            f.Watch.Tick();
            check((int)Report(f)["watch_age_secs"] <= 5,
                "after a jump, older uptime cannot inflate the new coverage window");

            var back = new Fixture();
            back.Watch.Tick();
            back.Advance();
            back.Now = back.Now.AddMinutes(-2);
            back.Watch.Tick();
            var rollback = back.State.RustDeskInbound.Intervals.FirstOrDefault();
            check(rollback != null && rollback.Kind == "unknown" && rollback.StartUtcTicks == back.Now.Ticks
                && (rollback.EndUtcTicks ?? long.MaxValue) >= back.Start.Ticks
                && back.State.RustDeskInbound.WatchStartUtcTicks >= back.Start.Ticks,
                "a backward jump covers both clock readings without moving the watch start earlier");
            var uncertain = Report(back);
            check((int)uncertain["watch_age_secs"] == 0 && Intervals(uncertain).Any(i => i["end_age_secs"] == null),
                "the backward span stays open on the wire until the corrected clock catches up");

            var paused = new Fixture();
            paused.Watch.Tick();
            paused.Advance(90);
            paused.Watch.Tick();
            var gap = paused.State.RustDeskInbound.Intervals.FirstOrDefault();
            check(gap != null && gap.Kind == "gap" && gap.StartUtcTicks == paused.Start.Ticks && gap.EndUtcTicks == paused.Now.Ticks,
                "a suspended watcher reports the missed sample window even if both clocks advanced together");
        }

        private static void TimedOutProbe(Action<bool, string> check)
        {
            var f = new Fixture();
            f.Watch.Tick();
            f.Advance();
            f.Processes.Add(Connection);
            f.Probe = () => { f.Advance(6); return RustDeskSessionObservation.Clear; };
            f.Watch.Tick();
            check(f.State.RustDeskInbound.Intervals.Any(i => i.Kind == "unknown" && i.EndUtcTicks == null),
                "a clear result delivered after the five-second deadline is unknown");
            f.Next(RustDeskSessionObservation.Session);
            check(f.Probes == 3 && f.Watch.Ledger.OpenInterval()?.Kind == "session",
                "a late clear result cannot seed the cache for the next sample");

            var blocked = new Fixture();
            using (var release = new ManualResetEventSlim())
            using (var finished = new ManualResetEventSlim())
            {
                blocked.Probe = () =>
                {
                    release.Wait(TimeSpan.FromSeconds(12));
                    finished.Set();
                    return RustDeskSessionObservation.Clear;
                };
                try
                {
                    blocked.Watch.Tick();
                    blocked.Advance();
                    blocked.Watch.Tick();
                    check(blocked.Probes == 1 && !finished.IsSet
                        && blocked.State.RustDeskInbound.Intervals.Any(i => i.Kind == "unknown" && i.EndUtcTicks == null),
                        "a stalled probe times out and stays single-flight across the next tick");
                }
                finally { release.Set(); finished.Wait(TimeSpan.FromSeconds(2)); }
            }
        }

        // Use the same receipt builder as the HTTPS heartbeat, including the updating branch.
        // Round-trip its JSON to assert the actual member types and names.
        private static Dictionary<string, object> Report(Fixture f, bool updating = false)
        {
            var worker = new Worker();
            const BindingFlags flags = BindingFlags.Instance | BindingFlags.NonPublic;
            typeof(Worker).GetField("_state", flags).SetValue(worker, f.State);
            typeof(Worker).GetField("_inboundWatch", flags).SetValue(worker, f.Watch);
            var fields = (Dictionary<string, object>)typeof(Worker).GetMethod("BuildRustDeskHeartbeatFields", flags)
                .Invoke(worker, new object[] { RustDeskRuntimeSnapshot.Unavailable(), updating });
            var serializer = new JavaScriptSerializer();
            var status = (Dictionary<string, object>)serializer.DeserializeObject(serializer.Serialize(fields["rustdesk_status"]));
            return status.TryGetValue("inbound", out var inbound) ? (Dictionary<string, object>)inbound : null;
        }

        private static Dictionary<string, object>[] Intervals(Dictionary<string, object> report)
            => ((object[])report["intervals"]).Cast<Dictionary<string, object>>().ToArray();

        private static void HeartbeatDuringProbe(Action<bool, string> check)
        {
            var f = new Fixture();
            bool HasUnknownTail(Dictionary<string, object> report) => report != null
                && Intervals(report).Any(i => (string)i["kind"] == "unknown" && i["end_age_secs"] == null);

            // Build each receipt inside the fake query, before Tick can publish its result.
            Dictionary<string, object> first = null, fresh = null, jumped = null, overdue = null;
            f.Probe = () =>
            {
                first = Report(f);
                return RustDeskSessionObservation.Clear;
            };
            f.Watch.Tick();
            check(HasUnknownTail(first), "the first in-flight sample still needs an unknown tail");
            f.Advance();
            f.Processes.Add(Connection);
            f.Probe = () =>
            {
                fresh = Report(f);
                f.Now = f.Now.AddMinutes(1);
                jumped = Report(f);
                f.Now = f.Start + f.Elapsed;
                f.Advance(6);
                overdue = Report(f);
                return RustDeskSessionObservation.Session;
            };
            f.Watch.Tick();
            check(fresh != null && Intervals(fresh).Length == 0,
                "a fresh completed clear sample stays clear while the next probe is in flight");
            check(HasUnknownTail(jumped), "a clock jump still opens an unknown tail during an in-flight probe");
            check(HasUnknownTail(overdue), "an overdue sample still opens an unknown tail during an in-flight probe");
        }

        private static void OpenSessionAtCapacity(Action<bool, string> check)
        {
            Fixture FullHistory()
            {
                var f = new Fixture();
                for (int n = 0; n < 12; n++) f.Next(RustDeskSessionObservation.Clear);
                var history = f.Watch.Ledger;
                history.Add("session", f.Start.Ticks, f.Start.AddSeconds(1).Ticks);
                for (int n = 1; n <= 19; n++)
                    history.Add("gap", f.Start.AddSeconds(2 * n).Ticks, f.Start.AddSeconds(2 * n + 1).Ticks);
                history.Add("session", f.Start.AddSeconds(1).Ticks, null);
                return f;
            }
            bool SessionCoversWatch(Fixture f, Dictionary<string, object> report)
                => Intervals(report).Any(i => (string)i["kind"] == "session" && i["end_age_secs"] == null
                    && (int)i["start_age_secs"] == (int)(f.Now - f.Start).TotalSeconds);

            var copy = FullHistory();
            copy.Advance(11);
            var report = Report(copy);
            check((bool)report["truncated"] && Intervals(report).Length == 20 && SessionCoversWatch(copy, report),
                "adding an overdue heartbeat tail retains the open session back to its oldest merged start");
            check(!copy.Watch.Ledger.Truncated && copy.Watch.Ledger.Intervals.Count == 20
                && copy.Watch.Ledger.Intervals.All(i => i.Kind != "unknown"),
                "truncating the heartbeat copy leaves the durable history intact");

            var durable = FullHistory();
            var ledger = durable.Watch.Ledger;
            ledger.Add("unknown", durable.Now.Ticks, null);
            ledger.Intervals.Single(i => i.Kind == "unknown").EndUtcTicks = durable.Now.Ticks;
            durable.State.Save();
            var saved = AgentState.Load().RustDeskInbound;
            check(saved.Truncated && saved.Intervals.Count == 20 && saved.Intervals.Any(i => i.Kind == "session"
                && i.StartUtcTicks == durable.Start.Ticks && i.EndUtcTicks == null),
                "the merged open session survives truncation and a state-file round trip");
            check(SessionCoversWatch(durable, Report(durable)),
                "every window touched by the open session is still blocked after the unknown tail closes");
        }

        private static void Heartbeat(Action<bool, string> check)
        {
            check(Worker.BuildAdvertisedCapabilities(null).Count(c => c == "rustdesk_inbound_watch_v1") == 1,
                "the heartbeat advertises the inbound-watch capability once");
            var f = new Fixture();
            var first = Report(f);
            check(first != null && Intervals(first).Any(i => (string)i["kind"] == "unknown" && i["end_age_secs"] == null),
                "a heartbeat before the first observation cannot report a clean history");
            f.Watch.Tick();
            f.Next(RustDeskSessionObservation.Session);
            f.Advance(2);
            var active = Report(f);
            check(active != null && active.Keys.OrderBy(k => k).SequenceEqual(new[] { "contract", "intervals", "truncated", "watch_age_secs" })
                && (string)active["contract"] == "inbound_watch_v1" && (int)active["watch_age_secs"] == 7
                && active["truncated"] is bool clipped && !clipped, "the heartbeat carries exactly the four v1 members with integer ages");
            if (active == null) return;
            var row = Intervals(active).Single();
            check(row.Keys.OrderBy(k => k).SequenceEqual(new[] { "end_age_secs", "kind", "start_age_secs" })
                && (string)row["kind"] == "session" && (int)row["start_age_secs"] == 7 && row["end_age_secs"] == null,
                "an open session carries only its kind and ages at body-build time");
            f.Advance(3);
            f.Processes.Remove(Connection);
            f.Probe = () => RustDeskSessionObservation.Clear;
            f.Watch.Tick();
            f.Advance(2);
            f.Now = f.Now.AddMilliseconds(500);
            f.Elapsed += TimeSpan.FromMilliseconds(500);
            var updating = Report(f, updating: true);
            row = Intervals(updating).Single();
            check((int)updating["watch_age_secs"] == 12 && (int)row["start_age_secs"] == 13 && (int)row["end_age_secs"] == 2,
                "the updating heartbeat rounds the interval outwards and clean coverage down to whole seconds");
            var saves = f.Saves;
            f.Advance(90);
            check(Intervals(Report(f)).Any(i => (string)i["kind"] == "unknown" && i["end_age_secs"] == null) && f.Saves == saves,
                "a heartbeat during a sampling stall reports open uncertainty without a state write");

            var old = new Fixture();
            var ledger = old.State.RustDeskInbound;
            ledger.WatchStartUtcTicks = old.Start.AddDays(-60).Ticks;
            ledger.LastAliveUtcTicks = old.Start.AddSeconds(-5).Ticks;
            ledger.Add("session", old.Start.AddDays(-50).Ticks, old.Start.AddDays(-49).Ticks);
            old.Restart();
            old.Watch.Tick();
            var limited = Report(old);
            var ancient = Intervals(limited).Single(i => (string)i["kind"] == "session");
            check((int)limited["watch_age_secs"] == 2678400 && (int)ancient["start_age_secs"] == 2678400
                && (int)ancient["end_age_secs"] == 2678400, "every age saturates at the wire limit");
        }

        private static void RestartFromDisk(Action<bool, string> check)
        {
            var oldDirectory = AgentState.StorageDirectoryOverrideForTests;
            var directory = Directory.CreateDirectory(Path.Combine(Path.GetTempPath(), "inbound-watch-" + Guid.NewGuid().ToString("N")));
            try
            {
                AgentState.StorageDirectoryOverrideForTests = directory.FullName;
                var f = new Fixture();
                for (int n = 0; n < 12; n++) f.Next(RustDeskSessionObservation.Clear);
                var stamp = f.Now;
                f.Next(RustDeskSessionObservation.Session);
                f.State.Save();
                f.Advance(90);
                f.State = AgentState.Load();
                f.Restart(_ => f.State.Save());
                var ledger = f.State.RustDeskInbound;
                var gap = ledger.Intervals.Single(i => i.Kind == "gap");
                check(ledger.WatchStartUtcTicks == f.Start.Ticks && gap.StartUtcTicks == stamp.Ticks
                    && gap.EndUtcTicks == f.Now.Ticks && ledger.Intervals.All(i => i.EndUtcTicks.HasValue),
                    "restart from disk closes old open evidence and covers downtime from the last stamp");
                f.Advance(10);
                f.State = AgentState.Load();
                f.Restart();
                gap = f.State.RustDeskInbound.Intervals.Single(i => i.Kind == "gap");
                check(gap.StartUtcTicks == stamp.Ticks && gap.EndUtcTicks == f.Now.Ticks,
                    "adjacent restart gaps merge without losing either end");
                // A live watch can finish a sample after the supervisor reloads state and
                // before it finishes restoring the manager. Save the new evidence on that state.
                var worker = new Worker();
                var stateField = typeof(Worker).GetField("_state", BindingFlags.Instance | BindingFlags.NonPublic);
                var live = new Fixture();
                stateField.SetValue(worker, live.State);
                live.Restart(worker.SaveInboundLedger);
                var reloaded = AgentState.Load();
                reloaded.TokenRotationRefusals = 2;
                stateField.SetValue(worker, reloaded);
                live.Next(RustDeskSessionObservation.Session);
                var saved = AgentState.Load();
                check(ReferenceEquals(reloaded.RustDeskInbound, live.Watch.Ledger) && saved.TokenRotationRefusals == 2
                    && saved.RustDeskInbound.Intervals.Any(i => i.Kind == "session" && i.EndUtcTicks == null),
                    "a watch write during supervisor reload preserves the open session and the reloaded state");
                var noStamp = new Fixture();
                noStamp.Next(RustDeskSessionObservation.Session);
                noStamp.Next(RustDeskSessionObservation.Clear);
                var lastKnown = noStamp.Now;
                noStamp.State.RustDeskInbound.LastAliveUtcTicks = 0;
                noStamp.Advance(30);
                noStamp.Restart();
                gap = noStamp.State.RustDeskInbound.Intervals.Single(i => i.Kind == "gap");
                check(gap.StartUtcTicks == lastKnown.Ticks && gap.EndUtcTicks == noStamp.Now.Ticks,
                    "a missing liveness stamp uses the last retained observation");
                f.State.RustDeskInbound.Intervals[0].Kind = "invalid";
                f.Advance();
                f.Restart();
                check(f.State.RustDeskInbound.WatchStartUtcTicks == f.Now.Ticks,
                    "malformed persisted evidence starts a fresh coverage window");
                OpenSessionAtCapacity(check);
            }
            finally
            {
                AgentState.StorageDirectoryOverrideForTests = oldDirectory;
                directory.Delete(true);
            }
        }
    }
}

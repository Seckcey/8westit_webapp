using System;
using System.Collections.Generic;
using System.Linq;
using System.Threading.Tasks;

namespace EightWest.Agent
{
    // UTC DateTime ticks keep the state file independent of local time and serializer date formats.
    public sealed class RustDeskInboundInterval
    {
        public string Kind { get; set; }
        public long StartUtcTicks { get; set; }
        public long? EndUtcTicks { get; set; }
    }

    public sealed class RustDeskInboundLedger
    {
        internal const int Limit = 20;
        public long WatchStartUtcTicks { get; set; }
        public long LastAliveUtcTicks { get; set; }
        public bool Truncated { get; set; }
        public List<RustDeskInboundInterval> Intervals { get; set; }

        internal bool IsUsable()
        {
            bool ValidTime(long ticks) => ticks > 0 && ticks <= DateTime.MaxValue.Ticks;
            return ValidTime(WatchStartUtcTicks) && (LastAliveUtcTicks == 0 || ValidTime(LastAliveUtcTicks))
                && Intervals != null && Intervals.Count <= Limit && Intervals.All(i => i != null
                    && (i.Kind == "session" || i.Kind == "unknown" || i.Kind == "gap")
                    && ValidTime(i.StartUtcTicks) && (!i.EndUtcTicks.HasValue
                        || (ValidTime(i.EndUtcTicks.Value) && i.EndUtcTicks.Value >= i.StartUtcTicks)));
        }

        internal RustDeskInboundInterval OpenInterval() => Intervals.Find(i => !i.EndUtcTicks.HasValue);

        internal void Add(string kind, long start, long? end)
        {
            for (int i = Intervals.Count - 1; i >= 0; --i)
            {
                var prior = Intervals[i];
                if (prior.Kind != kind || prior.StartUtcTicks > (end ?? long.MaxValue)
                    || start > (prior.EndUtcTicks ?? long.MaxValue)) continue;
                start = Math.Min(start, prior.StartUtcTicks);
                end = end.HasValue && prior.EndUtcTicks.HasValue ? Math.Max(end.Value, prior.EndUtcTicks.Value) : (long?)null;
                Intervals.RemoveAt(i);
            }
            Intervals.Add(new RustDeskInboundInterval { Kind = kind, StartUtcTicks = start, EndUtcTicks = end });
            Intervals.Sort((a, b) => b.StartUtcTicks.CompareTo(a.StartUtcTicks));
            if (Intervals.Count <= Limit) return;

            // Retain every open interval even if its start merged back past newer rows.
            // Open intervals of the same kind overlap, so at most three can be open.
            int oldestClosed = Intervals.FindLastIndex(i => i.EndUtcTicks.HasValue);
            long droppedEnd = Intervals[oldestClosed].EndUtcTicks.Value;
            Intervals.RemoveAt(oldestClosed);
            Truncated = true;
            // A restart gap may begin before a kept session and finish after it. The oldest
            // kept start alone cannot vouch for that discarded tail (endpoints are inclusive).
            if (droppedEnd >= Intervals[Limit - 1].StartUtcTicks)
                WatchStartUtcTicks = Math.Max(WatchStartUtcTicks,
                    Math.Min(DateTime.MaxValue.Ticks, droppedEnd + TimeSpan.TicksPerSecond));
        }
    }

    internal sealed class RustDeskInboundWatch
    {
        private const long StampPeriod = TimeSpan.TicksPerMinute;
        private const int MaxAgeSeconds = 2678400;
        private static readonly TimeSpan Period = TimeSpan.FromSeconds(5);
        private static readonly long MaxSampleSpacing = (Period + RustDeskManager.SessionProbeTimeout).Ticks;
        private readonly Func<DateTime> _utcNow;
        private readonly Func<TimeSpan> _elapsed;
        private readonly Func<HashSet<(int Pid, long StartedUtcTicks)>> _readProcesses;
        private readonly Func<HashSet<int>, RustDeskSessionObservation> _probe;
        private readonly Action<RustDeskInboundLedger> _save;
        internal readonly RustDeskInboundLedger Ledger;
        private long _lastUtc, _lastElapsed, _lastStampElapsed;
        private bool _sampled;
        private Task<ConfirmedSample> _pending;
        private ConfirmedSample _lastConfirmed;

        // Process identities are local to this watch and never go into state or a heartbeat.
        private sealed class ConfirmedSample
        {
            internal readonly HashSet<(int Pid, long StartedUtcTicks)> Processes;
            internal readonly RustDeskSessionObservation Observation;

            internal ConfirmedSample(HashSet<(int, long)> processes, RustDeskSessionObservation observation)
            {
                Processes = processes;
                Observation = observation;
            }
        }

        internal RustDeskInboundWatch(AgentState state, Func<DateTime> utcNow, Func<TimeSpan> elapsed,
            Func<HashSet<(int Pid, long StartedUtcTicks)>> readProcesses,
            Func<HashSet<int>, RustDeskSessionObservation> probe, Action<RustDeskInboundLedger> save)
        {
            _utcNow = utcNow;
            _elapsed = elapsed;
            _readProcesses = readProcesses;
            _probe = probe;
            _save = save;
            _lastUtc = utcNow().Ticks;
            _lastElapsed = elapsed().Ticks;
            Ledger = state.RustDeskInbound;
            if (Ledger == null || !Ledger.IsUsable())
            {
                state.RustDeskInbound = Ledger = new RustDeskInboundLedger
                {
                    WatchStartUtcTicks = _lastUtc,
                    Intervals = new List<RustDeskInboundInterval>(),
                };
            }
            else
            {
                long lastKnown = Math.Max(Ledger.WatchStartUtcTicks, Ledger.LastAliveUtcTicks);
                foreach (var i in Ledger.Intervals)
                    lastKnown = Math.Max(lastKnown, i.EndUtcTicks ?? i.StartUtcTicks);
                foreach (var i in Ledger.Intervals.Where(i => !i.EndUtcTicks.HasValue)) i.EndUtcTicks = lastKnown;
                var from = Ledger.LastAliveUtcTicks == 0 ? lastKnown : Ledger.LastAliveUtcTicks;
                Ledger.Add("gap", Math.Min(from, _lastUtc), Math.Max(from, _lastUtc));
                if (lastKnown > _lastUtc) RecordClockJump(lastKnown, _lastUtc);
            }
            if (Ledger.LastAliveUtcTicks == 0 || _lastUtc - Ledger.LastAliveUtcTicks >= StampPeriod)
                Ledger.LastAliveUtcTicks = _lastUtc;
            _lastStampElapsed = _lastElapsed - Math.Max(0, _lastUtc - Ledger.LastAliveUtcTicks);
            _save(Ledger);
        }

        internal void Run(Func<TimeSpan, bool> waitForStop)
        {
            while (!waitForStop(TimeSpan.Zero))
            {
                var start = _elapsed();
                Tick();
                var remaining = Period - (_elapsed() - start);
                if (remaining > TimeSpan.Zero && waitForStop(remaining)) return;
            }
        }

        // Only the watch thread starts probes. WMI's enumerator timeout alone cannot bound
        // a wedged provider. Leave an overdue call in its slot and discard its eventual answer.
        private ConfirmedSample Sample()
        {
            if (_pending != null && !_pending.IsCompleted) return null;
            var previous = _lastConfirmed;
            _pending = Task.Run(() =>
            {
                try { return ReadSample(previous); }
                catch { return null; }
            });
            return _pending.Wait(RustDeskManager.SessionProbeTimeout) ? _pending.Result : null;
        }

        private ConfirmedSample ReadSample(ConfirmedSample previous)
        {
            var processes = _readProcesses();
            if (previous != null && processes.SetEquals(previous.Processes)) return previous;
            if (processes.Count == 0) return new ConfirmedSample(processes, RustDeskSessionObservation.Clear);

            var observedPids = new HashSet<int>();
            var result = _probe(observedPids);
            // A WMI row can appear, disappear, or belong to a reused PID during the query.
            // Bind a definite answer only to the same identities on both sides of that read.
            if (result == RustDeskSessionObservation.Unknown) return null;
            if (!observedPids.SetEquals(processes.Select(p => p.Pid)) || !processes.SetEquals(_readProcesses()))
                return null;
            return new ConfirmedSample(processes, result);
        }

        private bool ClockJumped(long now, long elapsed) => now < _lastUtc
            || Math.Abs((now - _lastUtc) - (elapsed - _lastElapsed)) > 30 * TimeSpan.TicksPerSecond;

        private void RecordClockJump(long before, long after)
        {
            var later = Math.Max(before, after);
            Ledger.Add("unknown", Math.Min(before, after), later);
            // Trust clean time again only on the far side of both clock readings.
            Ledger.WatchStartUtcTicks = Math.Max(Ledger.WatchStartUtcTicks, later);
        }

        // Only monotonic time since the last sample can extend the coverage already earned.
        private long MaxObservedAge(long elapsed)
            => Math.Max(0, _lastUtc - Ledger.WatchStartUtcTicks) + (elapsed - _lastElapsed);

        internal void Tick()
        {
            long beganElapsed = _elapsed().Ticks;
            ConfirmedSample sample;
            try { sample = Sample(); }
            catch { sample = null; }

            lock (AgentState.FileGate)
            {
                long now = _utcNow().Ticks;
                long elapsed = _elapsed().Ticks;
                long maxAge = MaxObservedAge(elapsed);
                _lastConfirmed = elapsed - beganElapsed > RustDeskManager.SessionProbeTimeout.Ticks ? null : sample;
                var observed = _lastConfirmed?.Observation ?? RustDeskSessionObservation.Unknown;
                bool jump = ClockJumped(now, elapsed);
                bool missed = elapsed - _lastElapsed > MaxSampleSpacing;
                var open = Ledger.OpenInterval();
                bool changed = jump || missed;
                if (changed)
                {
                    if (open != null) open.EndUtcTicks = Math.Max(open.StartUtcTicks, _lastUtc);
                    open = null;
                    if (jump) RecordClockJump(_lastUtc, now);
                    else Ledger.Add("gap", _lastUtc, now);
                }
                // Until the corrected clock catches up, the unknown interval covers the probes.
                bool caughtUp = !jump && _lastUtc < Ledger.WatchStartUtcTicks && Ledger.WatchStartUtcTicks <= now;
                if (caughtUp)
                {
                    Ledger.Add("unknown", _lastUtc, now);
                    changed = true;
                }
                var kind = observed == RustDeskSessionObservation.Clear ? null
                    : observed == RustDeskSessionObservation.Session ? "session" : "unknown";
                if (now >= Ledger.WatchStartUtcTicks && open?.Kind != kind)
                {
                    if (open != null) open.EndUtcTicks = Math.Max(open.StartUtcTicks, now);
                    // The connection could have begun just after the previous sample. A gap
                    // or clock-jump interval already accounts for that time on a broken watch.
                    if (kind != null) Ledger.Add(kind, jump || missed || caughtUp ? now : _lastUtc, null);
                    changed = true;
                }
                Ledger.WatchStartUtcTicks = Math.Max(Ledger.WatchStartUtcTicks, now - maxAge);
                _lastUtc = now;
                _lastElapsed = elapsed;
                _sampled = true;
                if (elapsed - _lastStampElapsed >= StampPeriod)
                {
                    _lastStampElapsed = elapsed;
                    Ledger.LastAliveUtcTicks = now;
                    changed = true;
                }
                if (changed) _save(Ledger);
            }
        }

        private static int Seconds(long ticks, bool roundUp = false)
        {
            long age = Math.Max(0, ticks);
            if (roundUp) age += TimeSpan.TicksPerSecond - 1;
            return (int)Math.Min(MaxAgeSeconds, age / TimeSpan.TicksPerSecond);
        }

        internal Dictionary<string, object> Heartbeat()
        {
            lock (AgentState.FileGate)
            {
                long now = _utcNow().Ticks, elapsed = _elapsed().Ticks;
                bool jump = ClockJumped(now, elapsed);
                var report = Ledger;
                if (!_sampled || jump || elapsed - _lastElapsed > MaxSampleSpacing)
                {
                    // A heartbeat can win the race with a delayed tick. Include the uncertain
                    // tail in this receipt without mutating persisted evidence or waiting for WMI.
                    report = new RustDeskInboundLedger
                    {
                        WatchStartUtcTicks = Ledger.WatchStartUtcTicks,
                        Truncated = Ledger.Truncated,
                        Intervals = new List<RustDeskInboundInterval>(Ledger.Intervals),
                    };
                    report.Add("unknown", Math.Min(_lastUtc, now), null);
                }
                return new Dictionary<string, object>
                {
                    ["contract"] = "inbound_watch_v1",
                    ["watch_age_secs"] = jump ? 0 : Seconds(Math.Min(now - report.WatchStartUtcTicks, MaxObservedAge(elapsed))),
                    ["truncated"] = report.Truncated,
                    ["intervals"] = report.Intervals.Select(i => new Dictionary<string, object>
                    {
                        ["kind"] = i.Kind,
                        ["start_age_secs"] = Seconds(now - i.StartUtcTicks, roundUp: true),
                        ["end_age_secs"] = i.EndUtcTicks.HasValue && i.EndUtcTicks.Value <= now
                            ? (int?)Seconds(now - i.EndUtcTicks.Value) : null,
                    }).ToArray(),
                };
            }
        }
    }
}

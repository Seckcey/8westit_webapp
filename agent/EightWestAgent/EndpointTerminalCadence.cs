using System;

namespace EightWest.Agent
{
    internal sealed class EndpointTerminalCadence
    {
        internal const int ActiveMilliseconds = 2000;
        internal const int IdleMilliseconds = 10000;
        internal const int IdleJitterMilliseconds = 1000;
        internal const int RecentMilliseconds = 60000;

        private readonly Func<long> clock;
        private readonly Func<int, int> random;
        private readonly Func<int> activeCount;
        private readonly object sync = new object();
        private long? lastActivity;
        private long waitStarted;
        private int interval;

        internal EndpointTerminalCadence(Func<long> milliseconds, Func<int, int> random, Func<int> activeCount)
        {
            clock = milliseconds;
            this.random = random;
            this.activeCount = activeCount;
        }

        // Polls finish independently of the scheduler and of one another.
        internal void RecordResult(string state)
        {
            if (state == "idle" || state == "unsupported") return;
            lock (sync) lastActivity = clock();
        }

        internal int BeginWait()
        {
            lock (sync)
            {
                waitStarted = clock();
                interval = ActiveOrRecent(waitStarted) ? ActiveMilliseconds : IdleMilliseconds - random(IdleJitterMilliseconds + 1);
                return interval;
            }
        }

        internal int RemainingMilliseconds()
        {
            lock (sync)
            {
                var now = clock();
                // Keep the original deadline unless activity brings it forward.
                if (ActiveOrRecent(now)) interval = ActiveMilliseconds;
                return (int)Math.Max(0L, interval - (now - waitStarted));
            }
        }

        private bool ActiveOrRecent(long now)
        {
            if (activeCount() > 0) lastActivity = now;
            return lastActivity.HasValue && now - lastActivity.Value < RecentMilliseconds;
        }
    }
}

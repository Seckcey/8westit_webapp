using System;
using System.Diagnostics;

namespace EightWest.Desktop
{
    internal sealed class ShellClock
    {
        public int version { get; set; }
        public long server_unix_ms { get; set; }
        // Only in the desktop clock of a held poll: how long the server waited before answering.
        public long? held_ms { get; set; }
    }

    // The authenticated response supplies time. The local wall clock never
    // extends authority: charge the FULL request RTT, then monotonic elapsed.
    internal sealed class ShellDeadline
    {
        private readonly long expiresAt, requestStarted, receivedAt, frequency, lifetimeMs;
        private readonly Func<long> ticks;
        private ShellDeadline(long expiry, long serverMs, long started, long received, Func<long> clock, long hz)
        {
            if (expiry <= 0 || expiry > 253402300799L || serverMs <= 0 || serverMs > 253402300799999L
                || hz <= 0 || started < 0 || received < started)
                throw new InvalidOperationException("native_clock_invalid");
            var remaining = expiry * 1000 - serverMs;
            if (remaining <= 0) throw new InvalidOperationException("native_deadline_expired");
            if (remaining > 180000) throw new InvalidOperationException("native_clock_invalid");
            expiresAt=expiry;requestStarted=started;receivedAt=received;frequency=hz;lifetimeMs=remaining;ticks=clock;
            Require(expiry);
        }
        internal static ShellDeadline FromResponse(long expiry, long serverMs, long started, long received,
            Func<long> clock=null, long? frequency=null)
            => new ShellDeadline(expiry,serverMs,started,received,clock??Stopwatch.GetTimestamp,frequency??Stopwatch.Frequency);

        internal int RemainingMilliseconds
        {
            get
            {
                var now=ticks();
                if(now<receivedAt)throw new InvalidOperationException("native_clock_invalid");
                var elapsed=Math.Ceiling((now-requestStarted)*1000d/frequency);
                return (int)Math.Max(0,lifetimeMs-elapsed);
            }
        }
        internal void Require(long expiry)
        {
            if(expiry!=expiresAt)throw new InvalidOperationException("native_clock_invalid");
            if(RemainingMilliseconds<=0)throw new InvalidOperationException("native_deadline_expired");
        }
    }
}

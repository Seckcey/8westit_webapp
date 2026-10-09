using System;
using System.Diagnostics;
using System.Threading;

namespace EightWest.Desktop
{
    // The hook thread never takes the injection/UI lock. Cancellation changes
    // this snapshot first, so queued tagged input cannot race a physical Escape.
    public sealed class PhysicalInputControl
    {
        public const string Notice = "Press ESCAPE to take control and cancel the task.";
        public const int HeartbeatMilliseconds = 3000;
        private sealed class Lease
        {
            public readonly string Epoch;
            public readonly int Mode; // 0 released, 1 control, 2 human review
            public readonly long Until;
            public Lease(string epoch, int mode, long until) { Epoch = epoch; Mode = mode; Until = until; }
        }
        private readonly Func<long> milliseconds;
        private Lease lease;
        public event Action<string, string> Cancelled;
        public PhysicalInputControl() : this(() => Stopwatch.GetTimestamp() * 1000 / Stopwatch.Frequency) { }
        public PhysicalInputControl(Func<long> milliseconds) { this.milliseconds = milliseconds; }
        public void Start(string epoch)
        {
            if (string.IsNullOrEmpty(epoch)) throw new ArgumentException(nameof(epoch));
            Interlocked.Exchange(ref lease, new Lease(epoch, 1, milliseconds() + HeartbeatMilliseconds));
        }
        public void Release() { Interlocked.Exchange(ref lease, null); }
        public bool Active => Current()?.Mode == 1;
        public bool CanInject(string epoch) { var current = Current(); return current?.Mode == 1 && current.Epoch == epoch; }
        public void Pulse(string epoch) { Change(epoch, null); }
        public void Pause(string epoch) { Change(epoch, 2); }
        public void Resume(string epoch) { Change(epoch, 1); }
        private void Change(string epoch, int? mode)
        {
            while (true)
            {
                var current = Current();
                // A delayed pulse or review callback must not revive cancellation.
                if (current == null || current.Mode == 0 || current.Epoch != epoch) return;
                var next = new Lease(epoch, mode ?? current.Mode, milliseconds() + HeartbeatMilliseconds);
                if (Interlocked.CompareExchange(ref lease, next, current) == current) return;
            }
        }
        private Lease Current()
        {
            var current = Volatile.Read(ref lease);
            if (current?.Mode == 1 && milliseconds() >= current.Until)
            { Cancel(current, "connection_lost"); return Volatile.Read(ref lease); }
            return current;
        }
        public void CheckHeartbeat() { Current(); }
        public void Fail()
        {
            var current = Volatile.Read(ref lease);
            if (current != null && current.Mode != 0) Cancel(current, "session_unavailable", true);
        }
        private void Cancel(Lease current, string reason, bool retry = false)
        {
            var epoch = current.Epoch;
            while (current != null && current.Epoch == epoch && current.Mode != 0)
            {
                var released = new Lease(epoch, 0, 0);
                var actual = Interlocked.CompareExchange(ref lease, released, current);
                if (actual == current) { Cancelled?.Invoke(epoch, reason); return; }
                // A simultaneous heartbeat cannot swallow physical Escape.
                // A stale deadline check, however, must honor a timely renewal.
                if (!retry) return;
                current = actual;
            }
        }
        public bool SuppressKeyboard(uint key, bool keyUp, bool injected, bool tagged)
        {
            var current = Current();
            // Key/button releases remain usable even after Stop, including when
            // Escape arrives between the injected down and up events.
            if (injected) return tagged && !keyUp && current?.Mode != 1;
            if (current != null && current.Mode != 0 && key == 0x1b && !keyUp)
            {
                Cancel(current, "user_took_over", true);
                // Let an existing human dialog also consume its Cancel key.
                return current.Mode == 1;
            }
            if (current?.Mode != 1) return false;
            return true;
        }
        public bool SuppressMouse(bool injected, bool tagged, bool release)
        {
            var current = Current();
            return injected ? tagged && !release && current?.Mode != 1 : current?.Mode == 1;
        }
    }
}

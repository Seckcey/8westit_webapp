using System;
using System.Diagnostics;
using System.Threading;
using System.Threading.Tasks;

namespace EightWest.Desktop
{
    // UI Automation providers can hang inside COM. Keep them off the input/Stop
    // thread and allow only one outstanding read, even after its timeout. A late
    // read can neither capture pixels nor authorize a later action.
    // A read that finds the slot held waits once for that read's own completion.
    // One shared budget bounds the wait and the new read together. No read ever
    // clears another read's ownership, and two reads never run at once.
    internal sealed class BoundedDesktopReads
    {
        private readonly int budget;
        private Task current;
        public BoundedDesktopReads(int budgetMilliseconds = 2500)
        {
            if (budgetMilliseconds <= 0) throw new ArgumentOutOfRangeException(nameof(budgetMilliseconds));
            budget = budgetMilliseconds;
        }

        public async Task<T> Run<T>(Func<Func<bool>, T> read, Func<bool> authorized)
        {
            var watch = Stopwatch.StartNew();
            var cancelled = 0;
            Task<T> work = null;
            work = new Task<T>(() =>
            {
                try { return read(() => Volatile.Read(ref cancelled) == 0 && authorized()); }
                // Only the owning read releases the slot, after its provider returns.
                finally { Interlocked.CompareExchange(ref current, null, work); }
            }, TaskCreationOptions.DenyChildAttach);
            if (Interlocked.CompareExchange(ref current, work, null) != null)
            {
                // Wait once for the in-flight read itself: a completion, not a sleep.
                var inflight = Volatile.Read(ref current);
                var wait = Remaining(watch);
                var finished = inflight == null || (wait > 0 && await Task.WhenAny(inflight, Task.Delay(wait)) == inflight);
                if (!authorized()) throw new InvalidOperationException("observation_cancelled");
                // Busy, truthfully: the other read used the budget or kept the slot.
                if (!finished || Remaining(watch) <= 0 || Interlocked.CompareExchange(ref current, work, null) != null)
                    throw new InvalidOperationException("observation_busy");
            }
            work.Start(TaskScheduler.Default);
            if (await Task.WhenAny(work, Task.Delay(Math.Max(1, Remaining(watch)))) != work)
            {
                Interlocked.Exchange(ref cancelled, 1);
                _ = work.ContinueWith(t => { var ignored = t.Exception; }, TaskContinuationOptions.OnlyOnFaulted);
                throw new InvalidOperationException("observation_timeout");
            }
            if (!authorized()) throw new InvalidOperationException("observation_cancelled");
            return await work;
        }

        private int Remaining(Stopwatch watch) => (int)Math.Max(0, budget - watch.ElapsedMilliseconds);
    }
}

using System;
using System.Threading;
using System.Threading.Tasks;

namespace EightWest.Desktop
{
    // UI Automation providers can hang inside COM. Keep them off the input/Stop
    // thread and allow only one outstanding read, even after its timeout. A late
    // read can neither capture pixels nor authorize a later action.
    internal sealed class BoundedDesktopReads
    {
        private int reading;
        public async Task<T> Run<T>(Func<Func<bool>, T> read, Func<bool> authorized)
        {
            if (Interlocked.CompareExchange(ref reading, 1, 0) != 0)
                throw new InvalidOperationException("observation_busy");
            var cancelled = 0;
            var work = Task.Run(() =>
            {
                try { return read(() => Volatile.Read(ref cancelled) == 0 && authorized()); }
                finally { Interlocked.Exchange(ref reading, 0); }
            });
            if (await Task.WhenAny(work, Task.Delay(2500)) != work)
            {
                Interlocked.Exchange(ref cancelled, 1);
                _ = work.ContinueWith(t => { var ignored = t.Exception; }, TaskContinuationOptions.OnlyOnFaulted);
                throw new InvalidOperationException("observation_timeout");
            }
            if (!authorized()) throw new InvalidOperationException("observation_cancelled");
            return await work;
        }
    }
}

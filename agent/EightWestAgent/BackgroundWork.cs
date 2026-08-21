using System;
using System.Diagnostics;
using System.Threading;

namespace EightWest.Agent
{
    /// <summary>One outermost exception boundary for agent-owned background threads.</summary>
    public static class BackgroundWork
    {
        public static Thread Start(string name, Action work,
                                   Action<Exception> onFailure = null,
                                   Action onFinally = null)
        {
            var safeName = RuntimeDiagnostics.SafeToken(name, 80);
            var thread = new Thread(() => RunContained(safeName, work, onFailure, onFinally))
            {
                IsBackground = true,
                Name = safeName,
            };
            thread.Start();
            return thread;
        }

        /// <summary>
        /// Public pure/test seam. Failure/finally callbacks are contained separately so a
        /// diagnostic callback can never turn an optional-feature failure into a CLR exit.
        /// </summary>
        public static bool RunContained(string name, Action work,
                                        Action<Exception> onFailure = null,
                                        Action onFinally = null)
        {
            bool ok = false;
            try
            {
                if (work == null) throw new ArgumentNullException(nameof(work));
                work();
                ok = true;
                return true;
            }
            catch (Exception ex)
            {
                RuntimeDiagnostics.Phase("background_failed",
                    "name=" + RuntimeDiagnostics.SafeToken(name, 80) + " "
                    + RuntimeDiagnostics.DescribeException(ex));
                try { onFailure?.Invoke(ex); }
                catch (Exception callbackEx)
                {
                    RuntimeDiagnostics.Phase("background_failure_callback_failed",
                        "name=" + RuntimeDiagnostics.SafeToken(name, 80) + " "
                        + RuntimeDiagnostics.DescribeException(callbackEx));
                }
                return false;
            }
            finally
            {
                try { onFinally?.Invoke(); }
                catch (Exception finalEx)
                {
                    RuntimeDiagnostics.Phase("background_finally_callback_failed",
                        "name=" + RuntimeDiagnostics.SafeToken(name, 80) + " "
                        + RuntimeDiagnostics.DescribeException(finalEx));
                }
                if (!ok) { /* explicit: optional failure was contained */ }
            }
        }

        /// <summary>
        /// Bounded, stop-aware acquisition for optional background work. The short polling
        /// slice keeps a service-stop signal responsive even when another long job owns the
        /// shared execution gate. True means the caller owns the semaphore and must release it.
        /// </summary>
        public static bool TryAcquire(SemaphoreSlim gate, WaitHandle stop, TimeSpan timeout)
        {
            if (gate == null) throw new ArgumentNullException(nameof(gate));
            if (timeout < TimeSpan.Zero) throw new ArgumentOutOfRangeException(nameof(timeout));

            var elapsed = Stopwatch.StartNew();
            while (true)
            {
                if (stop != null && stop.WaitOne(0)) return false;

                var remaining = timeout - elapsed.Elapsed;
                if (remaining <= TimeSpan.Zero) return gate.Wait(0);
                var sliceMs = (int)Math.Min(250, Math.Max(1, remaining.TotalMilliseconds));
                if (gate.Wait(sliceMs)) return true;
            }
        }
    }
}

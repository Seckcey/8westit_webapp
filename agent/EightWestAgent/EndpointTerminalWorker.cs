using EightWest.Endpoint;
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Security.Principal;
using System.Threading;
using System.Threading.Tasks;

namespace EightWest.Agent
{
    // Optional participant: failures do not interrupt monitoring or the updater.
    // No interactive session, screen permission, customer desktop login, or model key is needed.
    internal sealed class EndpointTerminalWorker : IDisposable
    {
        private readonly Func<ApiClient> api;
        private readonly CancellationTokenSource shutdown = new CancellationTokenSource();
        private readonly TerminalPeer peer;
        private Task loop;
        public EndpointTerminalWorker(Func<ApiClient> api)
        {
            this.api = api;
            peer = new TerminalPeer(TerminalPeer.InstalledRuntime,
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.UserProfile), ".westy-terminal"), Send, RecordDiagnostic);
        }
        internal static void RecordDiagnostic(TerminalDiagnostic diagnostic)
        {
            try { if (diagnostic != null) RuntimeDiagnostics.Phase("terminal_v2", diagnostic.ToLogDetail()); }
            catch { /* A diagnostic sink cannot change execution or service liveness. */ }
        }
        public void Start()
        {
            using (var identity = WindowsIdentity.GetCurrent())
                if (!identity.IsSystem) throw new InvalidOperationException("terminal_requires_system_service");
            loop = Task.Run(Run);
        }
        private Task Run() => EndpointTerminalScheduler.Run(
            token => peer.RunOnce(null, null, token), 2000, shutdown.Token);
        private Task<TerminalReply> Send(string operation, object data, CancellationToken cancellation)
        {
            return Task.Run(() =>
            {
                var timer = Stopwatch.StartNew();
                if (!api().TryPostBounded("/api/endpoint_terminal.php", new { contract = TerminalExecution.Contract, operation, data },
                    () => cancellation.IsCancellationRequested, () => Math.Max(0, 3000 - (int)timer.ElapsedMilliseconds), out var value))
                    throw new IOException("terminal_connection_lost");
                return TerminalReply.Parse(value, operation, "system", null, (int)timer.ElapsedMilliseconds);
            }, cancellation);
        }
        public void Dispose()
        {
            // Stop signals are immediate; network shutdown remains bounded and cannot
            // keep the Windows service alive. The runtime owns a kill-on-close job.
            shutdown.Cancel(); peer.Stop();
            if (loop != null) { try { loop.Wait(5000); } catch { } }
            peer.Dispose();
        }
    }

    // Each peer claim has its own durable action lease and cancellation. A
    // long-running command must not own the unrelated job/updater semaphore.
    // Service shutdown cancels every session before disposing the pinned runtime.
    public static class EndpointTerminalScheduler
    {
        public static async Task Run(Func<CancellationToken, Task> claimOnce, int pollMilliseconds, CancellationToken shutdown)
        {
            if (claimOnce == null || pollMilliseconds < 1) throw new ArgumentException("Invalid terminal scheduler");
            var sessions = new List<Task>();
            try
            {
                while (!shutdown.IsCancellationRequested)
                {
                    for (var i = sessions.Count - 1; i >= 0; i--)
                    {
                        if (!sessions[i].IsCompleted) continue;
                        try { await sessions[i]; } catch { /* The peer preserves the actual receipt. */ }
                        sessions.RemoveAt(i);
                    }
                    if (sessions.Count < 20)
                    {
                        try { sessions.Add(claimOnce(shutdown) ?? Task.CompletedTask); }
                        catch { /* A later tick polls for a new claim, never replays this one. */ }
                    }
                    await Task.Delay(pollMilliseconds, shutdown);
                }
            }
            catch (OperationCanceledException) when (shutdown.IsCancellationRequested) { }
            finally { try { await Task.WhenAll(sessions); } catch { } }
        }
    }
}

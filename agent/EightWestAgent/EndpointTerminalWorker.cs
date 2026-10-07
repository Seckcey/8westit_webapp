using EightWest.Endpoint;
using System;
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
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "8WestIT", "Agent", "Terminal"), Send);
        }
        public void Start()
        {
            using (var identity = WindowsIdentity.GetCurrent())
                if (!identity.IsSystem) throw new InvalidOperationException("terminal_requires_system_service");
            loop = Task.Run(Run);
        }
        private async Task Run()
        {
            while (!shutdown.IsCancellationRequested)
            {
                var held = false;
                try
                {
                    // Sharing the existing gate preserves generic job/updater serialization.
                    held = await JobRunner.ExecGate.WaitAsync(0, shutdown.Token);
                    if (held) await peer.RunOnce(null, null, shutdown.Token);
                }
                catch { /* No payload, output, script or credential is logged. */ }
                finally { if (held) JobRunner.ExecGate.Release(); }
                try { await Task.Delay(2000, shutdown.Token); } catch (OperationCanceledException) { return; }
            }
        }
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
}

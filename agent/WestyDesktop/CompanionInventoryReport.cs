using System;
using System.Text;
using System.Threading;
using System.Threading.Tasks;

namespace EightWest.Desktop
{
    // Optional inventory only: an actual loaded assembly reports through the existing trusted pipe.
    internal static class CompanionInventoryReport
    {
        internal static Task Send(CancellationToken shutdown) => Task.Run(() => SendCore(shutdown));

        private static async Task SendCore(CancellationToken shutdown)
        {
            try
            {
                using (var timeout = CancellationTokenSource.CreateLinkedTokenSource(shutdown))
                {
                    timeout.CancelAfter(7000);
                    using (var pipe = await BrokerPipe.Connect(timeout.Token).ConfigureAwait(false))
                    using (var identity = BrokerIdentity.RequireAgent(pipe))
                    {
                        var version = typeof(CompanionInventoryReport).Assembly.GetName().Version.ToString();
                        var bytes = Encoding.UTF8.GetBytes("{\"contract\":\"westy-desktop-v1\",\"action\":\"companion_report\",\"version\":\"" + version + "\"}\n");
                        await pipe.WriteAsync(bytes, 0, bytes.Length, timeout.Token).ConfigureAwait(false);
                        await pipe.FlushAsync(timeout.Token).ConfigureAwait(false);
                        var reply = new byte[64]; var count = 0;
                        while (count < reply.Length)
                        {
                            var read = await pipe.ReadAsync(reply, count, 1, timeout.Token).ConfigureAwait(false);
                            if (read == 0) return;
                            if (reply[count++] == 10) break;
                        }
                        if (Encoding.UTF8.GetString(reply, 0, count) != "{\"ok\":true}\n") return;
                        // No pairing, capability, task or identity is returned or changed by this report.
                        identity.Recheck();
                    }
                }
            }
            catch { /* Inventory must never interrupt sign-in, pairing, or control. */ }
        }
    }
}

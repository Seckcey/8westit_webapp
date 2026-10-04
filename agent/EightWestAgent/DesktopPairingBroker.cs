using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.IO.Pipes;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using EightWest.DesktopSecurity;

namespace EightWest.Agent
{
    // Only pairing. This pipe has no observation, input, shell, file, approval,
    // token-export or arbitrary HTTP method. Core agent jobs remain unchanged.
    internal sealed class DesktopPairingBroker : IDisposable
    {
        private readonly Func<ApiClient> client;
        private readonly CancellationTokenSource stop = new CancellationTokenSource();
        private NamedPipeServerStream pipe;
        private Task loop;
        private DateTime nextRequest = DateTime.MinValue;
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GetNamedPipeClientProcessId(Microsoft.Win32.SafeHandles.SafePipeHandle handle, out uint process);
        public DesktopPairingBroker(Func<ApiClient> client) { this.client = client; }
        public void Start() { loop = Task.Run(Run); }
        private async Task Run()
        {
            while (!stop.IsCancellationRequested)
            {
                try
                {
                    var security = new PipeSecurity();
                    security.SetAccessRuleProtection(true, false);
                    security.AddAccessRule(new PipeAccessRule(new SecurityIdentifier(WellKnownSidType.NetworkSid, null),
                        PipeAccessRights.FullControl, AccessControlType.Deny));
                    security.AddAccessRule(new PipeAccessRule(new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null),
                        PipeAccessRights.FullControl, AccessControlType.Allow));
                    // Individual data rights deliberately omit CreateNewInstance.
                    security.AddAccessRule(new PipeAccessRule(new SecurityIdentifier(WellKnownSidType.InteractiveSid, null),
                        PipeAccessRights.ReadData | PipeAccessRights.WriteData | PipeAccessRights.ReadAttributes
                        | PipeAccessRights.WriteAttributes | PipeAccessRights.Synchronize, AccessControlType.Allow));
                    using (var server = new NamedPipeServerStream("8WestIT.Westy.Pair.v1", PipeDirection.InOut, 1,
                        PipeTransmissionMode.Byte, PipeOptions.Asynchronous, 4096, 8192, security))
                    {
                        pipe = server; await server.WaitForConnectionAsync(stop.Token);
                        await Serve(server);
                    }
                }
                catch (OperationCanceledException) { return; }
                catch { /* Optional companion failures never interrupt the agent worker. */ }
                finally { pipe = null; }
                try { await Task.Delay(1000, stop.Token); } catch (OperationCanceledException) { return; }
            }
        }
        private async Task Serve(NamedPipeServerStream server)
        {
            if (DateTime.UtcNow < nextRequest) return;
            nextRequest = DateTime.UtcNow.AddSeconds(5);
            using (var timeout = CancellationTokenSource.CreateLinkedTokenSource(stop.Token))
            {
                timeout.CancelAfter(15000);
                if (!GetNamedPipeClientProcessId(server.SafePipeHandle, out var pid)) return;
                int session;
                using (var process = Process.GetProcessById((int)pid)) session = process.SessionId;
                if (session < 1) return;
                DesktopCompanionTrust.RequirePeer(pid, DesktopCompanionTrust.CompanionPath,
                    typeof(DesktopPairingBroker).Assembly.Location, session);
                string sid = null, logonSid = null;
                server.RunAsClient(() =>
                {
                    using (var identity = WindowsIdentity.GetCurrent(true))
                    {
                        if (identity == null || identity.IsSystem || identity.IsAnonymous) return;
                        sid = identity.User.Value;
                        foreach (var group in identity.Groups)
                            if (group.Value.StartsWith("S-1-5-5-", StringComparison.Ordinal)) logonSid = group.Value;
                    }
                });
                if (sid == null || logonSid == null) return;
                var buffer = new byte[256]; int count = 0;
                while (count < buffer.Length)
                {
                    var read = await server.ReadAsync(buffer, count, 1, timeout.Token);
                    if (read == 0) return;
                    if (buffer[count++] == 10) break;
                }
                if (count == buffer.Length || buffer[count-1] != 10) return;
                var json = new JavaScriptSerializer { MaxJsonLength = 8192, RecursionLimit = 8 };
                var request = json.Deserialize<Dictionary<string, object>>(Encoding.UTF8.GetString(buffer, 0, count));
                if (request.Count != 2 || !request.TryGetValue("contract", out var contract)
                    || !(contract is string) || (string)contract != "westy-desktop-v1"
                    || !request.TryGetValue("action", out var action) || !(action is string) || (string)action != "pair") return;
                var watch = Stopwatch.StartNew();
                var api = client();
                if (api == null || !api.TryPostBounded("/api/desktop_pair.php", new Dictionary<string, object> {
                    ["contract"] = "westy-desktop-v1", ["windows_sid"] = sid, ["logon_sid"] = logonSid,
                    ["windows_session"] = session, ["companion_version"] = "0.1.0" },
                    () => timeout.IsCancellationRequested, () => Math.Max(0, 10000 - (int)watch.ElapsedMilliseconds), out var response)) return;
                // Exact response allowlist: never forward an agent API body wholesale.
                var safe = new Dictionary<string, object>();
                foreach (var key in new[] { "ok", "reason", "contract", "pairing_id", "native_capability", "native_url", "portal_url", "expires_at" })
                    if (response.TryGetValue(key, out var value)) safe[key] = value;
                var bytes = Encoding.UTF8.GetBytes(json.Serialize(safe) + "\n");
                if (bytes.Length > 8192) return;
                await server.WriteAsync(bytes, 0, bytes.Length, timeout.Token);
                await server.FlushAsync(timeout.Token);
            }
        }
        public void Dispose()
        {
            stop.Cancel(); try { pipe?.Dispose(); } catch { }
            // Never hold SCM shutdown behind a provider/network/signature check.
        }
    }
}

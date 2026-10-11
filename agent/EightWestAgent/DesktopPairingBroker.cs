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
using Stage = EightWest.Agent.DesktopPairingDiagnostics.Stage;
using Outcome = EightWest.Agent.DesktopPairingDiagnostics.Outcome;

namespace EightWest.Agent
{
    // Pairing and a bounded Companion version report. No observation, input, shell, file, approval,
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
                catch (OperationCanceledException) when (stop.IsCancellationRequested) { return; }
                catch (Exception error)
                {
                    // Optional companion failures never interrupt the agent worker.
                    DesktopPairingDiagnostics.Record(Stage.Listen, Outcome.Failed, 0, error);
                }
                finally { pipe = null; }
                try { await Task.Delay(1000, stop.Token); } catch (OperationCanceledException) { return; }
            }
        }
        private async Task Serve(NamedPipeServerStream server)
        {
            if (DateTime.UtcNow < nextRequest) return;
            var previousRequest = nextRequest;
            nextRequest = DateTime.UtcNow.AddSeconds(5);
            using (var timeout = CancellationTokenSource.CreateLinkedTokenSource(stop.Token))
            {
                timeout.CancelAfter(15000);
                var watch = Stopwatch.StartNew();
                var stage = Stage.Peer;
                var outcome = Outcome.Rejected;
                var requestVerified = false;
                var replyStarted = false;
                var failure = "pairing_unavailable";
                Exception failureError = null;
                var httpStatus = 0;
                var json = new JavaScriptSerializer { MaxJsonLength = 8192, RecursionLimit = 8 };
                try
                {
                    DesktopPairingDiagnostics.Record(stage, Outcome.Started, watch.ElapsedMilliseconds);
                    if (!GetNamedPipeClientProcessId(server.SafePipeHandle, out var pid)) return;
                    int session;
                    using (var process = Process.GetProcessById((int)pid)) session = process.SessionId;
                    if (session < 1) return;
                    DesktopCompanionTrust.RequirePeer(pid, DesktopCompanionTrust.CompanionPath,
                        typeof(DesktopPairingBroker).Assembly.Location, session);

                    stage = Stage.Request;
                    DesktopPairingDiagnostics.Record(stage, Outcome.Started, watch.ElapsedMilliseconds);
                    var buffer = new byte[256]; int count = 0;
                    while (count < buffer.Length)
                    {
                        var read = await server.ReadAsync(buffer, count, 1, timeout.Token);
                        if (read == 0) return;
                        if (buffer[count++] == 10) break;
                    }
                    if (count == buffer.Length || buffer[count - 1] != 10) return;
                    var request = json.Deserialize<Dictionary<string, object>>(new UTF8Encoding(false, true).GetString(buffer, 0, count));
                    if (!DesktopPairingProtocol.Allows(request)) return;
                    requestVerified = true;

                    stage = Stage.Identity; failure = "pairing_identity_unavailable";
                    DesktopPairingDiagnostics.Record(stage, Outcome.Started, watch.ElapsedMilliseconds);
                    // Query the actual pipe token after reading the exact pair request.
                    // WindowsIdentity.Groups filters out the required logon SID.
                    var identity = DesktopPairingIdentity.Read(server, session);
                    timeout.Token.ThrowIfCancellationRequested();
                    if (DesktopPairingProtocol.AllowsReport(request))
                    {
                        // Reporting must not extend the existing pairing throttle or mint a pairing.
                        nextRequest = previousRequest;
                        CompanionInventory.Record(pid, session, identity.UserSid, identity.LogonSid, (string)request["version"]);
                        requestVerified = false;
                        var acknowledgment = Encoding.UTF8.GetBytes("{\"ok\":true}\n");
                        await server.WriteAsync(acknowledgment, 0, acknowledgment.Length, timeout.Token);
                        await server.FlushAsync(timeout.Token);
                        outcome = Outcome.Sent;
                        return;
                    }

                    stage = Stage.Api; failure = "pairing_agent_unavailable";
                    DesktopPairingDiagnostics.Record(stage, Outcome.Started, watch.ElapsedMilliseconds);
                    var api = client();
                    if (api == null) throw new InvalidOperationException();
                    failure = "pairing_backend_unavailable";
                    var apiWatch = Stopwatch.StartNew();
                    if (!api.TryPostBounded("/api/desktop_pair.php", new Dictionary<string, object> {
                        ["contract"] = "westy-desktop-v1", ["windows_sid"] = identity.UserSid, ["logon_sid"] = identity.LogonSid,
                        ["windows_session"] = session, ["companion_version"] = "0.1.1" },
                        () => timeout.IsCancellationRequested, () => Math.Max(0, 10000 - (int)apiWatch.ElapsedMilliseconds), out var response))
                        throw new OperationCanceledException();

                    stage = Stage.Reply; failure = "pairing_invalid";
                    DesktopPairingDiagnostics.Record(stage, Outcome.Started, watch.ElapsedMilliseconds);
                    // Exact response allowlist: never forward an agent API body wholesale.
                    if (response == null || !response.TryGetValue("ok", out var ok) || !(ok is bool))
                        throw new InvalidOperationException();
                    var safe = new Dictionary<string, object>();
                    foreach (var key in new[] { "ok", "reason", "contract", "pairing_id", "native_capability", "native_url", "portal_url", "expires_at" })
                        if (response.TryGetValue(key, out var value)) safe[key] = value;
                    var bytes = Encoding.UTF8.GetBytes(json.Serialize(safe) + "\n");
                    if (bytes.Length > 8192) throw new InvalidOperationException();
                    replyStarted = true;
                    await server.WriteAsync(bytes, 0, bytes.Length, timeout.Token);
                    await server.FlushAsync(timeout.Token);
                    outcome = Outcome.Sent; // Sent is not successful pairing or human consent.
                }
                catch (Exception error)
                {
                    failureError = error;
                    httpStatus = (error as ApiException)?.StatusCode ?? 0;
                    outcome = stop.IsCancellationRequested ? Outcome.Cancelled
                        : timeout.IsCancellationRequested || error is OperationCanceledException ? Outcome.TimedOut : Outcome.Failed;
                    if (outcome == Outcome.TimedOut) failure = "pairing_timeout";
                    // Only a verified companion's exact pair request may receive a
                    // fixed refusal code. Never append a second/partial reply or
                    // extend the existing overall deadline to report an error.
                    if (requestVerified && !replyStarted && !timeout.IsCancellationRequested)
                    {
                        var bytes = Encoding.UTF8.GetBytes(json.Serialize(new { ok = false, reason = failure }) + "\n");
                        try
                        {
                            await server.WriteAsync(bytes, 0, bytes.Length, timeout.Token);
                            await server.FlushAsync(timeout.Token);
                        }
                        catch { /* The stage receipt still explains the original failure. */ }
                    }
                }
                finally { DesktopPairingDiagnostics.Record(stage, outcome, watch.ElapsedMilliseconds, failureError, httpStatus); }
            }
        }
        public void Dispose()
        {
            stop.Cancel(); try { pipe?.Dispose(); } catch { }
            // Never hold SCM shutdown behind a provider/network/signature check.
        }
    }
}

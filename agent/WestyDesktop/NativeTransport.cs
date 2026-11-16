using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.IO.Pipes;
using System.Net;
using System.Net.Http;
using System.Security.Principal;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using EightWest.Endpoint;

namespace EightWest.Desktop
{
    internal sealed class PairingResponse
    {
        public bool ok { get; set; }
        public string reason { get; set; }
        public string contract { get; set; }
        public string pairing_id { get; set; }
        public string native_capability { get; set; }
        public string native_url { get; set; }
        public string portal_url { get; set; }
        public long expires_at { get; set; }

        internal static PairingResponse Parse(string wire, long now)
        {
            var json = new JavaScriptSerializer { MaxJsonLength = 8192, RecursionLimit = 8 };
            Dictionary<string, object> value;
            try { value = json.DeserializeObject(wire) as Dictionary<string, object>; }
            catch (ArgumentException) { throw new InvalidOperationException("pairing_invalid"); }
            if (value == null || !value.TryGetValue("ok", out var ok) || !(ok is bool))
                throw new InvalidOperationException("pairing_invalid");
            foreach (var key in value.Keys)
                if (key != "ok" && key != "reason" && key != "contract" && key != "pairing_id" && key != "native_capability"
                    && key != "native_url" && key != "portal_url" && key != "expires_at")
                    throw new InvalidOperationException("pairing_invalid");
            if (value.TryGetValue("reason", out var reason) && !(reason is string)) throw new InvalidOperationException("pairing_invalid");
            if (!(bool)ok) throw new InvalidOperationException(reason as string ?? "pairing_unavailable");
            foreach (var key in new[] { "contract", "pairing_id", "native_capability", "native_url", "portal_url" })
                if (!value.TryGetValue(key, out var item) || !(item is string)) throw new InvalidOperationException("pairing_invalid");
            if (!value.TryGetValue("expires_at", out var expiry) || (!(expiry is int) && !(expiry is long)))
                throw new InvalidOperationException("pairing_invalid");
            var response = json.ConvertToType<PairingResponse>(value);
            if (response.contract != DesktopContract.Version || !DesktopContract.IsId(response.pairing_id)
                || !System.Text.RegularExpressions.Regex.IsMatch(response.native_capability, @"\A[a-f0-9]{64}\z")
                || DesktopContract.Origin(response.native_url) == "" || DesktopContract.Origin(response.portal_url) == ""
                || !Uri.TryCreate(response.native_url, UriKind.Absolute, out var native)
                || !native.AbsolutePath.EndsWith("/api/desktop_native.php", StringComparison.Ordinal)
                || native.Query != "" || native.Fragment != "" || response.expires_at <= now
                || response.expires_at > now + 3600)
                throw new InvalidOperationException("pairing_invalid");
            return response;
        }
    }
    internal sealed class NativeReply
    {
        public bool ok { get; set; }
        public string reason { get; set; }
        public string state { get; set; }
        public string task_id { get; set; }
        public string epoch { get; set; }
        public DesktopGrant grant { get; set; }
        public CuaCommand cua { get; set; }
        internal bool LegacyDesktopRequested { get; set; }
        public ShellCommand shell { get; set; }
        public ShellClock shell_clock { get; set; }
        public ShellClock desktop_clock { get; set; }
        // Only on a held poll: something changed while the server waited, so poll again now.
        public bool again { get; set; }
        public ConnectionLease connection { get; set; }
        internal TerminalReply Terminal { get; set; }
    }

    // Only exact authenticated response correlation may acknowledge a refusal.
    // No raw payload, script, capability or exception text is retained here.
    internal sealed class NativeShellRefusalException : InvalidOperationException
    {
        internal readonly string ActionId, Fingerprint, Reason;
        private NativeShellRefusalException(string action,string fingerprint,string reason) : base(reason)
        { ActionId=action;Fingerprint=fingerprint;Reason=reason; }
        internal static NativeShellRefusalException Correlate(string action,string fingerprint,string session,string pairing,string reason)
        {
            if(!DesktopContract.IsId(action)||!DesktopContract.IsId(session)||session!=pairing
                ||fingerprint==null||!System.Text.RegularExpressions.Regex.IsMatch(fingerprint,@"\A[a-f0-9]{64}\z"))return null;
            return new NativeShellRefusalException(action,fingerprint,reason);
        }
        internal static string SafeReason(Exception error)
            => error is InvalidOperationException && (error.Message=="native_clock_invalid"||error.Message=="native_deadline_expired")
                ? error.Message : "native_invalid_command";
    }

    internal sealed class NativeTransport : IDisposable
    {
        private readonly JavaScriptSerializer json = new JavaScriptSerializer { MaxJsonLength = 4 * 1024 * 1024, RecursionLimit = 32 };
        private readonly HttpClient client;
        private PairingResponse pairing;
        private PairingLifetime lifetime;
        internal string PairingId => pairing?.pairing_id;
        public string PortalUrl => pairing?.portal_url;
        public NativeTransport()
        {
            client = new HttpClient(new HttpClientHandler { AllowAutoRedirect = false, UseCookies = false });
            client.Timeout = TimeSpan.FromSeconds(15);
        }
        public async Task Connect(CancellationToken cancellation)
        {
            // Keep the same pipe and fixed SCM service handle through the exchange.
            using (var pipe = await BrokerPipe.Connect(cancellation))
            using (var identity = BrokerIdentity.RequireAgent(pipe))
            {
                var request = Encoding.UTF8.GetBytes("{\"contract\":\"westy-desktop-v1\",\"action\":\"pair\"}\n");
                await pipe.WriteAsync(request, 0, request.Length, cancellation);
                await pipe.FlushAsync(cancellation);
                var buffer = new byte[8192]; var count = 0;
                using (var timeout = CancellationTokenSource.CreateLinkedTokenSource(cancellation))
                {
                    timeout.CancelAfter(10000);
                    try
                    {
                        while (count < buffer.Length)
                        {
                            var read = await pipe.ReadAsync(buffer, count, 1, timeout.Token);
                            if (read == 0) break;
                            if (buffer[count++] == 10) break;
                        }
                    }
                    catch (OperationCanceledException) when (!cancellation.IsCancellationRequested)
                    { throw new InvalidOperationException("pairing_timeout"); }
                }
                if (count == 0 || count == buffer.Length || buffer[count - 1] != 10)
                    throw new InvalidOperationException("pairing_unavailable");
                identity.Recheck();
                pairing = PairingResponse.Parse(new UTF8Encoding(false, true).GetString(buffer, 0, count), DesktopContract.Now);
                DesktopContract.Clock.Bind(pairing.pairing_id);
                lifetime = new PairingLifetime(pairing.pairing_id, pairing.expires_at, DesktopContract.Now);
            }
        }
        public async Task<NativeReply> Send(string operation, object data, CancellationToken cancellation)
        {
            var expected = pairing; var expectedLifetime = lifetime;
            if (expected == null || expectedLifetime == null || !expectedLifetime.Active || expectedLifetime.ExpiresAt <= DesktopContract.Now)
                throw new InvalidOperationException("pairing_expired");
            using (var request = new HttpRequestMessage(HttpMethod.Post, pairing.native_url))
            {
                request.Headers.Authorization = new System.Net.Http.Headers.AuthenticationHeaderValue("Bearer", pairing.native_capability);
                request.Content = new StringContent(json.Serialize(new { contract = DesktopContract.Version,
                    pairing_id = pairing.pairing_id, operation, data }), Encoding.UTF8, "application/json");
                var requestStarted=Stopwatch.GetTimestamp();var expectedPairing=pairing.pairing_id;
                using (var response = await client.SendAsync(request, HttpCompletionOption.ResponseHeadersRead, cancellation))
                {
                    // Preserve the pairing across temporary service failures. Callers
                    // may poll presence again; no command/start is retried here.
                    if ((int)response.StatusCode >= 500 || (int)response.StatusCode == 408 || (int)response.StatusCode == 429)
                    {
                        CompanionDiagnostics.Record(operation, "http_failure", status: (int)response.StatusCode);
                        throw new HttpRequestException("service_temporarily_unavailable");
                    }
                    if ((int)response.StatusCode >= 300 && (int)response.StatusCode < 400) throw new InvalidOperationException("redirect_refused");
                    if (response.Content.Headers.ContentLength > 131072) throw new InvalidOperationException("response_too_large");
                    using (var stream = await response.Content.ReadAsStreamAsync())
                    using (var memory = new MemoryStream())
                    {
                        var buffer = new byte[4096]; int read;
                        while ((read = await stream.ReadAsync(buffer, 0, buffer.Length, cancellation)) != 0)
                        {
                            if (memory.Length + read > 131072) throw new InvalidOperationException("response_too_large");
                            memory.Write(buffer, 0, read);
                        }
                        var wire = new UTF8Encoding(false, true).GetString(memory.ToArray());
                        var received = Stopwatch.GetTimestamp();
                        if (!ReferenceEquals(pairing, expected) || !ReferenceEquals(lifetime, expectedLifetime) || !expectedLifetime.Active)
                            throw new InvalidOperationException("native_pairing_changed");
                        var result = ParseReply(wire,response.IsSuccessStatusCode,operation,expectedPairing,requestStarted,received);
                        if (operation == "connection" && result.connection != null)
                        {
                            expectedLifetime.Accept(result.connection, DesktopContract.Now,
                                (long)Math.Ceiling((received - requestStarted) * 1000d / Stopwatch.Frequency));
                            DesktopContract.Clock.Sample(expectedPairing, result.connection.server_unix_ms, requestStarted, received);
                        }
                        return result;
                    }
                }
            }
        }
        internal static NativeReply ParseReply(string wire,bool success,string operation,string pairing,long started,long received,
            Func<long> clock=null,long? frequency=null)
        {
            var serializer=new JavaScriptSerializer { MaxJsonLength=4*1024*1024,RecursionLimit=32 };
            Dictionary<string,object> value;
            try { value=serializer.DeserializeObject(wire) as Dictionary<string,object>; }
            catch(ArgumentException){throw new InvalidOperationException("invalid_response");}
            if (operation == "connection")
            {
                if (!success && WireValidation.Reply(value))
                    throw new InvalidOperationException(value.TryGetValue("reason", out var reason) ? reason as string : "connection_unavailable");
                if (!success || !WireValidation.Connection(value)) throw new InvalidOperationException("connection_lease_invalid");
                var connection = serializer.Deserialize<NativeReply>(wire);
                if (connection.connection != null && connection.connection.pairing_id != pairing)
                    throw new InvalidOperationException("native_pairing_changed");
                return connection;
            }
            if (operation.StartsWith("terminal_", StringComparison.Ordinal))
            {
                if (!success) throw new InvalidOperationException("terminal_unavailable");
                var elapsed = checked((int)Math.Ceiling((received - started) * 1000d / (frequency ?? Stopwatch.Frequency)));
                var terminal = TerminalReply.Parse(value, operation, "user", pairing, elapsed);
                return new NativeReply { ok = true, state = terminal.State, Terminal = terminal };
            }
            NativeShellRefusalException refusal=null;
            if(success&&operation=="shell_poll"&&value!=null&&value.TryGetValue("ok",out var ok)&&ok is bool&&(bool)ok
                &&value.TryGetValue("state",out var state)&&state as string=="claimed"
                &&value.TryGetValue("shell",out var raw)&&raw is Dictionary<string,object> fields)
            {
                fields.TryGetValue("action_id",out var action);fields.TryGetValue("fingerprint",out var fingerprint);fields.TryGetValue("session_id",out var session);
                refusal=NativeShellRefusalException.Correlate(action as string,fingerprint as string,session as string,pairing,"native_invalid_wire");
            }
            if(!WireValidation.Reply(value))throw (Exception)refusal??new InvalidOperationException("invalid_response");
            var result=serializer.Deserialize<NativeReply>(wire);
            if(result==null||!result.ok||!success)throw new InvalidOperationException(result?.reason??"connection_unavailable");
            // Retain only an unsupported-protocol marker so a stale server tool
            // stops this task without rebuilding the removed desktop action model.
            result.LegacyDesktopRequested = value.TryGetValue("action", out var oldAction) && oldAction != null
                || value.TryGetValue("observe", out var observe) && (bool)observe
                || value.TryGetValue("windows", out var windows) && (bool)windows;
            if((result.grant!=null&&result.grant.session_id!=pairing)
                ||(result.cua!=null&&result.cua.session_id!=pairing))
                throw new InvalidOperationException("native_pairing_changed");
            if(operation=="poll")
            {
                // A held poll says how long the server waited; only the rest was the network.
                if(result.desktop_clock?.held_ms!=null)DesktopContract.Clock.SampleHeld(pairing,result.desktop_clock.server_unix_ms,started,received,result.desktop_clock.held_ms.Value);
                else if(result.desktop_clock!=null)DesktopContract.Clock.Sample(pairing,result.desktop_clock.server_unix_ms,started,received);
                else if(result.grant?.contract==DesktopContract.ControlVersion||result.cua!=null)
                    throw new InvalidOperationException("desktop_clock_invalid");
            }
            else if(result.desktop_clock!=null)throw new InvalidOperationException("desktop_clock_invalid");
            if(operation=="shell_poll"&&result.shell!=null)
            {
                if(result.state!="claimed")throw new InvalidOperationException("invalid_response");
                try
                {
                    if(result.shell.session_id!=pairing||result.shell_clock==null)
                        throw new InvalidOperationException("native_clock_invalid");
                    result.shell.Deadline=ShellDeadline.FromResponse(result.shell.expires_at,result.shell_clock.server_unix_ms,started,received,clock,frequency);
                }
                catch(InvalidOperationException error)
                {
                    throw (Exception)NativeShellRefusalException.Correlate(result.shell.action_id,result.shell.fingerprint,result.shell.session_id,pairing,
                        NativeShellRefusalException.SafeReason(error))??error;
                }
            }
            return result;
        }
        public void Disconnect() { lifetime?.Disconnect(); lifetime = null; pairing = null; }
        public void Dispose() { Disconnect(); client.Dispose(); }
    }

    // The poll of a running task. A server that accepted westy-cua-v2 holds it until something
    // changes. A held poll never carries work: it says "again", and the next poll claims the
    // work on a fresh request.
    internal static class HeldPoll
    {
        internal sealed class Outcome { internal NativeReply Reply; internal bool Waits; }

        // If the server is rolled back to a release that does not know the waiting form, it
        // refuses it as an invalid request. The plain poll is then sent at once, in its place,
        // so the task carries on with one-second polls. Any other refusal is the caller's.
        internal static async Task<Outcome> Send(Func<object, Task<NativeReply>> send, bool wait, int milliseconds)
        {
            if (wait)
            {
                try { return new Outcome { Reply = await send(new { clock_version = 1, wait_ms = milliseconds }), Waits = true }; }
                catch (InvalidOperationException refused) when (refused.Message == "invalid_request") { }
            }
            return new Outcome { Reply = await send(new { clock_version = 1 }), Waits = false };
        }

        // Whether to poll again at once and not on the next one-second tick: after a poll the
        // server held for a real wait, or one it cut short to say something changed. A server
        // that keeps saying "again" with nothing to do is believed twice in a row, no more.
        internal static bool AskAgain(bool waits, bool again, long elapsedMilliseconds, ref int shortAgains)
        {
            if (!waits) { shortAgains = 0; return false; }
            if (elapsedMilliseconds >= 900) { shortAgains = 0; return true; }
            if (!again) { shortAgains = 0; return false; }
            return ++shortAgains <= 2;
        }
    }

    internal static class BrokerPipe
    {
        [System.Runtime.InteropServices.DllImport("kernel32.dll", CharSet = System.Runtime.InteropServices.CharSet.Unicode, SetLastError = true)]
        private static extern bool WaitNamedPipe(string name, uint timeout);
        [System.Runtime.InteropServices.DllImport("kernel32.dll", CharSet = System.Runtime.InteropServices.CharSet.Unicode, SetLastError = true)]
        private static extern Microsoft.Win32.SafeHandles.SafePipeHandle CreateFile(string name, uint access, uint share,
            IntPtr security, uint creation, uint flags, IntPtr template);
        public static Task<NamedPipeClientStream> Connect(CancellationToken cancellation)
        {
            return Task.Run(() =>
            {
                const string name = @"\\.\pipe\8WestIT.Westy.Pair.v1";
                cancellation.ThrowIfCancellationRequested();
                if (!WaitNamedPipe(name, 5000)) throw new InvalidOperationException("broker_unavailable");
                // Individual rights omit FILE_CREATE_PIPE_INSTANCE. SQOS identification
                // prevents the service from borrowing the caller's network authority.
                var handle = CreateFile(name, 0x00100183, 0, IntPtr.Zero, 3,
                    0x40000000 | 0x00100000 | 0x00010000, IntPtr.Zero);
                if (handle.IsInvalid) { handle.Dispose(); throw new InvalidOperationException("broker_unavailable"); }
                return new NamedPipeClientStream(PipeDirection.InOut, true, true, handle);
            }, cancellation);
        }
    }

}

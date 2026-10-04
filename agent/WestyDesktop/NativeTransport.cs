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
    }
    internal sealed class NativeReply
    {
        public bool ok { get; set; }
        public string reason { get; set; }
        public string state { get; set; }
        public string task_id { get; set; }
        public string epoch { get; set; }
        public DesktopGrant grant { get; set; }
        public DesktopAction action { get; set; }
        public bool observe { get; set; }
        public string observation_request_id { get; set; }
    }

    internal sealed class NativeTransport : IDisposable
    {
        private readonly JavaScriptSerializer json = new JavaScriptSerializer { MaxJsonLength = 4 * 1024 * 1024, RecursionLimit = 32 };
        private readonly HttpClient client;
        private PairingResponse pairing;
        public string PortalUrl => pairing?.portal_url;
        public NativeTransport()
        {
            client = new HttpClient(new HttpClientHandler { AllowAutoRedirect = false, UseCookies = false });
            client.Timeout = TimeSpan.FromSeconds(15);
        }
        public async Task Connect(CancellationToken cancellation)
        {
            // The pipe peer is additionally checked against the SCM-owned agent
            // process before any response is trusted (no local HTTP listener).
            using (var pipe = await BrokerPipe.Connect(cancellation))
            {
                BrokerIdentity.RequireAgent(pipe);
                var request = Encoding.UTF8.GetBytes("{\"contract\":\"westy-desktop-v1\",\"action\":\"pair\"}\n");
                await pipe.WriteAsync(request, 0, request.Length, cancellation);
                await pipe.FlushAsync(cancellation);
                var buffer = new byte[8192]; var count = 0;
                using (var timeout = CancellationTokenSource.CreateLinkedTokenSource(cancellation))
                {
                    timeout.CancelAfter(10000);
                    while (count < buffer.Length)
                    {
                        var read = await pipe.ReadAsync(buffer, count, 1, timeout.Token);
                        if (read == 0) break;
                        if (buffer[count++] == 10) break;
                    }
                }
                if (count == 0 || count == buffer.Length || buffer[count - 1] != 10)
                    throw new InvalidOperationException("pairing_unavailable");
                var response = json.Deserialize<PairingResponse>(Encoding.UTF8.GetString(buffer, 0, count));
                if (response == null || !response.ok) throw new InvalidOperationException(response?.reason ?? "pairing_unavailable");
                if (response.contract != DesktopContract.Version || !DesktopContract.IsId(response.pairing_id)
                    || response.native_capability == null || !System.Text.RegularExpressions.Regex.IsMatch(response.native_capability, @"\A[a-f0-9]{64}\z")
                    || DesktopContract.Origin(response.native_url) == "" || DesktopContract.Origin(response.portal_url) == ""
                    || !Uri.TryCreate(response.native_url, UriKind.Absolute, out var native)
                    || !native.AbsolutePath.EndsWith("/api/desktop_native.php", StringComparison.Ordinal)
                    || native.Query != "" || native.Fragment != "" || response.expires_at <= DesktopContract.Now
                    || response.expires_at > DesktopContract.Now + 3600)
                    throw new InvalidOperationException("pairing_invalid");
                pairing = response;
            }
        }
        public async Task<NativeReply> Send(string operation, object data, CancellationToken cancellation)
        {
            if (pairing == null || pairing.expires_at <= DesktopContract.Now) throw new InvalidOperationException("pairing_expired");
            using (var request = new HttpRequestMessage(HttpMethod.Post, pairing.native_url))
            {
                request.Headers.Authorization = new System.Net.Http.Headers.AuthenticationHeaderValue("Bearer", pairing.native_capability);
                request.Content = new StringContent(json.Serialize(new { contract = DesktopContract.Version,
                    pairing_id = pairing.pairing_id, operation, data }), Encoding.UTF8, "application/json");
                using (var response = await client.SendAsync(request, HttpCompletionOption.ResponseHeadersRead, cancellation))
                {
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
                        if (!WireValidation.Reply(json.DeserializeObject(wire) as Dictionary<string, object>))
                            throw new InvalidOperationException("invalid_response");
                        var result = json.Deserialize<NativeReply>(wire);
                        if (result == null || !result.ok || !response.IsSuccessStatusCode)
                            throw new InvalidOperationException(result?.reason ?? "connection_unavailable");
                        return result;
                    }
                }
            }
        }
        public void Dispose() { pairing = null; client.Dispose(); }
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

    internal static class BrokerIdentity
    {
        [System.Runtime.InteropServices.DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool GetNamedPipeServerProcessId(Microsoft.Win32.SafeHandles.SafePipeHandle handle, out uint process);
        public static void RequireAgent(NamedPipeClientStream pipe)
        {
            if (!GetNamedPipeServerProcessId(pipe.SafePipeHandle, out var pid)) throw new InvalidOperationException("broker_unverified");
            EightWest.DesktopSecurity.DesktopCompanionTrust.RequirePeer(pid,
                EightWest.DesktopSecurity.DesktopCompanionTrust.AgentPath, typeof(BrokerIdentity).Assembly.Location, 0);
        }
    }
}

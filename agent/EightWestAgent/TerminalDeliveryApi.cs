using System;
using System.Collections.Generic;
using System.IO;
using System.Net;
using System.Net.Http;
using System.Net.Http.Headers;
using System.Net.Sockets;
using System.Text;
using System.Threading;
using System.Web.Script.Serialization;

namespace EightWest.Agent
{
    public enum TerminalPostFailure { None, Timeout, Transport, Cancelled, HttpRejected, InvalidResponse, UnsupportedProbe }

    public partial class ApiClient
    {
        // Request-local classification for SYSTEM capability/poll only. Existing
        // API methods and immutable progress retry behavior are unchanged.
        public bool TryPostTerminalDeliveryBounded(string operation, object data,
            Func<bool> cancelled, Func<int> remainingMilliseconds,
            out Dictionary<string, object> response, out TerminalPostFailure failure)
        {
            response = null;
            if (operation != "terminal_delivery_capabilities" && operation != "terminal_poll")
            { failure = TerminalPostFailure.InvalidResponse; return false; }
            var observed = new TerminalResponseObservation();
            // The operation owns/disposes its cancellation source, even if the
            // bounded wrapper discards a late underlying task after aborting it.
            try
            {
                var ok = TryRunBoundedOperation(cancelled, remainingMilliseconds, () =>
                {
                    using (var abort = new CancellationTokenSource())
                    {
                        observed.BindCancellation(abort);
                        return SendTerminalDelivery(operation, data, observed, abort.Token, cancelled, remainingMilliseconds);
                    }
                }, observed.AbortRequest, out response);
                if (ok) { failure = TerminalPostFailure.None; return true; }
                failure = TerminalFenceFailure(observed, cancelled, remainingMilliseconds);
            }
            catch (ApiException) { failure = observed.UnsupportedProbe ? TerminalPostFailure.UnsupportedProbe : TerminalPostFailure.HttpRejected; }
            catch (HttpRequestException error)
            {
                Exception cause = error;
                while (cause.InnerException != null && !(cause is WebException) && !(cause is SocketException)) cause = cause.InnerException;
                failure = observed.HttpRejected ? TerminalPostFailure.HttpRejected
                    : cause is WebException web ? TerminalNetworkFailure(web.Status, observed, cancelled, remainingMilliseconds)
                    : cause is SocketException || cause is IOException ? TerminalPostFailure.Transport : TerminalPostFailure.InvalidResponse;
            }
            catch (WebException error) { failure = observed.HttpRejected ? TerminalPostFailure.HttpRejected : TerminalNetworkFailure(error.Status, observed, cancelled, remainingMilliseconds); }
            catch (OperationCanceledException) { failure = TerminalFenceFailure(observed, cancelled, remainingMilliseconds); }
            catch (IOException) { failure = observed.HttpRejected ? TerminalPostFailure.HttpRejected : TerminalPostFailure.Transport; }
            catch (Exception error) when (error is ArgumentException || error is InvalidOperationException || error is FormatException || error is NotSupportedException)
            { failure = observed.HttpRejected ? TerminalPostFailure.HttpRejected : TerminalPostFailure.InvalidResponse; }
            response = null;
            return false;
        }

        private Dictionary<string, object> SendTerminalDelivery(string operation, object data, TerminalResponseObservation observed,
            CancellationToken abort, Func<bool> cancelled, Func<int> remainingMilliseconds)
        {
            RequireBudget(cancelled, remainingMilliseconds);
            var serializer = new JavaScriptSerializer { MaxJsonLength = 16_000_000 };
            var body = serializer.Serialize(new { contract = EightWest.Endpoint.TerminalExecution.Contract, operation, data });
            RequireBudget(cancelled, remainingMilliseconds);
            using (var handler = new HttpClientHandler { AllowAutoRedirect = false, UseCookies = false })
            using (var client = new HttpClient(handler) { Timeout = Timeout.InfiniteTimeSpan })
            using (var request = new HttpRequestMessage(HttpMethod.Post, _baseUrl + "/api/endpoint_terminal.php"))
            {
                request.Headers.UserAgent.ParseAdd("EightWestAgent/" + Worker.Version);
                request.Headers.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
                if (!string.IsNullOrEmpty(_token)) request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", _token);
                request.Content = new StringContent(body, Encoding.UTF8, "application/json");
                RequireBudget(cancelled, remainingMilliseconds);
                // HttpWebRequest buffers some error bodies before surfacing their
                // status. Read headers first so a delayed refusal stays a refusal.
                using (var reply = client.SendAsync(request, HttpCompletionOption.ResponseHeadersRead, abort).GetAwaiter().GetResult())
                {
                    observed.Status = (int)reply.StatusCode;
                    observed.BindResponse(reply, abort);
                    RequireBudget(cancelled, remainingMilliseconds);
                    if (observed.HttpRejected)
                    {
                        if (operation == "terminal_delivery_capabilities" && reply.StatusCode == HttpStatusCode.BadRequest)
                        {
                            using (var reader = new StreamReader(reply.Content.ReadAsStreamAsync().GetAwaiter().GetResult()))
                            {
                                var buffer = new char[1025]; var length = reader.ReadBlock(buffer, 0, buffer.Length);
                                RequireBudget(cancelled, remainingMilliseconds);
                                if (length <= 1024)
                                {
                                    try
                                    {
                                        var value = serializer.Deserialize<Dictionary<string, object>>(new string(buffer, 0, length));
                                        observed.UnsupportedProbe = value != null && value.Count == 2
                                            && value.TryGetValue("ok", out var ok) && ok is bool && !(bool)ok
                                            && value.TryGetValue("reason", out var reason) && reason as string == "unsupported_action";
                                    }
                                    catch (ArgumentException) { }
                                    catch (InvalidOperationException) { }
                                }
                            }
                        }
                        throw new ApiException(observed.Status, "request_failed");
                    }
                    using (var reader = new StreamReader(reply.Content.ReadAsStreamAsync().GetAwaiter().GetResult()))
                    {
                        var raw = reader.ReadToEnd(); RequireBudget(cancelled, remainingMilliseconds);
                        var value = serializer.Deserialize<Dictionary<string, object>>(raw);
                        RequireBudget(cancelled, remainingMilliseconds);
                        return value ?? throw new InvalidOperationException("terminal_delivery_response_invalid");
                    }
                }
            }
        }

        private static TerminalPostFailure TerminalNetworkFailure(WebExceptionStatus status, TerminalResponseObservation observed,
            Func<bool> cancelled, Func<int> remainingMilliseconds)
        {
            switch (status)
            {
                case WebExceptionStatus.Timeout: return TerminalPostFailure.Timeout;
                case WebExceptionStatus.RequestCanceled: return TerminalFenceFailure(observed, cancelled, remainingMilliseconds);
                case WebExceptionStatus.ConnectFailure:
                case WebExceptionStatus.ConnectionClosed:
                case WebExceptionStatus.NameResolutionFailure:
                case WebExceptionStatus.ProxyNameResolutionFailure:
                case WebExceptionStatus.ReceiveFailure:
                case WebExceptionStatus.SendFailure:
                case WebExceptionStatus.KeepAliveFailure: return TerminalPostFailure.Transport;
                default: return TerminalPostFailure.InvalidResponse; // TLS trust/protocol/configuration is not transport loss.
            }
        }

        private static TerminalPostFailure TerminalFenceFailure(TerminalResponseObservation observed, Func<bool> cancelled, Func<int> remainingMilliseconds)
        {
            if (observed.HttpRejected) return TerminalPostFailure.HttpRejected;
            try
            {
                if (cancelled == null || remainingMilliseconds == null) return TerminalPostFailure.InvalidResponse;
                if (cancelled()) return TerminalPostFailure.Cancelled;
                return remainingMilliseconds() <= 0 ? TerminalPostFailure.Timeout : TerminalPostFailure.InvalidResponse;
            }
            catch { return TerminalPostFailure.InvalidResponse; }
        }

        private sealed class TerminalResponseObservation
        {
            private int status, unsupported, aborted;
            private HttpResponseMessage response;
            private CancellationTokenSource cancellation;
            public int Status { get => Volatile.Read(ref status); set => Volatile.Write(ref status, value); }
            public bool HttpRejected => Status > 0 && (Status < 200 || Status >= 300);
            public bool UnsupportedProbe { get => Volatile.Read(ref unsupported) == 1; set => Volatile.Write(ref unsupported, value ? 1 : 0); }
            public void BindCancellation(CancellationTokenSource value)
            { Interlocked.Exchange(ref cancellation, value); if (Volatile.Read(ref aborted) != 0) value.Cancel(); }
            public void AbortRequest()
            {
                Interlocked.Exchange(ref aborted, 1);
                try { Volatile.Read(ref cancellation)?.Cancel(); } catch (ObjectDisposedException) { }
                finally { AbortResponse(); }
            }
            public void BindResponse(HttpResponseMessage value, CancellationToken abort)
            { Interlocked.Exchange(ref response, value); if (abort.IsCancellationRequested) AbortResponse(); }
            public void AbortResponse() { Interlocked.Exchange(ref response, null)?.Dispose(); }
        }
    }
}

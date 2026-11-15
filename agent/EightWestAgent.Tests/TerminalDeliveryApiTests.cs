using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Net;
using System.Net.Sockets;
using System.Linq;
using System.Reflection;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using EightWest.Agent;
using EightWest.Endpoint;

namespace EightWest.Agent.Tests
{
    internal static class TerminalDeliveryApiTests
    {
        private static readonly object Request = new { runtime = "synthetic" };
        public static async Task Run(Action<bool, string> check)
        {
            foreach (var status in new[] { 400, 401, 403, 408, 409, 429, 500, 503 })
            {
                var result = await Case(status, "{\"ok\":false,\"reason\":\"synthetic-untrusted-body\"}");
                check(!result.Item1 && result.Item2 == TerminalPostFailure.HttpRejected && result.Item3 == null,
                    "delivery HTTP " + status + " is not a retryable transport loss and exposes no error body");
            }
            var unsupported = "{\"ok\":false,\"reason\":\"unsupported_action\"}";
            check((await Case(400, unsupported, true)).Item2 == TerminalPostFailure.UnsupportedProbe,
                "only the exact bounded legacy capability response selects unsupported");
            check((await Case(400, unsupported)).Item2 == TerminalPostFailure.HttpRejected,
                "the same HTTP body on a claim cannot select legacy fallback");
            foreach (var body in new[] { "malformed", "{\"ok\":false,\"reason\":\"unsupported_action\",\"extra\":true}", new string('x', 1025) })
                check((await Case(400, body, true)).Item2 == TerminalPostFailure.HttpRejected,
                    "malformed, widened or oversized capability refusal is not explicit unsupported");
            check((await Case(302, "", false)).Item2 == TerminalPostFailure.HttpRejected,"redirect refusal is never retried or followed");
            check((await Case(200, "not JSON")).Item2 == TerminalPostFailure.InvalidResponse,"malformed successful JSON is not network loss");
            var valid = await Case(200, "{\"ok\":true,\"state\":\"idle\"}");
            check(valid.Item1 && valid.Item2 == TerminalPostFailure.None && (string)valid.Item3["state"] == "idle","one valid bounded delivery response is returned");
            check((await Case(200, "{\"ok\":true,\"state\":\"idle\"}", false, 3000, 1000)).Item2 == TerminalPostFailure.Timeout,
                "lost successful response body reaches the real request timeout category");
            check((await Case(400, unsupported, true, 3000, 1000)).Item2 == TerminalPostFailure.HttpRejected,
                "observed HTTP refusal stays non-retryable when its body misses the deadline");

            var listener = new TcpListener(IPAddress.Loopback, 0); listener.Start();
            var port = ((IPEndPoint)listener.LocalEndpoint).Port;
            var api = new ApiClient("http://127.0.0.1:" + port, "synthetic-terminal-test-token");
            try
            {
                check(!api.TryPostTerminalDeliveryBounded("terminal_poll", Request, () => true, () => 1000, out var cancelled, out var failure)
                    && failure == TerminalPostFailure.Cancelled && cancelled == null && !listener.Pending(),
                    "pre-cancelled delivery starts no HTTP request");
            }
            finally { listener.Stop(); }
            var clock = Stopwatch.StartNew();
            check(!api.TryPostTerminalDeliveryBounded("terminal_poll", Request, () => false, () => Math.Max(0, 1000 - (int)clock.ElapsedMilliseconds), out var missing, out var lost)
                && (lost == TerminalPostFailure.Transport || lost == TerminalPostFailure.Timeout) && missing == null,
                "actual refused loopback connection is classified as transport loss without a fabricated HTTP refusal");
            await DelayedClaim(check);
        }

        private static async Task DelayedClaim(Action<bool, string> check)
        {
            var listener = new TcpListener(IPAddress.Loopback, 0); listener.Start();
            var port = ((IPEndPoint)listener.LocalEndpoint).Port;
            var requests = new List<Dictionary<string, object>>(); var received = new List<long>(); var clock = Stopwatch.StartNew();
            var json = new JavaScriptSerializer(); var action = Guid.NewGuid().ToString("N"); var now = DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
            var payload = json.Serialize(new { action_id = action, run_id = Guid.NewGuid().ToString("N"), session_id = Guid.NewGuid().ToString("N"),
                command = "Write-Output 'unexecuted loopback grant'", working_directory = (string)null, execution_context = "system",
                runtime = TerminalExecution.Runtime, tty = false, timeout_seconds = 60, expires_at = now / 1000 + 60 });
            string hash; using (var sha = SHA256.Create()) hash = BitConverter.ToString(sha.ComputeHash(Encoding.UTF8.GetBytes(TerminalExecution.Contract + "\n" + payload))).Replace("-", "").ToLowerInvariant();
            var escaped = 0; var accepted = 0; string bound = null;
            // Diagnostics for the timing assertion below: when each poll's connection was accepted,
            // and how busy the process was when this fixture started.
            var connected = new List<long>();
            int poolFree, ioFree, poolMax, ioMax;
            ThreadPool.GetMaxThreads(out poolMax, out ioMax); ThreadPool.GetAvailableThreads(out poolFree, out ioFree);
            var busyAtStart = poolMax - poolFree; var threadsAtStart = Process.GetCurrentProcess().Threads.Count;
            // How many thread-pool workers are busy while the first poll is in flight (the portal is
            // holding its answer). The request itself must be on its own thread: at most the one
            // pool thread that watches its deadline may be busy.
            var busyInFlight = new List<int>();
            using (var stop = new CancellationTokenSource())
            {
                // The synthetic portal runs on its own thread with blocking sockets. The timing
                // assertion below measures the times IT records, so they must never wait for a
                // thread-pool thread. The client under test holds pool threads while a request is
                // in flight; on a two-processor machine the pool then takes about a second to start
                // another one. A pool-scheduled server recorded the first poll that much late, and
                // the gap between the two polls looked about a second shorter than it was.
                var serverDone = new TaskCompletionSource<bool>(TaskCreationOptions.RunContinuationsAsynchronously);
                var serverThread = new Thread(() =>
                {
                  try
                  {
                    for (var index = 0; index < 3; index++)
                    {
                        using (var client = listener.AcceptTcpClient())
                        using (var stream = client.GetStream())
                        {
                            var connectedAt = clock.ElapsedMilliseconds;
                            stream.ReadTimeout = 30000; stream.WriteTimeout = 30000;
                            var request = json.Deserialize<Dictionary<string, object>>(ReadRequestBlocking(stream));
                            var operation = (string)request["operation"]; var fields = (Dictionary<string, object>)request["data"];
                            Dictionary<string, object> reply;
                            if (index == 0)
                            {
                                if (operation != "terminal_delivery_capabilities") throw new Exception("First operation was not the capability probe");
                                reply = new Dictionary<string, object> { ["ok"] = true, ["state"] = "ready", ["delivery_version"] = 1 };
                            }
                            else
                            {
                                if (operation != "terminal_poll") throw new Exception("Unexpected claim operation");
                                requests.Add(fields); received.Add(clock.ElapsedMilliseconds); connected.Add(connectedAt);
                                if (bound == null) { bound = (string)fields["delivery_id"]; accepted++; }
                                if ((string)fields["delivery_id"] != bound) throw new Exception("Retry changed the delivery identity");
                                reply = new Dictionary<string, object> { ["ok"] = true, ["state"] = "claimed", ["server_unix_ms"] = DateTimeOffset.UtcNow.ToUnixTimeMilliseconds(),
                                    ["terminal"] = new Dictionary<string, object> { ["contract"] = TerminalExecution.Contract, ["payload_json"] = payload,
                                        ["fingerprint"] = hash, ["approval_required"] = false, ["effect"] = "synthetic" },
                                    ["delivery"] = new Dictionary<string, object> { ["version"] = 1, ["delivery_id"] = bound, ["action_id"] = action, ["fingerprint"] = hash } };
                            }
                            var bytes = Encoding.UTF8.GetBytes(json.Serialize(reply));
                            var header = Encoding.ASCII.GetBytes("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: " + bytes.Length + "\r\n\r\n");
                            stream.Write(header, 0, header.Length);
                            // First wrapper has timed out before its body completes. While it is still
                            // waiting (the first three seconds), sample the thread pool twice.
                            if (index == 1)
                            {
                                foreach (var wait in new[] { 800, 800, 2600 })
                                {
                                    if (stop.Token.WaitHandle.WaitOne(wait)) throw new OperationCanceledException(stop.Token);
                                    if (busyInFlight.Count < 2)
                                    {
                                        int free, io; ThreadPool.GetAvailableThreads(out free, out io);
                                        busyInFlight.Add(poolMax - free);
                                    }
                                }
                            }
                            try { stream.Write(bytes, 0, bytes.Length); }
                            catch (IOException) when (index == 1) { /* The timed-out production wrapper closed its connection. */ }
                        }
                    }
                    serverDone.TrySetResult(true);
                  }
                  catch (Exception error) { serverDone.TrySetException(error); }
                }) { IsBackground = true, Name = "delivery-fixture-portal" };
                serverThread.Start();
                Task server = serverDone.Task;
                var api = new ApiClient("http://127.0.0.1:" + port, "synthetic-delivery-loopback");
                var workerType = typeof(ApiClient).Assembly.GetType("EightWest.Agent.EndpointTerminalWorker", true);
                var worker = (IDisposable)Activator.CreateInstance(workerType, new object[] { (Func<ApiClient>)(() => api) });
                var transport = (Func<string, object, CancellationToken, Task<TerminalReply>>)Delegate.CreateDelegate(
                    typeof(Func<string, object, CancellationToken, Task<TerminalReply>>), worker, workerType.GetMethod("SendDelivery", BindingFlags.Instance | BindingFlags.NonPublic));
                using (worker)
                using (var peer = new TerminalPeer("unused", "unused", (operation, data, token) =>
                { escaped++; throw new Exception("No Start, Stop, receipt or execution is allowed in this fixture"); }, null, transport))
                {
                    IDisposable prepared = null;
                    try
                    {
                        // Invoke only the real pre-grant helper. RunOnce/Start and the
                        // installed image/storage paths are never entered by this mode.
                        var task = (Task)typeof(TerminalPeer).GetMethod("PollSystemDelivery", BindingFlags.Instance | BindingFlags.NonPublic)
                            .Invoke(peer, new object[] { stop.Token, 0 });
                        await task;
                        prepared = (IDisposable)task.GetType().GetProperty("Result").GetValue(task);
                        var reply = (TerminalReply)prepared.GetType().GetField("Reply").GetValue(prepared);
                        await server;
                        check(reply.Grant.action_id == action && reply.Grant.fingerprint == hash && accepted == 1 && requests.Count == 2
                            && requests.Select(r => (int)r["delivery_attempt"]).SequenceEqual(new[] { 1, 2 })
                            && (string)requests[0]["delivery_id"] == (string)requests[1]["delivery_id"] && escaped == 0,
                            "real Worker/ApiClient/peer recover one delayed synthetic grant with exactly two same-ID polls and no execution calls");
                        ThreadPool.GetAvailableThreads(out poolFree, out ioFree);
                        Console.WriteLine("  info delivery poll gap=" + (received[1] - received[0]) + " ms (must be 4900..7999); polls=" + requests.Count
                            + "; active=" + peer.ActiveCount
                            + "; poll 1 connected at " + connected[0] + " ms and read at " + received[0]
                            + " ms; poll 2 connected at " + connected[1] + " ms and read at " + received[1]
                            + " ms; busy pool threads at start=" + busyAtStart + ", now=" + (poolMax - poolFree)
                            + "; process threads at start=" + threadsAtStart + ", now=" + Process.GetCurrentProcess().Threads.Count
                            + "; busy pool threads while poll 1 was in flight=" + string.Join(",", busyInFlight)
                            + "; processors=" + Environment.ProcessorCount);
                        check(busyInFlight.Count == 2 && busyInFlight.Min() <= busyAtStart + 1,
                            "a delivery request in flight holds at most one thread-pool thread (the request itself runs on its own thread)");
                        check(received[1] - received[0] >= 4900 && received[1] - received[0] < 8000 && peer.ActiveCount == 1,
                            "production three-second request budget plus two-second delay stays inside the eight-second acceptance window");
                    }
                    finally
                    {
                        prepared?.Dispose(); stop.Cancel(); listener.Stop();
                        try { await server; } catch (Exception error) when (stop.IsCancellationRequested && (error is IOException || error is ObjectDisposedException || error is SocketException || error is OperationCanceledException)) { }
                    }
                    check(peer.ActiveCount == 0 && escaped == 0, "disposing the unexecuted recovered grant releases only local attempt ownership");
                }
            }
        }

        /// <summary>ReadRequest for a server that runs on its own thread: blocking reads, no thread pool.</summary>
        private static string ReadRequestBlocking(NetworkStream stream)
        {
            var header = new StringBuilder(); var one = new byte[1];
            while (!header.ToString().EndsWith("\r\n\r\n", StringComparison.Ordinal))
            {
                if (header.Length > 8192 || stream.Read(one, 0, 1) != 1) throw new IOException("Synthetic request header incomplete");
                header.Append((char)one[0]);
            }
            var length = 0;
            foreach (var line in header.ToString().Split(new[] { "\r\n" }, StringSplitOptions.None))
                if (line.StartsWith("Content-Length:", StringComparison.OrdinalIgnoreCase)) length = int.Parse(line.Substring(15).Trim());
            if (length < 0 || length > 8192) throw new IOException("Synthetic request body size invalid");
            if (header.ToString().IndexOf("Expect: 100-continue", StringComparison.OrdinalIgnoreCase) >= 0)
            {
                var interim = Encoding.ASCII.GetBytes("HTTP/1.1 100 Continue\r\n\r\n");
                stream.Write(interim, 0, interim.Length);
            }
            var request = new byte[length]; var read = 0;
            while (read < request.Length)
            {
                var count = stream.Read(request, read, request.Length - read);
                if (count == 0) throw new IOException("Synthetic request body incomplete"); read += count;
            }
            return Encoding.UTF8.GetString(request);
        }

        private static async Task<string> ReadRequest(NetworkStream stream, CancellationToken stop)
        {
            var header = new StringBuilder(); var one = new byte[1];
            while (!header.ToString().EndsWith("\r\n\r\n", StringComparison.Ordinal))
            {
                if (header.Length > 8192 || await stream.ReadAsync(one, 0, 1, stop) != 1) throw new IOException("Synthetic request header incomplete");
                header.Append((char)one[0]);
            }
            var length = 0;
            foreach (var line in header.ToString().Split(new[] { "\r\n" }, StringSplitOptions.None))
                if (line.StartsWith("Content-Length:", StringComparison.OrdinalIgnoreCase)) length = int.Parse(line.Substring(15).Trim());
            if (length < 0 || length > 8192) throw new IOException("Synthetic request body size invalid");
            if (header.ToString().IndexOf("Expect: 100-continue", StringComparison.OrdinalIgnoreCase) >= 0)
            {
                var interim = Encoding.ASCII.GetBytes("HTTP/1.1 100 Continue\r\n\r\n");
                await stream.WriteAsync(interim, 0, interim.Length, stop);
            }
            var request = new byte[length]; var read = 0;
            while (read < request.Length)
            {
                var count = await stream.ReadAsync(request, read, request.Length - read, stop);
                if (count == 0) throw new IOException("Synthetic request body incomplete"); read += count;
            }
            return Encoding.UTF8.GetString(request);
        }

        private static async Task<Tuple<bool, TerminalPostFailure, Dictionary<string, object>>> Case(int status, string body,
            bool probe = false, int bodyDelay = 0, int budget = 2000)
        {
            var listener = new TcpListener(IPAddress.Loopback, 0); listener.Start();
            using (var stop = new CancellationTokenSource())
            {
                var port = ((IPEndPoint)listener.LocalEndpoint).Port;
                var server = Serve(listener, status, body, bodyDelay, stop.Token);
                try
                {
                    var api = new ApiClient("http://127.0.0.1:" + port, "synthetic-terminal-test-token");
                    var clock = Stopwatch.StartNew();
                    var ok = api.TryPostTerminalDeliveryBounded(probe ? "terminal_delivery_capabilities" : "terminal_poll", Request, () => false,
                        () => Math.Max(0, budget - (int)clock.ElapsedMilliseconds), out var reply, out var failure);
                    return Tuple.Create(ok, failure, reply);
                }
                finally
                {
                    stop.Cancel(); listener.Stop();
                    if (await Task.WhenAny(server, Task.Delay(2000)) != server) throw new Exception("Synthetic HTTP fixture did not stop");
                    await server;
                }
            }
        }

        private static async Task Serve(TcpListener listener, int status, string body, int bodyDelay, CancellationToken stop)
        {
            try
            {
                using (var client = await listener.AcceptTcpClientAsync())
                using (var stream = client.GetStream())
                {
                    var header = new StringBuilder(); var one = new byte[1];
                    while (!header.ToString().EndsWith("\r\n\r\n", StringComparison.Ordinal))
                    {
                        if (header.Length > 8192 || await stream.ReadAsync(one, 0, 1, stop) != 1) throw new IOException("Synthetic request header incomplete");
                        header.Append((char)one[0]);
                    }
                    var length = 0;
                    foreach (var line in header.ToString().Split(new[] { "\r\n" }, StringSplitOptions.None))
                        if (line.StartsWith("Content-Length:", StringComparison.OrdinalIgnoreCase)) length = int.Parse(line.Substring(15).Trim());
                    if (header.ToString().IndexOf("Expect: 100-continue", StringComparison.OrdinalIgnoreCase) >= 0)
                    {
                        var interim = Encoding.ASCII.GetBytes("HTTP/1.1 100 Continue\r\n\r\n");
                        await stream.WriteAsync(interim, 0, interim.Length, stop);
                    }
                    var request = new byte[length]; var read = 0;
                    while (read < request.Length)
                    {
                        var count = await stream.ReadAsync(request, read, request.Length - read, stop);
                        if (count == 0) throw new IOException("Synthetic request body incomplete"); read += count;
                    }
                    var bytes = Encoding.UTF8.GetBytes(body);
                    var response = Encoding.ASCII.GetBytes("HTTP/1.1 " + status + " Synthetic\r\nContent-Type: application/json\r\nContent-Length: " + bytes.Length
                        + "\r\nConnection: close\r\n" + (status == 302 ? "Location: http://127.0.0.1:1/no-follow\r\n" : "") + "\r\n");
                    await stream.WriteAsync(response, 0, response.Length, stop);
                    if (bodyDelay > 0) await Task.Delay(bodyDelay, stop);
                    await stream.WriteAsync(bytes, 0, bytes.Length, stop);
                }
            }
            catch (Exception error) when (stop.IsCancellationRequested && (error is IOException || error is SocketException
                || error is ObjectDisposedException || error is OperationCanceledException)) { }
        }
    }
}

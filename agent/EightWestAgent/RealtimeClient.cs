using System;
using System.Collections.Generic;
using System.Net.WebSockets;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;

namespace EightWest.Agent
{
    /// <summary>
    /// Milepost Phase 1 real-time client (PHASE1-SPEC §1 / §5).
    ///
    /// Owns one persistent <see cref="WebSocket"/> to the VPS backend through a connector whose
    /// actual opening request cannot redirect. It authenticates with the agent's EXISTING bearer
    /// token only after that handshake succeeds (no re-enrollment, constraint 4). It:
    ///   - sends <c>hello</c> and awaits <c>welcome</c> (10 s deadline);
    ///   - replies to backend <c>ping</c> with <c>pong</c>;
    ///   - streams <c>metrics</c> on the backend-dictated cadence (coalesced, lossy);
    ///   - receives <c>command</c>, dedupes by job_id, runs it via the EXISTING
    ///     <see cref="JobRunner"/>, and reports <c>cmd_result</c>;
    ///   - holds each result in an on-disk outbox until <c>cmd_result_ack</c> OR the
    ///     REST fallback (POST /api/jobs.php) writes it after a grace period.
    ///
    /// Everything degrades to the existing HTTP polling loop: this class NEVER stops
    /// polling and NEVER executes a job that the poller could also claim twice
    /// (idempotency by job_id end to end). Uses only the BCL — no new NuGet.
    ///
    /// Threading model: a single owner thread runs the connect/receive loop. A serializing
    /// <see cref="SemaphoreSlim"/> guards all socket sends (WebSocket permits one
    /// in-flight send + one receive). Command execution runs on the thread-pool with a
    /// concurrency gate of 1 (SYSTEM shells must not overlap).
    /// </summary>
    public sealed class RealtimeClient
    {
        // --- internal tunables (constants by design; not registry keys, PHASE1-SPEC §7.3) ---
        private const string SubProtocol = "milepost.v1";
        private const int HelloTimeoutSecs = 10;
        private const int SilenceDeadSecs = 45;          // no frame for this long => dead socket
        private const int SendTimeoutMilliseconds = 30000; // abort a wedged transport, never cancel SendAsync
        private const int BackoffBaseSecs = 5;
        private const int BackoffCapSecs = 60;
        private const int BackoffWideCapSecs = 5 * 60;   // widen after many failures
        private const int BackoffWidenAfter = 10;
        private const int ConnSurvivedResetSecs = 60;    // reset attempt counter after this
        private const int RtResultFallbackSecs = 30;     // ack grace before REST fallback
        private const int MaxFrameBytes = 256 * 1024;    // 256 KB cap (matches backend maxPayload)
        private const int WireOutputCap = 256 * 1024;    // on-wire output cap per cmd_result

        private readonly string _url;
        private readonly Func<string> _tokenProvider;
        private readonly Func<string, string, JobResult> _executor;
        private readonly MetricsCollector _metrics;
        private readonly AgentState _state;
        private readonly Func<string> _rustDeskIdProvider;
        private readonly ApiClient _restFallback;        // existing POST /api/jobs.php path
        private readonly IRealtimeWebSocketConnector _connector;
        private TerminalManager _terminal;               // sessions and sink belong to one connection
        private RealtimeTerminalSink _terminalSink;

        private readonly JavaScriptSerializer _json = new JavaScriptSerializer { MaxJsonLength = 16_000_000 };
        private readonly Random _rng = new Random();

        private Thread _thread;
        private CancellationTokenSource _cts;
        private volatile bool _started;

        // Set true when the backend closes 4401 (token bad). Cleared by NotifyTokenRotated().
        private volatile bool _tokenRejected;

        // Per-connection state (reset on each connect).
        private WebSocket _ws;
        private RealtimeWebSocketConnection _wsConnection;
        private SendConnection _sendConnection;
        private volatile int _metricsIntervalSecs = 60;
        private long _lastInboundTicks;                  // Environment.TickCount of last frame
        private long _lastMetricsTicks;
        private int _welcomed;                           // 0/1 via Interlocked

        public RealtimeClient(
            string url,
            Func<string> tokenProvider,
            Func<string, string, JobResult> executor,
            MetricsCollector metrics,
            AgentState state,
            ApiClient restFallback,
            Func<string> rustDeskIdProvider = null,
            IRealtimeWebSocketConnector connector = null)
        {
            _url = (url ?? "").Trim();
            _tokenProvider = tokenProvider ?? throw new ArgumentNullException(nameof(tokenProvider));
            _executor = executor ?? throw new ArgumentNullException(nameof(executor));
            _metrics = metrics ?? throw new ArgumentNullException(nameof(metrics));
            _state = state ?? throw new ArgumentNullException(nameof(state));
            _restFallback = restFallback;
            _rustDeskIdProvider = rustDeskIdProvider;
            _connector = connector ?? new NoRedirectRealtimeWebSocketConnector();
        }

        /// <summary>True while the socket is open AND past the welcome handshake.</summary>
        public bool IsConnected
        {
            get
            {
                var socket = _ws;
                return socket != null && socket.State == WebSocketState.Open && Volatile.Read(ref _welcomed) == 1;
            }
        }

        public void Start()
        {
            if (_started) return;
            _started = true;
            _cts = new CancellationTokenSource();
            var startedCts = _cts;
            _thread = BackgroundWork.Start("MilepostRealtime", () => RunLoop(startedCts.Token));
            Log.Info("Realtime client started. endpoint=" + RuntimeDiagnostics.DescribeUrl(_url));
        }

        public void Stop()
        {
            if (!_started) return;
            _started = false;
            try { _cts?.Cancel(); } catch { }
            // Service stop kills every terminal session too (no orphan SYSTEM shells, spec §2).
            try { _terminal?.Shutdown(); } catch { }
            // Best-effort graceful bye + close.
            try
            {
                var ws = _ws;
                if (ws != null && ws.State == WebSocketState.Open)
                {
                    TrySendAsync(BuildEnvelope("bye", null, null,
                        new Dictionary<string, object> { ["reason"] = "service_stop" }),
                        CancellationToken.None).Wait(2000);
                    ws.CloseAsync(WebSocketCloseStatus.NormalClosure, "bye", CancellationToken.None).Wait(2000);
                }
            }
            catch { }
            try { _thread?.Join(TimeSpan.FromSeconds(5)); } catch { }
            Log.Info("Realtime client stopped.");
        }

        /// <summary>
        /// Called by Worker after the existing 401 handler re-enrolls and rotates the
        /// token. Clears the 4401 "token bad" latch so the loop reconnects with the
        /// fresh token (PHASE1-SPEC §5.3).
        /// </summary>
        public void NotifyTokenRotated()
        {
            if (_tokenRejected)
            {
                _tokenRejected = false;
                Log.Info("Realtime: token rotated, will reconnect.");
            }
        }

        // ────────────────────────────────────────────────────────────────────
        //  Connect / reconnect loop with full-jitter exponential backoff.
        // ────────────────────────────────────────────────────────────────────
        private void RunLoop(CancellationToken ct)
        {
            int attempt = 0;
            while (!ct.IsCancellationRequested)
            {
                if (_tokenRejected)
                {
                    // Token is bad; do not hammer the backend. Poll carries the load.
                    // Wait for NotifyTokenRotated() (or cancellation).
                    SleepCancelable(TimeSpan.FromSeconds(10), ct);
                    continue;
                }

                var connectedAt = DateTime.UtcNow;
                bool connectedOk = false;
                try
                {
                    connectedOk = ConnectAndServe(ct).GetAwaiter().GetResult();
                }
                catch (OperationCanceledException) { break; }
                catch (Exception ex)
                {
                    Log.Warn("Realtime connection error: " + RuntimeDiagnostics.DescribeException(ex));
                }

                if (ct.IsCancellationRequested) break;
                if (_tokenRejected) continue; // skip backoff sleep; the latch handler waits

                // Reset attempt counter if the connection survived long enough.
                if (connectedOk && (DateTime.UtcNow - connectedAt).TotalSeconds >= ConnSurvivedResetSecs)
                    attempt = 0;
                else
                    attempt++;

                var delay = ComputeBackoff(attempt);
                Log.Info($"Realtime: reconnecting in {delay.TotalSeconds:0}s (attempt {attempt}).");
                SleepCancelable(delay, ct);
            }
        }

        private TimeSpan ComputeBackoff(int attempt)
        {
            int cap = attempt >= BackoffWidenAfter ? BackoffWideCapSecs : BackoffCapSecs;
            // base * 2^attempt, clamped to cap; full jitter rand(0, that).
            double exp = BackoffBaseSecs * Math.Pow(2, Math.Min(attempt, 16));
            double ceiling = Math.Min(cap, exp);
            double secs;
            lock (_rng) { secs = _rng.NextDouble() * ceiling; }
            return TimeSpan.FromSeconds(Math.Max(1, secs));
        }

        private void SleepCancelable(TimeSpan d, CancellationToken ct)
        {
            try { ct.WaitHandle.WaitOne(d); } catch { }
        }

        // ────────────────────────────────────────────────────────────────────
        //  One connection: connect, hello/welcome, then serve until death.
        //  Returns true if the welcome handshake completed (used for backoff reset).
        // ────────────────────────────────────────────────────────────────────
        private async Task<bool> ConnectAndServe(CancellationToken outerCt)
        {
            using (var connCts = CancellationTokenSource.CreateLinkedTokenSource(outerCt))
            {
                Task silence = null;
                Volatile.Write(ref _welcomed, 0);
                _metricsIntervalSecs = 60;

                // Hard safety net: the bearer token rides in the hello frame, so refuse to
                // connect over anything but wss://. ResolveRtUrl() already validates scheme +
                // host before we get here; this guards against any future call path.
                if (!IsSecureWsUrl(_url))
                {
                    Log.Error("Realtime: refusing non-wss URL (token must never cross plaintext): endpoint="
                        + RuntimeDiagnostics.DescribeUrl(_url));
                    _tokenRejected = true; // park until reconfigured; polling carries the load
                    return false;
                }

                try
                {
                    // The connector's *actual* Upgrade request is WSS-only, credential-free,
                    // and AllowAutoRedirect=false. Fetch the bearer only after its exact 101,
                    // origin, accept-key, and subprotocol checks succeed, so a 3xx response can
                    // never receive the hello token (including differential WebSocket redirects).
                    _wsConnection = await _connector.ConnectAsync(
                        new Uri(_url), SubProtocol, connCts.Token).ConfigureAwait(false);
                    InitializeConnection(_wsConnection);

                    if (!string.Equals(_ws.SubProtocol, SubProtocol, StringComparison.Ordinal))
                    {
                        Log.Warn("Realtime: server did not negotiate milepost.v1; closing.");
                        await SafeClose(WebSocketCloseStatus.ProtocolError, "subprotocol").ConfigureAwait(false);
                        return false;
                    }

                    var token = _tokenProvider();
                    if (string.IsNullOrEmpty(token))
                    {
                        Log.Warn("Realtime: no auth token yet; deferring.");
                        await SafeClose(WebSocketCloseStatus.NormalClosure, "no auth").ConfigureAwait(false);
                        return false;
                    }

                    MarkInbound();
                    // Start before hello/outbox sends as well as normal serving: no sender can
                    // postpone silence detection by waiting for the gate during connection setup.
                    silence = SilenceLoop(_sendConnection, connCts.Token);
                    await SendHello(token, connCts.Token).ConfigureAwait(false);

                    bool welcomed = await AwaitWelcome(connCts.Token).ConfigureAwait(false);
                    if (!welcomed)
                    {
                        if (_tokenRejected) return false; // 4401 handled inside
                        Log.Warn("Realtime: no welcome within timeout.");
                        await SafeClose(WebSocketCloseStatus.NormalClosure, "no welcome").ConfigureAwait(false);
                        return false;
                    }

                    Log.Info("Realtime: connected and welcomed.");

                    // On (re)connect, immediately try to flush any pending results.
                    await FlushOutboxViaWs(connCts.Token).ConfigureAwait(false);

                    await ServeLoop(connCts.Token, silence).ConfigureAwait(false);
                    return true;
                }
                catch (OperationCanceledException) { throw; }
                catch (RealtimeWebSocketHandshakeException hex)
                {
                    Log.Warn("Realtime handshake refused: outcome="
                        + RuntimeDiagnostics.SafeToken(hex.OutcomeCode, 80));
                    return false;
                }
                catch (WebSocketException wex)
                {
                    Log.Warn("Realtime websocket: " + RuntimeDiagnostics.DescribeException(wex));
                    return Volatile.Read(ref _welcomed) == 1;
                }
                finally
                {
                    // Socket teardown kills every terminal session (spec §2). The socket is
                    // already gone, so nothing is sent — the backend synthesizes socket_lost
                    // for the browser (spec §4/§6).
                    var sender = _sendConnection;
                    _sendConnection = null;
                    // Abort and stream disposal release in-flight IO; retirement cancels every gate waiter.
                    // The gate is disposed only after the last sender/waiter has returned.
                    sender?.Abort();
                    connCts.Cancel();
                    if (silence != null)
                        try { await silence.ConfigureAwait(false); } catch (OperationCanceledException) { }
                    try { _terminal?.Shutdown(TerminalManager.CloseSocketLost); } catch { }
                    _terminal = null;
                    _terminalSink = null;
                    try { _wsConnection?.Dispose(); } catch { }
                    _ws = null;
                    _wsConnection = null;
                    Volatile.Write(ref _welcomed, 0);
                }
            }
        }

        private void InitializeConnection(RealtimeWebSocketConnection connection)
        {
            _ws = connection.Socket;
            _sendConnection = new SendConnection(connection);
            // Old spawn/output/close callbacks retain their original sink and retired sender.
            // They cannot send terminal frames on a replacement connection, even after reconnect.
            _terminalSink = new RealtimeTerminalSink(this, _sendConnection);
            _terminal = new TerminalManager(_tokenProvider, _terminalSink);
        }

        // Receive, cadence (metrics + outbox sweep), and silence detection run as three
        // INDEPENDENT loops. CRITICAL: never cancel the WebSocket ReceiveAsync to wake up for
        // cadence — cancelling a WebSocket receive ABORTS the socket (it transitions to
        // Aborted). The old single-loop design bounded each receive with a 5 s CancelAfter,
        // which aborted the connection ~5 s after every connect (close code 1006) and produced
        // an endless connect/abort/reconnect loop. So the receive now blocks on the connection
        // token only. Silence detection never awaits a send or its gate.
        private async Task ServeLoop(CancellationToken ct, Task silence)
        {
            using (var loopCts = CancellationTokenSource.CreateLinkedTokenSource(ct))
            {
                var connection = _sendConnection;
                var receive = ReceiveLoop(loopCts.Token);
                var cadence = CadenceLoop(loopCts.Token);
                await Task.WhenAny(receive, cadence, silence).ConfigureAwait(false);
                connection.Abort(); // unblock transport IO and gate waiters before joining loops
                loopCts.Cancel(); // whichever ended first, stop the other
                try { await Task.WhenAll(receive, cadence, silence).ConfigureAwait(false); }
                catch { /* cancellation / already-handled close errors */ }
            }
        }

        // Blocks on ReceiveAsync (NO abort-on-timeout) until a frame arrives, the server closes,
        // or the connection is cancelled; dispatches each frame.
        private async Task ReceiveLoop(CancellationToken ct)
        {
            var buf = new byte[16 * 1024];
            var msg = new System.IO.MemoryStream();

            while (!ct.IsCancellationRequested && _ws.State == WebSocketState.Open)
            {
                WebSocketReceiveResult res;
                msg.SetLength(0);
                try
                {
                    do
                    {
                        res = await _ws.ReceiveAsync(new ArraySegment<byte>(buf), ct).ConfigureAwait(false);
                        if (res.MessageType == WebSocketMessageType.Close)
                        {
                            Log.Info($"Realtime: server close status={(int?)res.CloseStatus}");
                            await HandleServerClose(res).ConfigureAwait(false);
                            return;
                        }
                        if (res.MessageType == WebSocketMessageType.Binary)
                        {
                            await SafeClose((WebSocketCloseStatus)1003, "binary").ConfigureAwait(false);
                            return;
                        }
                        if (msg.Length + res.Count > MaxFrameBytes)
                        {
                            await SafeClose((WebSocketCloseStatus)1009, "too large").ConfigureAwait(false);
                            return;
                        }
                        msg.Write(buf, 0, res.Count);
                    }
                    while (!res.EndOfMessage);
                }
                catch (OperationCanceledException) { return; }
                catch (WebSocketException wex)
                {
                    Log.Warn("Realtime receive error: " + RuntimeDiagnostics.DescribeException(wex));
                    return;
                }

                MarkInbound();
                var text = Encoding.UTF8.GetString(msg.GetBuffer(), 0, (int)msg.Length);
                await HandleFrame(text, ct).ConfigureAwait(false);
            }
        }

        // Independent even when metrics, pong, or cmd_ack is parked behind a stuck frame.
        private async Task SilenceLoop(SendConnection connection, CancellationToken ct)
        {
            while (!ct.IsCancellationRequested && connection.Socket.State == WebSocketState.Open)
            {
                if (TickElapsedSecs(Interlocked.Read(ref _lastInboundTicks)) >= SilenceDeadSecs)
                {
                    Log.Warn("Realtime: 45s silence, treating socket as dead.");
                    connection.Abort(); // a close frame could itself wait behind the stuck send
                    return;
                }
                try { await Task.Delay(1000, ct).ConfigureAwait(false); }
                catch (OperationCanceledException) { return; }
            }
        }

        // Metrics cadence and REST-fallback sweep, separate from receive and silence detection.
        private async Task CadenceLoop(CancellationToken ct)
        {
            while (!ct.IsCancellationRequested && _ws.State == WebSocketState.Open)
            {
                // Metrics cadence (coalesced: we only ever send the newest sample).
                if (TickElapsedSecs(_lastMetricsTicks) >= _metricsIntervalSecs)
                {
                    _lastMetricsTicks = Environment.TickCount;
                    await SendMetrics(ct).ConfigureAwait(false);
                }

                // REST fallback sweep for results that have waited past the grace.
                SweepOutboxFallback();

                try { await Task.Delay(1000, ct).ConfigureAwait(false); }
                catch (OperationCanceledException) { return; }
            }
        }

        // ────────────────────────────────────────────────────────────────────
        //  Inbound frame dispatch.
        // ────────────────────────────────────────────────────────────────────
        private async Task HandleFrame(string text, CancellationToken ct)
        {
            Dictionary<string, object> env;
            try { env = _json.Deserialize<Dictionary<string, object>>(text); }
            catch { return; } // malformed JSON: ignore (forward-compat)
            if (env == null) return;

            var t = Str(env, "t");
            var id = StrOrNull(env, "id");
            var d = Dict(env, "d");

            switch (t)
            {
                case "ping":
                    await TrySendAsync(BuildEnvelope("pong", null, id, new Dictionary<string, object>()), ct)
                        .ConfigureAwait(false);
                    break;

                case "command":
                    await OnCommand(id, d, ct).ConfigureAwait(false);
                    break;

                case "set_metrics_interval":
                    var s = (int)Num(d, "seconds", _metricsIntervalSecs);
                    if (s >= 2 && s <= 3600) _metricsIntervalSecs = s;
                    break;

                case "cmd_result_ack":
                    OnResultAck(d);
                    break;

                // Phase 6.4 interactive terminal (docs/PHASE_6_4_REALTIME_TERMINAL.md §1).
                // Opens reserve a slot then spawn off-receive. User input/resize only enqueue;
                // a suspended user host must never stall this channel's command/ping handling.
                case "term_open":
                    OnTermOpen(id, d);
                    break;

                case "term_in":
                    _terminal.WriteInput(Str(d, "sid"), Str(d, "data"));
                    break;

                case "term_resize":
                    _terminal.Resize(Str(d, "sid"), Num(d, "cols", 0), Num(d, "rows", 0));
                    break;

                case "term_close":
                    _terminal.Close(Str(d, "sid"), Str(d, "reason"));
                    break;

                case "error":
                    Log.Warn("Realtime: backend error code="
                        + RuntimeDiagnostics.SafeToken(Str(d, "code"), 40));
                    break;

                // welcome is consumed by AwaitWelcome; any other / unknown type: ignore.
                default:
                    break;
            }
        }

        private void OnResultAck(Dictionary<string, object> d)
        {
            if (!ToBool(d, "persisted")) return;
            int jobId = (int)Num(d, "job_id", 0);
            if (jobId == 0) return;
            _state.RemoveResult(jobId);
            Log.Info($"Realtime: result for job {jobId} acked & persisted.");
        }

        // term_open: decide (grant → cap → spawn) inside TerminalManager, then ack with
        // ref = the term_open id (spec §1). reason is present only on refusal.
        private void OnTermOpen(string id, Dictionary<string, object> d)
        {
            var sid = Str(d, "sid");
            // A malformed term_open (no usable sid) gets no ack: the backend's 10 s open
            // timeout reports the failure honestly (spec §4).
            if (string.IsNullOrEmpty(sid) || sid.Length > TerminalManager.MaxSidLength)
            {
                Log.Warn("Realtime: term_open with missing/oversized sid ignored.");
                return;
            }
            var socket = _ws;
            var sink = _terminalSink;
            _terminal.OpenAsync(sid, Num(d, "cols", 0), Num(d, "rows", 0), Str(d, "grant"), r =>
            {
                if (!ReferenceEquals(socket, _ws)) return; // no stale ack on a replacement socket
                var ack = new Dictionary<string, object> { ["sid"] = sid, ["accepted"] = r.Accepted };
                if (!r.Accepted) ack["reason"] = r.Reason;
                sink.Send("term_open_ack", ack, id);
            });
        }

        // Execute a pushed command exactly once, then report and outbox the result.
        private async Task OnCommand(string commandId, Dictionary<string, object> d, CancellationToken ct)
        {
            int jobId = (int)Num(d, "job_id", 0);
            string jobType = Str(d, "job_type");
            string payload = Str(d, "payload");
            long notAfter = (long)Num(d, "not_after", 0);

            if (jobId == 0)
            {
                await SendCmdAck(commandId, jobId, false, "missing job_id", ct).ConfigureAwait(false);
                return;
            }

            // Defense in depth: only ever execute the known job types as SYSTEM, even if
            // a pushed frame carries something else (the backend enforces the same set).
            if (!IsAllowedJobType(jobType))
            {
                await SendCmdAck(commandId, jobId, false, "unsupported job_type", ct).ConfigureAwait(false);
                return;
            }

            // Refuse if past not_after — leave the job queued for the poller.
            if (notAfter > 0 && NowUnix() > notAfter)
            {
                await SendCmdAck(commandId, jobId, false, "expired", ct).ConfigureAwait(false);
                return;
            }

            // Idempotency: if we already ran this job_id, re-send the result (cheap)
            // rather than re-executing (PHASE1-SPEC §1.6, §5.2).
            if (_state.HasSeenJob(jobId))
            {
                await SendCmdAck(commandId, jobId, true, "already_ran", ct).ConfigureAwait(false);
                var prior = _state.FindResult(jobId);
                if (prior != null) await SendCmdResult(prior, ct).ConfigureAwait(false);
                return;
            }

            await SendCmdAck(commandId, jobId, true, "", ct).ConfigureAwait(false);

            // Claim the job BEFORE executing. If the socket dies mid-run, the backend
            // requeues this job to 'queued'; marking it seen now makes the polling path
            // (Worker.DrainJobs) recognize we own it and NOT run it a second time. The
            // poller only re-reports once a concrete result lands in the outbox below;
            // while the result is still pending it simply yields to us.
            _state.MarkJobSeen(jobId);

            // Run on the thread-pool with single-flight gating so we keep serving the socket.
            var pending = await Task.Run(() => RunJobGated(jobId, jobType, payload)).ConfigureAwait(false);

            // Persist the result to disk BEFORE we try to send, so a crash can't lose it.
            _state.EnqueueResult(pending);

            await SendCmdResult(pending, ct).ConfigureAwait(false);
        }

        private PendingResult RunJobGated(int jobId, string jobType, string payload)
        {
            // Shared single-flight gate (JobRunner.ExecGate): never overlap a poll-path job.
            JobRunner.ExecGate.Wait();
            try
            {
                Log.Info($"Realtime: running job {jobId} ({jobType}).");
                JobResult r;
                try { r = _executor(jobType, payload); }
                catch (Exception ex)
                {
                    r = new JobResult { Success = false, ExitCode = -1,
                        Output = "Agent exception: " + RuntimeDiagnostics.DescribeException(ex) };
                }

                var output = r.Output ?? "";
                bool truncated = false;
                if (Encoding.UTF8.GetByteCount(output) > WireOutputCap)
                {
                    output = TruncateUtf8(output, WireOutputCap);
                    truncated = true;
                }

                return new PendingResult
                {
                    JobId = jobId,
                    Status = r.Success ? "done" : "error",
                    ExitCode = r.ExitCode,
                    Output = output,
                    Truncated = truncated,
                    ProducedTs = NowUnix(),
                };
            }
            finally { JobRunner.ExecGate.Release(); }
        }

        // ────────────────────────────────────────────────────────────────────
        //  Outbound message builders.
        // ────────────────────────────────────────────────────────────────────
        private Task SendHello(string token, CancellationToken ct)
        {
            var d = new Dictionary<string, object>
            {
                ["agent_uid"] = _state.AgentUid ?? "",
                ["token"] = token,
                ["agent_version"] = Worker.Version,
                ["caps"] = new[] { "metrics", "exec" },
                ["min_metrics_interval"] = 2,
                ["boot_ts"] = BootUnix(),
                ["rustdesk_id"] = _rustDeskIdProvider != null ? (_rustDeskIdProvider() ?? "") : "",
            };
            return TrySendAsync(BuildEnvelope("hello", NewId(), null, d), ct);
        }

        private async Task<bool> AwaitWelcome(CancellationToken ct)
        {
            var deadline = DateTime.UtcNow.AddSeconds(HelloTimeoutSecs);
            var buf = new byte[16 * 1024];
            var msg = new System.IO.MemoryStream();

            while (DateTime.UtcNow < deadline && !ct.IsCancellationRequested && _ws.State == WebSocketState.Open)
            {
                using (var recvCts = CancellationTokenSource.CreateLinkedTokenSource(ct))
                {
                    var remaining = deadline - DateTime.UtcNow;
                    if (remaining <= TimeSpan.Zero) break;
                    recvCts.CancelAfter(remaining);
                    msg.SetLength(0);
                    WebSocketReceiveResult res;
                    try
                    {
                        do
                        {
                            res = await _ws.ReceiveAsync(new ArraySegment<byte>(buf), recvCts.Token).ConfigureAwait(false);
                            if (res.MessageType == WebSocketMessageType.Close)
                            {
                                await HandleServerClose(res).ConfigureAwait(false);
                                return false;
                            }
                            msg.Write(buf, 0, res.Count);
                        }
                        while (!res.EndOfMessage);
                    }
                    catch (OperationCanceledException) when (!ct.IsCancellationRequested)
                    {
                        return false; // welcome timeout
                    }
                    catch (WebSocketException) { return false; }
                }

                MarkInbound();
                var text = Encoding.UTF8.GetString(msg.GetBuffer(), 0, (int)msg.Length);
                Dictionary<string, object> env;
                try { env = _json.Deserialize<Dictionary<string, object>>(text); }
                catch { continue; }
                if (env == null) continue;

                if (Str(env, "t") == "welcome")
                {
                    var d = Dict(env, "d");
                    var mi = (int)Num(d, "metrics_interval", 60);
                    if (mi >= 2 && mi <= 3600) _metricsIntervalSecs = mi;
                    _lastMetricsTicks = Environment.TickCount - (_metricsIntervalSecs * 1000); // send soon
                    Volatile.Write(ref _welcomed, 1);
                    return true;
                }
                // Any other frame before welcome: ignore and keep waiting.
            }
            return false;
        }

        private Task SendCmdAck(string commandId, int jobId, bool accepted, string reason, CancellationToken ct)
        {
            var d = new Dictionary<string, object>
            {
                ["job_id"] = jobId,
                ["accepted"] = accepted,
                ["reason"] = reason ?? "",
            };
            return TrySendAsync(BuildEnvelope("cmd_ack", NewId(), commandId, d), ct);
        }

        private Task SendCmdResult(PendingResult r, CancellationToken ct)
        {
            var d = new Dictionary<string, object>
            {
                ["job_id"] = r.JobId,
                ["status"] = r.Status,
                ["exit_code"] = r.ExitCode,
                ["output"] = r.Output ?? "",
                ["truncated"] = r.Truncated,
            };
            return TrySendAsync(BuildEnvelope("cmd_result", NewId(), null, d), ct);
        }

        private async Task SendMetrics(CancellationToken ct)
        {
            if (Volatile.Read(ref _welcomed) != 1) return;
            Dictionary<string, object> d;
            try { d = _metrics.Sample(); }
            catch { return; }
            // metrics are fire-and-forget (id:null), lossy by design.
            await TrySendAsync(BuildEnvelope("metrics", null, null, d), ct).ConfigureAwait(false);
        }

        // ────────────────────────────────────────────────────────────────────
        //  Outbox: WS flush on connect, ack-gated; REST fallback after grace.
        // ────────────────────────────────────────────────────────────────────
        private async Task FlushOutboxViaWs(CancellationToken ct)
        {
            foreach (var r in _state.SnapshotOutbox())
            {
                if (ct.IsCancellationRequested) return;
                await SendCmdResult(r, ct).ConfigureAwait(false);
            }
        }

        // Write any result older than the grace via the existing REST path. Idempotent
        // by job_id: the second write hits a non-'running' row and no-ops on the portal.
        private void SweepOutboxFallback()
        {
            if (_restFallback == null) return;
            foreach (var r in _state.SnapshotOutbox())
            {
                if (NowUnix() - r.ProducedTs < RtResultFallbackSecs) continue;
                if (TryRestWriteResult(r))
                {
                    _state.RemoveResult(r.JobId);
                    Log.Info($"Realtime: result for job {r.JobId} delivered via REST fallback.");
                }
            }
        }

        private bool TryRestWriteResult(PendingResult r)
        {
            try
            {
                _restFallback.Post("/api/jobs.php", new Dictionary<string, object>
                {
                    ["job_id"] = r.JobId,
                    ["status"] = r.Status,
                    ["exit_code"] = r.ExitCode,
                    ["output"] = r.Output ?? "",
                });
                return true;
            }
            catch (ApiException aex)
            {
                // 401 will be handled by the polling loop (re-enroll); a terminal 4xx
                // (job already done) is effectively success for our purposes.
                if (aex.StatusCode >= 400 && aex.StatusCode < 500 && aex.StatusCode != 401)
                    return true;
                Log.Warn($"Realtime: REST fallback for job {r.JobId} failed: "
                    + RuntimeDiagnostics.DescribeException(aex));
                return false;
            }
            catch (Exception ex)
            {
                Log.Warn($"Realtime: REST fallback for job {r.JobId} error: "
                    + RuntimeDiagnostics.DescribeException(ex));
                return false;
            }
        }

        /// <summary>
        /// Public entry point so Worker can drain the outbox via REST while WS is down
        /// (called each polling cycle). Safe to call from the polling thread.
        /// </summary>
        public void DrainResultOutboxViaRest()
        {
            if (_restFallback == null) return;
            foreach (var r in _state.SnapshotOutbox())
            {
                // While disconnected, don't wait for the grace — push it now.
                bool overdue = NowUnix() - r.ProducedTs >= RtResultFallbackSecs;
                if (!overdue && IsConnected) continue;
                if (TryRestWriteResult(r))
                {
                    _state.RemoveResult(r.JobId);
                    Log.Info($"Realtime: outbox job {r.JobId} flushed via REST (WS down).");
                }
            }
        }

        // ────────────────────────────────────────────────────────────────────
        //  Socket send / close helpers.
        // ────────────────────────────────────────────────────────────────────
        // The connection owner retains one reference until retirement; every queued or active
        // sender retains another. SemaphoreSlim.Dispose does not complete WaitAsync waiters,
        // so cancel them first and defer disposal until all senders have left their finally.
        private sealed class SendConnection
        {
            internal readonly WebSocket Socket;
            private readonly RealtimeWebSocketConnection _connection;
            internal readonly SemaphoreSlim Gate = new SemaphoreSlim(1, 1);
            private readonly CancellationTokenSource _stop = new CancellationTokenSource();
            internal readonly CancellationToken Token;
            private readonly object _lifetime = new object();
            private int _users = 1, _aborted;
            private bool _retired;

            internal SendConnection(RealtimeWebSocketConnection connection)
            {
                _connection = connection;
                Socket = connection.Socket;
                Token = _stop.Token;
            }

            internal bool TryUse()
            {
                lock (_lifetime)
                {
                    if (_retired) return false;
                    _users++;
                    return true;
                }
            }

            internal void Release()
            {
                lock (_lifetime)
                {
                    if (--_users != 0) return;
                    Gate.Dispose();
                    _stop.Dispose();
                }
            }

            internal void Abort()
            {
                if (Interlocked.Exchange(ref _aborted, 1) != 0) return;
                lock (_lifetime) _retired = true;
                try
                {
                    if (Socket.State != WebSocketState.Closed && Socket.State != WebSocketState.Aborted)
                        Socket.Abort();
                }
                catch { }
                finally
                {
                    // Framework Abort alone need not settle a pending write. Close the backing
                    // stream now, before any caller joins send/receive loops. Capture this owner
                    // per sender so a late completion can never dispose a replacement connection.
                    try { _connection.Dispose(); } catch { }
                    try { _stop.Cancel(); }
                    finally { Release(); }
                }
            }
        }

        private Task<bool> TrySendAsync(string text, CancellationToken ct)
            => SendOnConnection(_sendConnection, text, ct);

        private async Task<bool> SendOnConnection(SendConnection connection, string text, CancellationToken ct)
        {
            if (connection == null || !connection.TryUse()) return false;

            var ws = connection.Socket;
            var gate = connection.Gate;
            bool taken = false;
            try
            {
                if (ws.State != WebSocketState.Open) return false;
                var bytes = Encoding.UTF8.GetBytes(text);
                if (bytes.Length > MaxFrameBytes)
                {
                    Log.Warn("Realtime: outbound frame exceeds cap; dropping.");
                    return false;
                }
                using (var waiting = CancellationTokenSource.CreateLinkedTokenSource(ct, connection.Token))
                {
                    await gate.WaitAsync(waiting.Token).ConfigureAwait(false);
                    taken = true;
                    waiting.Token.ThrowIfCancellationRequested();
                    if (ws.State != WebSocketState.Open || !ReferenceEquals(connection, _sendConnection)) return false;
                    // Session teardown/deadlines cancel only the gate wait. A frame that has
                    // entered SendAsync keeps the gate until it settles; only the connection's
                    // watchdog may abort a wedged transport. Never cancel the actual send token.
                    var send = ws.SendAsync(new ArraySegment<byte>(bytes), WebSocketMessageType.Text, true, CancellationToken.None);
                    using (var watchdog = new CancellationTokenSource())
                    {
                        try
                        {
                            var timeout = Task.Delay(SendTimeoutMilliseconds, watchdog.Token);
                            if (await Task.WhenAny(send, timeout).ConfigureAwait(false) != send && !send.IsCompleted)
                            {
                                Log.Warn("Realtime: send timed out; aborting socket.");
                                connection.Abort();
                            }
                            await send.ConfigureAwait(false);
                            return !connection.Token.IsCancellationRequested && ws.State == WebSocketState.Open;
                        }
                        finally { watchdog.Cancel(); }
                    }
                }
            }
            catch (OperationCanceledException) { }
            catch (ObjectDisposedException) { }
            catch (WebSocketException wex)
            {
                Log.Warn("Realtime send failed: " + RuntimeDiagnostics.DescribeException(wex));
            }
            finally
            {
                if (taken) gate.Release();
                connection.Release();
            }
            return false;
        }

        private async Task HandleServerClose(WebSocketReceiveResult res)
        {
            int code = res.CloseStatus.HasValue ? (int)res.CloseStatus.Value : 1000;
            if (code == 4401)
            {
                // Auth failed / token revoked / archived: stop WS for this token.
                _tokenRejected = true;
                Log.Warn("Realtime: auth rejected (4401). Halting WS until token rotates; polling continues.");
            }
            await SafeClose(WebSocketCloseStatus.NormalClosure, "ack close").ConfigureAwait(false);
        }

        private async Task SafeClose(WebSocketCloseStatus status, string desc)
        {
            var ws = _ws;
            if (ws == null) return;
            try
            {
                if (ws.State == WebSocketState.Open || ws.State == WebSocketState.CloseReceived)
                {
                    using (var cts = new CancellationTokenSource(TimeSpan.FromSeconds(3)))
                        await ws.CloseOutputAsync(status, desc, cts.Token).ConfigureAwait(false);
                }
            }
            catch { /* best effort */ }
        }

        // ────────────────────────────────────────────────────────────────────
        //  Envelope + parsing helpers.
        // ────────────────────────────────────────────────────────────────────
        private string BuildEnvelope(string t, string id, string @ref, Dictionary<string, object> d)
        {
            var env = new Dictionary<string, object>
            {
                ["t"] = t,
                ["id"] = (object)id, // may be null (serialized as null)
                ["ts"] = NowUnix(),
                ["ref"] = (object)@ref,
                ["d"] = d ?? new Dictionary<string, object>(),
            };
            return _json.Serialize(env);
        }

        private static string NewId() => Guid.NewGuid().ToString();

        private static bool IsSecureWsUrl(string url)
        {
            if (string.IsNullOrEmpty(url)) return false;
            try { return string.Equals(new Uri(url).Scheme, "wss", StringComparison.OrdinalIgnoreCase); }
            catch { return false; }
        }

        private static bool IsAllowedJobType(string t)
        {
            switch ((t ?? "").ToLowerInvariant())
            {
                case "powershell":
                case "cmd":
                case "restart":
                case "message":
                    return true;
                default:
                    return false;
            }
        }

        private void MarkInbound() => Interlocked.Exchange(ref _lastInboundTicks, Environment.TickCount);

        private static long TickElapsedSecs(long sinceTick)
        {
            long ms = unchecked(Environment.TickCount - sinceTick);
            if (ms < 0) ms = 0; // TickCount wrapped; treat as fresh
            return ms / 1000;
        }

        private static long NowUnix() => DateTimeOffset.UtcNow.ToUnixTimeSeconds();

        private static long BootUnix()
        {
            try { return NowUnix() - Math.Max(0, Environment.TickCount / 1000); }
            catch { return NowUnix(); }
        }

        private static string TruncateUtf8(string s, int maxBytes)
        {
            if (string.IsNullOrEmpty(s)) return s;
            var bytes = Encoding.UTF8.GetBytes(s);
            if (bytes.Length <= maxBytes) return s;
            // Trim to a valid UTF-8 boundary.
            int len = maxBytes;
            while (len > 0 && (bytes[len] & 0xC0) == 0x80) len--; // back off continuation bytes
            return Encoding.UTF8.GetString(bytes, 0, len);
        }

        private static string Str(Dictionary<string, object> r, string k) =>
            r != null && r.ContainsKey(k) && r[k] != null ? r[k].ToString() : "";

        private static string StrOrNull(Dictionary<string, object> r, string k) =>
            r != null && r.ContainsKey(k) && r[k] != null ? r[k].ToString() : null;

        private static double Num(Dictionary<string, object> r, string k, double dflt) =>
            r != null && r.ContainsKey(k) && r[k] != null && double.TryParse(r[k].ToString(), out var v) ? v : dflt;

        private static bool ToBool(Dictionary<string, object> r, string k)
        {
            if (r == null || !r.ContainsKey(k) || r[k] == null) return false;
            try { return Convert.ToBoolean(r[k]); } catch { return string.Equals(r[k].ToString(), "true", StringComparison.OrdinalIgnoreCase); }
        }

        private static Dictionary<string, object> Dict(Dictionary<string, object> r, string k) =>
            r != null && r.ContainsKey(k) ? r[k] as Dictionary<string, object> : null;

        /// <summary>
        /// Terminal frames use id:null through the same send gate as metrics/cmd_result.
        /// Output awaits SendAsync completion so a slow socket applies backpressure to
        /// the bounded per-session writer instead of accumulating unobserved send tasks.
        /// </summary>
        private sealed class RealtimeTerminalSink : ITerminalAsyncFrameSink
        {
            private readonly RealtimeClient _owner;
            private readonly SendConnection _connection;
            public RealtimeTerminalSink(RealtimeClient owner, SendConnection connection)
            { _owner = owner; _connection = connection; }

            public void Send(string type, Dictionary<string, object> d, string refId)
            {
                try { _ = _owner.SendOnConnection(_connection, _owner.BuildEnvelope(type, null, refId, d), CancellationToken.None); }
                catch { }
            }

            public async Task SendAsync(string type, Dictionary<string, object> d, string refId,
                CancellationToken cancellation)
            {
                // Await the actual send (and shared send gate), not just its scheduling. The
                // session's bounded writer may cancel the gate wait, but an in-flight frame
                // finishes before cancellation is reported and the remaining queue is dropped.
                bool sent = await _owner.SendOnConnection(_connection, _owner.BuildEnvelope(type, null, refId, d), cancellation).ConfigureAwait(false);
                cancellation.ThrowIfCancellationRequested();
                if (!sent) throw new WebSocketException();
            }
        }
    }
}

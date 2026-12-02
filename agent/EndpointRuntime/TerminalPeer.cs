using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Text;
using System.Threading;
using System.Threading.Tasks;

namespace EightWest.Endpoint
{
    public sealed class TerminalReply
    {
        public string State, Effect;
        public bool ApprovalRequired;
        public TerminalGrant Grant;
        public TerminalInput Input;
        public TerminalRecovery Recovery;
        public TerminalDeliveryBinding Delivery;
        public int DeliveryVersion;

        public static TerminalReply Parse(IDictionary<string, object> value, string operation, string context,
            string expectedSession, int elapsedMilliseconds, string expectedDeliveryId = null)
        {
            if (operation == "terminal_delivery_capabilities")
            {
                if (context != "system" || expectedSession != null || expectedDeliveryId != null || value == null
                    || !value.TryGetValue("ok", out var probeOk) || !(probeOk is bool) || !(bool)probeOk
                    || !value.TryGetValue("state", out var probeState)) throw new InvalidOperationException("terminal_delivery_capability_invalid");
                if (probeState as string == "unsupported" && value.Count == 2) return new TerminalReply { State = "unsupported" };
                if (probeState as string == "ready" && value.Count == 3 && value.TryGetValue("delivery_version", out var version)
                    && (version is int || version is long) && Convert.ToInt64(version) == 1)
                    return new TerminalReply { State = "ready", DeliveryVersion = 1 };
                throw new InvalidOperationException("terminal_delivery_capability_invalid");
            }
            var allowed = new[] { "ok", "state", "reason", "terminal", "server_unix_ms", "input", "recovery", "delivery" };
            if (value == null || value.Keys.Except(allowed).Any() || !value.TryGetValue("ok", out var ok) || !(ok is bool) || !(bool)ok
                || !value.TryGetValue("state", out var state) || !(state is string)) throw new InvalidOperationException("terminal_response_invalid");
            var reply = new TerminalReply { State = (string)state };
            if (value.TryGetValue("recovery", out var recovery))
            {
                var fields = recovery as IDictionary<string, object>;
                if ((operation != "terminal_poll" && operation != "terminal_reconcile") || reply.State != "reconciling" || fields == null || fields.Count != 4
                    || !fields.TryGetValue("action_id", out var action) || !TerminalGrant.IsId(action as string)
                    || !fields.TryGetValue("session_id", out var session) || !TerminalGrant.IsId(session as string)
                    || !fields.TryGetValue("fingerprint", out var fingerprint) || !(fingerprint is string hash)
                    || hash.Length != 64 || hash.Any(c => !(c >= '0' && c <= '9') && !(c >= 'a' && c <= 'f'))
                    || !fields.TryGetValue("execution_context", out var owner) || owner as string != context
                    || value.ContainsKey("terminal") || value.ContainsKey("input")) throw new InvalidOperationException("terminal_recovery_invalid");
                reply.Recovery = new TerminalRecovery { ActionId = (string)action, Fingerprint = hash };
            }
            else if (reply.State == "reconciling") throw new InvalidOperationException("terminal_recovery_invalid");
            if (value.TryGetValue("terminal", out var raw))
            {
                var frame = raw as IDictionary<string, object>;
                var keys = new[] { "contract", "payload_json", "fingerprint", "approval_required", "effect" };
                if (operation != "terminal_poll" || reply.State != "claimed" || frame == null || frame.Count != keys.Length || keys.Any(k => !frame.ContainsKey(k))
                    || frame["contract"] as string != TerminalExecution.Contract || !(frame["payload_json"] is string) || !(frame["fingerprint"] is string)
                    || !(frame["approval_required"] is bool) || !(frame["effect"] is string) || ((string)frame["effect"]).Length > 2000
                    || !value.TryGetValue("server_unix_ms", out var clock) || !(clock is long || clock is int)) throw new InvalidOperationException("terminal_response_invalid");
                reply.Grant = TerminalGrant.Parse((string)frame["payload_json"], (string)frame["fingerprint"], Convert.ToInt64(clock), elapsedMilliseconds);
                if (reply.Grant.execution_context != context || (expectedSession != null && reply.Grant.session_id != expectedSession))
                    throw new InvalidOperationException("terminal_peer_mismatch");
                reply.ApprovalRequired = (bool)frame["approval_required"]; reply.Effect = (string)frame["effect"];
            }
            else if (reply.State == "claimed") throw new InvalidOperationException("terminal_response_invalid");
            if (value.TryGetValue("delivery", out var delivery))
            {
                if (context != "system" || expectedSession != null || !TerminalGrant.IsId(expectedDeliveryId) || reply.Recovery != null
                    || !new[] { "terminal_poll", "terminal_start", "terminal_progress", "terminal_stop" }.Contains(operation))
                    throw new InvalidOperationException("terminal_delivery_binding_invalid");
                reply.Delivery = TerminalDeliveryBinding.Parse(delivery, expectedDeliveryId);
                if (reply.Grant != null && !reply.Delivery.Matches(expectedDeliveryId, reply.Grant.action_id, reply.Grant.fingerprint))
                    throw new InvalidOperationException("terminal_delivery_binding_invalid");
            }
            if (expectedDeliveryId != null && reply.Delivery == null
                && (operation != "terminal_poll" || reply.Grant != null || !new[] { "idle", "unsupported", "reconciling", "awaiting_approval" }.Contains(reply.State)))
                throw new InvalidOperationException("terminal_delivery_binding_missing");
            if (value.TryGetValue("input", out var input) && input != null)
            {
                var fields = input as IDictionary<string, object>;
                if (operation != "terminal_progress" || reply.State != "running" || fields == null || fields.Count != 3
                    || !fields.TryGetValue("sequence", out var seq) || !(seq is int || seq is long) || Convert.ToInt64(seq) < 1 || Convert.ToInt64(seq) > 120
                    || !fields.TryGetValue("write_id", out var id) || !TerminalGrant.IsId(id as string)
                    || !fields.TryGetValue("chars", out var chars) || !(chars is string) || Encoding.UTF8.GetByteCount((string)chars) > 16384)
                    throw new InvalidOperationException("terminal_input_contract");
                reply.Input = new TerminalInput { sequence = Convert.ToInt64(seq), write_id = (string)id, chars = (string)chars };
            }
            return reply;
        }
    }

    public sealed class TerminalRecovery { public string ActionId, Fingerprint; }

    // Both Windows identities use this state machine. Only their authenticated
    // transport, storage root and human approval surface differ.
    public sealed partial class TerminalPeer : IDisposable
    {
        public static string InstalledRuntime => Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles), "8 West IT", "Agent", "Runtime", "codex.exe");
        private string executable;
        private readonly string storage;
        private readonly Func<string> resolve;
        private readonly Action<string> rejected;
        private readonly Func<string, ModuleDirectories> checkLaunch;
        private string badPath;
        private readonly Func<long> monotonic = Stopwatch.GetTimestamp;
        private long badAt;
        private readonly Func<string, object, CancellationToken, Task<TerminalReply>> send;
        private readonly Action<TerminalDiagnostic> diagnostic;
        private readonly Dictionary<string, CancellationTokenSource> active = new Dictionary<string, CancellationTokenSource>(StringComparer.Ordinal);
        private readonly Dictionary<string, TerminalGrant> grants = new Dictionary<string, TerminalGrant>(StringComparer.Ordinal);
        private int stopGeneration;
        private readonly object lifecycle = new object();
        private IDisposable image;
        private bool disposed;
        public TerminalGrant Current { get { lock (lifecycle) return grants.Values.FirstOrDefault(); } }
        public int ActiveCount { get { lock (lifecycle) return active.Count; } }
        public TerminalPeer(string executable, string storage, Func<string, object, CancellationToken, Task<TerminalReply>> send)
            : this(executable, storage, send, null) { }
        public TerminalPeer(string executable, string storage, Func<string, object, CancellationToken, Task<TerminalReply>> send,
            Action<TerminalDiagnostic> diagnostic)
        { this.executable = executable; this.storage = storage; this.send = send; this.diagnostic = diagnostic; }
        internal TerminalPeer(Func<string> resolve, string storage, Func<string, object, CancellationToken, Task<TerminalReply>> send,
            Action<TerminalDiagnostic> diagnostic = null, Func<string, object, CancellationToken, Task<TerminalReply>> delivery = null,
            Action<string> rejected = null, Func<string, ModuleDirectories> checkLaunch = null, Func<long> monotonic = null)
            : this((string)null, storage, send, diagnostic)
        {
            this.resolve = resolve; this.rejected = rejected; deliverySend = delivery; this.checkLaunch = checkLaunch;
            if (monotonic != null) this.monotonic = monotonic;
        }
        public void Stop()
        {
            lock (lifecycle) { stopGeneration++; CancelPendingDeliveries(); foreach (var cancellation in active.Values.ToArray()) cancellation.Cancel(); }
        }
        // Retry only an immutable progress/result frame. Never retry a claim,
        // native start or an execution RPC after an ambiguous response.
        internal async Task<TerminalReply> SendProgress(object data, CancellationToken cancellation)
        {
            for(var attempt=0;;attempt++)
            {
                cancellation.ThrowIfCancellationRequested();
                try { return await send("terminal_progress",data,cancellation); }
                catch(Exception error) when(attempt<2 && !cancellation.IsCancellationRequested
                    && (error is IOException || error is System.Net.Http.HttpRequestException || error is TaskCanceledException))
                { await Task.Delay(500*(attempt+1),cancellation); }
            }
        }
        public void Dispose()
        {
            lock (lifecycle)
            {
                disposed = true; stopGeneration++;
                CancelPendingDeliveries();
                foreach (var cancellation in active.Values.ToArray()) cancellation.Cancel();
                image?.Dispose(); image = null;
            }
        }

        public async Task<string> RunOnce(Func<TerminalGrant, string, Task<bool>> approve, Action<TerminalGrant, string> changed,
            CancellationToken shutdown, bool evidenceOnly = false)
        {
            int generation;
            // A valid pinned image must exist before any ready presence is sent.
            lock (lifecycle)
            {
                if (disposed) throw new ObjectDisposedException(nameof(TerminalPeer));
                generation = stopGeneration;
                if (image == null)
                {
                    try
                    {
                        if (resolve != null) executable = resolve();
                        if (badPath != null && badPath == executable && monotonic() - badAt < 60L * Stopwatch.Frequency) return "unsupported";
                        image = CodexExecutionRuntime.LockModuleImage(executable, checkLaunch?.Invoke(executable));
                        badPath = null;
                    }
                    catch (InvalidOperationException error) when (error.Message == "runtime_digest_mismatch")
                    {
                        badPath = executable; badAt = monotonic();
                        rejected?.Invoke(executable);
                        return "unsupported";
                    }
                    catch (Exception error) when (error is IOException || error is UnauthorizedAccessException || error is InvalidOperationException)
                    { return "unsupported"; }
                }
            }
            if (deliverySend != null && !evidenceOnly)
            {
                using (var prepared = await PollSystemDelivery(shutdown, generation))
                {
                    if (prepared.Reply.Recovery != null) return await Recover(prepared.Reply.Recovery, shutdown);
                    if (prepared.Reply.Grant == null) return prepared.Reply.State;
                    return await RunClaim(prepared.Reply, prepared.Owner, generation, prepared.DeliveryId, approve, changed, shutdown);
                }
            }
            var claim = await send(evidenceOnly ? "terminal_reconcile" : "terminal_poll", new { runtime = TerminalExecution.Runtime, tty_supported = CodexExecutionRuntime.SupportsTty, recovery_version = 1 }, shutdown);
            if (claim.Recovery != null) return await Recover(claim.Recovery, shutdown);
            if (evidenceOnly && claim.Grant != null) throw new InvalidOperationException("terminal_recovery_cannot_execute");
            if (claim.Grant == null) return claim.State;
            var grant = claim.Grant;
            using (var cancellation = CancellationTokenSource.CreateLinkedTokenSource(shutdown))
            {
                lock (lifecycle)
                {
                    if (disposed || stopGeneration != generation) cancellation.Cancel();
                    if (active.ContainsKey(grant.action_id)) return "busy";
                    active.Add(grant.action_id, cancellation); grants.Add(grant.action_id, grant);
                }
                cancellation.CancelAfter(grant.ExecutionTimeoutMilliseconds);
                return await RunClaim(claim, cancellation, generation, null, approve, changed, shutdown);
            }
        }

        private enum StartOwnership { None, ReceiptOwned, StartAttempted, StartAcknowledged }

        private async Task<string> RunClaim(TerminalReply claim, CancellationTokenSource cancellation, int generation, string deliveryId,
            Func<TerminalGrant, string, Task<bool>> approve, Action<TerminalGrant, string> changed, CancellationToken shutdown)
        {
            var grant = claim.Grant;
            var trace = diagnostic == null ? null : new TerminalTrace(grant.action_id, diagnostic);
            var ownership = StartOwnership.None;
            var dispatched = false;
            TerminalStorage storageLease = null;
            try
            {
                changed?.Invoke(grant, "claimed");
                if (grant.tty && !CodexExecutionRuntime.SupportsTty) return "unsupported";
                var approved = false;
                if (claim.ApprovalRequired)
                {
                    if (grant.execution_context == "system" || approve == null || !(approved = await approve(grant, claim.Effect)))
                        return "cancelled";
                }
                cancellation.Token.ThrowIfCancellationRequested(); grant.Validate();
                storageLease = TerminalStorage.Open(storage, grant.action_id);
                storageLease.Claim(grant);
                ownership = StartOwnership.ReceiptOwned;
                trace?.Record(TerminalStage.ClaimSaved, TerminalOutcome.Succeeded);
                if (deliveryId != null) cancellation.Token.ThrowIfCancellationRequested();
                trace?.Record(TerminalStage.StartSend, TerminalOutcome.Started);
                object startData = deliveryId == null
                    ? (object)new { action_id = grant.action_id, fingerprint = grant.fingerprint, approved, tty_supported = CodexExecutionRuntime.SupportsTty }
                    : new Dictionary<string, object> { ["action_id"] = grant.action_id, ["fingerprint"] = grant.fingerprint,
                        ["delivery_id"] = deliveryId, ["approved"] = approved, ["tty_supported"] = CodexExecutionRuntime.SupportsTty };
                Task<TerminalReply> starting;
                if (deliveryId == null)
                { ownership = StartOwnership.StartAttempted; starting = send("terminal_start", startData, cancellation.Token); }
                else lock (lifecycle)
                {
                    if (disposed || stopGeneration != generation) cancellation.Cancel();
                    cancellation.Token.ThrowIfCancellationRequested();
                    ownership = StartOwnership.StartAttempted;
                    starting = send("terminal_start", startData, cancellation.Token);
                }
                var start = await starting;
                if (deliveryId != null) RequireDeliveryBinding(start, deliveryId, grant);
                if (start.State != "running") throw new InvalidOperationException("terminal_start_refused");
                ownership = StartOwnership.StartAcknowledged;
                dispatched = true;
                trace?.Record(TerminalStage.StartAccepted, TerminalOutcome.Succeeded);
                changed?.Invoke(grant, "running");
                var home = storageLease.RuntimeDirectory;
                Func<Task<TerminalProgress>> execute = () => new TerminalExecution(executable, home, trace, async (path, dir, ct) =>
                {
                    using (checkLaunch?.Invoke(path)) return await CodexExecutionRuntime.Start(path, dir, ct);
                }).Execute(grant, async (progress, token) =>
                {
                    var reply = await SendClaimProgress(grant, deliveryId, progress, token);
                    return new TerminalControl { state = reply.State, input = reply.Input };
                }, cancellation.Token);
                Task<TerminalProgress> execution;
                if (deliveryId == null) execution = Task.Run(execute, cancellation.Token);
                else lock (lifecycle)
                {
                    if (disposed || stopGeneration != generation) cancellation.Cancel();
                    cancellation.Token.ThrowIfCancellationRequested();
                    execution = Task.Run(execute, cancellation.Token);
                }
                var result = await execution;
                trace?.Record(TerminalStage.FinalReady, TerminalTrace.State(result.state));
                // An immutable result may be delivered once after local Stop. This never
                // repeats start/input; a lost receipt is an unknown outcome in the portal.
                // A full disk must not suppress an already available final receipt.
                // Failed persistence never authorizes replay; delivery can still settle it.
                trace?.Record(TerminalStage.FinalSave, TerminalOutcome.Started);
                try { storageLease.SaveResult(result); trace?.Record(TerminalStage.FinalSave, TerminalOutcome.Succeeded); }
                catch (Exception error) when (error is IOException || error is UnauthorizedAccessException || error is System.Security.Cryptography.CryptographicException) { trace?.Failure(error); }
                trace?.Record(TerminalStage.FinalAck, TerminalOutcome.Started);
                var final = await SendClaimProgress(grant, deliveryId, result, shutdown);
                trace?.Record(TerminalStage.FinalAck, TerminalTrace.State(final.State));
                if (final.State == "completed")
                {
                    trace?.Record(TerminalStage.FinalRetire, TerminalOutcome.Started);
                    storageLease.AcknowledgeResult();
                    trace?.Record(TerminalStage.FinalRetire, TerminalOutcome.Succeeded);
                }
                changed?.Invoke(grant, final.State);
                return final.State;
            }
            catch (Exception error) when (!(error is OutOfMemoryException) && !(error is StackOverflowException))
            {
                trace?.Failure(error);
                var state = dispatched || (deliveryId != null && ownership >= StartOwnership.StartAttempted) ? "unknown" : "cancelled";
                changed?.Invoke(grant, state);
                return state;
            }
            finally
            {
                // Legacy behavior is unchanged. A versioned attempt owns automatic
                // Stop only after receiving its matching start acknowledgment.
                if (deliveryId == null || ownership == StartOwnership.StartAcknowledged)
                {
                    trace?.Record(TerminalStage.Stop, TerminalOutcome.Started);
                    try
                    {
                        object stopData = deliveryId == null ? (object)new { action_id = grant.action_id, fingerprint = grant.fingerprint }
                            : new Dictionary<string, object> { ["action_id"] = grant.action_id, ["fingerprint"] = grant.fingerprint, ["delivery_id"] = deliveryId };
                        var stopped = await send("terminal_stop", stopData, shutdown);
                        if (deliveryId != null) RequireDeliveryBinding(stopped, deliveryId, grant);
                        trace?.Record(TerminalStage.Stop, TerminalOutcome.Succeeded);
                    }
                    catch (Exception error) { trace?.Failure(error); }
                }
                try { storageLease?.Dispose(); }
                finally
                {
                    lock (lifecycle)
                    {
                        if (active.TryGetValue(grant.action_id, out var owner) && ReferenceEquals(owner, cancellation))
                        { active.Remove(grant.action_id); grants.Remove(grant.action_id); }
                    }
                }
            }
        }

        private async Task<TerminalReply> SendClaimProgress(TerminalGrant grant, string deliveryId, TerminalProgress progress, CancellationToken cancellation)
        {
            object data = deliveryId == null ? (object)new { action_id = grant.action_id, fingerprint = grant.fingerprint, progress }
                : new Dictionary<string, object> { ["action_id"] = grant.action_id, ["fingerprint"] = grant.fingerprint,
                    ["delivery_id"] = deliveryId, ["progress"] = progress };
            var reply = await SendProgress(data, cancellation);
            if (deliveryId != null) RequireDeliveryBinding(reply, deliveryId, grant);
            return reply;
        }

        private async Task<string> Recover(TerminalRecovery item, CancellationToken shutdown)
        {
            // Pure evidence delivery. No grant, process/start, stdin or approval.
            TerminalStorage recovered = null;
            TerminalProgress result = null;
            var lease_released = false;
            try
            {
                recovered = TerminalStorage.OpenRecovery(storage, item.ActionId);
                result = recovered.ReadResult(item.Fingerprint);
                lease_released = true;
            }
            catch (Exception error) when (error is IOException || error is UnauthorizedAccessException || error is InvalidOperationException || error is System.Security.Cryptography.CryptographicException)
            { /* Missing or locked evidence is unknown, never permission. */ }
            try
            {
                await send("terminal_recovery", new { action_id = item.ActionId, fingerprint = item.Fingerprint,
                    lease_released, method = !lease_released ? "no_local_evidence" : result == null ? "released_runtime_lease" : "final_receipt", progress = result }, shutdown);
                if (lease_released) recovered.AcknowledgeResult();
            }
            finally { recovered?.Dispose(); }
            return "reconciled";
        }
    }

}

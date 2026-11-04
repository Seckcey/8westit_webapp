using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Linq;
using System.Security.Cryptography;
using System.Threading;
using System.Threading.Tasks;

namespace EightWest.Endpoint
{
    public enum TerminalDeliveryFailure { Timeout, Transport, Cancelled, HttpRejected, InvalidResponse }

    // Deliberately not IOException: this classification cannot widen the existing
    // immutable progress retry policy. Only the new pre-grant helper consumes it.
    public sealed class TerminalDeliveryException : Exception
    {
        public TerminalDeliveryFailure Failure { get; }
        public bool Retryable => Failure == TerminalDeliveryFailure.Timeout || Failure == TerminalDeliveryFailure.Transport;
        public TerminalDeliveryException(TerminalDeliveryFailure failure) : base("terminal_delivery_" + failure.ToString().ToLowerInvariant())
        { Failure = failure; }
    }

    public sealed class TerminalDeliveryBinding
    {
        public string DeliveryId, ActionId, Fingerprint;
        public bool Matches(string deliveryId, string actionId, string fingerprint)
            => DeliveryId == deliveryId && ActionId == actionId && Fingerprint == fingerprint;
        internal static TerminalDeliveryBinding Parse(object raw, string expectedId)
        {
            var value = raw as IDictionary<string, object>;
            if (value == null || value.Count != 4 || !value.TryGetValue("version", out var version)
                || !(version is int || version is long) || Convert.ToInt64(version) != 1
                || !value.TryGetValue("delivery_id", out var id) || !TerminalGrant.IsId(id as string) || (string)id != expectedId
                || !value.TryGetValue("action_id", out var action) || !TerminalGrant.IsId(action as string)
                || !value.TryGetValue("fingerprint", out var fingerprint) || !(fingerprint is string hash)
                || hash.Length != 64 || hash.Any(c => !(c >= '0' && c <= '9') && !(c >= 'a' && c <= 'f')))
                throw new InvalidOperationException("terminal_delivery_binding_invalid");
            return new TerminalDeliveryBinding { DeliveryId = (string)id, ActionId = (string)action, Fingerprint = hash };
        }
    }

    public sealed partial class TerminalPeer
    {
        private readonly Func<string, object, CancellationToken, Task<TerminalReply>> deliverySend;
        private readonly Func<int, CancellationToken, Task> deliveryDelay = Task.Delay;
        private readonly Dictionary<string, PendingDelivery> pendingDeliveries = new Dictionary<string, PendingDelivery>(StringComparer.Ordinal);
        internal int PendingDeliveryCount { get { lock (lifecycle) return pendingDeliveries.Count; } }

        public TerminalPeer(string executable, string storage, Func<string, object, CancellationToken, Task<TerminalReply>> send,
            Action<TerminalDiagnostic> diagnostic, Func<string, object, CancellationToken, Task<TerminalReply>> deliverySend)
            : this(executable, storage, send, diagnostic)
        { this.deliverySend = deliverySend ?? throw new ArgumentNullException(nameof(deliverySend)); }

        // A deterministic delay barrier for the linked-source assertion harness.
        // Production always uses Task.Delay with the fixed 2,000 ms interval.
        internal TerminalPeer(string executable, string storage, Func<string, object, CancellationToken, Task<TerminalReply>> send,
            Func<string, object, CancellationToken, Task<TerminalReply>> deliverySend, Func<int, CancellationToken, Task> delay)
            : this(executable, storage, send, null, deliverySend)
        { deliveryDelay = delay ?? throw new ArgumentNullException(nameof(delay)); }

        private enum DeliveryPhase { Created, Probe, Ready, PollOne, Delay, PollTwo, LegacyPoll, Accepted, Retired }
        private sealed class PendingDelivery
        {
            public readonly string Id;
            public readonly int Generation;
            public readonly CancellationTokenSource Owner, Deadline, BeforeGrant;
            public Stopwatch Clock;
            public DeliveryPhase Phase;
            public PendingDelivery(CancellationToken shutdown, int generation)
            {
                var bytes = new byte[16]; using (var random = RandomNumberGenerator.Create()) random.GetBytes(bytes);
                Id = BitConverter.ToString(bytes).Replace("-", "").ToLowerInvariant(); Generation = generation;
                Owner = CancellationTokenSource.CreateLinkedTokenSource(shutdown);
                Deadline = new CancellationTokenSource();
                BeforeGrant = CancellationTokenSource.CreateLinkedTokenSource(Owner.Token, Deadline.Token);
            }
        }
        internal sealed class PreparedDelivery : IDisposable
        {
            public TerminalReply Reply;
            public CancellationTokenSource Owner;
            public string DeliveryId;
            public Action Release;
            public void Dispose()
            {
                var release = Interlocked.Exchange(ref Release, null);
                try { release?.Invoke(); } finally { Owner.Dispose(); }
            }
        }

        private void CancelPendingDeliveries()
        { foreach (var pending in pendingDeliveries.Values.ToArray()) pending.Owner.Cancel(); }

        // All checks and nonblocking delegate admission share Stop's lifecycle lock.
        // Awaiting a request or delay always happens after releasing that lock.
        private void CheckPending(PendingDelivery pending, DeliveryPhase expected)
        {
            if (disposed || stopGeneration != pending.Generation || pending.Phase != expected
                || !pendingDeliveries.TryGetValue(pending.Id, out var owner) || !ReferenceEquals(owner, pending))
                throw new OperationCanceledException("terminal_delivery_retired");
            pending.Owner.Token.ThrowIfCancellationRequested();
            if (pending.Clock != null && (pending.Clock.ElapsedMilliseconds >= 8000 || pending.BeforeGrant.IsCancellationRequested))
                throw new OperationCanceledException("terminal_delivery_expired");
        }

        private Task<TerminalReply> AdmitDeliverySend(PendingDelivery pending, DeliveryPhase expected, DeliveryPhase phase,
            string operation, object data, bool versioned)
        {
            lock (lifecycle)
            {
                CheckPending(pending, expected);
                if (phase == DeliveryPhase.PollOne)
                {
                    pending.Clock = Stopwatch.StartNew();
                    pending.Deadline.CancelAfter(8000);
                }
                pending.Phase = phase;
                var transport = versioned ? deliverySend : send;
                return transport(operation, data, pending.BeforeGrant.Token)
                    ?? throw new InvalidOperationException("terminal_delivery_transport_invalid");
            }
        }

        internal async Task<PreparedDelivery> PollSystemDelivery(CancellationToken shutdown, int generation)
        {
            var pending = new PendingDelivery(shutdown, generation);
            var returned = false; string activeId = null;
            try
            {
                lock (lifecycle)
                {
                    if (disposed || stopGeneration != generation) throw new OperationCanceledException("terminal_delivery_stopped");
                    pending.Owner.Token.ThrowIfCancellationRequested();
                    pendingDeliveries.Add(pending.Id, pending);
                }
                var capability = await AdmitDeliverySend(pending, DeliveryPhase.Created, DeliveryPhase.Probe,
                    "terminal_delivery_capabilities", new { runtime = TerminalExecution.Runtime }, true);
                bool versioned;
                lock (lifecycle)
                {
                    CheckPending(pending, DeliveryPhase.Probe);
                    if (capability.State == "unsupported" && capability.DeliveryVersion == 0) versioned = false;
                    else if (capability.State == "ready" && capability.DeliveryVersion == 1) versioned = true;
                    else throw new InvalidOperationException("terminal_delivery_capability_invalid");
                    pending.Phase = DeliveryPhase.Ready;
                }
                TerminalReply reply;
                var responsePhase = DeliveryPhase.LegacyPoll;
                if (!versioned)
                {
                    // Only an explicit non-dispatch probe can select the old protocol.
                    reply = await AdmitDeliverySend(pending, DeliveryPhase.Ready, DeliveryPhase.LegacyPoll, "terminal_poll",
                        new { runtime = TerminalExecution.Runtime, tty_supported = CodexExecutionRuntime.SupportsTty, recovery_version = 1 }, false);
                }
                else
                {
                    responsePhase = DeliveryPhase.PollOne;
                    try
                    {
                        reply = await AdmitDeliverySend(pending, DeliveryPhase.Ready, DeliveryPhase.PollOne, "terminal_poll",
                            DeliveryPollData(pending.Id, 1), true);
                    }
                    catch (TerminalDeliveryException error) when (error.Retryable)
                    {
                        Task delay;
                        lock (lifecycle)
                        {
                            CheckPending(pending, DeliveryPhase.PollOne);
                            pending.Phase = DeliveryPhase.Delay; // The first wrapper has completed; it can no longer accept.
                            delay = deliveryDelay(2000, pending.BeforeGrant.Token);
                        }
                        await delay;
                        responsePhase = DeliveryPhase.PollTwo;
                        reply = await AdmitDeliverySend(pending, DeliveryPhase.Delay, DeliveryPhase.PollTwo, "terminal_poll",
                            DeliveryPollData(pending.Id, 2), true);
                    }
                }
                lock (lifecycle)
                {
                    CheckPending(pending, responsePhase);
                    if (reply == null) throw new InvalidOperationException("terminal_delivery_response_invalid");
                    if (reply.Grant != null)
                    {
                        if (reply.Grant.execution_context != "system" || reply.Recovery != null) throw new InvalidOperationException("terminal_peer_mismatch");
                        if (versioned) RequireDeliveryBinding(reply, pending.Id, reply.Grant);
                        if (active.ContainsKey(reply.Grant.action_id)) reply = new TerminalReply { State = "busy" };
                        else
                        {
                            activeId = reply.Grant.action_id;
                            active.Add(activeId, pending.Owner); grants.Add(activeId, reply.Grant);
                        }
                    }
                    pending.Phase = DeliveryPhase.Accepted;
                    pendingDeliveries.Remove(pending.Id); // Same lock/CTS: Stop cannot miss pending-to-active ownership.
                }
                if (reply.Grant != null) pending.Owner.CancelAfter(reply.Grant.ExecutionTimeoutMilliseconds);
                returned = true;
                return new PreparedDelivery { Reply = reply, Owner = pending.Owner, DeliveryId = versioned ? pending.Id : null,
                    Release = () =>
                    {
                        lock (lifecycle)
                        {
                            if (activeId != null && active.TryGetValue(activeId, out var owner) && ReferenceEquals(owner, pending.Owner))
                            {
                                try { pending.Owner.Cancel(); }
                                finally { active.Remove(activeId); grants.Remove(activeId); }
                            }
                        }
                    } };
            }
            finally
            {
                lock (lifecycle)
                {
                    if (pendingDeliveries.TryGetValue(pending.Id, out var current) && ReferenceEquals(current, pending)) pendingDeliveries.Remove(pending.Id);
                    if (!returned && activeId != null && active.TryGetValue(activeId, out var owner) && ReferenceEquals(owner, pending.Owner))
                    { active.Remove(activeId); grants.Remove(activeId); }
                    pending.Phase = DeliveryPhase.Retired;
                }
                pending.BeforeGrant.Dispose(); pending.Deadline.Dispose();
                if (!returned) pending.Owner.Dispose();
            }
        }

        private static object DeliveryPollData(string id, int attempt) => new Dictionary<string, object>
        {
            ["runtime"] = TerminalExecution.Runtime, ["tty_supported"] = CodexExecutionRuntime.SupportsTty, ["recovery_version"] = 1,
            ["delivery_version"] = 1, ["delivery_id"] = id, ["delivery_attempt"] = attempt
        };

        private static void RequireDeliveryBinding(TerminalReply reply, string id, TerminalGrant grant)
        {
            if (reply.Delivery == null || !reply.Delivery.Matches(id, grant.action_id, grant.fingerprint))
                throw new InvalidOperationException("terminal_delivery_owner_mismatch");
        }
    }
}

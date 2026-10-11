using System;
using System.Collections.Generic;

namespace EightWest.Desktop
{
    // Account/task authority remains with Westy. Targets, observation freshness
    // and input semantics belong to Cua; this gate never interprets its controls.
    public sealed class SessionGate
    {
        private readonly object sync = new object();
        private DesktopGrant grant;
        private readonly HashSet<string> consumed = new HashSet<string>(StringComparer.Ordinal);
        private bool reviewing, connectionInterrupted;
        private long connectionRevision;
        public string LastReason { get; private set; } = "inactive";
        public bool Active { get { lock (sync) return grant != null; } }
        public DesktopGrant Grant { get { lock (sync) return grant?.Snapshot(); } }
        public bool ConnectionInterrupted { get { lock (sync) return connectionInterrupted; } }
        public long ConnectionRevision { get { lock (sync) return connectionRevision; } }
        public event Action<DesktopGrant, string> Stopped;

        public void StartAuthorizedTask(DesktopGrant value, long now)
        {
            lock (sync)
            {
                if (value == null || value.contract != DesktopContract.ControlVersion || !value.Valid(now))
                    throw new InvalidOperationException("invalid_task_grant");
                if (grant != null) throw new InvalidOperationException("session_busy");
                grant = value.Snapshot(); consumed.Clear(); reviewing = false; connectionInterrupted = false; LastReason = "active";
            }
        }
        public string ClaimCua(CuaCommand command, long now)
        {
            lock (sync)
            {
                if (!CanObserve(now)) return "inactive";
                if (command == null || !command.Valid(grant, now)) return "invalid_cua_request";
                if (consumed.Contains(command.action_id)) return "action_already_claimed";
                if (consumed.Count >= DesktopContract.MaxActions) return "step_limit";
                // Consume before dispatch. A missing result cannot replay an RPC.
                consumed.Add(command.action_id); return null;
            }
        }
        public void Stop(string reason)
        {
            DesktopGrant previous;
            lock (sync)
            {
                previous = grant; grant = null; reviewing = false; connectionInterrupted = false; LastReason = reason;
            }
            Stopped?.Invoke(previous, reason);
        }
        public bool CanObserve(long now)
        { lock (sync) return grant != null && !reviewing && !connectionInterrupted && grant.expires_at > now; }
        public bool Matches(DesktopGrant expected)
        {
            lock (sync) return expected != null && grant != null && grant.session_id == expected.session_id
                && grant.task_id == expected.task_id && grant.epoch == expected.epoch;
        }
        // A failed presence read retains the grant until its exact lease is
        // confirmed. An in-flight RPC instead remains uncertain and is stopped.
        public bool InterruptConnection(DesktopGrant expected)
        {
            lock (sync)
            {
                if (!Matches(expected)) return false;
                connectionInterrupted = true; connectionRevision++; return true;
            }
        }
        public bool RestoreConnection(DesktopGrant expected, long now, long revision)
        {
            lock (sync)
            {
                if (!Matches(expected) || grant.expires_at <= now || revision != connectionRevision) return false;
                connectionInterrupted = false; return true;
            }
        }
        public void BeginHumanReview() { lock (sync) { if (grant != null) reviewing = true; } }
        public void EndHumanReview() { lock (sync) reviewing = false; }
    }
}

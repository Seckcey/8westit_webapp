using System;
using System.Collections.Generic;
using System.Linq;

namespace EightWest.Desktop
{
    // Shared by real input dispatch and the portable contract harness. No process,
    // network or screen access lives here. A remote grant cannot start this gate.
    public sealed class SessionGate
    {
        private readonly object sync = new object();
        private DesktopGrant grant;
        private string localEpoch;
        private string window;
        private int process;
        private readonly HashSet<string> consumed = new HashSet<string>(StringComparer.Ordinal);
        private readonly HashSet<string> approvals = new HashSet<string>(StringComparer.Ordinal);
        private int actions;
        private bool reviewing;
        public string LastReason { get; private set; } = "inactive";
        public bool Active { get { lock (sync) return grant != null; } }
        public DesktopGrant Grant { get { lock (sync) return grant?.Snapshot(); } }
        public bool ObservingOrActing { get { lock (sync) return grant != null && !reviewing; } }
        public event Action<DesktopGrant, string> Stopped;

        // Only called by the native human consent button, never a WebView message.
        public void StartFromHumanConsent(DesktopGrant value, string targetWindow, int targetProcess, long now)
        {
            lock (sync)
            {
                if (value == null || !value.Valid(now) || string.IsNullOrEmpty(targetWindow) || targetProcess <= 0)
                    throw new InvalidOperationException("invalid_consent");
                if (grant != null) throw new InvalidOperationException("session_busy");
                grant = value.Snapshot();
                localEpoch = value.epoch;
                window = targetWindow;
                process = targetProcess;
                consumed.Clear(); approvals.Clear(); actions = 0; reviewing = false; LastReason = "active";
            }
        }

        public void Stop(string reason)
        {
            DesktopGrant previous;
            lock (sync)
            {
                previous = grant;
                grant = null; localEpoch = null; reviewing = false; approvals.Clear(); LastReason = reason;
            }
            Stopped?.Invoke(previous, reason);
        }

        public bool CanObserve(long now)
        {
            lock (sync) return grant != null && !reviewing && grant.expires_at > now;
        }

        public void BeginHumanReview() { lock (sync) { if (grant != null) reviewing = true; } }
        public void EndHumanReview() { lock (sync) reviewing = false; }

        public void ApproveFromHuman(DesktopAction action)
        {
            lock (sync)
            {
                if (grant == null || action.epoch != localEpoch || action.task_id != grant.task_id
                    || action.session_id != grant.session_id) throw new InvalidOperationException("inactive");
                approvals.Add(action.Fingerprint());
            }
        }

        public string Validate(DesktopAction action, DesktopObservation observed, long now, bool humanReviewRequired)
        {
            lock (sync) return ValidateLocked(action, observed, now, humanReviewRequired);
        }

        private string ValidateLocked(DesktopAction a, DesktopObservation o, long now, bool review)
        {
            if (grant == null || grant.expires_at <= now) return "inactive";
            if (reviewing) return "human_review_pending";
            if (a == null || a.contract != DesktopContract.Version || !DesktopContract.IsId(a.action_id)
                || a.session_id != grant.session_id || a.task_id != grant.task_id || a.epoch != localEpoch)
                return "session_mismatch";
            if (consumed.Contains(a.action_id)) return "action_already_claimed";
            if (actions >= DesktopContract.MaxActions) return "step_limit";
            if (a.expires_at <= now || a.expires_at > now + 30) return "action_expired";
            if (o == null || !o.available || o.sensitive) return "observation_unavailable";
            if (a.observation_id != o.observation_id || now < o.observed_at
                || now - o.observed_at > DesktopContract.MaxObservationAgeSeconds) return "observation_stale";
            if (a.window != window || a.process_id != process || o.window != window || o.process_id != process)
                return "target_changed";
            if (!new[] { "click", "double_click", "type", "key", "scroll", "focus", "navigate" }.Contains(a.kind))
                return "unsupported_action";
            var positioned = a.kind == "click" || a.kind == "double_click" || a.kind == "scroll";
            if ((!positioned && (a.x != 0 || a.y != 0)) || (a.kind != "scroll" && a.amount != 0)
                || (a.kind != "type" && a.text != null) || (a.kind != "key" && a.key != null)
                || (a.kind != "navigate" && a.url != null) || string.IsNullOrWhiteSpace(a.effect) || a.effect.Length > 600)
                return "invalid_action";
            if (o.width < 1 || o.height < 1) return "observation_unavailable";
            if ((a.kind == "click" || a.kind == "double_click" || a.kind == "scroll")
                && (a.x < 0 || a.y < 0 || a.x >= o.width || a.y >= o.height)) return "outside_target";
            if (a.kind == "type" && (string.IsNullOrEmpty(a.text) || a.text.Length > DesktopContract.MaxTextLength
                || a.text.Any(c => char.IsControl(c) && c != '\n' && c != '\t'))) return "invalid_text";
            if (a.kind == "scroll" && (a.amount == 0 || Math.Abs((long)a.amount) > 8)) return "invalid_scroll";
            if (a.kind == "key" && !new[] { "TAB", "SHIFT+TAB", "ENTER", "ESC", "UP", "DOWN", "LEFT", "RIGHT",
                "HOME", "END", "PAGEUP", "PAGEDOWN", "BACKSPACE", "CTRL+A" }.Contains(a.key))
                return "unsupported_key";
            if (o.browser_origin != null)
            {
                if (o.browser_origin == "" || !grant.allowed_origins.Contains(o.browser_origin, StringComparer.OrdinalIgnoreCase))
                    return "browser_origin_unavailable";
            }
            if (a.kind == "navigate")
            {
                if (DesktopContract.IsControllerUrl(a.url)) return "controller_surface";
                if (o.browser_origin == null || string.IsNullOrEmpty(a.url) || a.url.Length > 2048
                    || !grant.allowed_origins.Contains(DesktopContract.Origin(a.url), StringComparer.OrdinalIgnoreCase))
                    return "navigation_not_allowed";
            }
            if (review && !approvals.Contains(a.Fingerprint())) return "human_approval_required";
            return null;
        }

        // Mark consumed BEFORE entering the OS. An uncertain OS/result delivery is
        // never grounds to repeat a click. Stop and injection share the same lock.
        public string Claim(DesktopAction action, DesktopObservation observed, long now, bool review)
        {
            lock (sync)
            {
                var reason = ValidateLocked(action, observed, now, review);
                if (reason != null) return reason;
                consumed.Add(action.action_id); approvals.Remove(action.Fingerprint()); actions++;
                return null;
            }
        }

        public bool InjectIfActive(string epoch, long now, Action inject)
        {
            lock (sync)
            {
                if (grant == null || reviewing || grant.expires_at <= now || epoch != localEpoch) return false;
                inject(); return true;
            }
        }
    }
}

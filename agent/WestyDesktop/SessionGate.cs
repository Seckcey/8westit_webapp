using System;
using System.Collections.Generic;
using System.Linq;

namespace EightWest.Desktop
{
    // Shared by real input dispatch and the portable contract harness. No process,
    // network or screen access lives here. V1 needs local consent; V2 starts only
    // from the authenticated, user-bound task grant and keeps Stop/takeover active.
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
        private bool connectionInterrupted;
        private long connectionRevision;
        public PhysicalInputControl Input { get; } = new PhysicalInputControl();
        public string LastReason { get; private set; } = "inactive";
        public bool Active { get { lock (sync) return grant != null; } }
        public DesktopGrant Grant { get { lock (sync) return grant?.Snapshot(); } }
        public bool ObservingOrActing { get { lock (sync) return grant != null && !reviewing && !connectionInterrupted; } }
        public bool ConnectionInterrupted { get { lock (sync) return connectionInterrupted; } }
        public long ConnectionRevision { get { lock (sync) return connectionRevision; } }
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
                consumed.Clear(); approvals.Clear(); actions = 0; reviewing = false; connectionInterrupted = false; LastReason = "active";
                Input.Start(localEpoch);
            }
        }

        public void StartAuthorizedTask(DesktopGrant value, long now)
        {
            lock (sync)
            {
                if (value == null || value.contract != DesktopContract.ControlVersion || !value.Valid(now))
                    throw new InvalidOperationException("invalid_task_grant");
                if (grant != null) throw new InvalidOperationException("session_busy");
                grant = value.Snapshot(); localEpoch = value.epoch; window = null; process = 0;
                consumed.Clear(); approvals.Clear(); actions = 0; reviewing = false; connectionInterrupted = false; LastReason = "active";
                Input.Start(localEpoch);
            }
        }

        public string ClaimSelection(DesktopAction action, DesktopWindowInventory inventory, long now)
        {
            lock (sync)
            {
                if (grant == null || grant.contract != DesktopContract.ControlVersion || grant.expires_at <= now || reviewing || connectionInterrupted) return "inactive";
                if (action == null || action.contract != grant.contract || action.session_id != grant.session_id || action.task_id != grant.task_id
                    || action.epoch != localEpoch || !DesktopContract.IsId(action.action_id) || action.kind != "select"
                    || action.review_decision != "ordinary" || action.text != null || action.url != null || action.key != null
                    || action.x != 0 || action.y != 0 || action.amount != 0) return "invalid_selection";
                if (consumed.Contains(action.action_id)) return "action_already_claimed";
                if (actions >= DesktopContract.MaxActions) return "step_limit";
                if (action.expires_at <= now || action.expires_at > now + 30) return "action_expired";
                if (inventory == null || inventory.inventory_id != action.observation_id || inventory.observed_at > now
                    || inventory.observed_at < now - DesktopContract.MaxObservationAgeSeconds || inventory.windows == null
                    || !inventory.windows.Any(w => w.window == action.window && w.process_id == action.process_id)) return "window_inventory_stale";
                consumed.Add(action.action_id); actions++; window = action.window; process = action.process_id;
                return null;
            }
        }

        public void Stop(string reason)
        {
            DesktopGrant previous;
            lock (sync)
            {
                previous = grant;
                Input.Release();
                grant = null; localEpoch = null; reviewing = false; connectionInterrupted = false; approvals.Clear(); LastReason = reason;
            }
            Stopped?.Invoke(previous, reason);
        }

        public string ClaimLaunch(DesktopAction action, DesktopWindowInventory reviewed, DesktopWindowInventory fresh, long now)
        {
            lock (sync)
            {
                if (grant == null || grant.contract != DesktopContract.ControlVersion || grant.expires_at <= now || reviewing || connectionInterrupted) return "inactive";
                if (action == null || action.contract != grant.contract || action.session_id != grant.session_id || action.task_id != grant.task_id
                    || action.epoch != localEpoch || !DesktopContract.IsId(action.action_id) || action.kind != "launch"
                    || action.review_decision != "ordinary" || !DesktopContract.IsApplication(action.text) || action.url == null
                    || action.url.Length > 8192 || action.url.Any(char.IsControl) || action.key != null || action.window != "0"
                    || action.process_id != 0 || action.x != 0 || action.y != 0 || action.amount != 0) return "invalid_launch";
                if (consumed.Contains(action.action_id)) return "action_already_claimed";
                if (actions >= DesktopContract.MaxActions) return "step_limit";
                if (action.expires_at <= now || action.expires_at > now + 30) return "action_expired";
                // The authenticated action stays bound to the reviewed inventory.
                // A slow review never refreshes it: a distinct new native capture
                // supplies the current window/process evidence used for launch.
                if (reviewed == null || reviewed.inventory_id != action.observation_id || reviewed.windows == null
                    || reviewed.observed_at > now || fresh == null || fresh.windows == null
                    || !DesktopContract.IsId(fresh.inventory_id) || fresh.inventory_id == reviewed.inventory_id
                    || fresh.observed_at < reviewed.observed_at || fresh.observed_at > now
                    || fresh.observed_at < now - DesktopContract.MaxObservationAgeSeconds) return "window_inventory_stale";
                consumed.Add(action.action_id); actions++; window = null; process = 0;
                return null;
            }
        }

        public bool CanObserve(long now)
        {
            lock (sync) return grant != null && !reviewing && !connectionInterrupted && grant.expires_at > now;
        }

        public bool Matches(DesktopGrant expected)
        {
            lock (sync) return expected != null && grant != null && grant.session_id == expected.session_id
                && grant.task_id == expected.task_id && localEpoch == expected.epoch;
        }
        // A failed read/presence request is not a task cancellation. Retain its
        // identity and deadline, release physical control, and wait for the
        // existing lease endpoint to confirm this exact still-active grant.
        public bool InterruptConnection(DesktopGrant expected)
        {
            lock (sync)
            {
                if (!Matches(expected)) return false;
                connectionInterrupted = true; connectionRevision++; Input.Pause(localEpoch); return true;
            }
        }
        public bool RestoreConnection(DesktopGrant expected, long now, long revision)
        {
            lock (sync)
            {
                if (!Matches(expected) || grant.expires_at <= now || revision != connectionRevision) return false;
                connectionInterrupted = false;
                if (!reviewing) Input.Resume(localEpoch);
                return true;
            }
        }
        public void BeginHumanReview() { lock (sync) { if (grant != null) { reviewing = true; Input.Pause(localEpoch); } } }
        public void EndHumanReview()
        {
            lock (sync)
            {
                reviewing = false;
                if (grant != null && !connectionInterrupted) Input.Resume(localEpoch);
            }
        }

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

        private string ValidateLocked(DesktopAction a, DesktopObservation o, long now, bool review, string reviewedObservationId = null)
        {
            if (grant == null || grant.expires_at <= now) return "inactive";
            if (connectionInterrupted) return "connection_interrupted";
            if (reviewing) return "human_review_pending";
            if (a == null || a.contract != grant.contract || !DesktopContract.IsId(a.action_id)
                || a.session_id != grant.session_id || a.task_id != grant.task_id || a.epoch != localEpoch)
                return "session_mismatch";
            if (consumed.Contains(a.action_id)) return "action_already_claimed";
            if (actions >= DesktopContract.MaxActions) return "step_limit";
            if (a.expires_at <= now || a.expires_at > now + 30) return "action_expired";
            if (o == null || !o.available || o.sensitive) return "observation_unavailable";
            if (a.observation_id != (reviewedObservationId ?? o.observation_id) || now < o.observed_at
                || now - o.observed_at > DesktopContract.MaxObservationAgeSeconds) return "observation_stale";
            if (a.window != window || a.process_id != process || o.window != window || o.process_id != process)
                return "target_changed";
            if (!(grant.contract == DesktopContract.ControlVersion
                ? new[] { "click", "double_click", "right_click", "middle_click", "type", "key", "scroll", "focus", "navigate" }
                : new[] { "click", "double_click", "type", "key", "scroll", "focus", "navigate" }).Contains(a.kind))
                return "unsupported_action";
            var positioned = new[] { "click", "double_click", "right_click", "middle_click", "scroll" }.Contains(a.kind);
            if ((!positioned && (a.x != 0 || a.y != 0)) || (a.kind != "scroll" && a.amount != 0)
                || (a.kind != "type" && a.text != null) || (a.kind != "key" && a.key != null)
                || (a.kind != "navigate" && a.url != null) || string.IsNullOrWhiteSpace(a.effect) || a.effect.Length > 600)
                return "invalid_action";
            if (o.width < 1 || o.height < 1) return "observation_unavailable";
            if (positioned
                && (a.x < 0 || a.y < 0 || a.x >= o.width || a.y >= o.height)) return "outside_target";
            if (a.kind == "type" && (string.IsNullOrEmpty(a.text) || a.text.Length > DesktopContract.MaxTextLength
                || a.text.Any(c => char.IsControl(c) && c != '\n' && c != '\t'))) return "invalid_text";
            if (a.kind == "scroll" && (a.amount == 0 || Math.Abs((long)a.amount) > 8)) return "invalid_scroll";
            if (a.kind == "key" && !(grant.contract == DesktopContract.ControlVersion ? DesktopContract.KeyChord(a.key) != null
                : new[] { "TAB", "SHIFT+TAB", "ENTER", "ESC", "UP", "DOWN", "LEFT", "RIGHT",
                "HOME", "END", "PAGEUP", "PAGEDOWN", "BACKSPACE", "CTRL+A" }.Contains(a.key)))
                return "unsupported_key";
            if (o.browser_origin != null)
            {
                if (grant.contract == DesktopContract.ControlVersion
                    ? (o.browser_origin != "browser:blank" && DesktopContract.BrowserOrigin(o.browser_origin) != o.browser_origin)
                        || (o.browser_origin == "browser:blank" && a.kind != "navigate")
                    : o.browser_origin == "" || !grant.allowed_origins.Contains(o.browser_origin, StringComparer.OrdinalIgnoreCase))
                    return "browser_origin_unavailable";
            }
            if (a.kind == "navigate")
            {
                if (DesktopContract.IsControllerUrl(a.url)) return "controller_surface";
                if (o.browser_origin == null || string.IsNullOrEmpty(a.url) || a.url.Length > 2048
                    || (grant.contract == DesktopContract.ControlVersion ? DesktopContract.BrowserOrigin(a.url) == ""
                        : !grant.allowed_origins.Contains(DesktopContract.Origin(a.url), StringComparer.OrdinalIgnoreCase)))
                    return "navigation_not_allowed";
            }
            if (grant.contract == DesktopContract.ControlVersion && (a.review_decision != "ordinary" && a.review_decision != "approval"))
                return "review_unavailable";
            if (grant.contract == DesktopContract.ControlVersion && (string.IsNullOrWhiteSpace(a.review_reason) || a.review_reason.Length > 1600))
                return "review_unavailable";
            if (grant.contract == DesktopContract.ControlVersion && a.review_decision == "approval") review = true;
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

        // A slow independent review does not lengthen observation freshness. The
        // native caller captures again, compares the exact reviewed target, then
        // claims using the NEW capture's age. Neither capture is rewritten.
        public string ValidateReviewed(DesktopAction action, DesktopObservation reviewed, DesktopObservation fresh, long now, bool review)
        {
            lock (sync) return ValidateReviewedLocked(action, reviewed, fresh, now, review);
        }

        private string ValidateReviewedLocked(DesktopAction action, DesktopObservation reviewed, DesktopObservation fresh, long now, bool review)
        {
            if (action?.contract != DesktopContract.ControlVersion || reviewed == null || !reviewed.available || reviewed.sensitive
                || reviewed.observation_id != action.observation_id || fresh == null || fresh.observation_id == reviewed.observation_id
                || fresh.observed_at < reviewed.observed_at || !SameReviewedTarget(reviewed, fresh, action)) return "target_changed";
            return ValidateLocked(action, fresh, now, review, reviewed.observation_id);
        }

        public string ClaimReviewed(DesktopAction action, DesktopObservation reviewed, DesktopObservation fresh, long now, bool review)
        {
            lock (sync)
            {
                var reason = ValidateReviewedLocked(action, reviewed, fresh, now, review);
                if (reason != null) return reason;
                consumed.Add(action.action_id); approvals.Remove(action.Fingerprint()); actions++;
                return null;
            }
        }

        public static bool SameReviewedTarget(DesktopObservation a, DesktopObservation b, DesktopAction action = null)
        {
            if (a == null || b == null || a.window != b.window || a.process_id != b.process_id || a.application != b.application
                || a.left != b.left || a.top != b.top || a.width != b.width || a.height != b.height || a.dpi != b.dpi
                || a.browser_origin != b.browser_origin || (a as DesktopObservationV2)?.browser_url != (b as DesktopObservationV2)?.browser_url) return false;
            if (action?.contract == DesktopContract.ControlVersion && a is DesktopObservationV2 av && b is DesktopObservationV2 bv)
            {
                if (action.kind == "type" || action.kind == "key")
                {
                    var left = (a.elements ?? new DesktopElement[0]).FirstOrDefault(e => e.reference == av.focused_reference);
                    var right = (b.elements ?? new DesktopElement[0]).FirstOrDefault(e => e.reference == bv.focused_reference);
                    // Stable native runtime references bind the actual editor; a
                    // changing status bar or tab caption is not another editor.
                    if (StableReference(av.focused_reference) && StableReference(bv.focused_reference))
                        return av.focused_reference == bv.focused_reference
                            && SameElement(left, right, left?.role != "ControlType.Edit" && left?.role != "ControlType.Document");
                }
                if (new[] { "click", "double_click", "right_click", "middle_click", "scroll" }.Contains(action.kind))
                {
                    var left = At(a, action.x, action.y); var right = At(b, action.x, action.y);
                    if (StableReference(left?.reference) && StableReference(right?.reference)) return SameElement(left, right, true);
                }
                if (action.kind == "navigate" || action.kind == "focus") return true;
            }
            if ((a as DesktopObservationV2)?.focused_reference != (b as DesktopObservationV2)?.focused_reference
                || (a as DesktopObservationV2)?.complete != (b as DesktopObservationV2)?.complete) return false;
            var first = a.elements ?? new DesktopElement[0]; var second = b.elements ?? new DesktopElement[0];
            if (first.Length != second.Length) return false;
            for (var i = 0; i < first.Length; i++)
                if (first[i].reference != second[i].reference || first[i].role != second[i].role || first[i].name != second[i].name
                    || first[i].left != second[i].left || first[i].top != second[i].top || first[i].width != second[i].width || first[i].height != second[i].height) return false;
            return true;
        }

        private static DesktopElement At(DesktopObservation observation, int x, int y)
            => (observation.elements ?? new DesktopElement[0]).Where(e => x >= e.left && y >= e.top
                && x < (long)e.left + e.width && y < (long)e.top + e.height)
                .OrderBy(e => (long)e.width * e.height).FirstOrDefault();
        private static bool StableReference(string reference) => reference?.Length == 16
            && reference.All(c => c >= '0' && c <= '9' || c >= 'a' && c <= 'f');
        private static bool SameElement(DesktopElement a, DesktopElement b, bool compareName)
            => a != null && b != null && a.reference == b.reference && a.role == b.role && !a.password && !b.password
                && (!compareName || a.name == b.name) && a.left == b.left && a.top == b.top && a.width == b.width && a.height == b.height;

        public bool InjectIfActive(string epoch, long now, Action inject)
        {
            lock (sync)
            {
                if (grant == null || reviewing || connectionInterrupted || grant.expires_at <= now || epoch != localEpoch || !Input.CanInject(epoch)) return false;
                inject(); return true;
            }
        }
    }
}

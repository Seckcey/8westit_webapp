using System;

namespace EightWest.Desktop
{
    // Each launch (manual, --show or the --background logon start) makes one ordinary
    // Connect through the agent broker, bound only by the person's own signed-in portal
    // session. Revealing a window never pairs, and launching never consents to a task.
    public static class CompanionLaunch
    {
        // Only deliberate native controls pause new requests. Server task Stop
        // still ends its grant, without turning a completed/refused task into a
        // persistent device-wide pause. Windows/session loss cancels local work.
        public static bool PausesNewWork(string reason)
            => reason == "native_stop";
        public static bool ReportsNativeStop(string reason)
            => reason != "stopped" && reason != "task_expired";
        public static bool StopsAllWork(string reason)
            => PausesNewWork(reason) || reason == "desktop_locked" || reason == "session_unavailable"
                || reason == "connection_lost" || reason == "companion_closed" || reason == "chat_unavailable";

        // A task-bound reply refused because the server's current task changed, or
        // Windows leaving the default desktop, ends only that task,
        // with the Stop the lease and the desktop checks already use. Not login loss.
        public static string TaskEndReason(Exception error)
            => !(error is InvalidOperationException) ? null
                : error.Message == "task_changed" ? "session_unavailable"
                : error.Message == "desktop_locked" ? "desktop_locked" : null;

        // WebView2 ProcessFailedKind name -> chat recovery. WebView2 recreates GPU,
        // utility and helper processes itself, and a frame renderer never holds the
        // top-level chat. A main-frame renderer that exited or stopped responding
        // reopens the fixed workspace. Only a browser-process exit, or a kind not
        // known here, closes the chat and its pairing.
        public static string ChatProcessFailure(string kind)
        {
            switch (kind)
            {
                case "GpuProcessExited": case "UtilityProcessExited": case "SandboxHelperProcessExited":
                case "PpapiPluginProcessExited": case "PpapiBrokerProcessExited": case "FrameRenderProcessExited":
                    return "recovered";
                case "RenderProcessExited": case "RenderProcessUnresponsive":
                    return "reopen";
                default:
                    return "close";
            }
        }

        public static bool TemporaryConnectionFailure(Exception error)
            => error is System.IO.IOException || error is System.Net.Http.HttpRequestException
                || error is System.Threading.Tasks.TaskCanceledException
                || error is InvalidOperationException && error.Message == "desktop_clock_invalid";

        public static string IdleStatus(bool paired, bool interrupted, bool paused, string commands)
        {
            if (interrupted) return "Connection interrupted. Westy is checking the connection. Existing work will not be retried.";
            if (!paired) return "Waiting for sign-in to finish in this Westy window.";
            if (paused) return "Computer work is paused. Choose Resume computer checks to allow new requested work.";
            if (commands == "unavailable") return "Connected to your support account. Computer commands are temporarily unavailable; Westy is checking again.";
            if (commands != "ready") return "Connected to your support account. Checking computer tools…";
            return "Connected to your support account. Computer tools are ready for your requests.";
        }

        // Safeharbor's page after Sign out in this window. Sign-out revokes the pairing, so the next
        // poll or connection check disconnects within seconds; the page stays on screen so the
        // person can read it, with Reconnect beside it. Only a loss of the pairing's authority keeps
        // it: a failed reconnect or a chat that could not open still reports its own reason.
        public const string SignedOutPath = "/portal/signed-out.php";
        public const string SignedOutMessage = "You signed out of Westy. Choose Reconnect Westy to sign in again. Computer control is off.";

        public static bool ShowsSignedOutPage(string pageUrl, string portalUrl)
        {
            var origin = DesktopContract.Origin(portalUrl);
            return origin != "" && DesktopContract.Origin(pageUrl) == origin
                && Uri.TryCreate(pageUrl, UriKind.Absolute, out var page) && page.AbsolutePath == SignedOutPath;
        }

        public static bool KeepsSignedOutPage(string reason, string pageUrl, string portalUrl)
        {
            switch (reason)
            {
                case "revoked": case "unauthorized": case "expired": case "session_expired": case "pairing_expired":
                    return ShowsSignedOutPage(pageUrl, portalUrl);
                default:
                    return false;
            }
        }

        public const string IdentityRefusalMessage = "Westy could not verify this Windows session. Open Milepost - Westy normally from Start, without Run as administrator. If it still cannot open, contact your support team.";

        public static bool TryParse(string[] args, out bool show)
        {
            show = false;
            if (args == null) return false;
            if (args.Length == 0) { show = true; return true; }
            if (args.Length != 1) return false;
            if (args[0] == "--show") { show = true; return true; }
            return args[0] == "--background";
        }

        public static string ConnectionMessage(string reason)
        {
            switch (reason)
            {
                case "pairing_expired": case "session_expired": case "expired":
                    return "Your computer connection expired. Reconnect Westy to continue. Computer control is off.";
                case "revoked": case "unauthorized": case "actor_unavailable": case "device_reassigned":
                    return "This computer connection is no longer authorized. Reconnect and sign in again. Computer control is off.";
                case "broker_unavailable":
                case "pairing_agent_unavailable":
                    return "The Milepost service is unavailable. Ask your support team to check the agent, then try again.";
                case "pairing_identity_unavailable":
                    return "Westy could not verify your Windows sign-in. Contact your support team. Computer control is off.";
                case "pairing_unavailable":
                    return "The Milepost service did not complete this computer connection. Reconnect, or ask your support team to check the agent. Computer control is off.";
                case "pairing_backend_unavailable":
                    return "The Milepost service could not connect Westy to the server. Reconnect, or contact your support team. Computer control is off.";
                case "pairing_timeout":
                    return "This computer connection timed out. Reconnect Westy to try again. Computer control is off; interrupted actions will not repeat.";
                case "peer_signature": case "peer_publisher": case "peer_path": case "peer_session":
                case "peer_unreadable": case "peer_file": case "peer_reparse": case "broker_unverified": case "peer_service":
                case "pairing_invalid": case "invalid_response":
                    return "Westy could not verify this computer connection. Contact your support team.";
                case "capability_disabled": case "policy_unavailable": case "needs_setup":
                    return "Your organization has not enabled this connection. Contact your support team.";
                case "webview_unavailable":
                    return "Westy's chat could not open. Ask your support team to check Microsoft Edge WebView2, then reconnect.";
                default:
                    return "Westy could not connect. Check your internet connection, then reconnect. Computer control is off; interrupted actions will not repeat.";
            }
        }
    }
}

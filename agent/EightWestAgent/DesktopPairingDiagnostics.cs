using System;

namespace EightWest.Agent
{
    internal static class DesktopPairingDiagnostics
    {
        internal enum Stage { Listen, Peer, Request, Identity, Api, Reply }
        internal enum Outcome { Started, Rejected, Failed, TimedOut, Cancelled, Sent }

        internal static void Record(Stage stage, Outcome outcome, long elapsed, Exception error = null, int httpStatus = 0)
        {
            // Only fixed stage/outcome names, timing and numeric error metadata.
            // Never accept request/response/identity/URL text, even on failure.
            var detail = "stage=" + (Enum.IsDefined(typeof(Stage), stage) ? stage.ToString().ToLowerInvariant() : "unknown")
                + " outcome=" + (Enum.IsDefined(typeof(Outcome), outcome) ? outcome.ToString().ToLowerInvariant() : "unknown")
                + " elapsed_ms=" + Math.Max(0, elapsed)
                + (httpStatus >= 100 && httpStatus <= 599 ? " http_status=" + httpStatus : "")
                + (error == null ? "" : " " + RuntimeDiagnostics.DescribeException(error));
            RuntimeDiagnostics.Phase("desktop_pairing", detail);
        }
    }
}

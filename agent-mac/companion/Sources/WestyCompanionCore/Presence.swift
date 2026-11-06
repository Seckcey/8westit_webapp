import Foundation

/// Native presence: the only portal operation a Mac pairing may perform.
public enum NativePresence {
    /// The exact presence request body for this pairing.
    public static func requestBody(pairingID: String) -> Data {
        Data("{\"contract\":\"\(WestyContract.version)\",\"pairing_id\":\"\(pairingID)\",\"operation\":\"connection\",\"data\":{\"version\":1}}".utf8)
    }

    public enum Outcome: Equatable {
        /// The pairing is current. `state` is pairing (waiting for sign-in), paired or stopped.
        case alive(state: String, expiresAt: Int64)
        /// The pairing ended or was refused; mint a new one before trying again.
        case ended(String)
        /// The portal or network had a temporary problem; keep the pairing and retry presence.
        case temporaryFailure
    }

    private struct Lease: Decodable {
        let pairingID: String
        let expiresAt: Int64
        init(from decoder: Decoder) throws {
            let c = try decoder.container(keyedBy: WireKey.self)
            try c.requireOnly(["version", "pairing_id", "expires_at", "server_unix_ms"])
            guard try c.value(Int.self, "version") == 1 else { throw WestyWireError.invalid }
            _ = try c.value(Int64.self, "server_unix_ms")
            pairingID = try c.value(String.self, "pairing_id")
            expiresAt = try c.value(Int64.self, "expires_at")
        }
    }

    private struct Wire: Decodable {
        let ok: Bool
        let state: String?
        let reason: String?
        let connection: Lease?
        init(from decoder: Decoder) throws {
            let c = try decoder.container(keyedBy: WireKey.self)
            try c.requireOnly(["ok", "state", "reason", "connection"])
            ok = try c.value(Bool.self, "ok")
            state = try c.optional(String.self, "state")
            reason = try c.optional(String.self, "reason")
            connection = try c.optional(Lease.self, "connection")
        }
    }

    public static func outcome(status: Int, body: Data, pairingID: String, now: Int64) -> Outcome {
        // Keep the pairing across temporary service failures, as the Windows companion does.
        if status == 0 || status == 408 || status == 429 || status >= 500 { return .temporaryFailure }
        guard let wire = try? decodeWire(Wire.self, from: body, limit: WestyContract.maxNativeReply) else {
            return .ended("connection_invalid")
        }
        guard status == 200, wire.ok else {
            if let reason = wire.reason, WestyContract.isReason(reason) { return .ended(reason) }
            return .ended("connection_unavailable")
        }
        guard let state = wire.state else { return .ended("connection_invalid") }
        if state == "revoked" || state == "expired" { return .ended(state) }
        guard ["pairing", "paired", "stopped"].contains(state), let lease = wire.connection,
              lease.pairingID == pairingID, lease.expiresAt > now
        else { return .ended("connection_invalid") }
        return .alive(state: state, expiresAt: lease.expiresAt)
    }
}

/// Bounded retry spacing for minting a new pairing after a failure: 5s doubling to 5 minutes.
public enum PairingBackoff {
    public static func delay(afterFailures failures: Int) -> TimeInterval {
        guard failures > 0 else { return 0 }
        return min(300, 5 * pow(2, Double(min(failures, 10) - 1)))
    }
}

/// When the person returns to the chat window, whether it needs a new pairing before the portal ends
/// the current one. Safeharbor creates the "Continue in your browser" sign-in link when the page first
/// loads for a pairing and honours it for five minutes, and macOS suspends the page while its window is
/// in the background, so a page still waiting for sign-in can hold a link that can only fail.
public enum PairingRefresh {
    /// Safeharbor's five-minute sign-in link, plus a margin for the page load that follows the pairing.
    public static let signInLinkLifetime: TimeInterval = 300 + 15

    public static func onReturn(hasPairing: Bool, waitingForSignIn: Bool, pairedAt: Date, now: Date) -> Bool {
        !hasPairing || (waitingForSignIn && now.timeIntervalSince(pairedAt) >= signInLinkLifetime)
    }

    /// Whether the five-second tick may mint a replacement on its own. Only while the window is in
    /// front, and never while it shows Safeharbor's signed-out page: Sign out ends the pairing, and
    /// pairing again would replace the page before the person has read it. Choosing Chat with Westy
    /// or coming back to the window (`onReturn`) still pairs.
    public static func automatically(windowInFront: Bool, pageURL: URL?, portalOrigin: String?) -> Bool {
        windowInFront && !SignedOutPage.isShowing(pageURL, portalOrigin: portalOrigin)
    }
}

/// Plain-language text for every fixed reason the companion can show.
public enum CompanionMessage {
    public static func text(for reason: String) -> String {
        switch reason {
        case "agent_unavailable":
            return "The Milepost agent isn't running on this Mac. Restart the Mac, or contact 8 West IT."
        case "agent_untrusted":
            return "Westy couldn't verify the Milepost agent on this Mac, so it didn't connect. Contact 8 West IT."
        case "rate_limit":
            return "Westy is already connecting. It will try again in a moment."
        case "device_unavailable", "unsupported_platform":
            return "This Mac isn't set up for Westy yet. Contact 8 West IT."
        case "pairing_backend_unavailable", "service_unavailable", "connection_unavailable":
            return "Westy can't reach 8 West IT right now. It will keep trying."
        case "cleanup_unavailable":
            return "8 West IT's servers couldn't prepare this Mac's Westy connection. Try again later, or contact 8 West IT."
        case "revoked", "expired", "session_expired", "unauthorized":
            return "The Westy connection ended. Open Westy to reconnect."
        default:
            return "Westy couldn't connect. It will try again."
        }
    }
}

import Foundation

/// The two requests the root agent's companion broker serves.
public enum BrokerAction: String, CaseIterable {
    case pair
    case remoteStatus = "remote_status"

    /// The exact newline-terminated request line (key order is fixed on purpose).
    public var requestLine: Data {
        Data("{\"contract\":\"\(WestyContract.version)\",\"action\":\"\(rawValue)\"}\n".utf8)
    }
}

/// A validated pairing: the portal minted it for this Mac's console user through the agent.
public struct Pairing: Equatable {
    public let pairingID: String
    public let capability: String
    public let nativeURL: URL
    public let portalURL: URL
    public let expiresAt: Int64
    /// The Safeharbor origin the chat window may stay on.
    public let portalOrigin: String
}

public enum PairingReply: Equatable {
    case paired(Pairing)
    case refused(String)
}

/// Parses the broker's pairing reply with the same allowlist the agent applied.
public enum PairingReplyParser {
    private struct Wire: Decodable {
        let ok: Bool
        let reason: String?
        let hasReason: Bool
        let contract: String?
        let pairingID: String?
        let capability: String?
        let nativeURL: String?
        let portalURL: String?
        let expiresAt: Int64?

        init(from decoder: Decoder) throws {
            let c = try decoder.container(keyedBy: WireKey.self)
            try c.requireOnly(["ok", "reason", "contract", "pairing_id", "native_capability", "native_url", "portal_url", "expires_at"])
            ok = try c.value(Bool.self, "ok")
            hasReason = c.has("reason")
            reason = try c.optional(String.self, "reason")
            contract = try c.optional(String.self, "contract")
            pairingID = try c.optional(String.self, "pairing_id")
            capability = try c.optional(String.self, "native_capability")
            nativeURL = try c.optional(String.self, "native_url")
            portalURL = try c.optional(String.self, "portal_url")
            expiresAt = try c.optional(Int64.self, "expires_at")
        }
    }

    public static func parse(_ data: Data, now: Int64) throws -> PairingReply {
        let wire = try decodeWire(Wire.self, from: data, limit: WestyContract.maxBrokerReply)
        guard wire.ok else {
            if let reason = wire.reason, WestyContract.isReason(reason) { return .refused(reason) }
            return .refused("pairing_unavailable")
        }
        guard !wire.hasReason, wire.contract == WestyContract.version,
              let id = wire.pairingID, WestyContract.isPairingID(id),
              let capability = wire.capability, WestyContract.isCapability(capability),
              let expiresAt = wire.expiresAt, expiresAt > now, expiresAt <= now + WestyContract.pairingMaxLifetime,
              let nativeRaw = wire.nativeURL, let native = WestyContract.strictHTTPS(nativeRaw),
              native.path == WestyContract.nativePath, native.percentEncodedQuery == nil,
              let portalRaw = wire.portalURL, let portal = WestyContract.strictHTTPS(portalRaw),
              portal.path == WestyContract.portalPath, portal.percentEncodedQuery == "pair=" + id,
              let portalOrigin = WestyContract.origin(of: portal), WestyContract.origin(of: native) != nil,
              let nativeURL = native.url, let portalURL = portal.url
        else { throw WestyWireError.invalid }
        return .paired(Pairing(pairingID: id, capability: capability, nativeURL: nativeURL, portalURL: portalURL,
                               expiresAt: expiresAt, portalOrigin: portalOrigin))
    }
}

/// The companion's view of this Mac's RustDesk setup, from the agent's own readiness snapshot.
public struct RemoteStatus: Equatable {
    public enum Installed: String { case present, missing, unknown }
    public enum Running: String { case running, notRunning = "not_running", notApplicable = "not_applicable", unknown }
    public enum Approval: String { case clickAllowed = "click_allowed", passwordOnly = "password_only", unknown }

    public let installed: Installed
    public let machineService: Running
    public let sessionServer: Running
    public let approval: Approval
    /// The RustDesk ID the console user can already see in RustDesk; empty when unknown.
    public let deviceID: String

    public static let unknown = RemoteStatus(installed: .unknown, machineService: .unknown, sessionServer: .unknown,
                                             approval: .unknown, deviceID: "")

    public init(installed: Installed, machineService: Running, sessionServer: Running, approval: Approval, deviceID: String) {
        self.installed = installed
        self.machineService = machineService
        self.sessionServer = sessionServer
        self.approval = approval
        self.deviceID = deviceID
    }

    /// "123456789" -> "123 456 789", grouped from the right like RustDesk's own display.
    public var displayID: String {
        guard RemoteStatus.validDeviceID(deviceID) else { return "" }
        var groups: [String] = []
        var digits = Substring(deviceID)
        while digits.count > 3 {
            groups.insert(String(digits.suffix(3)), at: 0)
            digits = digits.dropLast(3)
        }
        groups.insert(String(digits), at: 0)
        return groups.joined(separator: " ")
    }

    static func validDeviceID(_ value: String) -> Bool {
        let bytes = Array(value.utf8)
        return (6...32).contains(bytes.count) && bytes.allSatisfy { (48...57).contains($0) }
    }
}

public enum RemoteStatusReply: Equatable {
    case status(RemoteStatus)
    case refused(String)
}

public enum RemoteStatusParser {
    private struct WireRemote: Decodable {
        let status: RemoteStatus
        init(from decoder: Decoder) throws {
            let c = try decoder.container(keyedBy: WireKey.self)
            try c.requireOnly(["installed", "machine_service", "session_server", "approval", "device_id"])
            let deviceID = try c.value(String.self, "device_id")
            guard deviceID.isEmpty || RemoteStatus.validDeviceID(deviceID) else { throw WestyWireError.invalid }
            // Unknown enum spellings degrade to unknown rather than guessing.
            status = RemoteStatus(
                installed: RemoteStatus.Installed(rawValue: try c.value(String.self, "installed")) ?? .unknown,
                machineService: RemoteStatus.Running(rawValue: try c.value(String.self, "machine_service")) ?? .unknown,
                sessionServer: RemoteStatus.Running(rawValue: try c.value(String.self, "session_server")) ?? .unknown,
                approval: RemoteStatus.Approval(rawValue: try c.value(String.self, "approval")) ?? .unknown,
                deviceID: deviceID)
        }
    }

    private struct Wire: Decodable {
        let ok: Bool
        let reason: String?
        let remote: WireRemote?
        init(from decoder: Decoder) throws {
            let c = try decoder.container(keyedBy: WireKey.self)
            try c.requireOnly(["ok", "reason", "remote"])
            ok = try c.value(Bool.self, "ok")
            reason = try c.optional(String.self, "reason")
            remote = try c.optional(WireRemote.self, "remote")
        }
    }

    public static func parse(_ data: Data) throws -> RemoteStatusReply {
        let wire = try decodeWire(Wire.self, from: data, limit: WestyContract.maxBrokerReply)
        if !wire.ok {
            guard wire.remote == nil else { throw WestyWireError.invalid }
            if let reason = wire.reason, WestyContract.isReason(reason) { return .refused(reason) }
            return .refused("status_unavailable")
        }
        guard wire.reason == nil, let remote = wire.remote else { throw WestyWireError.invalid }
        return .status(remote.status)
    }
}

/// Facts about a filesystem object, taken with lstat (never following a symlink).
public struct FileFacts: Equatable {
    public enum Kind { case directory, socket, symlink, other }
    public let kind: Kind
    public let ownerUID: UInt32
    public let permissions: UInt16

    public init(kind: Kind, ownerUID: UInt32, permissions: UInt16) {
        self.kind = kind
        self.ownerUID = ownerUID
        self.permissions = permissions
    }
}

/// Only root can create the agent's socket, so the companion trusts the path, not a claim.
public enum BrokerTrust {
    /// The socket directory must be root's, a real directory, and not writable by group or others.
    public static func trustsDirectory(_ facts: FileFacts) -> Bool {
        facts.kind == .directory && facts.ownerUID == 0 && facts.permissions & 0o022 == 0
    }

    /// The socket itself must be a root-owned socket (never a link to something else).
    public static func trustsSocket(_ facts: FileFacts) -> Bool {
        facts.kind == .socket && facts.ownerUID == 0
    }

    /// LOCAL_PEERCRED from the companion's side names the listener: it must be root.
    public static func trustsListener(credVersion: UInt32, credUID: UInt32) -> Bool {
        credVersion == 0 && credUID == 0
    }
}

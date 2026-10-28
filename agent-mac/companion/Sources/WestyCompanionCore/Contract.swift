import Foundation

/// The westy-desktop-v1 wire contract as seen by Westy Companion for Mac 0.1.
///
/// The companion talks to exactly two parties: the root Milepost agent over its local Unix socket
/// (pairing and RustDesk setup facts) and the Milepost native endpoint over HTTPS (presence only).
/// It never holds the agent bearer token, and a Mac pairing carries no screen, input, shell or
/// terminal authority on the portal side.
public enum WestyContract {
    public static let version = "westy-desktop-v1"
    /// The pairing contract the agent's broker reports to the portal, not the app's build version.
    public static let companionVersion = "0.1.0"
    public static let bundleIdentifier = "com.8westit.westy-companion"
    public static let socketDirectory = "/var/run/com.8westit.agent"
    public static let socketPath = "/var/run/com.8westit.agent/westy.sock"
    public static let maxBrokerReply = 8192
    public static let maxNativeReply = 131_072
    public static let nativePath = "/api/desktop_native.php"
    public static let portalPath = "/portal/desktop.php"
    public static let helpPath = "/portal/new.php"
    public static let pairingMaxLifetime: Int64 = 3600

    /// 32 lowercase hex characters (desktop_id on the portal).
    public static func isPairingID(_ value: String) -> Bool { isLowerHex(value, count: 32) }

    /// 64 lowercase hex characters: the per-pairing native capability.
    public static func isCapability(_ value: String) -> Bool { isLowerHex(value, count: 64) }

    /// The fixed refusal grammar shared with the agent broker: [a-z][a-z0-9_]{0,47}.
    public static func isReason(_ value: String) -> Bool {
        let bytes = Array(value.utf8)
        guard let first = bytes.first, bytes.count <= 48, (97...122).contains(first) else { return false }
        return bytes.allSatisfy { (97...122).contains($0) || (48...57).contains($0) || $0 == 95 }
    }

    static func isLowerHex(_ value: String, count: Int) -> Bool {
        let bytes = Array(value.utf8)
        return bytes.count == count && bytes.allSatisfy { (48...57).contains($0) || (97...102).contains($0) }
    }

    /// A strict absolute HTTPS URL: no credentials, explicit port, fragment, whitespace, backslash or
    /// percent-encoded path. The caller then checks the exact path, query and origin it needs.
    public static func strictHTTPS(_ raw: String) -> URLComponents? {
        guard raw.utf8.count <= 512, !raw.unicodeScalars.contains(where: { $0.value <= 0x20 || $0 == "\\" || $0.value == 0x7f }),
              let components = URLComponents(string: raw), components.scheme == "https",
              let host = components.host, !host.isEmpty, components.user == nil, components.password == nil,
              components.port == nil, components.fragment == nil, components.percentEncodedPath == components.path
        else { return nil }
        return components
    }

    /// "https://host" for an exact-origin comparison (hosts compare case-insensitively).
    public static func origin(of components: URLComponents) -> String? {
        guard components.scheme == "https", let host = components.host, !host.isEmpty, components.port == nil else { return nil }
        return "https://" + host.lowercased()
    }

    public static func origin(of url: URL) -> String? {
        guard let components = URLComponents(url: url, resolvingAgainstBaseURL: false) else { return nil }
        return origin(of: components)
    }
}

/// One JSON object decoded with every key checked against an allowlist.
struct WireKey: CodingKey {
    let stringValue: String
    init(_ value: String) { stringValue = value }
    init?(stringValue: String) { self.stringValue = stringValue }
    var intValue: Int? { nil }
    init?(intValue: Int) { nil }
}

public enum WestyWireError: Error, Equatable {
    case invalid
}

extension KeyedDecodingContainer where Key == WireKey {
    func requireOnly(_ allowed: Set<String>) throws {
        guard allKeys.allSatisfy({ allowed.contains($0.stringValue) }) else { throw WestyWireError.invalid }
    }
    func has(_ key: String) -> Bool { contains(WireKey(key)) }
    func value<T: Decodable>(_ type: T.Type, _ key: String) throws -> T { try decode(type, forKey: WireKey(key)) }
    func optional<T: Decodable>(_ type: T.Type, _ key: String) throws -> T? { try decodeIfPresent(type, forKey: WireKey(key)) }
}

/// Bounded decode of one top-level JSON object.
func decodeWire<T: Decodable>(_ type: T.Type, from data: Data, limit: Int) throws -> T {
    guard !data.isEmpty, data.count <= limit else { throw WestyWireError.invalid }
    do { return try JSONDecoder().decode(type, from: data) } catch { throw WestyWireError.invalid }
}

#if canImport(AppKit)
import Darwin
import Foundation
import WestyCompanionCore

enum BrokerClientError: Error {
    /// No agent socket: the Milepost agent is not installed or not running.
    case unavailable
    /// Something other than root's socket is at the agent path, or a non-root process answered.
    case untrusted
    /// The exchange broke, timed out or returned nothing (the agent refuses other users silently).
    case failed
}

/// One request/reply exchange with the root agent's local broker. Blocking: call off the main thread.
enum BrokerClient {
    static func exchange(_ action: BrokerAction, timeoutSeconds: Int = 15) throws -> Data {
        guard let directory = facts(WestyContract.socketDirectory) else { throw BrokerClientError.unavailable }
        guard BrokerTrust.trustsDirectory(directory) else { throw BrokerClientError.untrusted }
        guard let socketFacts = facts(WestyContract.socketPath) else { throw BrokerClientError.unavailable }
        guard BrokerTrust.trustsSocket(socketFacts) else { throw BrokerClientError.untrusted }

        let fd = socket(AF_UNIX, SOCK_STREAM, 0)
        guard fd >= 0 else { throw BrokerClientError.failed }
        defer { close(fd) }
        var enabled: Int32 = 1
        _ = setsockopt(fd, SOL_SOCKET, SO_NOSIGPIPE, &enabled, socklen_t(MemoryLayout<Int32>.size))
        var limit = timeval(tv_sec: timeoutSeconds, tv_usec: 0)
        _ = setsockopt(fd, SOL_SOCKET, SO_RCVTIMEO, &limit, socklen_t(MemoryLayout<timeval>.size))
        _ = setsockopt(fd, SOL_SOCKET, SO_SNDTIMEO, &limit, socklen_t(MemoryLayout<timeval>.size))

        var address = sockaddr_un()
        let path = Array(WestyContract.socketPath.utf8)
        guard path.count < MemoryLayout.size(ofValue: address.sun_path) else { throw BrokerClientError.failed }
        address.sun_family = sa_family_t(AF_UNIX)
        address.sun_len = UInt8(MemoryLayout<sockaddr_un>.size)
        withUnsafeMutableBytes(of: &address.sun_path) { raw in raw.copyBytes(from: path) }
        let connected = withUnsafePointer(to: &address) { pointer in
            pointer.withMemoryRebound(to: sockaddr.self, capacity: 1) { connect(fd, $0, socklen_t(MemoryLayout<sockaddr_un>.size)) }
        }
        guard connected == 0 else { throw BrokerClientError.unavailable }

        // LOCAL_PEERCRED (SOL_LOCAL 0, option 0x001) names the listener, captured when it called
        // listen(). Read the documented head of struct xucred (cr_version, cr_uid): only root may answer.
        var credential = [UInt32](repeating: 0, count: 19)
        var length = socklen_t(credential.count * MemoryLayout<UInt32>.size)
        let credentialResult = credential.withUnsafeMutableBytes { raw in getsockopt(fd, 0, 0x001, raw.baseAddress, &length) }
        guard credentialResult == 0, length >= 8,
              BrokerTrust.trustsListener(credVersion: credential[0], credUID: credential[1])
        else { throw BrokerClientError.untrusted }

        let request = [UInt8](action.requestLine)
        var sent = 0
        while sent < request.count {
            let written = request.withUnsafeBytes { raw in write(fd, raw.baseAddress! + sent, request.count - sent) }
            guard written > 0 else { throw BrokerClientError.failed }
            sent += written
        }
        var reply = [UInt8]()
        var buffer = [UInt8](repeating: 0, count: 2048)
        while reply.count <= WestyContract.maxBrokerReply {
            let count = buffer.withUnsafeMutableBytes { raw in read(fd, raw.baseAddress, raw.count) }
            guard count > 0 else { break }
            reply.append(contentsOf: buffer[0..<count])
            if let newline = reply.firstIndex(of: 10) { return Data(reply[..<newline]) }
        }
        throw BrokerClientError.failed
    }

    /// lstat facts: never follows a symlink.
    private static func facts(_ path: String) -> FileFacts? {
        var info = stat()
        guard lstat(path, &info) == 0 else { return nil }
        let kind: FileFacts.Kind
        switch info.st_mode & S_IFMT {
        case S_IFDIR: kind = .directory
        case S_IFSOCK: kind = .socket
        case S_IFLNK: kind = .symlink
        default: kind = .other
        }
        return FileFacts(kind: kind, ownerUID: info.st_uid, permissions: UInt16(info.st_mode & 0o7777))
    }
}
#endif

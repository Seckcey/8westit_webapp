import Foundation
#if canImport(CoreGraphics)
import CoreGraphics
#endif
import XCTest
@testable import WestyCompanionCore

final class WestyCompanionCoreTests: XCTestCase {
    let now: Int64 = 1_800_000_000
    let id = String(repeating: "a", count: 32)

    func pairingFields() -> [String: Any] {
        ["ok": true, "contract": "westy-desktop-v1", "pairing_id": id, "native_capability": String(repeating: "b", count: 64),
         "native_url": "https://support.8westit.com/api/desktop_native.php",
         "portal_url": "https://safeharbor.8westit.com/portal/desktop.php?pair=" + id, "expires_at": now + 1800]
    }

    func json(_ object: Any) -> Data { try! JSONSerialization.data(withJSONObject: object) }

    func testChatTargetFollowsTheVisibleFrame() {
        func check(_ width: CGFloat, _ height: CGFloat, _ expectedWidth: CGFloat, _ expectedHeight: CGFloat) {
            let frame = CGRect(x: 0, y: 0, width: width, height: height)
            XCTAssertEqual(ChatWindowSize.target(visibleFrame: frame), CGSize(width: expectedWidth, height: expectedHeight), "\(frame)")
        }
        check(1920, 1040, 576, 884)
        check(1366, 728, 480, 640)
        check(2560, 1400, 640, 900)
        check(800, 600, 480, 568)
        check(400, 300, 368, 268)
        check(24, 16, 1, 1)
    }

    func testChatGrowthKeepsLargerDimensions() {
        let visible = CGRect(x: 0, y: 0, width: 1920, height: 1040)
        let target = CGSize(width: 576, height: 884)
        let large = CGRect(x: 120, y: 40, width: 700, height: 950)
        XCTAssertEqual(ChatWindowSize.grow(window: large, target: target, visibleFrame: visible), large)
        let wide = CGRect(x: 900, y: 350, width: 700, height: 600)
        XCTAssertEqual(ChatWindowSize.grow(window: wide, target: target, visibleFrame: visible),
                       CGRect(x: 900, y: 66, width: 700, height: 884))
    }

    func testChatGrowthKeepsTheTopEdgeAndHorizontalCentre() {
        let visible = CGRect(x: -1920, y: 40, width: 1920, height: 1040)
        let welcome = CGRect(x: -1180, y: 280, width: 440, height: 680)
        let target = CGSize(width: 576, height: 884)
        let chat = ChatWindowSize.grow(window: welcome, target: target, visibleFrame: visible)
        XCTAssertEqual(chat.size, target)
        XCTAssertEqual(chat.maxY, welcome.maxY)
        XCTAssertEqual(chat.midX, welcome.midX)
    }

    func testChatGrowthFitsInsideAnOffsetDisplay() {
        let visible = CGRect(x: -1600, y: 80, width: 800, height: 600)
        let welcome = CGRect(x: -1590, y: 90, width: 400, height: 300)
        let target = CGSize(width: 480, height: 568)
        XCTAssertEqual(ChatWindowSize.grow(window: welcome, target: target, visibleFrame: visible),
                       CGRect(origin: visible.origin, size: target))
        XCTAssertEqual(ChatWindowSize.grow(window: welcome, target: CGSize(width: 1800, height: 1200), visibleFrame: visible), visible)
    }

    func testBrokerRequestsAreExactLines() {
        XCTAssertEqual(String(data: BrokerAction.pair.requestLine, encoding: .utf8),
                       "{\"contract\":\"westy-desktop-v1\",\"action\":\"pair\"}\n")
        XCTAssertEqual(String(data: BrokerAction.remoteStatus.requestLine, encoding: .utf8),
                       "{\"contract\":\"westy-desktop-v1\",\"action\":\"remote_status\"}\n")
    }

    func testValidPairingIsAccepted() throws {
        guard case .paired(let pairing) = try PairingReplyParser.parse(json(pairingFields()), now: now) else {
            return XCTFail("valid pairing refused")
        }
        XCTAssertEqual(pairing.pairingID, id)
        XCTAssertEqual(pairing.portalOrigin, "https://safeharbor.8westit.com")
        XCTAssertEqual(pairing.nativeURL.absoluteString, "https://support.8westit.com/api/desktop_native.php")
        XCTAssertEqual(pairing.expiresAt, now + 1800)
    }

    func testInvalidPairingsAreRejected() {
        let mutations: [String: (inout [String: Any]) -> Void] = [
            "unknown key": { $0["token"] = "agent bearer" },
            "reason beside success": { $0["reason"] = "x" },
            "string ok": { $0["ok"] = "true" },
            "numeric ok": { $0["ok"] = 1 },
            "wrong contract": { $0["contract"] = "westy-desktop-v2" },
            "uppercase id": { $0["pairing_id"] = String(repeating: "A", count: 32) },
            "unicode id": { $0["pairing_id"] = String(repeating: "a", count: 31) + "\u{0301}" },
            "short capability": { $0["native_capability"] = String(repeating: "b", count: 63) },
            "native over http": { $0["native_url"] = "http://support.8westit.com/api/desktop_native.php" },
            "native other path": { $0["native_url"] = "https://support.8westit.com/api/heartbeat.php" },
            "native query": { $0["native_url"] = "https://support.8westit.com/api/desktop_native.php?x=1" },
            "native port": { $0["native_url"] = "https://support.8westit.com:444/api/desktop_native.php" },
            "native userinfo": { $0["native_url"] = "https://u:p@support.8westit.com/api/desktop_native.php" },
            "portal other pair": { $0["portal_url"] = "https://safeharbor.8westit.com/portal/desktop.php?pair=" + String(repeating: "c", count: 32) },
            "portal extra query": { $0["portal_url"] = "https://safeharbor.8westit.com/portal/desktop.php?pair=\(self.id)&next=x" },
            "portal fragment": { $0["portal_url"] = "https://safeharbor.8westit.com/portal/desktop.php?pair=\(self.id)#x" },
            "portal encoded path": { $0["portal_url"] = "https://safeharbor.8westit.com/portal/desktop%2Ephp?pair=\(self.id)" },
            "portal whitespace": { $0["portal_url"] = " https://safeharbor.8westit.com/portal/desktop.php?pair=\(self.id)" },
            "expired": { $0["expires_at"] = self.now },
            "beyond the hour": { $0["expires_at"] = self.now + 3601 },
            "fractional expiry": { $0["expires_at"] = Double(self.now) + 1.5 },
            "missing capability": { $0.removeValue(forKey: "native_capability") },
        ]
        for (name, mutate) in mutations {
            var fields = pairingFields()
            mutate(&fields)
            XCTAssertThrowsError(try PairingReplyParser.parse(json(fields), now: now), name)
        }
        XCTAssertThrowsError(try PairingReplyParser.parse(Data("[]".utf8), now: now))
        XCTAssertThrowsError(try PairingReplyParser.parse(Data(), now: now))
        XCTAssertThrowsError(try PairingReplyParser.parse(Data(repeating: 32, count: WestyContract.maxBrokerReply + 1), now: now))
    }

    func testRefusalsCarryOnlyFixedReasons() throws {
        XCTAssertEqual(try PairingReplyParser.parse(json(["ok": false, "reason": "rate_limit"]), now: now), .refused("rate_limit"))
        XCTAssertEqual(try PairingReplyParser.parse(json(["ok": false, "reason": "<b>raw</b>"]), now: now), .refused("pairing_unavailable"))
        XCTAssertEqual(try PairingReplyParser.parse(json(["ok": false]), now: now), .refused("pairing_unavailable"))
        XCTAssertTrue(WestyContract.isReason("device_unavailable"))
        XCTAssertFalse(WestyContract.isReason("Device"))
        XCTAssertFalse(WestyContract.isReason(String(repeating: "a", count: 49)))
    }

    func testRemoteStatusParsing() throws {
        let body = json(["ok": true, "remote": ["installed": "present", "machine_service": "running", "session_server": "not_running",
                                                "approval": "click_allowed", "device_id": "1234567890"]])
        guard case .status(let status) = try RemoteStatusParser.parse(body) else { return XCTFail("status refused") }
        XCTAssertEqual(status.installed, .present)
        XCTAssertEqual(status.sessionServer, .notRunning)
        XCTAssertEqual(status.approval, .clickAllowed)
        XCTAssertEqual(status.displayID, "1 234 567 890")
        XCTAssertEqual(RemoteStatus(installed: .present, machineService: .running, sessionServer: .running, approval: .unknown,
                                    deviceID: "123456789").displayID, "123 456 789")
        let novel = json(["ok": true, "remote": ["installed": "maybe", "machine_service": "x", "session_server": "y",
                                                 "approval": "z", "device_id": ""]])
        XCTAssertEqual(try RemoteStatusParser.parse(novel), .status(.unknown))
        XCTAssertEqual(try RemoteStatusParser.parse(json(["ok": false, "reason": "rate_limit"])), .refused("rate_limit"))
        for invalid: Any in [
            ["ok": true],
            ["ok": true, "remote": ["installed": "present", "machine_service": "running", "session_server": "running",
                                    "approval": "unknown", "device_id": "12ab"]],
            ["ok": true, "remote": ["installed": "present", "machine_service": "running", "session_server": "running",
                                    "approval": "unknown", "device_id": "", "credential": "x"]],
            ["ok": true, "extra": 1],
        ] {
            XCTAssertThrowsError(try RemoteStatusParser.parse(json(invalid)))
        }
    }

    func testPresenceOutcomes() {
        let lease: [String: Any] = ["version": 1, "pairing_id": id, "expires_at": now + 600, "server_unix_ms": now * 1000]
        XCTAssertEqual(NativePresence.outcome(status: 200, body: json(["ok": true, "state": "paired", "connection": lease]), pairingID: id, now: now),
                       .alive(state: "paired", expiresAt: now + 600))
        XCTAssertEqual(NativePresence.outcome(status: 200, body: json(["ok": true, "state": "pairing", "connection": lease]), pairingID: id, now: now),
                       .alive(state: "pairing", expiresAt: now + 600))
        XCTAssertEqual(NativePresence.outcome(status: 200, body: json(["ok": true, "state": "revoked"]), pairingID: id, now: now), .ended("revoked"))
        XCTAssertEqual(NativePresence.outcome(status: 409, body: json(["ok": false, "reason": "unsupported_platform"]), pairingID: id, now: now),
                       .ended("unsupported_platform"))
        XCTAssertEqual(NativePresence.outcome(status: 401, body: Data("<html>".utf8), pairingID: id, now: now), .ended("connection_invalid"))
        XCTAssertEqual(NativePresence.outcome(status: 503, body: Data(), pairingID: id, now: now), .temporaryFailure)
        XCTAssertEqual(NativePresence.outcome(status: 429, body: Data(), pairingID: id, now: now), .temporaryFailure)
        XCTAssertEqual(NativePresence.outcome(status: 0, body: Data(), pairingID: id, now: now), .temporaryFailure)
        var other = lease
        other["pairing_id"] = String(repeating: "c", count: 32)
        XCTAssertEqual(NativePresence.outcome(status: 200, body: json(["ok": true, "state": "paired", "connection": other]), pairingID: id, now: now),
                       .ended("connection_invalid"))
        XCTAssertEqual(NativePresence.outcome(status: 200, body: json(["ok": true, "state": "active", "connection": lease]), pairingID: id, now: now),
                       .ended("connection_invalid"), "a Mac pairing can never be an active computer-control task")
        XCTAssertEqual(String(data: NativePresence.requestBody(pairingID: id), encoding: .utf8),
                       "{\"contract\":\"westy-desktop-v1\",\"pairing_id\":\"\(id)\",\"operation\":\"connection\",\"data\":{\"version\":1}}")
    }

    func testNavigationStaysOnSafeharbor() {
        let policy = NavigationPolicy(portalURL: URL(string: "https://safeharbor.8westit.com/portal/desktop.php?pair=" + id)!)!
        let same = URL(string: "https://SAFEHARBOR.8westit.com/portal/westy.php")!
        let other = URL(string: "https://identity.8westit.com/login")!
        XCTAssertEqual(policy.decide(same, mainFrame: true, newWindow: false, userClicked: false), .allow)
        XCTAssertEqual(policy.decide(same, mainFrame: false, newWindow: false, userClicked: false), .deny, "subframes are refused")
        XCTAssertEqual(policy.decide(other, mainFrame: true, newWindow: false, userClicked: false), .deny)
        XCTAssertEqual(policy.decide(other, mainFrame: true, newWindow: false, userClicked: true), .openInBrowser(other))
        XCTAssertEqual(policy.decide(same, mainFrame: true, newWindow: true, userClicked: true), .openInBrowser(same))
        XCTAssertEqual(policy.decide(other, mainFrame: true, newWindow: true, userClicked: false), .deny, "scripts cannot open windows")
        XCTAssertEqual(policy.decide(URL(string: "http://safeharbor.8westit.com/portal/")!, mainFrame: true, newWindow: false, userClicked: true), .deny)
        XCTAssertEqual(policy.decide(URL(string: "file:///etc/passwd")!, mainFrame: true, newWindow: false, userClicked: true), .deny)
        XCTAssertEqual(policy.decide(URL(string: "rustdesk://123")!, mainFrame: true, newWindow: true, userClicked: true), .deny)
        XCTAssertNil(NavigationPolicy(portalURL: URL(string: "http://safeharbor.8westit.com/")!))
        XCTAssertEqual(HelpLink.url(origin: "https://safeharbor.8westit.com")?.absoluteString, "https://safeharbor.8westit.com/portal/new.php")
        XCTAssertNil(HelpLink.url(origin: "https://safeharbor.8westit.com/evil?x"))
    }

    func testBrokerTrustRequiresRoot() {
        XCTAssertTrue(BrokerTrust.trustsDirectory(FileFacts(kind: .directory, ownerUID: 0, permissions: 0o755)))
        XCTAssertFalse(BrokerTrust.trustsDirectory(FileFacts(kind: .directory, ownerUID: 0, permissions: 0o775)))
        XCTAssertFalse(BrokerTrust.trustsDirectory(FileFacts(kind: .directory, ownerUID: 501, permissions: 0o755)))
        XCTAssertFalse(BrokerTrust.trustsDirectory(FileFacts(kind: .symlink, ownerUID: 0, permissions: 0o755)))
        XCTAssertTrue(BrokerTrust.trustsSocket(FileFacts(kind: .socket, ownerUID: 0, permissions: 0o666)))
        XCTAssertFalse(BrokerTrust.trustsSocket(FileFacts(kind: .socket, ownerUID: 501, permissions: 0o666)))
        XCTAssertFalse(BrokerTrust.trustsSocket(FileFacts(kind: .other, ownerUID: 0, permissions: 0o666)))
        XCTAssertTrue(BrokerTrust.trustsListener(credVersion: 0, credUID: 0))
        XCTAssertFalse(BrokerTrust.trustsListener(credVersion: 0, credUID: 501))
        XCTAssertFalse(BrokerTrust.trustsListener(credVersion: 1, credUID: 0))
    }

    func testSetupGuideIsPlainAndHonest() {
        let ready = RemoteStatus(installed: .present, machineService: .running, sessionServer: .running, approval: .clickAllowed, deviceID: "123456789")
        let steps = SetupGuide.steps(for: ready)
        XCTAssertEqual(steps.map(\.state), [.done, .done, .check, .check, .done])
        XCTAssertEqual(steps.compactMap(\.action), [.openScreenRecording, .openAccessibility],
                       "Apple's privacy grants are always the person's own check")
        let stopped = RemoteStatus(installed: .present, machineService: .running, sessionServer: .notRunning, approval: .unknown, deviceID: "")
        XCTAssertEqual(SetupGuide.steps(for: stopped)[1].action, .openRustDesk)
        XCTAssertEqual(SetupGuide.steps(for: .unknown).first?.state, .unknown)
        let missing = RemoteStatus(installed: .missing, machineService: .unknown, sessionServer: .unknown, approval: .unknown, deviceID: "")
        XCTAssertEqual(SetupGuide.steps(for: missing).first?.state, .needed)
    }

    func testBackoffAndMessages() {
        XCTAssertEqual(PairingBackoff.delay(afterFailures: 0), 0)
        XCTAssertEqual(PairingBackoff.delay(afterFailures: 1), 5)
        XCTAssertEqual(PairingBackoff.delay(afterFailures: 3), 20)
        XCTAssertEqual(PairingBackoff.delay(afterFailures: 50), 300)
        XCTAssertTrue(CompanionMessage.text(for: "agent_unavailable").contains("Milepost agent"))
        XCTAssertFalse(CompanionMessage.text(for: "anything_else").isEmpty)
        // A refused server-side preparation has its own plain message, not the generic one.
        XCTAssertNotEqual(CompanionMessage.text(for: "cleanup_unavailable"), CompanionMessage.text(for: "anything_else"))
        XCTAssertTrue(CompanionMessage.text(for: "cleanup_unavailable").contains("contact 8 West IT"))
    }

    func testReturningToTheWindowNeverLeavesAnExpiredSignInLink() {
        let paired = Date(timeIntervalSince1970: 1_800_000_000)
        func refresh(_ hasPairing: Bool, _ waiting: Bool, after seconds: TimeInterval) -> Bool {
            PairingRefresh.onReturn(hasPairing: hasPairing, waitingForSignIn: waiting, pairedAt: paired,
                                    now: paired.addingTimeInterval(seconds))
        }
        XCTAssertTrue(refresh(false, false, after: 0), "a lapsed pairing is replaced")
        XCTAssertFalse(refresh(true, true, after: 120), "a live sign-in link is kept for someone part-way through signing in")
        XCTAssertFalse(refresh(true, true, after: 314))
        XCTAssertTrue(refresh(true, true, after: 315), "an expired sign-in link is replaced")
        XCTAssertTrue(refresh(true, true, after: 8 * 3600))
        XCTAssertFalse(refresh(true, false, after: 8 * 3600), "a signed-in chat keeps its pairing")
    }

    func testTheSignedOutPageIsNotReplacedAutomatically() {
        let origin = "https://safeharbor.8westit.com"
        func automatic(_ inFront: Bool, _ page: String?, _ portal: String? = "https://safeharbor.8westit.com") -> Bool {
            PairingRefresh.automatically(windowInFront: inFront, pageURL: page.flatMap { URL(string: $0) }, portalOrigin: portal)
        }
        XCTAssertFalse(automatic(true, origin + "/portal/signed-out.php"), "Sign out's page stays on screen")
        XCTAssertFalse(automatic(true, "https://SafeHarbor.8westit.com/portal/signed-out.php?from=desktop"),
                       "recognised by origin and path, whatever its query")
        XCTAssertTrue(automatic(true, origin + "/portal/desktop.php?pair=" + id), "an ended chat page in front still pairs again")
        XCTAssertTrue(automatic(true, nil), "a window with no page yet still pairs")
        XCTAssertFalse(automatic(false, origin + "/portal/desktop.php"), "a window in the background never pairs on its own")
        for page in ["https://evil.example.com/portal/signed-out.php", "https://safeharbor.8westit.com.evil.example/portal/signed-out.php",
                     "http://safeharbor.8westit.com/portal/signed-out.php", "https://safeharbor.8westit.com:8443/portal/signed-out.php",
                     origin + "/portal/signed-out.php/", origin + "/Portal/Signed-Out.php", origin + "/signed-out.php"] {
            XCTAssertTrue(automatic(true, page), "only the portal's own signed-out page holds the pairing back: " + page)
        }
        XCTAssertTrue(automatic(true, origin + "/portal/signed-out.php", nil), "no portal origin, no signed-out page")
        // Coming back to the window, or choosing Chat with Westy, still pairs after Sign out.
        XCTAssertTrue(PairingRefresh.onReturn(hasPairing: false, waitingForSignIn: false, pairedAt: .distantPast, now: Date()))
    }
}

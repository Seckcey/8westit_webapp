#if canImport(AppKit)
import Foundation
import WestyCompanionCore

/// Presence over HTTPS with no cookies, cache, credential store or redirects.
final class NativePresenceClient: NSObject, URLSessionTaskDelegate {
    private var session: URLSession!

    override init() {
        super.init()
        let configuration = URLSessionConfiguration.ephemeral
        configuration.httpShouldSetCookies = false
        configuration.httpCookieAcceptPolicy = .never
        configuration.httpCookieStorage = nil
        configuration.urlCache = nil
        configuration.urlCredentialStorage = nil
        configuration.timeoutIntervalForRequest = 15
        configuration.timeoutIntervalForResource = 20
        session = URLSession(configuration: configuration, delegate: self, delegateQueue: nil)
    }

    func connection(_ pairing: Pairing, completion: @escaping (NativePresence.Outcome) -> Void) {
        var request = URLRequest(url: pairing.nativeURL)
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.setValue("Bearer " + pairing.capability, forHTTPHeaderField: "Authorization")
        request.httpBody = NativePresence.requestBody(pairingID: pairing.pairingID)
        session.dataTask(with: request) { data, response, error in
            let status = error == nil ? (response as? HTTPURLResponse)?.statusCode ?? 0 : 0
            let outcome = NativePresence.outcome(status: status, body: data ?? Data(), pairingID: pairing.pairingID,
                                                 now: Int64(Date().timeIntervalSince1970))
            DispatchQueue.main.async { completion(outcome) }
        }.resume()
    }

    // The capability is never replayed to a redirect target.
    func urlSession(_ session: URLSession, task: URLSessionTask, willPerformHTTPRedirection response: HTTPURLResponse,
                    newRequest request: URLRequest, completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }
}

/// The pairing lifecycle. Main thread only. A pairing is minted when the person opens Westy, kept
/// alive by presence every five seconds, and replaced after the portal ends it, or when the person
/// comes back to a page whose sign-in link has expired.
final class CompanionSession {
    enum Status: Equatable {
        case idle
        case connecting
        case waitingForSignIn
        case connected
        case unavailable(String)
    }

    private(set) var pairing: Pairing?
    private(set) var status: Status = .idle {
        didSet { if status != oldValue { onChange?() } }
    }
    var onChange: (() -> Void)?
    /// Every new pairing, on the main thread: the chat window loads its Safeharbor page.
    var onPairing: ((Pairing) -> Void)?
    /// Mint a replacement automatically only while the person has the chat window in front, and not
    /// while it shows the signed-out page (`PairingRefresh.automatically`). Otherwise wait until they
    /// come back to it, so no sign-in link is created and left to expire unseen.
    var shouldReconnect: (() -> Bool)?

    private let presence = NativePresenceClient()
    private let brokerQueue = DispatchQueue(label: "com.8westit.westy-companion.broker")
    private var timer: Timer?
    private var leaseExpiresAt: Int64 = 0
    private var pairedAt = Date.distantPast
    private var failures = 0
    private var retryAt = Date.distantPast
    private var pairingInFlight = false
    private var presenceInFlight = false

    /// The person opened or came back to the chat window.
    func start() {
        if PairingRefresh.onReturn(hasPairing: pairing != nil, waitingForSignIn: status == .waitingForSignIn,
                                   pairedAt: pairedAt, now: Date()) {
            pairNow()
        }
        guard timer == nil else { return }
        let ticker = Timer(timeInterval: 5, repeats: true) { [weak self] _ in self?.tick() }
        RunLoop.main.add(ticker, forMode: .common)
        timer = ticker
    }

    /// "Try again" is a deliberate request: it skips the automatic backoff and shows Connecting at
    /// once. A failure still counts, so automatic retries keep backing off afterwards.
    func retryNow() {
        retryAt = .distantPast
        start()
    }

    private func tick() {
        if let current = pairing {
            sendPresence(current)
        } else if shouldReconnect?() == true {
            pairNow()
        }
    }

    private func pairNow() {
        guard !pairingInFlight, Date() >= retryAt else { return }
        pairingInFlight = true
        status = .connecting
        brokerQueue.async { [weak self] in
            let result: Result<PairingReply, Error>
            do {
                let reply = try BrokerClient.exchange(.pair)
                result = .success(try PairingReplyParser.parse(reply, now: Int64(Date().timeIntervalSince1970)))
            } catch {
                result = .failure(error)
            }
            DispatchQueue.main.async { self?.finishPairing(result) }
        }
    }

    private func finishPairing(_ result: Result<PairingReply, Error>) {
        pairingInFlight = false
        switch result {
        case .success(.paired(let fresh)):
            failures = 0
            retryAt = .distantPast
            pairing = fresh
            pairedAt = Date()
            leaseExpiresAt = fresh.expiresAt
            status = .waitingForSignIn
            onPairing?(fresh)
            sendPresence(fresh)
        case .success(.refused(let reason)):
            fail(reason)
        case .failure(BrokerClientError.unavailable):
            fail("agent_unavailable")
        case .failure(BrokerClientError.untrusted):
            fail("agent_untrusted")
        case .failure:
            fail("pairing_invalid")
        }
    }

    private func fail(_ reason: String) {
        failures += 1
        retryAt = Date().addingTimeInterval(PairingBackoff.delay(afterFailures: failures))
        status = .unavailable(reason)
    }

    private func sendPresence(_ current: Pairing) {
        guard !presenceInFlight else { return }
        if Int64(Date().timeIntervalSince1970) >= leaseExpiresAt {
            end(current, "expired")
            return
        }
        presenceInFlight = true
        presence.connection(current) { [weak self] outcome in
            guard let self = self else { return }
            self.presenceInFlight = false
            guard self.pairing == current else { return }
            switch outcome {
            case .alive(let state, let expiresAt):
                self.leaseExpiresAt = expiresAt
                self.status = state == "pairing" ? .waitingForSignIn : .connected
            case .temporaryFailure:
                break
            case .ended(let reason):
                self.end(current, reason)
            }
        }
    }

    private func end(_ current: Pairing, _ reason: String) {
        guard pairing == current else { return }
        pairing = nil
        // A pairing that simply ran out may be replaced at once. Anything else, or a pairing that
        // ended within a minute of being minted, backs off so two endpoints can never ping-pong.
        if (reason == "revoked" || reason == "expired") && Date().timeIntervalSince(pairedAt) >= 60 {
            failures = 0
            retryAt = .distantPast
            status = .unavailable(reason)
        } else {
            fail(reason)
        }
    }
}
#endif

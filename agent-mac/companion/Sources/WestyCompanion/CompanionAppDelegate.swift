#if canImport(AppKit)
import AppKit
import WestyCompanionCore

/// The menu-bar item. Chat, remote support setup and Get help; nothing here controls the computer.
final class CompanionAppDelegate: NSObject, NSApplicationDelegate, NSMenuDelegate {
    private var statusItem: NSStatusItem?
    private let session = CompanionSession()
    private lazy var chat = ChatWindowController()
    private lazy var setup = SetupWindowController()
    private let statusLine = NSMenuItem(title: "", action: nil, keyEquivalent: "")

    func applicationDidFinishLaunching(_ notification: Notification) {
        let item = NSStatusBar.system.statusItem(withLength: NSStatusItem.squareLength)
        if let button = item.button {
            button.image = NSImage(systemSymbolName: "bubble.left.and.bubble.right.fill", accessibilityDescription: "Westy")
            button.image?.isTemplate = true
            button.toolTip = "Westy Companion"
        }
        let menu = NSMenu()
        menu.delegate = self
        menu.addItem(menuItem("Chat with Westy", #selector(openChat)))
        menu.addItem(menuItem("Remote support setup…", #selector(openSetup)))
        menu.addItem(menuItem("Get help from 8 West IT…", #selector(getHelp)))
        menu.addItem(.separator())
        statusLine.isEnabled = false
        menu.addItem(statusLine)
        menu.addItem(.separator())
        menu.addItem(menuItem("Quit Westy Companion", #selector(quit), key: "q"))
        item.menu = menu
        statusItem = item

        session.onChange = { [weak self] in self?.refreshStatus() }
        session.onPairing = { [weak self] pairing in self?.chat.load(pairing) }
        session.shouldReconnect = { [weak self] in
            guard let self = self else { return false }
            return PairingRefresh.automatically(windowInFront: self.chat.isInFront, pageURL: self.chat.pageURL,
                                                portalOrigin: self.chat.portalOrigin)
        }
        chat.onRetry = { [weak self] in self?.session.retryNow() }
        chat.onReturn = { [weak self] in self?.session.start() }
        refreshStatus()
    }

    func menuWillOpen(_ menu: NSMenu) { refreshStatus() }

    @objc private func openChat() {
        chat.present()
        // A deliberate choice, like Try again: it pairs at once even inside the backoff a quick
        // Sign out leaves behind, now that the tick no longer pairs behind the signed-out page.
        session.retryNow()
        refreshStatus()
    }

    @objc private func openSetup() { setup.present() }

    @objc private func getHelp() {
        let configured = Bundle.main.object(forInfoDictionaryKey: "WestyHelpOrigin") as? String
        let origin = session.pairing?.portalOrigin ?? configured ?? "https://safeharbor.8westit.com"
        if let url = HelpLink.url(origin: origin) { NSWorkspace.shared.open(url) }
    }

    @objc private func quit() { NSApp.terminate(nil) }

    private func refreshStatus() {
        switch session.status {
        case .idle: statusLine.title = "Open Westy to connect"
        case .connecting: statusLine.title = "Connecting…"
        case .waitingForSignIn: statusLine.title = "Waiting for you to sign in"
        case .connected: statusLine.title = "Connected"
        case .unavailable(let reason): statusLine.title = CompanionMessage.text(for: reason)
        }
        chat.show(status: session.status)
    }

    private func menuItem(_ title: String, _ action: Selector, key: String = "") -> NSMenuItem {
        let item = NSMenuItem(title: title, action: action, keyEquivalent: key)
        item.target = self
        return item
    }
}
#endif

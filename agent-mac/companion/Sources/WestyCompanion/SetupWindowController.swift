#if canImport(AppKit)
import AppKit
import WestyCompanionCore

/// Remote support setup: the RustDesk ID to read to a technician, and the steps Apple requires the
/// person at the Mac to complete themselves. Westy reads only the agent's enum facts; it cannot see
/// or change Apple's privacy grants.
final class SetupWindowController: NSWindowController {
    private let content = NSStackView()
    private let brokerQueue = DispatchQueue(label: "com.8westit.westy-companion.setup")
    private var status = RemoteStatus.unknown
    private var problem: String?
    private var loading = false

    init() {
        let window = NSWindow(contentRect: NSRect(x: 0, y: 0, width: 520, height: 620),
                              styleMask: [.titled, .closable, .miniaturizable], backing: .buffered, defer: false)
        window.title = "Remote support setup"
        window.isReleasedWhenClosed = false
        window.center()
        super.init(window: window)
        content.orientation = .vertical
        content.alignment = .leading
        content.spacing = 14
        content.edgeInsets = NSEdgeInsets(top: 22, left: 24, bottom: 22, right: 24)
        content.translatesAutoresizingMaskIntoConstraints = false
        let container = NSView()
        container.addSubview(content)
        NSLayoutConstraint.activate([
            content.topAnchor.constraint(equalTo: container.topAnchor),
            content.leadingAnchor.constraint(equalTo: container.leadingAnchor),
            content.trailingAnchor.constraint(equalTo: container.trailingAnchor),
            content.bottomAnchor.constraint(lessThanOrEqualTo: container.bottomAnchor),
            content.widthAnchor.constraint(equalToConstant: 520),
        ])
        window.contentView = container
        render()
    }

    required init?(coder: NSCoder) { return nil }

    func present() {
        if #available(macOS 14.0, *) { NSApp.activate() } else { NSApp.activate(ignoringOtherApps: true) }
        showWindow(nil)
        window?.makeKeyAndOrderFront(nil)
        refresh()
    }

    @objc private func refresh() {
        guard !loading else { return }
        loading = true
        render()
        brokerQueue.async { [weak self] in
            var fresh = RemoteStatus.unknown
            var failure: String?
            do {
                switch try RemoteStatusParser.parse(try BrokerClient.exchange(.remoteStatus)) {
                case .status(let value): fresh = value
                case .refused(let reason): failure = reason
                }
            } catch BrokerClientError.unavailable {
                failure = "agent_unavailable"
            } catch BrokerClientError.untrusted {
                failure = "agent_untrusted"
            } catch {
                failure = "status_unavailable"
            }
            DispatchQueue.main.async {
                guard let self = self else { return }
                self.loading = false
                if failure != "rate_limit" { self.status = fresh }
                self.problem = failure == "rate_limit" ? nil : failure
                self.render()
            }
        }
    }

    private func render() {
        content.arrangedSubviews.forEach { $0.removeFromSuperview() }
        let title = NSTextField(labelWithString: "Remote support setup")
        title.font = .boldSystemFont(ofSize: 18)
        content.addArrangedSubview(title)
        content.addArrangedSubview(wrapping("8 West IT uses RustDesk to help you on this Mac. These steps only need to be done once."))

        let idTitle = NSTextField(labelWithString: "Your remote support ID")
        idTitle.font = .systemFont(ofSize: 12, weight: .semibold)
        content.addArrangedSubview(idTitle)
        let id = NSTextField(labelWithString: status.displayID.isEmpty ? (loading ? "Checking…" : "Not available yet") : status.displayID)
        id.font = .monospacedDigitSystemFont(ofSize: 22, weight: .medium)
        id.isSelectable = true
        let copy = ActionButton(title: "Copy") { [weak self] in
            guard let self = self, !self.status.deviceID.isEmpty else { return }
            NSPasteboard.general.clearContents()
            NSPasteboard.general.setString(self.status.deviceID, forType: .string)
        }
        copy.isEnabled = !status.deviceID.isEmpty
        content.addArrangedSubview(row([id, copy]))

        if let problem = problem {
            let notice = wrapping(CompanionMessage.text(for: problem == "status_unavailable" ? "agent_unavailable" : problem))
            notice.textColor = .systemOrange
            content.addArrangedSubview(notice)
        }

        for step in SetupGuide.steps(for: status) {
            let glyph = NSTextField(labelWithString: symbol(step.state))
            glyph.font = .systemFont(ofSize: 15, weight: .bold)
            glyph.textColor = color(step.state)
            let heading = NSTextField(labelWithString: step.title)
            heading.font = .systemFont(ofSize: 13, weight: .semibold)
            let text = NSStackView(views: [heading, wrapping(step.detail, width: 380)])
            text.orientation = .vertical
            text.alignment = .leading
            text.spacing = 3
            var views: [NSView] = [glyph, text]
            if let action = step.action { views.append(button(for: action)) }
            let line = row(views)
            line.alignment = .top
            content.addArrangedSubview(line)
        }

        let refresh = ActionButton(title: loading ? "Checking…" : "Refresh") { [weak self] in self?.refresh() }
        refresh.isEnabled = !loading
        content.addArrangedSubview(refresh)
        content.addArrangedSubview(wrapping(
            "Westy can't see whether these switches are on. If something is missing, RustDesk asks again when your technician connects.",
            width: 470, small: true))
    }

    private func button(for action: SetupStep.Action) -> NSButton {
        switch action {
        case .openRustDesk:
            return ActionButton(title: "Open RustDesk") {
                guard let app = NSWorkspace.shared.urlForApplication(withBundleIdentifier: SetupGuide.rustDeskBundleIdentifier) else {
                    let alert = NSAlert()
                    alert.messageText = "RustDesk isn't installed"
                    alert.informativeText = "Contact 8 West IT. They install remote support for you."
                    alert.runModal()
                    return
                }
                NSWorkspace.shared.openApplication(at: app, configuration: NSWorkspace.OpenConfiguration(), completionHandler: nil)
            }
        case .openScreenRecording:
            return ActionButton(title: "Open Settings") { SetupWindowController.openSettings(SetupGuide.screenRecordingSettings) }
        case .openAccessibility:
            return ActionButton(title: "Open Settings") { SetupWindowController.openSettings(SetupGuide.accessibilitySettings) }
        }
    }

    private static func openSettings(_ link: String) {
        if let url = URL(string: link) { NSWorkspace.shared.open(url) }
    }

    private func symbol(_ state: SetupStep.State) -> String {
        switch state {
        case .done: return "✓"
        case .needed: return "!"
        case .check: return "○"
        case .unknown: return "…"
        }
    }

    private func color(_ state: SetupStep.State) -> NSColor {
        switch state {
        case .done: return .systemGreen
        case .needed: return .systemOrange
        case .check, .unknown: return .secondaryLabelColor
        }
    }

    private func wrapping(_ text: String, width: CGFloat = 470, small: Bool = false) -> NSTextField {
        let field = NSTextField(wrappingLabelWithString: text)
        field.preferredMaxLayoutWidth = width
        if small {
            field.font = .systemFont(ofSize: 11)
            field.textColor = .secondaryLabelColor
        }
        return field
    }

    private func row(_ views: [NSView]) -> NSStackView {
        let stack = NSStackView(views: views)
        stack.orientation = .horizontal
        stack.alignment = .centerY
        stack.spacing = 10
        return stack
    }
}

/// A push button that runs a closure.
final class ActionButton: NSButton {
    private let handler: () -> Void

    init(title: String, handler: @escaping () -> Void) {
        self.handler = handler
        super.init(frame: .zero)
        self.title = title
        bezelStyle = .rounded
        target = self
        action = #selector(run)
    }

    required init?(coder: NSCoder) { return nil }

    @objc private func run() { handler() }
}
#endif

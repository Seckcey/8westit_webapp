#if canImport(AppKit)
import AppKit
import WebKit
import WestyCompanionCore

/// The Westy chat window: Safeharbor's workspace for this Mac, locked to the Safeharbor origin.
/// Like the Windows companion it exposes no script bridge, refuses downloads, permission prompts
/// and subframe navigation, and sends sign-in and other sites to the person's own browser only
/// from a deliberate click.
final class ChatWindowController: NSWindowController, NSWindowDelegate, WKNavigationDelegate, WKUIDelegate {
    private var webView: WKWebView?
    private var keepWindowSize = false
    private var liveResizeStart: CGSize?
    private var policy: NavigationPolicy?
    private var current: Pairing?
    private let message = NSTextField(wrappingLabelWithString: "")
    private let spinner = NSProgressIndicator()
    private let retry = NSButton(title: "Try again", target: nil, action: nil)
    var onRetry: (() -> Void)?
    /// The person brought the window to the front.
    var onReturn: (() -> Void)?

    init() {
        let window = NSWindow(contentRect: NSRect(x: 0, y: 0, width: 440, height: 680),
                              styleMask: [.titled, .closable, .miniaturizable, .resizable], backing: .buffered, defer: false)
        window.title = "Westy"
        window.minSize = NSSize(width: 360, height: 480)
        window.isReleasedWhenClosed = false
        window.center()
        super.init(window: window)
        window.delegate = self
        window.contentView = placeholderView()
    }

    required init?(coder: NSCoder) { return nil }

    /// On screen with keyboard focus: the person is using the window, so macOS keeps its page running.
    var isInFront: Bool { (window?.isVisible ?? false) && (window?.isKeyWindow ?? false) }

    /// The page on screen and the Safeharbor origin it is locked to, for the automatic-pairing decision.
    var pageURL: URL? { webView?.url }
    var portalOrigin: String? { policy?.origin }

    func windowDidBecomeKey(_ notification: Notification) { onReturn?() }

    func windowWillStartLiveResize(_ notification: Notification) { liveResizeStart = window?.frame.size }

    func windowDidEndLiveResize(_ notification: Notification) {
        if let start = liveResizeStart, let window, window.frame.size != start { keepWindowSize = true }
        liveResizeStart = nil
        applyChatSizeIfNeeded()
    }

    func windowDidResize(_ notification: Notification) {
        guard webView != nil, !keepWindowSize, liveResizeStart == nil else { return }
        // Let AppKit finish restoring the unzoomed frame before growing it.
        DispatchQueue.main.async { [weak self] in self?.applyChatSizeIfNeeded() }
    }

    func windowDidDeminiaturize(_ notification: Notification) { applyChatSizeIfNeeded() }
    func windowDidExitFullScreen(_ notification: Notification) { applyChatSizeIfNeeded() }

    func present() {
        if #available(macOS 14.0, *) { NSApp.activate() } else { NSApp.activate(ignoringOtherApps: true) }
        showWindow(nil)
        window?.makeKeyAndOrderFront(nil)
    }

    /// Shown until the first pairing loads, and whenever no page is available.
    func show(status: CompanionSession.Status) {
        guard webView == nil else { return }
        switch status {
        case .idle, .connecting:
            setMessage("Connecting to Westy…", busy: true, canRetry: false)
        case .waitingForSignIn, .connected:
            setMessage("Opening Westy…", busy: true, canRetry: false)
        case .unavailable(let reason):
            setMessage(CompanionMessage.text(for: reason), busy: false, canRetry: true)
        }
    }

    func load(_ pairing: Pairing) {
        guard let policy = NavigationPolicy(portalURL: pairing.portalURL) else { return }
        self.policy = policy
        current = pairing
        let web = webView ?? makeWebView()
        web.load(URLRequest(url: pairing.portalURL))
    }

    private func makeWebView() -> WKWebView {
        let configuration = WKWebViewConfiguration()
        // The app's own persistent store keeps the Safeharbor sign-in between launches.
        configuration.websiteDataStore = .default()
        configuration.preferences.javaScriptCanOpenWindowsAutomatically = false
        configuration.defaultWebpagePreferences.allowsContentJavaScript = true
        // No script message handlers, user scripts or custom URL schemes: the page gets no native bridge.
        let web = WKWebView(frame: window?.contentView?.bounds ?? .zero, configuration: configuration)
        web.navigationDelegate = self
        web.uiDelegate = self
        web.allowsBackForwardNavigationGestures = false
        web.allowsLinkPreview = false
        web.autoresizingMask = [.width, .height]
        window?.contentView = web
        webView = web
        applyChatSizeIfNeeded()
        return web
    }

    private func applyChatSizeIfNeeded() {
        guard webView != nil, !keepWindowSize, let window, liveResizeStart == nil, !window.inLiveResize,
              !window.isMiniaturized, !window.isZoomed, !window.styleMask.contains(.fullScreen),
              let visibleFrame = (window.screen ?? NSScreen.main)?.visibleFrame else { return }
        keepWindowSize = true
        let target = ChatWindowSize.target(visibleFrame: visibleFrame)
        let frame = ChatWindowSize.grow(window: window.frame, target: target, visibleFrame: visibleFrame)
        if frame != window.frame { window.setFrame(frame, display: window.isVisible, animate: false) }
    }

    // MARK: Navigation

    func webView(_ webView: WKWebView, decidePolicyFor navigationAction: WKNavigationAction,
                 decisionHandler: @escaping (WKNavigationActionPolicy) -> Void) {
        let newWindow = navigationAction.targetFrame == nil
        let decision = policy?.decide(navigationAction.request.url,
                                      mainFrame: navigationAction.targetFrame?.isMainFrame ?? false,
                                      newWindow: newWindow,
                                      userClicked: navigationAction.navigationType == .linkActivated) ?? .deny
        switch decision {
        case .allow:
            decisionHandler(.allow)
        case .openInBrowser(let url):
            decisionHandler(.cancel)
            NSWorkspace.shared.open(url)
        case .deny:
            decisionHandler(.cancel)
        }
    }

    func webView(_ webView: WKWebView, decidePolicyFor navigationResponse: WKNavigationResponse,
                 decisionHandler: @escaping (WKNavigationResponsePolicy) -> Void) {
        // Anything the view cannot display would become a download: refuse it.
        decisionHandler(navigationResponse.canShowMIMEType ? .allow : .cancel)
    }

    func webViewWebContentProcessDidTerminate(_ webView: WKWebView) {
        // Reopen only the fixed workspace for the current pairing.
        if let pairing = current { webView.load(URLRequest(url: pairing.portalURL)) }
    }

    // MARK: Windows, files and permissions

    func webView(_ webView: WKWebView, createWebViewWith configuration: WKWebViewConfiguration,
                 for navigationAction: WKNavigationAction, windowFeatures: WKWindowFeatures) -> WKWebView? {
        // New windows were already decided (and only a click may open the browser) above.
        return nil
    }

    func webView(_ webView: WKWebView, runOpenPanelWith parameters: WKOpenPanelParameters,
                 initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping ([URL]?) -> Void) {
        // A file reaches the page only when the person picks it.
        guard let window = window else { return completionHandler(nil) }
        let panel = NSOpenPanel()
        panel.allowsMultipleSelection = parameters.allowsMultipleSelection
        panel.canChooseDirectories = false
        panel.canChooseFiles = true
        panel.beginSheetModal(for: window) { response in
            completionHandler(response == .OK ? panel.urls : nil)
        }
    }

    @available(macOS 12.0, *)
    func webView(_ webView: WKWebView, requestMediaCapturePermissionFor origin: WKSecurityOrigin,
                 initiatedByFrame frame: WKFrameInfo, type: WKMediaCaptureType,
                 decisionHandler: @escaping (WKPermissionDecision) -> Void) {
        decisionHandler(.deny)
    }

    // MARK: Placeholder

    private func placeholderView() -> NSView {
        let view = NSView()
        spinner.style = .spinning
        spinner.controlSize = .regular
        message.alignment = .center
        message.preferredMaxLayoutWidth = 320
        retry.target = self
        retry.action = #selector(retryPressed)
        retry.isHidden = true
        let stack = NSStackView(views: [spinner, message, retry])
        stack.orientation = .vertical
        stack.alignment = .centerX
        stack.spacing = 14
        stack.translatesAutoresizingMaskIntoConstraints = false
        view.addSubview(stack)
        NSLayoutConstraint.activate([
            stack.centerXAnchor.constraint(equalTo: view.centerXAnchor),
            stack.centerYAnchor.constraint(equalTo: view.centerYAnchor),
            stack.leadingAnchor.constraint(greaterThanOrEqualTo: view.leadingAnchor, constant: 24),
            stack.trailingAnchor.constraint(lessThanOrEqualTo: view.trailingAnchor, constant: -24),
        ])
        setMessage("Connecting to Westy…", busy: true, canRetry: false)
        return view
    }

    private func setMessage(_ text: String, busy: Bool, canRetry: Bool) {
        message.stringValue = text
        retry.isHidden = !canRetry
        if busy { spinner.startAnimation(nil) } else { spinner.stopAnimation(nil) }
        spinner.isHidden = !busy
    }

    @objc private func retryPressed() { onRetry?() }
}
#endif

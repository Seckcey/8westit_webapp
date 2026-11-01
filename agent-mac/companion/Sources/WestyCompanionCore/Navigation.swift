import Foundation

/// What the chat window may do with a navigation. Mirrors the Windows companion: the embedded view
/// stays on the exact Safeharbor origin; sign-in and other sites open in the user's own browser,
/// and only from a deliberate click.
public enum NavigationDecision: Equatable {
    case allow
    case openInBrowser(URL)
    case deny
}

public struct NavigationPolicy: Equatable {
    public let origin: String

    public init?(portalURL: URL) {
        guard let origin = WestyContract.origin(of: portalURL) else { return nil }
        self.origin = origin
    }

    /// - Parameters:
    ///   - mainFrame: false for any subframe navigation (always refused, as on Windows).
    ///   - newWindow: the page asked for a new window (target=_blank or window.open).
    ///   - userClicked: the navigation came from a link the user activated.
    public func decide(_ url: URL?, mainFrame: Bool, newWindow: Bool, userClicked: Bool) -> NavigationDecision {
        guard let url = url, let components = URLComponents(url: url, resolvingAgainstBaseURL: false) else { return .deny }
        let sameOrigin = WestyContract.origin(of: components) == origin
        if newWindow || (mainFrame && !sameOrigin) {
            // Only a user's click may leave the window, and only to an ordinary HTTPS page.
            guard userClicked, WestyContract.strictHTTPS(url.absoluteString) != nil else { return .deny }
            return .openInBrowser(url)
        }
        return mainFrame && sameOrigin ? .allow : .deny
    }
}

/// Safeharbor's page after Sign out in the chat window, on the exact origin of the window's pairing.
public enum SignedOutPage {
    public static let path = "/portal/signed-out.php"

    public static func isShowing(_ url: URL?, portalOrigin: String?) -> Bool {
        guard let url = url, let origin = portalOrigin,
              let components = URLComponents(url: url, resolvingAgainstBaseURL: false),
              WestyContract.origin(of: components) == origin
        else { return false }
        return components.percentEncodedPath == path
    }
}

/// The Safeharbor "contact support" page used by Get help.
public enum HelpLink {
    public static func url(origin: String) -> URL? {
        guard let components = WestyContract.strictHTTPS(origin), components.path.isEmpty || components.path == "/",
              components.percentEncodedQuery == nil, let exact = WestyContract.origin(of: components)
        else { return nil }
        return URL(string: exact + WestyContract.helpPath)
    }
}

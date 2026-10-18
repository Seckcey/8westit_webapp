import Foundation

/// Remote support setup steps, in plain language, from the agent's RustDesk facts.
/// Apple's privacy grants cannot be read by this app, so those steps are always shown as checks
/// the person confirms in System Settings.
public struct SetupStep: Equatable {
    public enum State: Equatable { case done, needed, check, unknown }
    public enum Action: Equatable { case openRustDesk, openScreenRecording, openAccessibility }

    public let title: String
    public let detail: String
    public let state: State
    public let action: Action?
}

public enum SetupGuide {
    public static let screenRecordingSettings = "x-apple.systempreferences:com.apple.preference.security?Privacy_ScreenCapture"
    public static let accessibilitySettings = "x-apple.systempreferences:com.apple.preference.security?Privacy_Accessibility"
    public static let rustDeskBundleIdentifier = "com.carriez.rustdesk"

    public static func steps(for status: RemoteStatus) -> [SetupStep] {
        var steps: [SetupStep] = []
        switch status.installed {
        case .present:
            steps.append(SetupStep(title: "Remote support app is installed", detail: "RustDesk is installed and managed by 8 West IT.",
                                   state: .done, action: nil))
        case .missing:
            steps.append(SetupStep(title: "Remote support app is not installed",
                                   detail: "Contact 8 West IT. They install RustDesk for you; you don't need to download anything.",
                                   state: .needed, action: nil))
        case .unknown:
            steps.append(SetupStep(title: "Checking the remote support app",
                                   detail: "Westy is still checking this Mac. Try Refresh in a minute.", state: .unknown, action: nil))
        }
        switch status.sessionServer {
        case .running:
            steps.append(SetupStep(title: "Remote support is running", detail: "RustDesk is ready in your login session.",
                                   state: .done, action: nil))
        case .notRunning:
            steps.append(SetupStep(title: "Open RustDesk", detail: "Open RustDesk and leave it running so your technician can reach this Mac.",
                                   state: .needed, action: .openRustDesk))
        case .notApplicable, .unknown:
            steps.append(SetupStep(title: "Checking whether RustDesk is running",
                                   detail: "If RustDesk is closed, open it and leave it running.", state: .unknown, action: .openRustDesk))
        }
        steps.append(SetupStep(
            title: "Allow Screen Recording for RustDesk",
            detail: "In System Settings, open Privacy & Security, then Screen Recording (called Screen & System Audio Recording on newer macOS). Turn on RustDesk. This lets your technician see your screen.",
            state: .check, action: .openScreenRecording))
        steps.append(SetupStep(
            title: "Allow Accessibility for RustDesk",
            detail: "In System Settings, open Privacy & Security, then Accessibility. Turn on RustDesk. This lets your technician use the mouse and keyboard.",
            state: .check, action: .openAccessibility))
        switch status.approval {
        case .clickAllowed:
            steps.append(SetupStep(title: "Accept when your technician connects",
                                   detail: "RustDesk shows a window on this Mac. Click Accept to let your technician in. You can end the session at any time.",
                                   state: .done, action: nil))
        case .passwordOnly:
            steps.append(SetupStep(title: "This Mac accepts managed connections only",
                                   detail: "8 West IT set RustDesk to connect with its managed password, so no Accept window appears.",
                                   state: .done, action: nil))
        case .unknown:
            steps.append(SetupStep(title: "Accept when your technician connects",
                                   detail: "When RustDesk shows a connection window, click Accept only if you are expecting 8 West IT.",
                                   state: .unknown, action: nil))
        }
        return steps
    }
}

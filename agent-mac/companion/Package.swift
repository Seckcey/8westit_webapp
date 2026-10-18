// swift-tools-version:5.9
// Westy Companion for Mac 0.1: a chat-only menu-bar companion bundled with the Milepost agent.
// WestyCompanionCore is Foundation-only (tested on Linux and macOS); WestyCompanion is the AppKit app.
import PackageDescription

let package = Package(
    name: "WestyCompanion",
    platforms: [.macOS(.v12)],
    products: [.executable(name: "WestyCompanion", targets: ["WestyCompanion"])],
    targets: [
        .target(name: "WestyCompanionCore"),
        .executableTarget(name: "WestyCompanion", dependencies: ["WestyCompanionCore"]),
        .testTarget(name: "WestyCompanionCoreTests", dependencies: ["WestyCompanionCore"]),
    ],
    swiftLanguageVersions: [.v5]
)

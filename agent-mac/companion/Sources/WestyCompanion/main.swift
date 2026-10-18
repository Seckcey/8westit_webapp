#if canImport(AppKit)
import AppKit

let application = NSApplication.shared
let delegate = CompanionAppDelegate()
application.delegate = delegate
// A menu-bar accessory: no Dock icon, no main window until the person asks for one.
application.setActivationPolicy(.accessory)
application.run()
#else
// The companion is a macOS app. Other platforms build only the tested core.
print("Westy Companion runs on macOS.")
#endif

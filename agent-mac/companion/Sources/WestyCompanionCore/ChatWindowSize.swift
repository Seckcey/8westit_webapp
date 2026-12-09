import Foundation
#if canImport(CoreGraphics)
import CoreGraphics
#endif

public enum ChatWindowSize {
    public static func target(visibleFrame: CGRect) -> CGSize {
        let width = min(640, max(480, (visibleFrame.width * 0.30).rounded()))
        let height = min(900, max(640, (visibleFrame.height * 0.85).rounded()))
        return CGSize(width: max(1, min(width, visibleFrame.width - 32)),
                      height: max(1, min(height, visibleFrame.height - 32)))
    }

    public static func grow(window: CGRect, target: CGSize, visibleFrame: CGRect) -> CGRect {
        let width = min(visibleFrame.width, max(window.width, target.width))
        let height = min(visibleFrame.height, max(window.height, target.height))
        let x = max(visibleFrame.minX, min(window.midX - width / 2, visibleFrame.maxX - width))
        let y = max(visibleFrame.minY, min(window.maxY, visibleFrame.maxY) - height)
        return CGRect(x: x, y: y, width: width, height: height)
    }
}

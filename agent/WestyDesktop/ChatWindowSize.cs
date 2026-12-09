using System;
using System.Drawing;

namespace EightWest.Desktop
{
    internal static class ChatWindowSize
    {
        internal static Size Target(Rectangle workArea, int dpi)
        {
            var scale = Math.Max(96, dpi) / 96.0;
            int Dimension(int pixels, double fraction, int minimum, int maximum)
            {
                var available = pixels / scale;
                var desired = Math.Max(minimum, Math.Min(maximum, available * fraction));
                // Round the margin up so it fits even at a fractional display scale.
                var limit = Math.Max(Math.Ceiling(scale), pixels - Math.Ceiling(32 * scale));
                return (int)Math.Min(limit, Math.Round(desired * scale, MidpointRounding.AwayFromZero));
            }
            return new Size(Dimension(workArea.Width, 0.30, 480, 640), Dimension(workArea.Height, 0.85, 640, 900));
        }

        internal static Rectangle Grow(Rectangle window, Size target, Rectangle workArea)
        {
            var width = Math.Min(workArea.Width, Math.Max(window.Width, target.Width));
            var height = Math.Min(workArea.Height, Math.Max(window.Height, target.Height));
            var left = Math.Max(workArea.Left, Math.Min(window.Right, workArea.Right) - width);
            var top = Math.Max(workArea.Top, Math.Min(window.Bottom, workArea.Bottom) - height);
            return new Rectangle(left, top, width, height);
        }
    }
}

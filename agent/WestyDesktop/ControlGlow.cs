using System;
using System.Collections.Generic;
using System.Drawing;
using System.Linq;
using System.Runtime.InteropServices;
using System.Windows.Forms;
using Microsoft.Win32;

namespace EightWest.Desktop
{
    // A soft blue glow on the edges of every monitor while the control bar is shown,
    // so control is visible on whichever screen the person is looking at. The edges
    // never take input or focus, have no title (the driver does not list untitled
    // windows), and ask to stay out of captures so Westy's screenshots never show them.
    internal sealed class ControlGlow : IDisposable
    {
        internal static readonly Color Tint = Color.FromArgb(56, 140, 255);
        private const int Thickness = 22, Line = 3; // at 96 DPI
        private readonly List<Edge> edges = new List<Edge>();
        private readonly Timer timer = new Timer { Interval = 50 };
        private readonly Action raise;
        private readonly bool animate;
        private volatile bool changed;
        private bool shown;
        private int ticks;

        internal ControlGlow(Action raise)
        {
            this.raise = raise;
            // A slow pulse marks live control; it holds steady when Windows animations are off.
            animate = !SystemParametersInfo(0x1042, 0, out var enabled, 0) || enabled;
            timer.Tick += (s, e) => Tick();
            SystemEvents.DisplaySettingsChanged += DisplayChanged;
        }

        internal IEnumerable<IntPtr> Handles => edges.Select(edge => edge.Handle).ToArray();

        internal void Show()
        {
            if (shown) return;
            shown = true; changed = false; ticks = 0; Build(); timer.Start();
        }
        internal void Hide()
        {
            if (!shown) return;
            shown = false; timer.Stop(); Clear();
        }
        public void Dispose()
        {
            SystemEvents.DisplaySettingsChanged -= DisplayChanged;
            Hide(); timer.Dispose();
        }
        private void DisplayChanged(object sender, EventArgs e) => changed = true;

        private void Build()
        {
            foreach (var screen in Screen.AllScreens)
            {
                var monitor = screen.Bounds; var dpi = Dpi(monitor);
                var thickness = Thickness * dpi / 96; var line = Math.Max(1, Line * dpi / 96);
                var alpha = Enumerable.Range(0, thickness).Select(d => Alpha(d, thickness, line)).ToArray();
                foreach (var strip in Strips(monitor, thickness))
                {
                    if (strip.Width <= 0 || strip.Height <= 0) continue;
                    var edge = new Edge(strip, () => changed = true);
                    edge.Paint(Pixels(strip, monitor, alpha), Level(0));
                    edges.Add(edge);
                }
            }
            raise();
        }
        private void Clear()
        {
            foreach (var edge in edges) edge.DestroyHandle();
            edges.Clear();
        }
        private void Tick()
        {
            if (!shown) return;
            if (changed) { changed = false; Clear(); Build(); return; }
            ticks++;
            if (animate) foreach (var edge in edges) edge.Fade(Level(ticks));
            // The taskbar and other topmost windows rise when clicked; keep the glow
            // over them and the control bar over the glow.
            if (ticks % 40 == 0) { foreach (var edge in edges) edge.Raise(); raise(); }
        }

        // Full strength, easing to 62% and back every 2.4 seconds.
        internal static byte Level(int tick)
            => (byte)Math.Round(255 * (0.81 + 0.19 * Math.Cos(2 * Math.PI * tick * 50 / 2400.0)));

        // Strips along the edges of one monitor. Top and bottom span the full width and
        // carry the corners; left and right fill the height between them.
        internal static Rectangle[] Strips(Rectangle monitor, int thickness)
        {
            var t = Math.Max(1, Math.Min(thickness, Math.Min(monitor.Width, monitor.Height) / 2));
            return new[] {
                new Rectangle(monitor.Left, monitor.Top, monitor.Width, t),
                new Rectangle(monitor.Left, monitor.Bottom - t, monitor.Width, t),
                new Rectangle(monitor.Left, monitor.Top + t, t, monitor.Height - 2 * t),
                new Rectangle(monitor.Right - t, monitor.Top + t, t, monitor.Height - 2 * t) };
        }

        // Opacity at a distance from the screen edge: a crisp line, then a soft fade to nothing.
        internal static int Alpha(int distance, int thickness, int line)
        {
            if (distance < 0 || distance >= thickness) return 0;
            if (distance < line) return 235;
            var fade = 1.0 - (double)(distance - line) / Math.Max(1, thickness - line);
            return (int)Math.Round(170 * fade * fade);
        }

        // Premultiplied BGRA for one strip. Each pixel takes the strongest glow of the
        // monitor edges it is near, so strips meet without seams at the corners.
        internal static int[] Pixels(Rectangle strip, Rectangle monitor, int[] alpha)
        {
            var pixels = new int[strip.Width * strip.Height];
            int At(int distance) => distance >= 0 && distance < alpha.Length ? alpha[distance] : 0;
            for (var y = 0; y < strip.Height; y++)
            {
                var py = strip.Top + y;
                var row = Math.Max(At(py - monitor.Top), At(monitor.Bottom - 1 - py));
                for (var x = 0; x < strip.Width; x++)
                {
                    var px = strip.Left + x;
                    var a = Math.Max(row, Math.Max(At(px - monitor.Left), At(monitor.Right - 1 - px)));
                    pixels[y * strip.Width + x] = a << 24 | Tint.R * a / 255 << 16 | Tint.G * a / 255 << 8 | Tint.B * a / 255;
                }
            }
            return pixels;
        }

        private static int Dpi(Rectangle monitor)
        {
            var rect = new NativeRect { Left = monitor.Left, Top = monitor.Top, Right = monitor.Right, Bottom = monitor.Bottom };
            try {
                var handle = MonitorFromRect(ref rect, 2);
                return handle != IntPtr.Zero && GetDpiForMonitor(handle, 0, out var x, out _) == 0 && x >= 96 ? (int)x : 96;
            } catch (EntryPointNotFoundException) { return 96; } catch (DllNotFoundException) { return 96; }
        }

        private sealed class Edge : NativeWindow
        {
            private readonly Rectangle bounds;
            private readonly Action changed;
            internal Edge(Rectangle bounds, Action changed)
            {
                this.bounds = bounds; this.changed = changed;
                // WS_POPUP; layered, click-through, tool window, no-activate, topmost.
                CreateHandle(new CreateParams { Caption = "", X = bounds.X, Y = bounds.Y, Width = bounds.Width, Height = bounds.Height,
                    Style = unchecked((int)0x80000000), ExStyle = 0x00080000 | 0x20 | 0x80 | 0x08000000 | 0x08 });
                // Failure leaves the glow visible but in captures; it never blocks control.
                SetWindowDisplayAffinity(Handle, 0x11);
            }
            internal void Paint(int[] pixels, byte level)
            {
                var screen = GetDC(IntPtr.Zero); var memory = CreateCompatibleDC(screen);
                var info = new BitmapInfo { Size = 40, Width = bounds.Width, Height = -bounds.Height, Planes = 1, BitCount = 32 };
                var bitmap = CreateDIBSection(screen, ref info, 0, out var bits, IntPtr.Zero, 0);
                try {
                    if (bitmap == IntPtr.Zero || bits == IntPtr.Zero) return;
                    Marshal.Copy(pixels, 0, bits, pixels.Length);
                    var old = SelectObject(memory, bitmap);
                    var position = new NativePoint { X = bounds.X, Y = bounds.Y }; var origin = new NativePoint();
                    var size = new NativeSize { Width = bounds.Width, Height = bounds.Height };
                    var blend = new Blend { Alpha = level, Format = 1 };
                    UpdateLayeredWindow(Handle, screen, ref position, ref size, memory, ref origin, 0, ref blend, 2);
                    SelectObject(memory, old);
                } finally {
                    if (bitmap != IntPtr.Zero) DeleteObject(bitmap);
                    DeleteDC(memory); ReleaseDC(IntPtr.Zero, screen);
                }
                ShowWindow(Handle, 8); // SW_SHOWNA
            }
            // Only the overall strength changes, so the pixels are not sent again.
            internal void Fade(byte level)
            {
                var blend = new Blend { Alpha = level, Format = 1 };
                UpdateLayeredWindow(Handle, IntPtr.Zero, IntPtr.Zero, IntPtr.Zero, IntPtr.Zero, IntPtr.Zero, 0, ref blend, 2);
            }
            internal void Raise() => SetWindowPos(Handle, new IntPtr(-1), 0, 0, 0, 0, 0x0001 | 0x0002 | 0x0010 | 0x0200);
            protected override void WndProc(ref Message message)
            {
                if (message.Msg == 0x0084) { message.Result = new IntPtr(-1); return; } // HTTRANSPARENT
                if (message.Msg == 0x0021) { message.Result = new IntPtr(3); return; }  // MA_NOACTIVATE
                if (message.Msg == 0x02E0 || message.Msg == 0x007E) changed();         // DPI or display change
                base.WndProc(ref message);
            }
        }

        [StructLayout(LayoutKind.Sequential)] private struct NativePoint { public int X, Y; }
        [StructLayout(LayoutKind.Sequential)] private struct NativeSize { public int Width, Height; }
        [StructLayout(LayoutKind.Sequential)] private struct NativeRect { public int Left, Top, Right, Bottom; }
        [StructLayout(LayoutKind.Sequential, Pack = 1)] private struct Blend { public byte Op, Flags, Alpha, Format; }
        [StructLayout(LayoutKind.Sequential)] private struct BitmapInfo
        {
            public uint Size; public int Width, Height; public ushort Planes, BitCount;
            public uint Compression, SizeImage; public int XPelsPerMeter, YPelsPerMeter; public uint ClrUsed, ClrImportant, Colors;
        }
        [DllImport("user32.dll", SetLastError = true)]
        private static extern bool UpdateLayeredWindow(IntPtr window, IntPtr destination, ref NativePoint position, ref NativeSize size,
            IntPtr source, ref NativePoint origin, int key, ref Blend blend, int flags);
        [DllImport("user32.dll", SetLastError = true)]
        private static extern bool UpdateLayeredWindow(IntPtr window, IntPtr destination, IntPtr position, IntPtr size,
            IntPtr source, IntPtr origin, int key, ref Blend blend, int flags);
        [DllImport("user32.dll")] private static extern bool ShowWindow(IntPtr window, int command);
        [DllImport("user32.dll")] private static extern bool SetWindowPos(IntPtr window, IntPtr after, int x, int y, int width, int height, uint flags);
        [DllImport("user32.dll", SetLastError = true)] private static extern bool SetWindowDisplayAffinity(IntPtr window, uint affinity);
        [DllImport("user32.dll")] private static extern bool SystemParametersInfo(uint action, uint parameter, out bool value, uint flags);
        [DllImport("user32.dll")] private static extern IntPtr MonitorFromRect(ref NativeRect rect, uint flags);
        [DllImport("shcore.dll")] private static extern int GetDpiForMonitor(IntPtr monitor, int type, out uint x, out uint y);
        [DllImport("user32.dll")] private static extern IntPtr GetDC(IntPtr window);
        [DllImport("user32.dll")] private static extern int ReleaseDC(IntPtr window, IntPtr dc);
        [DllImport("gdi32.dll")] private static extern IntPtr CreateCompatibleDC(IntPtr dc);
        [DllImport("gdi32.dll")] private static extern bool DeleteDC(IntPtr dc);
        [DllImport("gdi32.dll")] private static extern IntPtr CreateDIBSection(IntPtr dc, ref BitmapInfo info, uint usage, out IntPtr bits, IntPtr section, uint offset);
        [DllImport("gdi32.dll")] private static extern IntPtr SelectObject(IntPtr dc, IntPtr value);
        [DllImport("gdi32.dll")] private static extern bool DeleteObject(IntPtr value);
    }
}

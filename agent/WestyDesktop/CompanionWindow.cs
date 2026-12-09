using System;
using System.Drawing;
using System.Linq;
using System.Runtime.InteropServices;
using System.Windows.Forms;

namespace EightWest.Desktop
{
    // Native chrome remains usable before sign-in, offline, or without WebView2.
    // Chat itself stays in the existing authenticated customer-portal WebView.
    internal sealed class CompanionWindow : Form
    {
        internal readonly Panel Content = new Panel { Dock = DockStyle.Fill };
        internal readonly Label Status = new Label { AutoSize = true, Dock = DockStyle.Fill,
            Text = "Connect to your support account. Computer control is off.", Margin = new Padding(0, 0, 0, 10) };
        internal readonly Button Connect = new Button { Text = "Connect Westy", AutoSize = true,
            Dock = DockStyle.Fill, Padding = new Padding(8), FlatStyle = FlatStyle.Flat };
        internal readonly Button StopControl = new Button { Text = "Stop computer control", AutoSize = true,
            Dock = DockStyle.Fill, Padding = new Padding(8), Visible = false, FlatStyle = FlatStyle.Flat };
        private const int WmDpiChanged = 0x02E0, WmDisplayChange = 0x007E, WmSettingChange = 0x001A, SpiSetWorkArea = 0x002F;
        private const uint MonitorDefaultToNearest = 2;
        private const int MonitorEffectiveDpi = 0;
        [DllImport("user32.dll")] private static extern IntPtr MonitorFromPoint(Point point, uint flags);
        [DllImport("shcore.dll")] private static extern int GetDpiForMonitor(IntPtr monitor, int type, out uint dpiX, out uint dpiY);

        private enum ChatSizeState { NotRequested, Pending, Finished }
        private ChatSizeState chatSize;
        private Size dragStartSize;
        private bool placed, moving, correcting, placementQueued;
        private FormWindowState lastState;

        internal CompanionWindow()
        {
            var runningVersion = typeof(CompanionWindow).Assembly.GetName().Version;
            Text = "Westy Companion " + (runningVersion == null ? "version unavailable" : runningVersion.ToString(3));
            AutoScaleMode = AutoScaleMode.Dpi;
            ClientSize = new Size(420, 640); MinimumSize = new Size(360, 480);
            StartPosition = FormStartPosition.Manual;
            Font = new Font("Segoe UI", 10);
            BackColor = Color.FromArgb(18, 29, 43); ForeColor = Color.FromArgb(235, 240, 245);
            using (var source = typeof(CompanionWindow).Assembly.GetManifestResourceStream("EightWest.Desktop.Westy.ico"))
                if (source != null) { using (var icon = new Icon(source)) Icon = (Icon)icon.Clone(); }
            var layout = new TableLayoutPanel { Dock = DockStyle.Fill, ColumnCount = 1, RowCount = 2 };
            layout.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
            layout.RowStyles.Add(new RowStyle(SizeType.Percent, 100));
            layout.RowStyles.Add(new RowStyle(SizeType.AutoSize));
            var welcome = new TableLayoutPanel { Dock = DockStyle.Fill, Padding = new Padding(26), ColumnCount = 1, RowCount = 4 };
            welcome.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
            welcome.RowStyles.Add(new RowStyle(SizeType.Percent, 40));
            welcome.RowStyles.Add(new RowStyle(SizeType.AutoSize));
            welcome.RowStyles.Add(new RowStyle(SizeType.AutoSize));
            welcome.RowStyles.Add(new RowStyle(SizeType.Percent, 60));
            welcome.Controls.Add(new Label { Text = "How can I help?", AutoSize = true, Dock = DockStyle.Fill,
                Font = new Font("Segoe UI Semibold", 22), Margin = new Padding(0, 0, 0, 14) }, 0, 1);
            welcome.Controls.Add(new Label { Name = "welcome-description", Text = "Ask a question about your computer. Your replies stay in this Westy window.\n\nYou review repairs and choose when Westy can use your screen.",
                AutoSize = true, Dock = DockStyle.Fill, ForeColor = Color.FromArgb(181, 196, 210), Margin = Padding.Empty }, 0, 2);
            Content.Controls.Add(welcome);
            var footer = new TableLayoutPanel { Dock = DockStyle.Fill, AutoSize = true, ColumnCount = 1, Padding = new Padding(16) };
            footer.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
            Connect.BackColor = Color.FromArgb(140, 218, 195); Connect.ForeColor = Color.FromArgb(14, 35, 34);
            Connect.FlatAppearance.BorderSize = 0;
            StopControl.BackColor = Color.FromArgb(75, 38, 40);
            footer.Controls.Add(Status); footer.Controls.Add(Connect); footer.Controls.Add(StopControl);
            layout.Controls.Add(Content, 0, 0); layout.Controls.Add(footer, 0, 1);
            Controls.Add(layout);
        }

        internal void Present()
        {
            if (!placed)
            {
                var area = Screen.FromPoint(Cursor.Position).WorkingArea;
                Size = new Size(Math.Min(Width, area.Width), Math.Min(Height, area.Height));
                Location = new Point(Math.Max(area.Left, area.Right - Width - 16), Math.Max(area.Top, area.Bottom - Height - 16));
                placed = true;
            }
            // A hidden window is corrected before it appears. One hidden while
            // minimized is restored by its real HWND state, then corrected.
            if (!Visible) CorrectPlacement();
            Show();
            if (WindowState == FormWindowState.Minimized || NativeMethods.IsIconic(Handle)) WindowState = FormWindowState.Normal;
            KeepReachable();
            Activate();
        }

        internal void UseChatSize()
        {
            if (chatSize == ChatSizeState.Finished || IsDisposed) return;
            if (moving || WindowState != FormWindowState.Normal || (IsHandleCreated && NativeMethods.IsIconic(Handle)))
            {
                chatSize = ChatSizeState.Pending;
                return;
            }
            chatSize = ChatSizeState.Finished;
            Rectangle area;
            int dpi;
            if (!placed)
            {
                // Present anchors on the cursor's display, even when the form has no handle yet.
                var cursor = Cursor.Position;
                area = Screen.FromPoint(cursor).WorkingArea;
                var monitor = MonitorFromPoint(cursor, MonitorDefaultToNearest);
                dpi = GetDpiForMonitor(monitor, MonitorEffectiveDpi, out var dpiX, out _) == 0 ? (int)dpiX : DeviceDpi;
            }
            else
            {
                area = Screen.FromRectangle(Bounds).WorkingArea;
                dpi = IsHandleCreated ? (int)NativeMethods.GetDpiForWindow(Handle) : DeviceDpi;
            }
            var grown = ChatWindowSize.Grow(Bounds, ChatWindowSize.Target(area, dpi), area);
            MinimumSize = new Size(Math.Min(MinimumSize.Width, area.Width), Math.Min(MinimumSize.Height, area.Height));
            if (!placed) Size = grown.Size;
            else { Bounds = grown; KeepReachable(); }
        }

        // Valid: a caption-height square at each top corner of the caption (inside
        // the side frames, so DWM's invisible resize borders do not count) lies in
        // some work area. That placement, even one spanning monitors, is returned
        // unchanged. Otherwise it is clamped into the nearest work area: only a
        // dimension larger than that area shrinks, then it shifts inside. The
        // work area also caps the minimum: Close must fit on a small screen.
        internal static Rectangle Reachable(Rectangle window, int captionHeight, Size minimum,
            Rectangle[] workAreas, Rectangle nearestWorkArea, int frame = 0)
        {
            var size = Math.Max(1, captionHeight); var inset = Math.Max(0, frame);
            var left = new Rectangle(window.Left + inset, window.Top, size, size);
            var right = new Rectangle(window.Right - inset - size, window.Top, size, size);
            if (workAreas.Any(area => area.Contains(left)) && workAreas.Any(area => area.Contains(right))) return window;
            var width = Math.Min(window.Width, nearestWorkArea.Width);
            var height = Math.Min(window.Height, nearestWorkArea.Height);
            return new Rectangle(Math.Max(nearestWorkArea.Left, Math.Min(window.Left, nearestWorkArea.Right - width)),
                Math.Max(nearestWorkArea.Top, Math.Min(window.Top, nearestWorkArea.Bottom - height)), width, height);
        }

        // Posted and resize-time checks act only on the shown, normal window.
        private void KeepReachable() { if (Visible) CorrectPlacement(); }

        // Moves or shrinks only a placement whose caption ends are unreachable.
        // Setting Bounds neither activates nor recreates the window, so the HWND,
        // WebView, profile and conversation stay. Nothing here takes focus.
        private void CorrectPlacement()
        {
            if (correcting || moving || IsDisposed || !IsHandleCreated || WindowState != FormWindowState.Normal || NativeMethods.IsIconic(Handle)) return;
            correcting = true;
            try {
                var area = Screen.FromRectangle(Bounds).WorkingArea;
                var dpi = Math.Max(96, (int)NativeMethods.GetDpiForWindow(Handle));
                MinimumSize = new Size(Math.Min(360 * dpi / 96, area.Width), Math.Min(480 * dpi / 96, area.Height));
                var bounds = Bounds; var client = RectangleToScreen(ClientRectangle);
                var reachable = Reachable(bounds, client.Top - bounds.Top, MinimumSize,
                    Screen.AllScreens.Select(screen => screen.WorkingArea).ToArray(), area, client.Left - bounds.Left);
                if (reachable != bounds) Bounds = reachable;
            } finally { correcting = false; }
        }

        private void QueuePlacement()
        {
            if (placementQueued || correcting || moving || !Visible || !IsHandleCreated || IsDisposed) return;
            placementQueued = true;
            BeginInvoke(new Action(() => { placementQueued = false; KeepReachable(); }));
        }
        protected override void OnShown(EventArgs e) { base.OnShown(e); QueuePlacement(); }
        protected override void OnLocationChanged(EventArgs e) { base.OnLocationChanged(e); QueuePlacement(); }

        // An OS restore (taskbar, Alt+Tab) never calls Present. Check after the
        // restore's own size and position messages: a posted message, not a delay.
        protected override void OnResize(EventArgs e)
        {
            base.OnResize(e);
            var restored = lastState == FormWindowState.Minimized && WindowState == FormWindowState.Normal;
            lastState = WindowState;
            if (chatSize == ChatSizeState.Pending && lastState == FormWindowState.Normal && !moving && IsHandleCreated && !IsDisposed)
                BeginInvoke(new Action(UseChatSize));
            if (restored) QueuePlacement();
        }

        // A finished user move or resize; never mid-drag.
        protected override void OnResizeBegin(EventArgs e)
        {
            dragStartSize = Size;
            moving = true;
            base.OnResizeBegin(e);
        }
        protected override void OnResizeEnd(EventArgs e)
        {
            if (moving && Size != dragStartSize) chatSize = ChatSizeState.Finished;
            moving = false;
            base.OnResizeEnd(e);
            if (chatSize == ChatSizeState.Pending) UseChatSize();
            KeepReachable();
        }

        // DPI, display and work-area changes can leave the caption outside every
        // work area. Check after Windows has applied its own adjustment.
        protected override void WndProc(ref Message m)
        {
            var dpiChangedDuringDrag = moving && m.Msg == WmDpiChanged;
            var beforeDpiChange = dpiChangedDuringDrag ? Size : Size.Empty;
            base.WndProc(ref m);
            // Moving between displays can resize the window without the person dragging an edge.
            if (dpiChangedDuringDrag) dragStartSize += Size - beforeDpiChange;
            if ((m.Msg == WmDpiChanged || m.Msg == WmDisplayChange || (m.Msg == WmSettingChange && m.WParam == new IntPtr(SpiSetWorkArea)))
                && IsHandleCreated && !IsDisposed) QueuePlacement();
        }

        protected override void Dispose(bool disposing)
        {
            if (disposing) { Icon?.Dispose(); }
            base.Dispose(disposing);
        }
    }
}

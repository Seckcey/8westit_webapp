using System;
using System.Drawing;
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
        private readonly Image avatar;
        private bool placed;
        [DllImport("user32.dll")] private static extern bool DestroyIcon(IntPtr icon);

        internal CompanionWindow()
        {
            Text = "Milepost — Westy";
            AutoScaleMode = AutoScaleMode.Dpi;
            ClientSize = new Size(420, 640); MinimumSize = new Size(360, 480);
            StartPosition = FormStartPosition.Manual;
            Font = new Font("Segoe UI", 10);
            BackColor = Color.FromArgb(18, 29, 43); ForeColor = Color.FromArgb(235, 240, 245);
            using (var source = typeof(CompanionWindow).Assembly.GetManifestResourceStream("EightWest.Desktop.WestyAvatar.png"))
                if (source != null) { using (var image = Image.FromStream(source)) avatar = new Bitmap(image); }
            if (avatar != null)
            {
                using (var bitmap = new Bitmap(avatar, new Size(32, 32)))
                {
                    var handle = bitmap.GetHicon();
                    try { using (var borrowed = System.Drawing.Icon.FromHandle(handle)) Icon = (Icon)borrowed.Clone(); }
                    finally { DestroyIcon(handle); }
                }
            }
            var layout = new TableLayoutPanel { Dock = DockStyle.Fill, ColumnCount = 1, RowCount = 3 };
            layout.ColumnStyles.Add(new ColumnStyle(SizeType.Percent, 100));
            layout.RowStyles.Add(new RowStyle(SizeType.Absolute, 68));
            layout.RowStyles.Add(new RowStyle(SizeType.Percent, 100));
            layout.RowStyles.Add(new RowStyle(SizeType.AutoSize));
            var header = new FlowLayoutPanel { Dock = DockStyle.Fill, Padding = new Padding(14, 10, 8, 8), WrapContents = false };
            header.Controls.Add(new PictureBox { Image = avatar, SizeMode = PictureBoxSizeMode.Zoom, Size = new Size(44, 44), Margin = new Padding(0, 0, 10, 0) });
            header.Controls.Add(new Label { Text = "Westy", AutoSize = true, Font = new Font("Segoe UI Semibold", 17), Margin = new Padding(0, 2, 10, 0) });
            header.Controls.Add(new Label { Text = "Milepost support", AutoSize = true, ForeColor = Color.FromArgb(160, 178, 196), Margin = new Padding(0, 12, 0, 0) });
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
            layout.Controls.Add(header, 0, 0); layout.Controls.Add(Content, 0, 1); layout.Controls.Add(footer, 0, 2);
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
            if (WindowState == FormWindowState.Minimized) WindowState = FormWindowState.Normal;
            Show(); Activate();
        }

        protected override void Dispose(bool disposing)
        {
            if (disposing) { avatar?.Dispose(); Icon?.Dispose(); }
            base.Dispose(disposing);
        }
    }
}

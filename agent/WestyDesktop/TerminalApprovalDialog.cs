using EightWest.Endpoint;
using System.Drawing;
using System.Windows.Forms;

namespace EightWest.Desktop
{
    internal sealed class TerminalApprovalDialog : Form
    {
        private TerminalApprovalDialog(TerminalGrant grant, string effect)
        {
            Text = "Review Westy's command"; Width = 720; Height = 560; MinimumSize = new Size(540, 380);
            StartPosition = FormStartPosition.CenterParent; MinimizeBox = false; MaximizeBox = false;
            var details = new Label { Dock = DockStyle.Top, Height = 108, Padding = new Padding(12), Text = effect
                + "\n\nRuns as your Windows user · " + grant.timeout_seconds + " second limit"
                + "\nWorking folder: " + (grant.working_directory ?? "Your user folder") };
            var command = new TextBox { Dock = DockStyle.Fill, Multiline = true, ReadOnly = true,
                ScrollBars = ScrollBars.Both, WordWrap = false, Text = grant.command, Font = new Font("Consolas", 10) };
            var buttons = new FlowLayoutPanel { Dock = DockStyle.Bottom, Height = 52, Padding = new Padding(8), FlowDirection = FlowDirection.RightToLeft };
            var approve = new Button { Text = "Run this command", Width = 154, DialogResult = DialogResult.Yes };
            var cancel = new Button { Text = "Cancel", Width = 90, DialogResult = DialogResult.Cancel };
            buttons.Controls.Add(cancel); buttons.Controls.Add(approve);
            Controls.Add(command); Controls.Add(details); Controls.Add(buttons); CancelButton = cancel; ActiveControl = cancel;
        }
        internal static bool Review(IWin32Window owner, TerminalGrant grant, string effect)
        { using (var dialog = new TerminalApprovalDialog(grant, effect)) return dialog.ShowDialog(owner) == DialogResult.Yes; }
    }
}

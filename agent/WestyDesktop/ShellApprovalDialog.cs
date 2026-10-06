using System.Drawing;
using System.Windows.Forms;

namespace EightWest.Desktop
{
    internal static class ShellApprovalDialog
    {
        public static bool Review(IWin32Window owner, ShellCommand command)
        {
            using(var dialog=new Form { Text="Review Westy's command",Width=780,Height=570,StartPosition=FormStartPosition.CenterParent,MinimizeBox=false,MaximizeBox=false })
            {
                var description=new Label { Dock=DockStyle.Top,Height=110,Padding=new Padding(12),Text="Westy's intended effect: "+command.effect
                    +"\n\nThis exact PowerShell command runs as your signed-in Windows user. It may change data or interrupt applications. Approve only if you understand its effect. Approval does not grant administrator access." };
                var script=new TextBox { Dock=DockStyle.Fill,Multiline=true,ReadOnly=true,ScrollBars=ScrollBars.Both,WordWrap=false,Font=new Font(FontFamily.GenericMonospace,10),Text=command.script };
                var buttons=new FlowLayoutPanel { Dock=DockStyle.Bottom,Height=48,FlowDirection=FlowDirection.RightToLeft };
                var decline=new Button { Text="Decline",DialogResult=DialogResult.Cancel,AutoSize=true };
                var approve=new Button { Text="Approve this command once",DialogResult=DialogResult.OK,AutoSize=true };
                buttons.Controls.Add(decline);buttons.Controls.Add(approve);
                dialog.Controls.Add(script);dialog.Controls.Add(description);dialog.Controls.Add(buttons);
                dialog.CancelButton=decline;dialog.AcceptButton=decline;
                return dialog.ShowDialog(owner)==DialogResult.OK;
            }
        }
    }
}

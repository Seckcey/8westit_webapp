using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Imaging;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Text;
using System.Windows.Automation;

namespace EightWest.Desktop
{
    public sealed class WindowChoice
    {
        public IntPtr Handle { get; set; }
        public int ProcessId { get; set; }
        public string Application { get; set; }
        public string Title { get; set; }
        public override string ToString() => Application + " — " + Title;
    }

    internal sealed class DesktopObserver
    {
        internal readonly BoundedDesktopReads Reads = new BoundedDesktopReads();
        public System.Threading.Tasks.Task<DesktopObservation> ObserveAsync(WindowChoice target, bool pixels, SessionGate gate)
        {
            var epoch = gate.Grant?.epoch;
            return Reads.Run(allowed => Observe(target, pixels, allowed),
                () => epoch != null && gate.Grant?.epoch == epoch && gate.CanObserve(DesktopContract.Now));
        }
        private static readonly HashSet<string> Forbidden = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
        {
            "WestyDesktop", "EightWestAgent", "consent", "credentialuibroker", "logonui", "winlogon",
            "cmd", "powershell", "pwsh", "WindowsTerminal", "wt", "wscript", "cscript", "mshta",
            "regedit", "mmc", "taskmgr", "msiexec", "rundll32", "control", "SystemSettings", "mstsc"
        };

        public static bool IsDefaultDesktop()
        {
            var desktop = NativeMethods.OpenInputDesktop(0, false, 1);
            if (desktop == IntPtr.Zero) return false;
            try
            {
                var name = new StringBuilder(128);
                return NativeMethods.GetUserObjectInformation(desktop, 2, name, 256, out var _)
                    && name.ToString().Equals("Default", StringComparison.OrdinalIgnoreCase);
            }
            finally { NativeMethods.CloseDesktop(desktop); }
        }

        public static bool IsOrdinaryProcess(int id)
        {
            var handle = NativeMethods.OpenProcess(0x1000, false, (uint)id);
            if (handle == IntPtr.Zero) return false;
            try
            {
                if (!NativeMethods.OpenProcessToken(handle, 8, out var token)) return false;
                try
                {
                    return NativeMethods.GetTokenInformation(token, 20, out var elevation,
                        Marshal.SizeOf(typeof(NativeMethods.TokenElevation)), out var _) && elevation.Elevated == 0;
                }
                finally { NativeMethods.CloseHandle(token); }
            }
            finally { NativeMethods.CloseHandle(handle); }
        }

        public static List<WindowChoice> Windows()
        {
            var choices = new List<WindowChoice>();
            var own = Process.GetCurrentProcess();
            NativeMethods.EnumWindows((window, ignored) =>
            {
                if (!NativeMethods.IsWindowVisible(window) || NativeMethods.IsIconic(window)) return true;
                NativeMethods.GetWindowThreadProcessId(window, out var pid);
                try
                {
                    using (var process = Process.GetProcessById((int)pid))
                    {
                        if (pid == own.Id || process.SessionId != own.SessionId || Forbidden.Contains(process.ProcessName)
                            || !IsOrdinaryProcess((int)pid)) return true;
                        var title = new StringBuilder(256);
                        NativeMethods.GetWindowText(window, title, title.Capacity);
                        if (title.Length == 0) return true;
                        choices.Add(new WindowChoice { Handle = window, ProcessId = (int)pid,
                            Application = process.ProcessName, Title = title.ToString() });
                    }
                }
                catch { /* A disappearing or inaccessible window is not a control target. */ }
                return true;
            }, IntPtr.Zero);
            return choices;
        }

        internal static bool IsBrowser(string app) => app == "msedge" || app == "chrome";

        private static bool IsBrowserChromeAddress(AutomationElement node, AutomationElement root)
        {
            // Web content can imitate an automation ID. A real address control is
            // outside every page Document and belongs to this selected top-level UI.
            for (var depth = 0; node != null && depth < 24; depth++)
            {
                if (node.Current.ControlType == ControlType.Document) return false;
                if (node.Equals(root)) return true;
                node = TreeWalker.ControlViewWalker.GetParent(node);
            }
            return false;
        }

        private DesktopObservation Observe(WindowChoice target, bool pixels, Func<bool> allowed)
        {
            var observation = new DesktopObservation { observation_id = DesktopContract.NewId(),
                observed_at = DesktopContract.Now, window = target.Handle.ToInt64().ToString(),
                process_id = target.ProcessId, application = target.Application, available = false,
                browser_origin = IsBrowser(target.Application) ? "" : null, elements = new DesktopElement[0] };
            if (!allowed()) return Refuse(observation, "inactive");
            if (!IsDefaultDesktop()) return Refuse(observation, "desktop_locked");
            if (Forbidden.Contains(target.Application) || !IsOrdinaryProcess(target.ProcessId))
                return Refuse(observation, "human_handoff");
            NativeMethods.GetWindowThreadProcessId(target.Handle, out var pid);
            if (pid != target.ProcessId || NativeMethods.GetForegroundWindow() != target.Handle
                || !NativeMethods.GetWindowRect(target.Handle, out var rect) || NativeMethods.IsIconic(target.Handle))
                return Refuse(observation, "target_changed");
            try
            {
                using (var process = Process.GetProcessById((int)pid))
                    if (process.SessionId != Process.GetCurrentProcess().SessionId || process.ProcessName != target.Application)
                        return Refuse(observation, "session_changed");
                observation.left = rect.Left; observation.top = rect.Top;
                observation.width = rect.Right - rect.Left; observation.height = rect.Bottom - rect.Top;
                if (observation.width < 32 || observation.height < 32 || observation.width > 7680 || observation.height > 4320)
                    return Refuse(observation, "capture_bounds");
                observation.dpi = (int)NativeMethods.GetDpiForWindow(target.Handle);
                var root = AutomationElement.FromHandle(target.Handle);
                var focused = AutomationElement.FocusedElement;
                if (focused == null || focused.Current.IsPassword) return Refuse(observation, "sensitive_input", true);
                var elements = new List<DesktopElement>();
                var nodes = new Queue<AutomationElement>(); nodes.Enqueue(root);
                var visited = 0;
                var watch = Stopwatch.StartNew();
                while (nodes.Count > 0 && visited++ < 400 && watch.ElapsedMilliseconds < 750 && allowed())
                {
                    var node = nodes.Dequeue();
                    var current = node.Current;
                    if (!current.IsOffscreen)
                    {
                        if (current.IsPassword) return Refuse(observation, "sensitive_input", true);
                        var bounds = current.BoundingRectangle;
                        if (bounds.Width > 0 && bounds.Height > 0)
                        {
                            var name = current.Name ?? "";
                            if (name.Length > 160) name = name.Substring(0, 160);
                            elements.Add(new DesktopElement { reference = visited.ToString(), role = current.ControlType.ProgrammaticName,
                                name = name, left = (int)bounds.Left - rect.Left, top = (int)bounds.Top - rect.Top,
                                width = (int)bounds.Width, height = (int)bounds.Height });
                        }
                        if (IsBrowser(target.Application) && current.ControlType == ControlType.Edit
                            && (current.AutomationId == "addressEditBox" || current.AutomationId == "view_1022")
                            && IsBrowserChromeAddress(node, root)
                            && node.TryGetCurrentPattern(ValuePattern.Pattern, out var pattern))
                        {
                            var address = ((ValuePattern)pattern).Current.Value;
                            if (DesktopContract.IsControllerUrl(address)) return Refuse(observation, "controller_surface");
                            observation.browser_origin = DesktopContract.Origin(address);
                        }
                    }
                    for (var child = TreeWalker.ControlViewWalker.GetFirstChild(node); child != null;
                        child = TreeWalker.ControlViewWalker.GetNextSibling(child))
                    {
                        if (nodes.Count >= 400 || !allowed()) break;
                        nodes.Enqueue(child);
                    }
                }
                // An incomplete accessibility scan cannot assert absence of password controls.
                if (nodes.Count > 0) return Refuse(observation, "observation_incomplete");
                observation.elements = elements.ToArray();
                if (IsBrowser(target.Application) && observation.browser_origin == "")
                    return Refuse(observation, "browser_origin_unavailable");
                if (pixels)
                {
                    if (!allowed()) return Refuse(observation, "inactive");
                    // Only the human-selected visible window bounds are captured. No background
                    // recorder, file write, clipboard access, or screen stream exists.
                    using (var bitmap = new Bitmap(observation.width, observation.height))
                    using (var graphics = Graphics.FromImage(bitmap))
                    using (var stream = new MemoryStream())
                    {
                        graphics.CopyFromScreen(rect.Left, rect.Top, 0, 0, bitmap.Size, CopyPixelOperation.SourceCopy);
                        if (!allowed() || NativeMethods.GetForegroundWindow() != target.Handle || !IsDefaultDesktop())
                            return Refuse(observation, "target_changed");
                        bitmap.Save(stream, ImageFormat.Png);
                        if (stream.Length > DesktopContract.MaxImageBytes) return Refuse(observation, "capture_too_large");
                        observation.image_png = Convert.ToBase64String(stream.ToArray());
                    }
                }
                observation.available = true; observation.reason = null;
                return observation;
            }
            catch { return Refuse(observation, "observation_unavailable"); }
        }

        private static DesktopObservation Refuse(DesktopObservation observation, string reason, bool sensitive = false)
        {
            observation.available = false; observation.sensitive = sensitive; observation.reason = reason;
            observation.image_png = null; observation.elements = new DesktopElement[0]; return observation;
        }
    }
}

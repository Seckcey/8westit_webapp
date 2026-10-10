using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Drawing;
using System.Drawing.Imaging;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Security.Principal;
using System.Text;
using System.Windows.Automation;
using EightWest.DesktopSecurity;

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
        internal readonly BoundedDesktopReads Reads;
        public DesktopObserver(int readBudgetMilliseconds = 2500) { Reads = new BoundedDesktopReads(readBudgetMilliseconds); }
        // text is a typed edit's requested text, or null. Its count in the
        // focused editor is the only readback that leaves this read.
        public async System.Threading.Tasks.Task<DesktopObservation> ObserveAsync(WindowChoice target, bool pixels, SessionGate gate,
            string text = null, Action<int> occurrences = null)
        {
            var grant = gate.Grant;
            var epoch = grant?.epoch;
            var generalControl = grant?.contract == DesktopContract.ControlVersion;
            try
            {
                return await Reads.Run(allowed => Observe(target, pixels, allowed, generalControl, text, occurrences),
                    () => epoch != null && gate.Grant?.epoch == epoch && gate.CanObserve(DesktopContract.Now));
            }
            catch (InvalidOperationException error) when (DesktopActionPreparation.ReadFailure(error) != null)
            {
                // A busy, timed out or cancelled read is an honest unavailable view
                // of this target, so a pending request is answered, never left open.
                return Refuse(Identity(target, generalControl), error.Message);
            }
        }
        private static readonly HashSet<string> Forbidden = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
        {
            "WestyDesktop", "EightWestAgent", "consent", "credentialuibroker", "logonui", "winlogon"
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
            if (id <= 0) return false;
            var handle = NativeMethods.OpenProcess(0x1000, false, (uint)id);
            if (handle == IntPtr.Zero) return false;
            try
            {
                if (!NativeMethods.OpenProcessToken(handle, 8, out var token)) return false;
                try
                {
                    if (!NativeMethods.GetTokenInformation(token, 20, out NativeMethods.TokenElevation elevation,
                        Marshal.SizeOf(typeof(NativeMethods.TokenElevation)), out var size)
                        || size != Marshal.SizeOf(typeof(NativeMethods.TokenElevation)) || elevation.Elevated != 0) return false;
                    using (var target = new WindowsIdentity(token))
                    using (var current = WindowsIdentity.GetCurrent())
                    {
                        if (current.IsSystem || target.IsSystem
                            || !NativeMethods.GetTokenInformation(current.Token, 20, out elevation,
                                Marshal.SizeOf(typeof(NativeMethods.TokenElevation)), out size)
                            || size != Marshal.SizeOf(typeof(NativeMethods.TokenElevation)) || elevation.Elevated != 0
                            || !NativeMethods.GetTokenInformation(current.Token, 12, out int ownSession, sizeof(int), out size) || size != sizeof(int)
                            || !NativeMethods.GetTokenInformation(token, 12, out int targetSession, sizeof(int), out size) || size != sizeof(int)) return false;
                        // WindowsIdentity.Groups excludes SE_GROUP_LOGON_ID. Query
                        // the same validated native record already used for pairing.
                        return SameLogon(current.User, DesktopPairingIdentity.ReadLogonSid(current), ownSession,
                            target.User, DesktopPairingIdentity.ReadLogonSid(target), targetSession);
                    }
                }
                finally { NativeMethods.CloseHandle(token); }
            }
            catch (Exception error) when (error is InvalidOperationException || error is ArgumentException
                || error is UnauthorizedAccessException || error is System.Security.SecurityException) { return false; }
            finally { NativeMethods.CloseHandle(handle); }
        }

        internal static bool SameLogon(SecurityIdentifier ownUser, string ownLogon, int ownSession,
            SecurityIdentifier targetUser, string targetLogon, int targetSession)
            => ownUser != null && targetUser != null && ownUser == targetUser
                && !string.IsNullOrEmpty(ownLogon) && string.Equals(ownLogon, targetLogon, StringComparison.Ordinal)
                && ownSession >= 0 && ownSession == targetSession;

        public static List<WindowChoice> Windows()
        {
            var choices = new List<WindowChoice>();
            var own = Process.GetCurrentProcess();
            NativeMethods.EnumWindows((window, ignored) =>
            {
                if (!NativeMethods.IsWindowVisible(window) || choices.Count >= 100) return true;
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

        public System.Threading.Tasks.Task<DesktopWindowInventory> InventoryAsync(SessionGate gate)
        {
            var epoch = gate.Grant?.epoch;
            return Reads.Run(allowed =>
            {
                if (!allowed() || !IsDefaultDesktop()) throw new InvalidOperationException("desktop_locked");
                var observedAt = DesktopContract.Now;
                var windows = Windows().Select(w => new DesktopWindow { window = w.Handle.ToInt64().ToString(),
                    process_id = w.ProcessId, application = w.Application, title = w.Title }).ToArray();
                if (!allowed()) throw new InvalidOperationException("inactive");
                return new DesktopWindowInventory { inventory_id = DesktopContract.NewId(), observed_at = observedAt, windows = windows };
            }, () => epoch != null && gate.Grant?.epoch == epoch && gate.CanObserve(DesktopContract.Now));
        }

        private sealed class BrowserNode : IBrowserAddressNode
        {
            private readonly AutomationElement node;
            public BrowserNode(AutomationElement value) { node = value; }
            public string Role => node.Current.ControlType.ProgrammaticName;
            public string Id => node.Current.AutomationId;
            public string ClassName => node.Current.ClassName;
            public bool Visible => !node.Current.IsOffscreen;
            public bool HasKeyboardFocus => node.Current.HasKeyboardFocus;
            public string Value => node.TryGetCurrentPattern(ValuePattern.Pattern, out var pattern)
                ? ((ValuePattern)pattern).Current.Value : null;
            public IEnumerable<IBrowserAddressNode> Children
            {
                get
                {
                    for (var child = TreeWalker.ControlViewWalker.GetFirstChild(node); child != null;
                        child = TreeWalker.ControlViewWalker.GetNextSibling(child)) yield return new BrowserNode(child);
                }
            }
        }

        // The target identity every capture and refusal reports.
        private static DesktopObservation Identity(WindowChoice target, bool generalControl)
        {
            DesktopObservation observation = generalControl ? new DesktopObservationV2() : new DesktopObservation();
            observation.observation_id = DesktopContract.NewId(); observation.observed_at = DesktopContract.Now;
            observation.window = target.Handle.ToInt64().ToString(); observation.process_id = target.ProcessId;
            observation.application = target.Application; observation.available = false;
            observation.browser_origin = IsBrowser(target.Application) ? "" : null; observation.elements = new DesktopElement[0];
            return observation;
        }

        // Reads the focused editor once for a typed edit: its value, otherwise its
        // document text up to the cap. Password fields are never read. The
        // content stays inside this read; only the requested text's count leaves.
        private static int EditorOccurrences(AutomationElement focused, string text, Func<bool> allowed)
        {
            try
            {
                if (!allowed() || focused.Current.IsPassword) return -1;
                string content = null;
                if (focused.TryGetCurrentPattern(ValuePattern.Pattern, out var value)) content = ((ValuePattern)value).Current.Value;
                // A document editor can expose an empty value; its text is the document.
                if (string.IsNullOrEmpty(content) && focused.TryGetCurrentPattern(TextPattern.Pattern, out var document))
                    content = ((TextPattern)document).DocumentRange.GetText(DesktopActionPreparation.ReadbackLimit + 1);
                return allowed() ? DesktopActionPreparation.Occurrences(content, text) : -1;
            }
            catch { return -1; }
        }

        private DesktopObservation Observe(WindowChoice target, bool pixels, Func<bool> allowed, bool generalControl,
            string text, Action<int> occurrences)
        {
            var observation = Identity(target, generalControl);
            try
            {
                var json = DesktopReadWorker.Serializer();
                var wire = DesktopReadProcess.Run(json.Serialize(new DesktopReadRequest { operation = "observe",
                    window = target.Handle.ToInt64().ToString(), process = target.ProcessId, application = target.Application,
                    general = generalControl, text = text }), allowed);
                var reply = json.Deserialize<Dictionary<string, object>>(wire);
                var captured = generalControl ? json.ConvertToType<DesktopObservationV2>(reply["observation"])
                    : json.ConvertToType<DesktopObservation>(reply["observation"]);
                if (captured == null) throw new InvalidOperationException("observation_unavailable");
                // The disposable child has no authenticated clock sample. Keep
                // the parent's capture-start time, including time spent reading;
                // completion must neither import wall-clock skew nor renew a view.
                captured.observed_at = observation.observed_at;
                observation = captured;
                if (!allowed()) return Refuse(observation, "inactive");
                if (!observation.available) return observation;
                if (text != null && occurrences != null) occurrences(json.ConvertToType<int>(reply["occurrences"]));
                if (pixels)
                {
                    // Only the authoritative parent captures pixels, after the
                    // read process exited and the original task is still current.
                    if (!CaptureTargetUnchanged(target, observation) || !allowed()) return Refuse(observation, "target_changed");
                    using (var bitmap = new Bitmap(observation.width, observation.height))
                    using (var graphics = Graphics.FromImage(bitmap))
                    using (var stream = new MemoryStream())
                    {
                        graphics.CopyFromScreen(observation.left, observation.top, 0, 0, bitmap.Size, CopyPixelOperation.SourceCopy);
                        if (!allowed() || !CaptureTargetUnchanged(target, observation)) return Refuse(observation, "target_changed");
                        bitmap.Save(stream, ImageFormat.Png);
                        if (stream.Length > DesktopContract.MaxImageBytes) return Refuse(observation, "capture_too_large");
                        observation.image_png = Convert.ToBase64String(stream.ToArray());
                    }
                }
                return observation;
            }
            catch (Exception error) when (DesktopActionPreparation.ReadFailure(error) != null) { throw; }
            catch { return Refuse(observation, "observation_unavailable"); }
        }

        private static bool CaptureTargetUnchanged(WindowChoice target, DesktopObservation observation)
        {
            NativeMethods.GetWindowThreadProcessId(target.Handle, out var process);
            return process == target.ProcessId && IsDefaultDesktop() && IsOrdinaryProcess(target.ProcessId)
                && NativeMethods.GetForegroundWindow() == target.Handle && !NativeMethods.IsIconic(target.Handle)
                && NativeMethods.GetWindowRect(target.Handle, out var rect) && rect.Left == observation.left && rect.Top == observation.top
                && rect.Right - rect.Left == observation.width && rect.Bottom - rect.Top == observation.height
                && NativeMethods.GetDpiForWindow(target.Handle) == observation.dpi;
        }

        internal static DesktopObservation ReadAccessibility(WindowChoice target, Func<bool> allowed, bool generalControl,
            string text, Action<int> occurrences)
        {
            var observation = Identity(target, generalControl);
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
                // Each single UIA call below can be slow; an abandoned or stopped
                // read ends here rather than holding the slot for it.
                if (!allowed()) return Refuse(observation, "inactive");
                var root = AutomationElement.FromHandle(target.Handle);
                var focused = AutomationElement.FocusedElement;
                if (focused == null || focused.Current.IsPassword) return Refuse(observation, "sensitive_input", true);
                if (IsBrowser(target.Application))
                {
                    // Acquire browser metadata separately so a large page cannot
                    // consume the chrome traversal budget before the address bar.
                    var address = BrowserAddress.Read(new BrowserNode(root), generalControl, allowed);
                    CompanionDiagnostics.RecordBrowserAddress(address, observation.observation_id, target.Handle.ToInt64(),
                        target.ProcessId, target.Application, NativeMethods.GetForegroundWindow() == target.Handle);
                    if (address.Reason != null) return Refuse(observation, address.Reason);
                    observation.browser_origin = address.Origin;
                    if (observation is DesktopObservationV2 browserView) browserView.browser_url = address.Url;
                }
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
                            var runtimeId = node.GetRuntimeId();
                            // UIA runtime identity survives unrelated tree insertions;
                            // a breadth-first ordinal does not identify an editor.
                            string reference;
                            if (runtimeId == null || runtimeId.Length == 0) reference = "p" + visited;
                            else using (var hash = System.Security.Cryptography.SHA256.Create())
                                    reference = BitConverter.ToString(hash.ComputeHash(System.Text.Encoding.UTF8.GetBytes(
                                        string.Join(":", runtimeId)))).Replace("-", "").Substring(0, 16).ToLowerInvariant();
                            elements.Add(new DesktopElement { reference = reference, role = current.ControlType.ProgrammaticName,
                                name = name, left = (int)bounds.Left - rect.Left, top = (int)bounds.Top - rect.Top,
                                width = (int)bounds.Width, height = (int)bounds.Height });
                            if (observation is DesktopObservationV2 v2 && node.Equals(focused)) v2.focused_reference = reference;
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
                if (observation is DesktopObservationV2 detailed) detailed.complete = nodes.Count == 0;
                else if (nodes.Count > 0) return Refuse(observation, "observation_incomplete");
                observation.elements = elements.ToArray();
                // The focused editor is a fact from this capture, not an earlier
                // instant while an accessibility provider was still responding.
                if (!focused.Equals(AutomationElement.FocusedElement)) return Refuse(observation, "target_changed");
                // The readback uses the same focused editor this capture just confirmed.
                if (text != null && occurrences != null) occurrences(EditorOccurrences(focused, text, allowed));
                if (IsBrowser(target.Application) && observation.browser_origin == "")
                    return Refuse(observation, "browser_origin_unavailable");
                observation.available = true; observation.reason = null;
                return observation;
            }
            catch { return Refuse(observation, "observation_unavailable"); }
        }

        private static DesktopObservation Refuse(DesktopObservation observation, string reason, bool sensitive = false)
        {
            observation.available = false; observation.sensitive = sensitive; observation.reason = reason;
            if (observation is DesktopObservationV2 v2) { v2.focused_reference = null; v2.complete = false; }
            observation.image_png = null; observation.elements = new DesktopElement[0]; return observation;
        }
    }
}

using System;
using System.Collections.Generic;
using System.Linq;
using System.Threading;
using System.Threading.Tasks;
using EightWest.Desktop;

internal static class Program
{
    private static int assertions;
    private const long Now = 1800000000;
    private static string Id(char c) => new string(c, 32);
    private static void Check(bool value, string name)
    { assertions++; if (!value) throw new Exception(name); }
    private static DesktopGrant Grant() => new DesktopGrant { contract = DesktopContract.Version,
        session_id = Id('a'), task_id = Id('b'), conversation_id = Id('c'), epoch = Id('d'),
        origin_channel = "portal", subject = "t2u3", display_name = "Test user", device_name = "Synthetic PC",
        intent = "Find the help page", expires_at = Now + 300, allowed_origins = new[] { "https://example.com" } };
    private static DesktopObservation Observation() => new DesktopObservation { observation_id = Id('e'),
        observed_at = Now, window = "123", process_id = 45, width = 100, height = 100, dpi = 96,
        available = true, browser_origin = "https://example.com" };
    private static DesktopAction Action() => new DesktopAction { contract = DesktopContract.Version,
        action_id = Id('f'), session_id = Id('a'), task_id = Id('b'), epoch = Id('d'), observation_id = Id('e'),
        expires_at = Now + 20, kind = "click", window = "123", process_id = 45, x = 20, y = 30,
        effect = "Open the help navigation" };
    private static SessionGate Started()
    { var gate = new SessionGate(); gate.StartFromHumanConsent(Grant(), "123", 45, Now); return gate; }
    private static void Refuses(Action<DesktopAction, DesktopObservation> change, string reason)
    { var gate = Started(); var action = Action(); var observed = Observation(); change(action, observed);
      Check(gate.Validate(action, observed, Now, false) == reason, reason); }

    private sealed class BrowserNode : IBrowserAddressNode
    {
        public string Role { get; set; } = "ControlType.Pane";
        public string Id { get; set; } = "";
        public string ClassName { get; set; } = "";
        public bool Visible { get; set; } = true;
        public bool HasKeyboardFocus { get; set; }
        public string Value { get; set; }
        public IEnumerable<IBrowserAddressNode> Children { get; set; } = Array.Empty<IBrowserAddressNode>();
    }
    private static void BrowserAddressCases()
    {
        BrowserAddressRegressionCases.Run(Check);
        var address = new BrowserNode { Role = "ControlType.Edit", Id = "view_1022", Value = "example.com/help" };
        var document = new BrowserNode { Role = "ControlType.Document", Id = "RootWebArea", Value = "https://example.com/help" };
        var root = new BrowserNode { Children = new[] { address, document } };
        var read = BrowserAddress.Read(root, true, () => true);
        Check(read.Origin == "https://example.com" && read.Url == document.Value, "actual document URL recovers scheme-elided omnibox without inventing HTTPS");
        document.Value = "http://localhost:8080/help";
        Check(BrowserAddress.Read(root, true, () => true).Origin == "http://localhost:8080", "actual HTTP and port survive address acquisition");
        Check(BrowserAddress.Read(root, false, () => true).Reason == "browser_origin_unavailable", "legacy HTTPS origin scope is not widened");
        address.Value = "https://typed-but-not-visited.example";
        Check(BrowserAddress.Read(root, true, () => true).Url == document.Value, "editable address is not proof that navigation happened");
        address.Value = ""; address.Id = "updated-address-id";
        foreach (var newTab in new[] { "chrome://new-tab-page/", "chrome://new-tab-page-third-party/" })
        {
            document.Value = newTab;
            var blank = BrowserAddress.Read(root, true, () => true);
            Check(blank.Origin == "browser:blank" && blank.Url == newTab, "Chromium's actual new-tab document is usable before a destination exists: " + newTab);
        }
        document.Value = "http://localhost:8080/help";
        var spoof = new BrowserNode { Role = "ControlType.Edit", Id = "view_1022", Value = "https://evil.example" };
        document.Children = Enumerable.Repeat<IBrowserAddressNode>(spoof, 500);
        Check(BrowserAddress.Read(root, true, () => true).Url == document.Value, "large page and spoofed address IDs cannot starve or replace browser metadata");
        root.Children = new[] { new BrowserNode { Role = "ControlType.Document", Children = new[] { spoof } } };
        Check(BrowserAddress.Read(root, true, () => true).Reason == "browser_origin_unavailable", "page-created address control is never trusted");
        address.Id = "changed-by-browser"; address.Role = "ControlType.ComboBox"; address.Value = "https://example.com/current";
        root.Children = new[] { new BrowserNode { Role = "ControlType.ToolBar", Children = new[] { address } } };
        Check(BrowserAddress.Read(root, true, () => true).Url == address.Value, "browser toolbar address supports changed ID and combobox role");
        address.Value = "example.com/current";
        Check(BrowserAddress.Read(root, true, () => true).Reason == "browser_origin_unavailable", "scheme-less display alone never fabricates an origin");
        address.Id = "addressEditBox"; address.Value = "";
        Check(BrowserAddress.Read(root, true, () => true).Origin == "browser:blank", "verified empty address bar permits existing new-tab navigation");
        address.Id = "search";
        Check(BrowserAddress.Read(root, true, () => true).Reason == "browser_origin_unavailable", "empty unrelated toolbar field is not a blank browser tab");
        document.Value = "https://safeharbor.8westit.com/portal/westy.php"; root.Children = new[] { document };
        Check(BrowserAddress.Read(root, true, () => true).Reason == "controller_surface", "controller document stays excluded even when its address bar is elided");
        document.Value = "https://example.com"; document.Visible = false;
        Check(BrowserAddress.Read(root, true, () => true).Reason == "browser_origin_unavailable", "hidden document is not the current browser surface");
        document.Visible = true;
        Check(BrowserAddress.Read(root, true, () => false).Reason == "inactive", "explicit Stop during acquisition cannot produce usable browser facts");
        root.Children = Enumerable.Repeat<IBrowserAddressNode>(document, 500);
        Check(BrowserAddress.Read(root, true, () => true).Reason == "browser_origin_unavailable", "truncated browser-chrome discovery never asserts unique URL authority");
    }

    private static void LaunchResolutionCases()
    {
        var inventory = new DesktopWindowInventory { windows = new[] {
            new DesktopWindow { window = "101", process_id = 10, application = "chrome" },
            new DesktopWindow { window = "102", process_id = 11, application = "Notepad" } } };
        var reads = 0;
        string Read(DesktopWindow window) { reads++; return @"C:\Actual Browser\chrome.exe"; }
        Check(DesktopLaunch.ResolveApplication("chrome.exe", inventory, Read) == @"C:\Actual Browser\chrome.exe" && reads == 1,
            "bare browser launch resolves only its matching inventory process image");
        Check(DesktopLaunch.ResolveApplication("CHROME.EXE", inventory, Read) == @"C:\Actual Browser\chrome.exe",
            "Windows executable name matching is case insensitive");
        reads = 0;
        Check(DesktopLaunch.ResolveApplication(@"D:\Chosen\chrome.exe", inventory, Read) == @"D:\Chosen\chrome.exe" && reads == 0,
            "explicit requested executable path is never substituted");
        Check(DesktopLaunch.ResolveApplication("other.exe", inventory, Read) == "other.exe" && reads == 0,
            "unmatched application retains ordinary process lookup without probing unrelated windows");
        foreach (var missing in new[] { null, "", "chrome.exe", @"relative\chrome.exe", @"C:\Other\different.exe" })
            Check(DesktopLaunch.ResolveApplication("chrome.exe", inventory, _ => missing) == "chrome.exe",
                "unavailable or mismatched process image does not invent a launch path");
        inventory.windows = new[] { inventory.windows[0], new DesktopWindow { window = "103", process_id = 12, application = "chrome" } };
        Check(DesktopLaunch.ResolveApplication("chrome.exe", inventory, Read) == @"C:\Actual Browser\chrome.exe",
            "multiple windows from the same executable resolve consistently");
        Check(DesktopLaunch.ResolveApplication("chrome.exe", inventory, window => window.process_id == 10
            ? @"C:\First\chrome.exe" : @"D:\Second\chrome.exe") == "chrome.exe",
            "ambiguous live images keep ordinary process lookup rather than selecting an invented target");
    }

    private static async Task<string> Fails(Task task)
    {
        try { await task; return null; } catch (InvalidOperationException error) { return error.Message; }
    }

    // The production read slot with small synthetic budgets. Reads are plain
    // delegates, so no window or accessibility provider is involved.
    private static async Task ReadSlotCases()
    {
        var sync = new object(); var running = 0; var peak = 0;
        Func<ManualResetEventSlim, int, Func<Func<bool>, int>> read = (hold, value) => allowed =>
        {
            lock (sync) { running++; peak = Math.Max(peak, running); }
            try { hold?.Wait(10000); return value; }
            finally { lock (sync) running--; }
        };
        var reads = new BoundedDesktopReads(1000);
        var slow = new ManualResetEventSlim();
        Check(await Fails(reads.Run(read(slow, 1), () => true)) == "observation_timeout",
            "a read that outlives its budget still reports observation_timeout");
        var next = reads.Run(read(null, 2), () => true);
        Check(!next.IsCompleted, "the next read waits for the in-flight read instead of overlapping or stealing it");
        slow.Set();
        Check(await next == 2 && peak == 1, "the next read recovers once the abandoned read completes, never concurrently");
        reads = new BoundedDesktopReads(400);
        var stuck = new ManualResetEventSlim(); var stole = false;
        Check(await Fails(reads.Run(read(stuck, 3), () => true)) == "observation_timeout", "a hung read times out within its budget");
        Check(await Fails(reads.Run(allowed => stole = true, () => true)) == "observation_busy" && !stole,
            "a read still in flight when the shared budget ends is observation_busy; its slot is never stolen or overlapped");
        stuck.Set();
        Check(await reads.Run(read(null, 4), () => true) == 4 && peak == 1,
            "only the abandoned read's own completion releases the slot for a later read");
        reads = new BoundedDesktopReads(1000);
        var stopGate = Started(); var stopGrant = stopGate.Grant; var held = new ManualResetEventSlim(); var ranAfterStop = false;
        Func<bool> authority = () => stopGate.Matches(stopGrant) && stopGate.CanObserve(Now);
        var inflight = reads.Run(read(held, 5), authority);
        var waiting = reads.Run(allowed => ranAfterStop = true, authority);
        stopGate.Stop("native_stop"); held.Set();
        Check(await Fails(waiting) == "observation_cancelled" && !ranAfterStop,
            "Stop during the wait cancels the next read before its delegate runs");
        Check(await Fails(inflight) == "observation_cancelled", "an in-flight read's late result is refused after Stop");
    }

    // A5.3 delivered-versus-verified outcomes are pure decisions over facts.
    private static void InputOutcomeCases()
    {
        string reason;
        Check(DesktopActionPreparation.InputOutcome("confirmed", "confirmed", out reason) == "executed" && reason == null,
            "all events delivered and the text read back is executed with no reason");
        Check(DesktopActionPreparation.InputOutcome("confirmed", "unavailable", out reason) == "executed" && reason == "text_not_confirmed",
            "delivered input without a readback is executed but text_not_confirmed");
        Check(DesktopActionPreparation.InputOutcome("confirmed", "mismatch", out reason) == "executed" && reason == "text_mismatch",
            "a known readback mismatch reports a failed or unverified edit, never success");
        foreach (var readback in new[] { "confirmed", "unavailable", "mismatch", null })
        {
            Check(DesktopActionPreparation.InputOutcome("uncertain", readback, out reason) == "unknown" && reason == "input_not_confirmed",
                "partial or uncertain delivery stays unknown whatever the readback: " + (readback ?? "none"));
            Check(DesktopActionPreparation.InputOutcome("stopped", readback, out reason) == "unknown" && reason == "stopped_during_input",
                "Stop during input stays unknown whatever the readback: " + (readback ?? "none"));
        }
        Check(DesktopActionPreparation.InputOutcome("confirmed", null, out reason) == "executed" && reason == null,
            "an action without typed text keeps its executed receipt");
        Check(DesktopActionPreparation.Readback(0, 1) == "confirmed" && DesktopActionPreparation.Readback(1, 2) == "confirmed",
            "a new occurrence of the requested text confirms the edit");
        Check(DesktopActionPreparation.Readback(0, 0) == "mismatch" && DesktopActionPreparation.Readback(1, 0) == "mismatch"
            && DesktopActionPreparation.Readback(-1, 0) == "mismatch", "a fully read editor without the requested text is a known mismatch");
        Check(DesktopActionPreparation.Readback(1, 1) == "unavailable", "text that was already present cannot confirm a new edit");
        Check(DesktopActionPreparation.Readback(-1, 1) == "unavailable" && DesktopActionPreparation.Readback(0, -1) == "unavailable",
            "an unread editor never confirms the edit");
        var requested = "Westy desktop interaction test";
        Check(DesktopActionPreparation.Occurrences("Westy tttttttttt", requested) == 0
            && DesktopActionPreparation.Readback(0, DesktopActionPreparation.Occurrences("Westy tttttttttt", requested)) == "mismatch",
            "the reported repeated-character result is detected as a known mismatch of the requested edit");
        Check(DesktopActionPreparation.Occurrences(requested, requested) == 1
            && DesktopActionPreparation.Occurrences("x " + requested + " " + requested, requested) == 2, "occurrences are counted exactly");
        Check(DesktopActionPreparation.Occurrences("one\r\ntwo\rthree", "one\ntwo\nthree") == 1, "editor line endings compare as typed");
        Check(DesktopActionPreparation.Occurrences(null, requested) == -1
            && DesktopActionPreparation.Occurrences(new string('a', DesktopActionPreparation.ReadbackLimit + 1), "a") == -1,
            "unread or over-limit editor content is never evidence");
    }

    private static async Task ControlRepairCases()
    {
        long clock = 0;
        var input = new PhysicalInputControl(() => clock);
        var cancelled = new List<string>();
        input.Cancelled += (epoch, reason) => cancelled.Add(epoch + ":" + reason);
        Check(!input.SuppressKeyboard(65, false, false, false) && !input.SuppressMouse(false, false, false),
            "idle Companion leaves ordinary physical input alone");
        input.Start("task-one");
        Check(input.SuppressKeyboard(65, false, false, false) && input.SuppressMouse(false, false, false),
            "active control blocks physical typing and pointer input");
        Check(!input.SuppressKeyboard(65, false, true, true) && !input.SuppressMouse(true, true, false),
            "tagged synthetic input reaches its target while control is active");
        Check(!input.SuppressKeyboard(27, false, true, true) && input.Active && cancelled.Count == 0,
            "Westy's synthetic Escape does not cancel the task");
        Check(!input.SuppressKeyboard(65, false, true, false), "other injected accessibility input is not mistaken for physical input");
        Check(input.SuppressKeyboard(27, false, false, false) && cancelled.SequenceEqual(new[] { "task-one:user_took_over" }),
            "physical Escape cancels once at the hook boundary");
        Check(!input.Active && !input.CanInject("task-one") && !input.SuppressMouse(false, false, false)
            && !input.SuppressKeyboard(65, false, false, false), "Escape restores physical input before the UI handles cancellation");
        Check(input.SuppressKeyboard(65, false, true, true) && input.SuppressMouse(true, true, false)
            && !input.SuppressKeyboard(65, true, true, true) && !input.SuppressMouse(true, true, true),
            "queued synthetic presses stop after Escape but key and button releases still clean up");
        input.Pulse("task-one"); input.Resume("task-one");
        Check(!input.Active, "late UI pulse and approval cannot resurrect escaped control");
        input.Start("task-two"); input.Pause("task-two");
        Check(!input.SuppressKeyboard(65, false, false, false) && !input.CanInject("task-two"),
            "a real human approval dialog receives physical input without synthetic typing");
        input.Resume("task-two"); clock = PhysicalInputControl.HeartbeatMilliseconds;
        input.CheckHeartbeat();
        Check(!input.Active && cancelled.Last() == "task-two:connection_lost", "stalled UI releases input without another key or mouse event");
        input.Pulse("task-two"); Check(!input.Active, "a delayed heartbeat cannot revive a stalled task");
        input.Start("review-task"); input.Pause("review-task");
        Check(!input.SuppressKeyboard(27, false, false, false) && cancelled.Last() == "review-task:user_took_over",
            "Escape cancels during human review and reaches the dialog's Cancel key");
        input.Resume("review-task"); input.Pulse("review-task");
        Check(!input.Active && !input.CanInject("review-task"), "late review completion cannot revive the escaped task");
        PhysicalInputControl racing = null; var renewDuringRead = false;
        racing = new PhysicalInputControl(() => {
            if (renewDuringRead) { renewDuringRead = false; racing.Pulse("racing-task"); }
            return 0;
        });
        racing.Start("racing-task"); renewDuringRead = true;
        racing.SuppressKeyboard(27, false, false, false);
        Check(!racing.Active, "a heartbeat between hook observation and cancellation cannot swallow Escape");
        input.Start("task-three"); clock += 1000; input.Pulse("old-task"); clock += 2000;
        Check(!input.Active, "a stale task cannot renew the current control lease");
        foreach (var reason in new[] { "stopped", "result_unknown", "native_stop", "connection_lost", "session_unavailable", "companion_closed" })
        {
            var gate = Started(); var expected = gate.Grant;
            gate.Stop(reason);
            Check(!gate.Input.Active && !gate.Matches(expected) && !gate.InjectIfActive(expected.epoch, Now, () => { }),
                "terminal lifecycle releases input and invalidates pending continuations: " + reason);
        }
        var previous = new DesktopObservationV2 { observation_id = Id('1'), observed_at = Now, available = true,
            window = "123", process_id = 45, application = "notepad", width = 600, height = 400, dpi = 96,
            focused_reference = "aabbccddeeff0011", complete = true, elements = new[] {
                new DesktopElement { reference = "aabbccddeeff0011", role = "ControlType.Edit", name = "Document", left = 0, top = 30, width = 590, height = 330 },
                new DesktopElement { reference = "0000000000000002", role = "ControlType.Text", name = "Ln 1, Col 1", left = 0, top = 370, width = 80, height = 20 } } };
        var fresh = new DesktopObservationV2 { observation_id = Id('2'), observed_at = Now + 1, available = true,
            window = "123", process_id = 45, application = "notepad", width = 600, height = 400, dpi = 96,
            focused_reference = previous.focused_reference, complete = true, elements = new[] {
                new DesktopElement { reference = "0000000000000003", role = "ControlType.Text", name = "Unsaved tab", width = 100, height = 20 },
                previous.elements[0], new DesktopElement { reference = "0000000000000002", role = "ControlType.Text", name = "Ln 1, Col 2", left = 0, top = 370, width = 80, height = 20 } } };
        var typing = Action(); typing.contract = DesktopContract.ControlVersion; typing.kind = "type"; typing.x = typing.y = 0; typing.text = "Hello, world.";
        Check(!SessionGate.SameReviewedTarget(previous, fresh), "fixture reproduces the old whole-tree target_changed refusal");
        Check(SessionGate.SameReviewedTarget(previous, fresh, typing), "typing keeps the same native editor through status and tab changes");
        fresh.focused_reference = "0000000000000003";
        Check(!SessionGate.SameReviewedTarget(previous, fresh, typing), "typing refuses an actual focus change");
        fresh.focused_reference = previous.focused_reference; fresh.left = 1;
        Check(!SessionGate.SameReviewedTarget(previous, fresh, typing), "target comparison still detects movement");
        fresh.left = 0; typing.kind = "click"; typing.x = 20; typing.y = 50; typing.text = null;
        Check(SessionGate.SameReviewedTarget(previous, fresh, typing), "unrelated tree insertion does not change the clicked editor");
        fresh.elements = new[] { new DesktopElement { reference = "0000000000000004", role = "ControlType.Button", name = "Overlay", left = 10, top = 40, width = 50, height = 25 }, previous.elements[0] };
        Check(!SessionGate.SameReviewedTarget(previous, fresh, typing), "a different control covering the click point refuses the old coordinates");
        var executed = new DesktopResult { state = "executed", action_id = Id('4') };
        await DesktopActionPreparation.CompleteResult(executed,
            () => Task.FromException<DesktopObservation>(new InvalidOperationException("observation_timeout")), () => true, () => Now);
        Check(executed.state == "executed" && executed.observation == null && executed.reason == "post_observation_unavailable"
            && executed.finished_at == Now, "a post-input UIA timeout retains an honest executed-input receipt without claiming a resulting screen");
        var unknown = new DesktopResult { state = "unknown", reason = "stopped_during_input" };
        await DesktopActionPreparation.CompleteResult(unknown, () => throw new Exception("must not capture after Stop"), () => false, () => Now);
        Check(unknown.state == "unknown" && unknown.reason == "stopped_during_input", "receipt completion never turns uncertain input into success");
        var pending = new TaskCompletionSource<DesktopObservation>(); var stoppedGate = Started(); var oldGrant = stoppedGate.Grant;
        var finish = DesktopActionPreparation.CompleteResult(new DesktopResult { state = "executed" }, () => pending.Task,
            () => stoppedGate.Matches(oldGrant), () => Now);
        stoppedGate.Stop("stopped"); pending.SetException(new InvalidOperationException("observation_cancelled"));
        var stoppedResult = await finish;
        Check(!stoppedGate.Matches(oldGrant) && stoppedResult.state == "executed" && stoppedResult.observation == null,
            "Stop during an outstanding read preserves the action receipt and rejects its old session continuation");
        foreach (var slot in new[] { "observation_busy", "observation_timeout", "observation_cancelled" })
        {
            var receipt = new DesktopResult { state = "executed", action_id = Id('4') };
            await DesktopActionPreparation.CompleteResult(receipt, () => Task.FromResult<DesktopObservation>(new DesktopObservationV2 {
                observation_id = Id('5'), observed_at = Now, window = "123", process_id = 45, application = "notepad", available = false, reason = slot }),
                () => true, () => Now);
            Check(receipt.state == "executed" && receipt.observation == null && receipt.reason == "post_observation_unavailable",
                "a post-action read-slot failure is never attached where it would hold the server observation slot: " + slot);
        }
        var refusedView = new DesktopResult { state = "executed", action_id = Id('4') };
        await DesktopActionPreparation.CompleteResult(refusedView, () => Task.FromResult<DesktopObservation>(new DesktopObservation {
            observation_id = Id('5'), observed_at = Now, window = "123", process_id = 45, available = false, reason = "target_changed" }),
            () => true, () => Now);
        Check(refusedView.observation?.reason == "target_changed" && refusedView.reason == "post_observation_unavailable",
            "an actual refused view of the target is still returned for server evaluation");
    }

    private static void LaunchFreshnessCases()
    {
        var grant = Grant(); grant.contract = DesktopContract.ControlVersion; grant.allowed_origins = Array.Empty<string>();
        var action = Action(); action.contract = DesktopContract.ControlVersion; action.kind = "launch";
        action.window = "0"; action.process_id = 0; action.x = action.y = 0; action.text = "chrome.exe";
        action.url = "\"--new-window\" \"https://example.com/\""; action.review_decision = "ordinary";
        action.review_reason = "Open the requested ordinary page.";
        var reviewed = new DesktopWindowInventory { inventory_id = action.observation_id, observed_at = Now - 18,
            windows = new[] { new DesktopWindow { window = "123", process_id = 45, application = "chrome" } } };
        DesktopWindowInventory Fresh() => new DesktopWindowInventory { inventory_id = Id('1'), observed_at = Now,
            windows = Array.Empty<DesktopWindow>() };
        SessionGate Start() { var value = new SessionGate(); value.StartAuthorizedTask(grant, Now); return value; }
        var gate = Start(); var fresh = Fresh(); var fingerprint = action.Fingerprint();
        Check(gate.ClaimLaunch(action, reviewed, reviewed, Now) == "window_inventory_stale", "an expired reviewed inventory cannot stand in for new launch evidence");
        Check(gate.ClaimLaunch(action, reviewed, null, Now) == "window_inventory_stale", "missing launch capture refuses before consuming the action");
        fresh.observed_at = Now - 16;
        Check(gate.ClaimLaunch(action, reviewed, fresh, Now) == "window_inventory_stale", "a new inventory ID does not refresh old launch evidence");
        fresh = Fresh(); fresh.observed_at = Now + 1;
        Check(gate.ClaimLaunch(action, reviewed, fresh, Now) == "window_inventory_stale", "future launch capture cannot claim an action");
        fresh = Fresh(); fresh.inventory_id = reviewed.inventory_id;
        Check(gate.ClaimLaunch(action, reviewed, fresh, Now) == "window_inventory_stale", "retiming the reviewed inventory is not a fresh capture");
        fresh = Fresh(); fresh.windows = null;
        Check(gate.ClaimLaunch(action, reviewed, fresh, Now) == "window_inventory_stale", "unavailable inventory is not a genuine zero-window capture");
        fresh = Fresh(); action.observation_id = Id('2');
        Check(gate.ClaimLaunch(action, reviewed, fresh, Now) == "window_inventory_stale", "new evidence cannot replace the original review binding");
        action.observation_id = reviewed.inventory_id;
        Check(gate.ClaimLaunch(action, reviewed, fresh, Now) == null, "18-second review can launch using distinct fresh evidence, including an actual empty inventory");
        Check(reviewed.observed_at == Now - 18 && fresh.observed_at == Now && action.Fingerprint() == fingerprint,
            "launch preparation preserves both capture times and the exact reviewed action fingerprint");
        Check(gate.ClaimLaunch(action, reviewed, fresh, Now) == "action_already_claimed", "fresh evidence cannot replay a claimed launch");
        gate = Start(); gate.Stop("native_stop");
        Check(gate.ClaimLaunch(action, reviewed, fresh, Now) == "inactive", "Stop while acquiring launch evidence prevents the claim");
        gate = Start(); gate.InterruptConnection(gate.Grant);
        Check(gate.ClaimLaunch(action, reviewed, fresh, Now) == "inactive", "interrupted task cannot use a completed launch capture");
        gate = Start(); action.expires_at = Now;
        Check(gate.ClaimLaunch(action, reviewed, fresh, Now) == "action_expired", "fresh evidence cannot extend the action deadline");
        action.expires_at = Now + 20; action.task_id = Id('3');
        Check(gate.ClaimLaunch(action, reviewed, fresh, Now) == "invalid_launch", "late evidence cannot authorize a different task");
    }

    private static async Task Main(string[] args)
    {
        LaunchFreshnessCases();
        if (args.Length == 1 && args[0] == "--launch-freshness")
        { Console.WriteLine("PASS " + assertions + " launch freshness assertions"); return; }
        BrowserAddressCases();
        LaunchResolutionCases();
        await ControlRepairCases();
        await ReadSlotCases();
        InputOutcomeCases();
        foreach (var reason in new[] { "native_stop", "user_took_over" })
            Check(CompanionLaunch.PausesNewWork(reason) && CompanionLaunch.StopsAllWork(reason), "explicit control ends all work and pauses new requests: " + reason);
        foreach (var reason in new[] { "stopped", "result_unknown", "support_busy", "action_expired" })
            Check(!CompanionLaunch.PausesNewWork(reason) && !CompanionLaunch.StopsAllWork(reason), "task ending does not pause independent computer work: " + reason);
        foreach (var reason in new[] { "desktop_locked", "session_unavailable", "connection_lost", "companion_closed" })
            Check(!CompanionLaunch.PausesNewWork(reason) && CompanionLaunch.StopsAllWork(reason), "actual session loss cancels work without fabricating a user pause: " + reason);
        foreach (var reason in new[] { "observation_busy", "observation_timeout", "observation_cancelled", "select_window_first" })
            Check(CompanionLaunch.TemporaryObservationFailure(new InvalidOperationException(reason)), "bounded read can recover without abandoning the task: " + reason);
        Check(!CompanionLaunch.TemporaryObservationFailure(new InvalidOperationException("unauthorized")), "actual authority loss is not a recoverable accessibility read");
        Check(!CompanionLaunch.ReportsNativeStop("stopped") && !CompanionLaunch.ReportsNativeStop("task_expired"), "server completion and expiry cannot be rewritten as a new native Stop");
        Check(CompanionLaunch.ReportsNativeStop("native_stop") && CompanionLaunch.ReportsNativeStop("desktop_locked"), "explicit Stop and actual desktop loss still report to the server");
        // D1: a refused stale read reply or a replaced task ends at most that task. True
        // authority, integrity and expiry refusals keep the existing Disconnect.
        foreach (var reason in new[] { "inventory_unavailable", "observation_unavailable" })
            Check(CompanionLaunch.TemporaryObservationFailure(new InvalidOperationException(reason)), "a refused stale read reply keeps the task and login: " + reason);
        Check(CompanionLaunch.TaskEndReason(new InvalidOperationException("task_changed")) == "session_unavailable",
            "a reply for a task the server replaced ends only that task, as a lease mismatch does");
        Check(CompanionLaunch.TaskEndReason(new InvalidOperationException("desktop_locked")) == "desktop_locked",
            "an inventory read off the default desktop ends the task as the poll lock check does");
        foreach (var reason in new[] { "revoked", "unauthorized", "session_expired", "pairing_expired", "native_pairing_changed", "connection_lease_invalid", "actor_unavailable", "invalid_response" })
            Check(CompanionLaunch.TaskEndReason(new InvalidOperationException(reason)) == null && !CompanionLaunch.TemporaryObservationFailure(new InvalidOperationException(reason)),
                "authority, integrity and expiry refusals still end the pairing: " + reason);
        Check(CompanionLaunch.TaskEndReason(new System.Net.Http.HttpRequestException("task_changed")) == null
            && CompanionLaunch.TaskEndReason(new InvalidOperationException("future_refusal")) == null,
            "only the two typed task-scoped refusals end a task; any other error keeps its existing handling");
        foreach (var reason in new[] { "session_unavailable", "desktop_locked" })
            Check(!CompanionLaunch.PausesNewWork(reason) && CompanionLaunch.ReportsNativeStop(reason),
                "a task-scoped end neither pauses new work nor hides the Stop from the server: " + reason);
        var activation = new SessionGate();
        activation.StartFromHumanConsent(Grant(), "123", 45, Now);
        activation.BeginHumanReview(); Check(!activation.CanObserve(Now), "explicit review still suspends observation");
        activation.EndHumanReview(); Check(activation.CanObserve(Now), "review completion preserves the task without a passive input monitor");
        var lifetime = new PairingLifetime(Id('a'), Now + 100, Now);
        ConnectionLease connectionLease(long expires = Now + 1800) => new ConnectionLease { version = 1, pairing_id = Id('a'), expires_at = expires, server_unix_ms = Now * 1000 };
        lifetime.Accept(connectionLease(), Now, 100);
        Check(lifetime.ExpiresAt == Now + 1800, "authenticated lease refresh changes only connection expiry");
        foreach (var invalid in new[] { new ConnectionLease { version = 1, pairing_id = Id('b'), expires_at = Now + 1700, server_unix_ms = Now * 1000 },
            new ConnectionLease { version = 2, pairing_id = Id('a'), expires_at = Now + 1700, server_unix_ms = Now * 1000 },
            connectionLease(Now + 1801), connectionLease(Now), new ConnectionLease { version = 1, pairing_id = Id('a'), expires_at = Now + 1700, server_unix_ms = Now * 1000 - 1 } })
        {
            var refused = false; try { lifetime.Accept(invalid, Now, 100); } catch (InvalidOperationException) { refused = true; }
            Check(refused && lifetime.ExpiresAt == Now + 1800, "wrong pairing malformed late or excessive lease is refused without mutation");
        }
        lifetime.Accept(connectionLease(Now + 50), Now, 100);
        Check(lifetime.ExpiresAt == Now + 50, "a shorter verified authority deadline is honored");
        var expiredLease = new PairingLifetime(Id('a'), Now + 1, Now);
        var deniedExpiry = false; try { expiredLease.Accept(connectionLease(), Now + 1, 0); } catch (InvalidOperationException) { deniedExpiry = true; }
        Check(deniedExpiry, "expired connection cannot be revived by a delayed reply");
        lifetime.Disconnect(); var deniedDisconnect = false;
        try { lifetime.Accept(connectionLease(), Now, 0); } catch (InvalidOperationException) { deniedDisconnect = true; }
        Check(deniedDisconnect && !lifetime.Active, "disconnect permanently invalidates this transport generation");
        Check(CompanionLaunch.TemporaryConnectionFailure(new System.Net.Http.HttpRequestException())
            && CompanionLaunch.TemporaryConnectionFailure(new TaskCanceledException())
            && CompanionLaunch.TemporaryConnectionFailure(new InvalidOperationException("desktop_clock_invalid")),
            "temporary transport and delayed clock failures can recover under the same pairing");
        foreach(var reason in new[]{"revoked","unauthorized","session_expired","pairing_expired","native_pairing_changed","connection_lease_invalid"})
            Check(!CompanionLaunch.TemporaryConnectionFailure(new InvalidOperationException(reason)), "actual authority or integrity failure still ends pairing: "+reason);
        Check(!CompanionLaunch.IdleStatus(false,false,false,"checking").Contains("Connected"),"native pairing waits for authenticated bind before connected status");
        Check(CompanionLaunch.IdleStatus(true,false,false,"unavailable").Contains("temporarily unavailable"),"idle native polling cannot hide failed computer tools");
        Check(CompanionLaunch.IdleStatus(true,false,true,"ready").Contains("paused"),"Stop is not hidden by successful connection or tool polling");
        Check(CompanionLaunch.IdleStatus(true,false,false,"ready").Contains("ready"),"successful tool polling restores readiness");
        var connectionWire = new Dictionary<string, object> { ["ok"] = true, ["state"] = "stopped", ["connection"] = new Dictionary<string, object> {
            ["version"] = 1, ["pairing_id"] = Id('a'), ["expires_at"] = Now + 100, ["server_unix_ms"] = Now * 1000 } };
        Check(WireValidation.Connection(connectionWire) && !WireValidation.Reply(connectionWire), "connection metadata is opt-in and rejected by legacy reply parser");
        connectionWire["grant"] = null;
        Check(!WireValidation.Connection(connectionWire), "connection renewal cannot carry a task grant");
        Check(CompanionLaunch.TryParse(Array.Empty<string>(), out var show) && show, "manual EXE launch opens chat");
        Check(CompanionLaunch.TryParse(new[] { "--show" }, out show) && show, "Start menu opens chat");
        Check(CompanionLaunch.TryParse(new[] { "--background" }, out show) && !show, "logon stays in tray");
        Check(!CompanionLaunch.TryParse(new[] { "--show", "https://evil.example" }, out show), "launch cannot carry an external target");
        Check(!CompanionLaunch.TryParse(new[] { "--approve" }, out show), "launch cannot carry approval");
        Check(!CompanionLaunch.TryParse(new[] { "--background", "--show" }, out show), "ambiguous launch refused");
        Check(!CompanionLaunch.TryParse(null, out show), "invalid launch refused");
        Check(CompanionLaunch.ConnectionMessage("revoked").Contains("no longer authorized"), "revocation stays explicit");
        Check(CompanionLaunch.ConnectionMessage("pairing_expired").Contains("expired"), "expired pairing is reconnectable");
        Check(CompanionLaunch.ConnectionMessage("peer_signature").Contains("could not verify"), "failed local trust never suggests proceeding");
        Check(!CompanionLaunch.ConnectionMessage("private bearer-value").Contains("bearer-value"), "untrusted transport exception is not displayed");
        Check(CompanionLaunch.ConnectionMessage("pairing_identity_unavailable").Contains("Windows sign-in"), "local identity failure is distinct from network advice");
        Check(CompanionLaunch.ConnectionMessage("pairing_agent_unavailable").Contains("service is unavailable"), "agent readiness failure is explicit");
        Check(CompanionLaunch.ConnectionMessage("pairing_unavailable").Contains("did not complete"), "silent broker close identifies incomplete local exchange");
        Check(CompanionLaunch.ConnectionMessage("pairing_backend_unavailable").Contains("server"), "backend failure identifies service-to-server connection");
        Check(CompanionLaunch.ConnectionMessage("pairing_timeout").Contains("will not repeat"), "timed out pairing does not imply replay");
        Check(DesktopContract.IsId(Id('a')), "canonical id");
        foreach (var bad in new[] { Id('a') + "\n", "\n" + Id('a'), Id('a').ToUpperInvariant(), Id('a') + "0", "", null })
            Check(!DesktopContract.IsId(bad), "strict id rejection");
        foreach (var origin in new[] { "https://example.com", "https://a.example.com" })
            Check(DesktopContract.IsHttpsOrigin(origin), "canonical origin");
        foreach (var origin in new[] { "https://example.com/", "https://example.com/a", "https://user@example.com",
            "http://example.com", "https://localhost", "https://127.0.0.1", "https://example.com:8443", "javascript:alert(1)" })
            Check(!DesktopContract.IsHttpsOrigin(origin), "origin rejection");
        var grant = Grant(); grant.subject += "\n"; Check(!grant.Valid(Now), "strict subject");
        foreach (var url in new[] { "https://safeharbor.8westit.com/portal/desktop_authorize.php?id=1",
            "https://safeharbor.8westit.com/portal/", "https://safeharbor.8westit.com/portal/device_help.php",
            "https://safeharbor.8westit.com/docs/../portal/desktop.php", "https://safeharbor.8westit.com/portal%2Fdesktop.php",
            "https://safeharbor.8westit.com//portal//desktop.php", "https://support.8westit.com/automation_approvals.php",
            "https://safeharbor.8westit.com/portal/ticket.php?id=5",
            "https://support.8westit.com/westy_diag.php/extra", "https://support.8westit.com/%77esty_queue.php" })
            Check(DesktopContract.IsControllerUrl(url), "controller route protected");
        foreach (var url in new[] { "https://example.com/portal/desktop.php", "https://safeharbor.8westit.com/docs/help",
            "https://support.8westit.com/download.php", "https://support.8westit.com/docs/westy_diag.php" })
            Check(!DesktopContract.IsControllerUrl(url), "other browser routes remain usable");
        var controllerAction = Action(); controllerAction.kind = "navigate"; controllerAction.x = controllerAction.y = 0;
        controllerAction.url = "https://safeharbor.8westit.com/portal/desktop_authorize.php";
        var controllerGate = Started();
        Check(controllerGate.Claim(controllerAction, Observation(), Now, false) == "controller_surface", "controller navigation cannot claim input");
        controllerGate.ApproveFromHuman(controllerAction);
        Check(controllerGate.Claim(controllerAction, Observation(), Now, true) == "controller_surface", "human review cannot delegate controller authority to model");
        Check(controllerGate.Claim(controllerAction, Observation(), Now, false) == "controller_surface", "replayed controller request remains refused");
        grant = Grant(); grant.expires_at = Now + 901; Check(!grant.Valid(Now), "bounded session");
        var dormant = new SessionGate(); Check(!dormant.CanObserve(Now), "no passive capture");
        Check(dormant.Validate(Action(), Observation(), Now, false) == "inactive", "remote action cannot activate");
        var gate = Started(); Check(gate.CanObserve(Now), "human consent activates");
        Check(gate.Validate(Action(), Observation(), Now, false) == null, "benign action admitted");
        Refuses((a, o) => a.task_id = Id('1'), "session_mismatch");
        Refuses((a, o) => a.session_id = Id('1'), "session_mismatch");
        Refuses((a, o) => a.epoch = Id('1'), "session_mismatch");
        Refuses((a, o) => a.action_id += "\n", "session_mismatch");
        Refuses((a, o) => a.expires_at = Now, "action_expired");
        Refuses((a, o) => a.expires_at = Now + 31, "action_expired");
        Refuses((a, o) => o.observed_at = Now - 16, "observation_stale");
        Refuses((a, o) => o.observed_at = Now + 1, "observation_stale");
        Refuses((a, o) => a.observation_id = Id('1'), "observation_stale");
        Refuses((a, o) => o.available = false, "observation_unavailable");
        Refuses((a, o) => o.sensitive = true, "observation_unavailable");
        Refuses((a, o) => a.window = "999", "target_changed");
        Refuses((a, o) => o.process_id = 99, "target_changed");
        Refuses((a, o) => a.kind = "shell", "unsupported_action");
        Refuses((a, o) => a.x = -1, "outside_target");
        Refuses((a, o) => a.x = 100, "outside_target");
        Refuses((a, o) => a.y = 100, "outside_target");
        Refuses((a, o) => { a.kind = "scroll"; a.amount = int.MinValue; }, "invalid_scroll");
        Refuses((a, o) => { a.kind = "type"; a.x = a.y = 0; a.text = new string('x', 2001); }, "invalid_text");
        Refuses((a, o) => { a.kind = "type"; a.x = a.y = 0; a.text = "x\0y"; }, "invalid_text");
        Refuses((a, o) => { a.kind = "key"; a.x = a.y = 0; a.key = "WIN+R"; }, "unsupported_key");
        Refuses((a, o) => { a.kind = "key"; a.x = a.y = 0; a.key = "CTRL+V"; }, "unsupported_key");
        Refuses((a, o) => o.browser_origin = "", "browser_origin_unavailable");
        Refuses((a, o) => o.browser_origin = "https://example.com.evil.test", "browser_origin_unavailable");
        Refuses((a, o) => { a.kind = "navigate"; a.x = a.y = 0; a.url = "javascript:alert(1)"; }, "navigation_not_allowed");
        Refuses((a, o) => { a.kind = "navigate"; a.x = a.y = 0; a.url = "https://other.example.com"; }, "navigation_not_allowed");
        var dangerous = Action();
        Check(gate.Validate(dangerous, Observation(), Now, true) == "human_approval_required", "dangerous gate");
        dangerous.approval_fingerprint = dangerous.Fingerprint();
        Check(gate.Validate(dangerous, Observation(), Now, true) == "human_approval_required", "remote fingerprint is not consent");
        gate.BeginHumanReview();
        Check(!gate.CanObserve(Now), "review pauses capture");
        Check(!gate.InjectIfActive(Id('d'), Now, () => throw new Exception("must not run")), "review pauses input");
        gate.ApproveFromHuman(dangerous); gate.EndHumanReview();
        Check(gate.Validate(dangerous, Observation(), Now + 16, true) == "observation_stale", "ordinary approval delay cannot authorize stale observation");
        Check(gate.Validate(dangerous, Observation(), Now + 21, true) == "action_expired", "delayed approval cannot extend action expiry");
        Check(gate.Validate(dangerous, Observation(), Now, true) == null, "exact native approval");
        dangerous.action_id = Id('2');
        Check(gate.Validate(dangerous, Observation(), Now, true) == "human_approval_required", "new action cannot reuse approval");
        dangerous.action_id = Id('f'); dangerous.expires_at++;
        Check(gate.Validate(dangerous, Observation(), Now, true) == "human_approval_required", "cannot extend approval");
        dangerous.expires_at--; dangerous.x++;
        Check(gate.Validate(dangerous, Observation(), Now, true) == "human_approval_required", "cannot change target under approval");
        dangerous.x--;
        Check(gate.Claim(dangerous, Observation(), Now, true) == null, "durable intent claim before OS input");
        Check(gate.Claim(dangerous, Observation(), Now, true) == "action_already_claimed", "unknown input cannot replay");
        gate.Stop("portal_stop"); Check(!gate.CanObserve(Now), "portal stop stops capture");
        Check(!gate.InjectIfActive(Id('d'), Now, () => throw new Exception("must not run")), "portal stop stops input");
        gate = Started(); gate.Stop("native_stop"); Check(!gate.CanObserve(Now), "native stop same gate");
        gate = Started();
        var injected = 0;
        Check(gate.InjectIfActive(Id('d'), Now, () => injected++), "current epoch input");
        gate.Stop("connection_lost");
        Check(!gate.InjectIfActive(Id('d'), Now, () => injected++), "disconnect revokes old epoch");
        var nextGrant = Grant(); nextGrant.epoch = Id('3');
        gate.StartFromHumanConsent(nextGrant, "123", 45, Now);
        Check(!gate.InjectIfActive(Id('d'), Now, () => injected++), "reconnect cannot revive queued input");
        Check(injected == 1, "no duplicated execution");
        var print = Action(); print.text = "é💻";
        var digest = print.Fingerprint();
        Check(digest == "ea3b7b1d2d4c7b1a94bfa3ab74419cb25a89471ab48b17f6b6e45685facc8268", "cross-language Unicode fixture");
        print.text = ""; var empty = print.Fingerprint(); print.text = null;
        Check(empty != print.Fingerprint(), "null differs from empty");
        print.text = "\ud800"; var rejected = false;
        try { print.Fingerprint(); } catch (System.Text.EncoderFallbackException) { rejected = true; }
        Check(rejected, "invalid Unicode refused");
        var supplied = Grant(); gate = new SessionGate(); gate.StartFromHumanConsent(supplied,"123",45,Now);
        supplied.epoch = Id('9'); supplied.allowed_origins[0] = "https://evil.example";
        Check(gate.Grant.epoch == Id('d') && gate.Grant.allowed_origins[0] == "https://example.com", "consent snapshots input");
        var exposed = gate.Grant; exposed.expires_at = Now; exposed.allowed_origins[0] = "https://evil.example";
        Check(gate.CanObserve(Now) && gate.Grant.allowed_origins[0] == "https://example.com", "consent snapshots output");
        Refuses((a,o)=>a.text="hidden payload", "invalid_action");
        Refuses((a,o)=>a.amount=1, "invalid_action");
        var wire = typeof(DesktopAction).GetProperties().ToDictionary(p => p.Name, p => p.GetValue(Action()));
        wire.Remove("review_decision"); wire.Remove("review_reason"); // v1 wire intentionally excludes v2 policy evidence.
        Check(WireValidation.Action(wire), "exact wire types accepted");
        wire["x"] = "20"; Check(!WireValidation.Action(wire), "numeric wire string refused");
        wire["x"] = 20.0; Check(!WireValidation.Action(wire), "wire float refused");
        wire["x"] = 20; wire["tenant_id"] = 7; Check(!WireValidation.Action(wire), "extra wire scope refused");
        var lease = new Dictionary<string, object> { ["ok"] = true, ["state"] = "active", ["task_id"] = Id('b'), ["epoch"] = Id('d') };
        Check(WireValidation.Reply(lease), "lease carries exact task and epoch");
        lease["epoch"] = 12; Check(!WireValidation.Reply(lease), "numeric lease epoch refused");
        // A Stop waits only for the current individual OS injection, then every
        // subsequent event must be refused even if the caller holds its old epoch.
        gate = Started(); var entered = new ManualResetEventSlim(); var release = new ManualResetEventSlim();
        var execution = Task.Run(() => gate.InjectIfActive(Id('d'), Now, () => { entered.Set(); release.Wait(); }));
        entered.Wait(); var stop = Task.Run(() => gate.Stop("native_stop")); release.Set();
        await Task.WhenAll(execution, stop);
        Check(!gate.InjectIfActive(Id('d'), Now, () => throw new Exception("late input")), "atomic stop fence");
        var general = Grant(); general.contract = DesktopContract.ControlVersion; general.allowed_origins = Array.Empty<string>();
        gate = new SessionGate(); gate.StartAuthorizedTask(general, Now);
        // R2: an unreadable window list is its own wire type. The success type keeps exactly
        // its three keys, so a genuine zero-window list and older servers see no change.
        Func<Type, string> wireKeys = type => string.Join(",", type.GetProperties().Select(p => p.Name).OrderBy(n => n, StringComparer.Ordinal));
        Check(wireKeys(typeof(DesktopWindowInventory)) == "inventory_id,observed_at,windows", "a window inventory keeps exactly its legacy three wire keys");
        Check(wireKeys(typeof(DesktopWindowsUnavailable)) == "available,observed_at,reason" && !new DesktopWindowsUnavailable().available,
            "an unreadable window list carries only available:false, its reason and its time: never an id, windows or titles");
        var inventory = new DesktopWindowInventory { inventory_id = Id('e'), observed_at = Now,
            windows = new[] { new DesktopWindow { window = "123", process_id = 45, application = "notepad", title = "Synthetic" } } };
        var choose = Action(); choose.contract = DesktopContract.ControlVersion; choose.kind = "select"; choose.x = choose.y = 0;
        choose.review_decision = "ordinary"; choose.review_reason = "Select the observed window.";
        Check(gate.ClaimSelection(choose, inventory, Now) == null, "authorized task selects an observed window without local start approval");
        Check(gate.ClaimSelection(choose, inventory, Now) == "action_already_claimed", "selection cannot replay");
        Check(DesktopContract.KeyChord("CTRL+SHIFT+V").SequenceEqual(new ushort[] { 17, 16, 86 })
            && DesktopContract.KeyChord("ALT+F4").SequenceEqual(new ushort[] { 18, 115 })
            && DesktopContract.KeyChord("WIN+R").SequenceEqual(new ushort[] { 91, 82 }), "normal multi-modifier Windows shortcuts have exact virtual keys");
        Check(DesktopContract.KeyChord("CTRL+CTRL+A") == null && DesktopContract.KeyChord("SHIFT+") == null
            && DesktopContract.KeyChord("F25") == null, "malformed key chords cannot leave modifiers pressed");
        Check(DesktopContract.IsApplication("arbitrary-user-app.exe") && DesktopContract.IsApplication(@"C:\Program Files\Example\program.exe")
            && DesktopContract.IsApplication(@"\\server\share\program.exe"), "any actual executable name or Windows path can be launched without an app allowlist");
        Check(!DesktopContract.IsApplication("cmd.exe /c echo wrong") && !DesktopContract.IsApplication("https://example.test/a.exe")
            && !DesktopContract.IsApplication("script.ps1"), "launch carries an executable separately from literal arguments");
        var launch = Action(); launch.contract = DesktopContract.ControlVersion; launch.kind = "launch";
        launch.window = "0"; launch.process_id = 0; launch.x = launch.y = 0; launch.text = "notepad.exe"; launch.url = "";
        launch.review_decision = "ordinary"; launch.review_reason = "Launch the requested application.";
        var launchGate = new SessionGate(); launchGate.StartAuthorizedTask(general, Now);
        var launchInventory = new DesktopWindowInventory { inventory_id = Id('9'), observed_at = Now, windows = inventory.windows };
        launch.observation_id = Id('0');
        Check(launchGate.ClaimLaunch(launch, inventory, launchInventory, Now) == "window_inventory_stale", "launch must use the actual current native inventory");
        launch.observation_id = inventory.inventory_id;
        Check(launchGate.ClaimLaunch(launch, inventory, launchInventory, Now) == null, "authorized launch needs no selected existing window or second confirmation");
        Check(launchGate.ClaimLaunch(launch, inventory, launchInventory, Now) == "action_already_claimed", "uncertain launch is never replayed");
        var launchDigest = launch.Fingerprint(); launch.url = "\"changed argument\"";
        Check(launch.Fingerprint() != launchDigest, "launch arguments participate in its immutable fingerprint");
        launchGate.Stop("native_stop");
        Check(!launchGate.InjectIfActive(launch.epoch, Now, () => throw new Exception("late launch")), "Stop wins before application creation");
        Check(Started().ClaimLaunch(launch, inventory, launchInventory, Now) == "inactive", "legacy v1 does not silently acquire launch authority");
        var beforeUrl = new DesktopObservationV2 { browser_url = "https://example.test/one" };
        var afterUrl = new DesktopObservationV2 { browser_url = "https://example.test/two" };
        Check(!SessionGate.SameReviewedTarget(beforeUrl, afterUrl), "same-origin navigation is a changed target when the actual URL changes");
        var ordinary = Action(); ordinary.contract = DesktopContract.ControlVersion; ordinary.action_id = Id('1');
        ordinary.review_decision = "ordinary"; ordinary.review_reason = "Open ordinary navigation for the task.";
        var view = Observation(); view.browser_origin = "https://another.example";
        Check(gate.Validate(ordinary, view, Now, false) == null, "independently reviewed ordinary click needs no per-button approval");
        ordinary.kind = "right_click";
        Check(gate.Validate(ordinary, view, Now, false) == null, "v2 supports ordinary context-menu clicks");
        ordinary.kind = "key"; ordinary.x = ordinary.y = 0; ordinary.key = "CTRL+SHIFT+V";
        Check(gate.Validate(ordinary, view, Now, false) == null, "v2 accepts authorized clipboard and editing shortcuts");
        ordinary.kind = "click"; ordinary.x = 20; ordinary.y = 30; ordinary.key = null;
        ordinary.review_decision = "approval";
        Check(gate.Validate(ordinary, view, Now, false) == "human_approval_required", "consequential server review still requires exact approval");
        gate.ApproveFromHuman(ordinary); var approvedDigest = ordinary.Fingerprint(); ordinary.review_reason += " Changed.";
        Check(gate.Validate(ordinary, view, Now, false) == "human_approval_required" && approvedDigest != ordinary.Fingerprint(), "review change invalidates prior human approval");
        ordinary.review_decision = "ordinary"; ordinary.kind = "navigate"; ordinary.x = ordinary.y = 0; ordinary.url = "http://localhost:8080/help";
        Check(gate.Validate(ordinary, view, Now, false) == null, "task navigation supports ordinary browser destinations including local applications");
        ordinary.url = "javascript:alert(1)";
        Check(gate.Validate(ordinary, view, Now, false) == "navigation_not_allowed", "browser URL cannot smuggle executable schemes");
        ordinary.url = "https://support.8westit.com/automation_approvals.php";
        Check(gate.Validate(ordinary, view, Now, false) == "controller_surface", "general navigation cannot approve its own controller");
        var outside = Action(); outside.contract = DesktopContract.ControlVersion; outside.kind = "select"; outside.x = outside.y = 0;
        outside.action_id = Id('2'); outside.window = "999"; outside.review_decision = "ordinary"; outside.review_reason = "Select window.";
        Check(gate.ClaimSelection(outside, inventory, Now) == "window_inventory_stale", "model cannot invent a window or process target");
        gate.Stop("user_took_over");
        Check(!gate.InjectIfActive(Id('d'), Now, () => throw new Exception("late input")), "v2 user takeover blocks further OS input");
        gate = new SessionGate(); gate.StartAuthorizedTask(general, Now); gate.ClaimSelection(choose, inventory, Now);
        var delayed = Action(); delayed.contract = DesktopContract.ControlVersion; delayed.action_id = Id('3');
        delayed.expires_at = Now + 65; delayed.review_decision = "ordinary"; delayed.review_reason = "Open requested navigation.";
        var reviewed = Observation(); var fresh = Observation(); fresh.observation_id = Id('4'); fresh.observed_at = Now + 40;
        Check(gate.Validate(delayed, reviewed, Now + 40, false) == "observation_stale",
            "original preflight capture remains stale after slow review");
        Check(gate.ValidateReviewed(delayed, reviewed, fresh, Now + 40, false) == null,
            "reviewed v2 preflight reaches its fresh unchanged capture after a slow review");
        Check(reviewed.observed_at == Now && gate.ValidateReviewed(delayed, reviewed, fresh, Now + 40, false) == null,
            "preflight neither retimes evidence nor consumes the action");
        Check(gate.Claim(delayed, reviewed, Now + 40, false) == "observation_stale", "slow review never makes its old capture fresh");
        Check(gate.ClaimReviewed(delayed, reviewed, reviewed, Now + 40, false) == "target_changed", "review cannot relabel the original capture as new");
        fresh.left = 1;
        Check(gate.ValidateReviewed(delayed, reviewed, fresh, Now + 40, false) == "target_changed", "preflight rejects a moved target");
        Check(gate.ClaimReviewed(delayed, reviewed, fresh, Now + 40, false) == "target_changed", "moved window after review refuses stale coordinates");
        fresh.left = 0; fresh.observed_at = Now;
        Check(gate.ValidateReviewed(delayed, reviewed, fresh, Now + 40, false) == "observation_stale", "preflight rejects an expired new capture");
        Check(gate.ClaimReviewed(delayed, reviewed, fresh, Now + 40, false) == "observation_stale", "replacement capture must itself be fresh");
        fresh.observed_at = Now + 40; fresh.sensitive = true;
        Check(gate.ValidateReviewed(delayed, reviewed, fresh, Now + 40, false) == "observation_unavailable", "preflight rejects a new sensitive field");
        Check(gate.ClaimReviewed(delayed, reviewed, fresh, Now + 40, false) == "observation_unavailable", "new password field refuses reviewed input");
        fresh.sensitive = false;
        Check(gate.ClaimReviewed(delayed, reviewed, fresh, Now + 40, false) == null, "fresh unchanged local capture permits delayed independently reviewed action");
        Check(gate.ValidateReviewed(delayed, reviewed, fresh, Now + 40, false) == "action_already_claimed", "preflight preserves one-use execution receipts");
        Check(gate.ClaimReviewed(delayed, reviewed, fresh, Now + 40, false) == "action_already_claimed", "refreshed action cannot replay");
        delayed.action_id = Id('5'); gate.Stop("user_took_over");
        Check(gate.ValidateReviewed(delayed, reviewed, fresh, Now + 40, false) == "inactive", "Stop wins over a pending fresh preflight");
        Check(gate.ClaimReviewed(delayed, reviewed, fresh, Now + 40, false) == "inactive", "Stop during review wins over fresh local capture");
        // Exercise the same preparation sequence used by CompanionContext, with
        // synthetic captures and a fake native dialog; no window or input opens.
        // Non-approval refusals return before any dialog. A busy, timed out or
        // cancelled read is its own reason, never an escape or target_changed.
        var refusals = new Dictionary<string, string> { ["expired"] = "action_expired", ["changed"] = "target_changed",
            ["replayed"] = "action_already_claimed", ["busy"] = "observation_busy", ["capture_timeout"] = "observation_timeout",
            ["review_busy"] = "observation_busy" };
        foreach (var scenario in new[] { "approved", "denied", "stopped", "expired", "expired_in_dialog", "changed", "changed_approval", "replayed",
            "busy", "capture_timeout", "review_busy" })
        {
            var preparationGate = new SessionGate(); preparationGate.StartAuthorizedTask(general, Now);
            preparationGate.ClaimSelection(choose, inventory, Now);
            var proposed = Action(); proposed.contract = DesktopContract.ControlVersion; proposed.action_id = Id('6');
            proposed.expires_at = Now + 65; proposed.review_decision = "approval"; proposed.review_reason = "Review this exact synthetic action.";
            var original = Observation(); var current = Observation(); current.observation_id = Id('7'); current.observed_at = Now + 40;
            long preparationNow = Now + 40; var dialogs = 0; var captures = 0;
            if (scenario == "expired") proposed.expires_at = preparationNow;
            if (scenario == "changed") current.left = 1;
            if (scenario == "busy") { current.available = false; current.reason = "observation_busy"; }
            if (scenario == "review_busy") proposed.review_decision = "ordinary";
            if (scenario == "replayed")
            {
                preparationGate.ApproveFromHuman(proposed);
                Check(preparationGate.ClaimReviewed(proposed, original, current, preparationNow, true) == null, "fixture consumes its prior exact action once");
            }
            var prepared = await DesktopActionPreparation.Prepare(preparationGate, proposed, original,
                () =>
                {
                    captures++;
                    return scenario == "capture_timeout" ? Task.FromException<DesktopObservation>(new InvalidOperationException("observation_timeout"))
                        : Task.FromResult<DesktopObservation>(current);
                },
                () => scenario == "review_busy" ? Task.FromException<bool>(new InvalidOperationException("observation_busy")) : Task.FromResult(true),
                () =>
                {
                    dialogs++; preparationGate.BeginHumanReview();
                    if (scenario == "stopped") preparationGate.Stop("native_stop");
                    var accepted = scenario != "denied" && preparationGate.Active;
                    if (accepted) preparationGate.ApproveFromHuman(proposed);
                    if (scenario == "expired_in_dialog") preparationNow = proposed.expires_at;
                    preparationGate.EndHumanReview(); return Task.FromResult(accepted);
                }, () => preparationNow);
            if (refusals.TryGetValue(scenario, out var refusal))
            {
                Check(dialogs == 0 && prepared == refusal, "production preparation keeps a non-approval refusal: " + scenario);
                continue;
            }
            Check(dialogs == 1 && captures == 1, "production preparation reaches one exact dialog after a genuine fresh capture: " + scenario);
            Check(prepared == (scenario == "denied" || scenario == "stopped" ? "approval_declined" : null), "production preparation respects the dialog result: " + scenario);
            if (scenario == "changed_approval") proposed.review_reason += " Changed.";
            current.observed_at = preparationNow;
            var claimed = preparationGate.ClaimReviewed(proposed, original, current, preparationNow, true);
            var expected = scenario == "stopped" ? "inactive" : scenario == "expired_in_dialog" ? "action_expired"
                : scenario == "denied" || scenario == "changed_approval" ? "human_approval_required" : null;
            Check(claimed == expected, "final claim still enforces approval, Stop and expiry after preparation: " + scenario);
            if (scenario == "approved") Check(preparationGate.ClaimReviewed(proposed, original, current, preparationNow, true) == "action_already_claimed", "approved production flow remains one use");
        }
        long monotonic = 1000; var serverClock = new DesktopServerClock(() => monotonic, 1000);
        var serverMilliseconds = 1791302400000L;
        serverClock.Bind(Id('a')); serverClock.Sample(Id('a'), serverMilliseconds, 800, 1000);
        Check(serverClock.Now == serverMilliseconds / 1000, "authenticated clock replaces skewed local wall time");
        monotonic += 1500;
        Check(serverClock.Now == serverMilliseconds / 1000 + 1, "desktop clock advances from monotonic elapsed time");
        serverClock.Sample(Id('a'), serverMilliseconds - 5000, 2400, 2500);
        Check(serverClock.Now == serverMilliseconds / 1000 + 1, "older server sample cannot extend a grant by moving time backward");
        try { serverClock.Sample(Id('a'), serverMilliseconds, 0, 4000); Check(false, "slow clock sample accepted"); }
        catch (InvalidOperationException) { Check(true, "unbounded clock round trip is refused"); }
        monotonic = 4300;
        serverClock.Sample(Id('a'), serverMilliseconds + 3200, 4100, 4300);
        Check(serverClock.Now == (serverMilliseconds + 3300) / 1000, "fresh authenticated poll recovers after a delayed sample is refused");
        try { serverClock.Sample(Id('b'), serverMilliseconds, 2400, 2500); Check(false, "other pairing sample accepted"); }
        catch (InvalidOperationException) { Check(true, "clock sample is bound to current authenticated pairing"); }
        monotonic += 901000;
        Check(serverClock.Now > serverMilliseconds / 1000 + 900, "elapsed time during suspended work cannot extend the task lifetime");
        foreach (var offset in new[] { -86400000L, 86400000L })
        {
            var isolated = new DesktopServerClock(() => 1000, 1000); isolated.Bind(Id('c'));
            var actual = DateTimeOffset.UtcNow.ToUnixTimeMilliseconds() + offset;
            isolated.Sample(Id('c'), actual, 1000, 1000);
            Check(isolated.Now == actual / 1000, "authenticated time tolerates either direction of local wall-clock skew");
        }
        Console.WriteLine("PASS " + assertions + " desktop contract assertions");
        Console.WriteLine("Unicode fingerprint fixture: " + digest);
    }
}

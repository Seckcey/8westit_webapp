using System;
using System.Collections.Generic;
using System.Linq;
using System.Threading;
using EightWest.Desktop;

internal static class BrowserAddressRegressionCases
{
    private sealed class Node : IBrowserAddressNode
    {
        public string Role { get; set; } = "ControlType.Pane";
        public string Id { get; set; } = "";
        public string ClassName { get; set; } = "";
        public bool Visible { get; set; } = true;
        public bool HasKeyboardFocus { get; set; }
        private string value;
        public Action OnValueRead { get; set; }
        public string Value { get { OnValueRead?.Invoke(); return value; } set { this.value = value; } }
        public IEnumerable<IBrowserAddressNode> Children { get; set; } = Array.Empty<IBrowserAddressNode>();
    }

    internal static void Run(Action<bool, string> check)
    {
        var document = new Node { Role = "ControlType.Document", Id = "RootWebArea", Value = "https://example.com/" };
        var address = new Node { Role = "ControlType.Edit", Id = "view_1022", Value = "https://support.8westit.com/agent.php?id=4" };
        var root = new Node { Children = new[] { address, document } };
        var result = BrowserAddress.Read(root, true, () => true);
        check(result.Url == document.Value && result.Reason == null,
            "complete ordinary document is not refused because unfocused browser chrome contains a controller URL");
        check(result.Complete && result.DocumentUrls == 1 && result.KnownAddressUrls == 1
            && result.ControllerKnownAddresses == 1 && result.ControllerDocuments == 0
            && result.Decision == BrowserAddressDecision.Document && result.FirstControllerSource == BrowserAddressSource.View1022
            && result.FirstControllerNode == 2, "cause facts identify complete document authority and conflicting browser-owned chrome");

        address.HasKeyboardFocus = true;
        result = BrowserAddress.Read(root, true, () => true);
        check(result.Reason == "controller_surface" && result.Url == null
            && result.Decision == BrowserAddressDecision.ControllerFocusedAddress && result.FocusedControllerAddresses == 1,
            "a controller address waiting for Enter stays excluded even before the ordinary document navigates");
        var duplicate = new Node { Role = "ControlType.Edit", Id = "addressEditBox", Value = address.Value };
        root.Children = new[] { duplicate, address, document };
        result = BrowserAddress.Read(root, true, () => true);
        check(result.Reason == "controller_surface" && result.KnownAddressUrls == 1 && result.ControllerKnownAddresses == 2
            && result.FocusedControllerAddresses == 1 && result.FirstFocusedControllerNode == 3,
            "deduplicating URL values cannot hide a later focused controller node");

        address.HasKeyboardFocus = false; address.Value = "https://example.com/";
        document.Value = "https://safeharbor.8westit.com/portal/westy.php";
        root.Children = new[] { address, document };
        result = BrowserAddress.Read(root, true, () => true);
        check(result.Reason == "controller_surface" && result.Decision == BrowserAddressDecision.ControllerDocument
            && result.ControllerDocuments == 1 && result.FirstControllerSource == BrowserAddressSource.Document,
            "an actual controller document is excluded regardless of an ordinary address value");
        document.Value = "https://safeharbor.8westit.com/ordinary-page";
        check(BrowserAddress.Read(root, true, () => true).Url == document.Value, "controller host does not block unrelated ordinary pages");

        document.Value = "https://example.com/";
        var second = new Node { Role = "ControlType.Document", Id = "RootWebArea", Value = "https://other.example/" };
        address.Value = "https://support.8westit.com/agent.php?id=4";
        root.Children = new[] { address, document, second };
        result = BrowserAddress.Read(root, true, () => true);
        check(result.Reason == "controller_surface" && result.Decision == BrowserAddressDecision.ControllerAmbiguous
            && result.DocumentUrls == 2, "multiple documents do not override controller-valued chrome");
        second.Value = "https://safeharbor.8westit.com/portal/westy.php";
        check(BrowserAddress.Read(root, true, () => true).Decision == BrowserAddressDecision.ControllerDocument,
            "a controller among multiple visible documents remains excluded");
        second.Value = "https://other.example/"; address.Value = "https://example.com/";
        check(BrowserAddress.Read(root, true, () => true).Decision == BrowserAddressDecision.Address,
            "existing unique-address fallback for multiple ordinary documents is preserved");
        address.Value = "https://support.8westit.com/agent.php?id=4"; root.Children = new[] { address };
        check(BrowserAddress.Read(root, true, () => true).Reason == "controller_surface", "controller chrome without document authority remains excluded");
        address.Visible = false; root.Children = new[] { address, document };
        result = BrowserAddress.Read(root, true, () => true);
        check(result.Url == document.Value && result.ControllerKnownAddresses == 0, "hidden controller chrome is not collected");
        address.Visible = true;

        foreach (var role in new[] { "ControlType.Edit", "ControlType.ComboBox" })
        {
            address.Role = role; address.Id = "browser-search";
            root.Children = new[] { new Node { Role = "ControlType.ToolBar", Children = new[] { address } }, document };
            result = BrowserAddress.Read(root, true, () => true);
            check(result.Url == document.Value && result.ControllerToolbarAddresses == 1 && result.KnownAddressUrls == 0,
                "unfocused generic browser toolbar text is not document authority: " + role);
            address.HasKeyboardFocus = true;
            check(BrowserAddress.Read(root, true, () => true).Decision == BrowserAddressDecision.ControllerFocusedAddress,
                "focused controller-valued toolbar fallback remains excluded: " + role);
            address.HasKeyboardFocus = false;
        }
        foreach (var kind in new[] { "addressEditBox", "OmniboxViewViews" })
        {
            address.Id = kind == "addressEditBox" ? kind : "";
            address.ClassName = kind == "OmniboxViewViews" ? kind : "";
            root.Children = new[] { address, document };
            result = BrowserAddress.Read(root, true, () => true);
            check(result.Url == document.Value && result.KnownAddressUrls == 1
                && result.FirstControllerSource == (kind == "addressEditBox" ? BrowserAddressSource.AddressEditBox : BrowserAddressSource.OmniboxClass),
                "known browser chrome provenance stays distinguishable: " + kind);
        }

        var active = true;
        document.OnValueRead = () => active = false;
        root.Children = new[] { document, address };
        result = BrowserAddress.Read(root, true, () => active);
        check(result.Reason == "inactive" && !result.Complete && result.Url == null && result.DocumentUrls == 1,
            "Stop after partial document acquisition never produces authority");
        document.OnValueRead = () => Thread.Sleep(550);
        result = BrowserAddress.Read(root, true, () => true);
        check(result.Reason == "browser_origin_unavailable" && !result.Complete && result.Url == null
            && result.DocumentUrls == 1 && result.Decision == BrowserAddressDecision.Incomplete,
            "time truncation after one document never hides pending controller metadata");
        document.OnValueRead = null;
        root.Children = new[] { document, new Node { Children = Enumerable.Repeat<IBrowserAddressNode>(address, 250) } };
        result = BrowserAddress.Read(root, true, () => true);
        check(result.Reason == "browser_origin_unavailable" && !result.Complete && result.Url == null && result.DocumentUrls == 1,
            "node truncation after one document never asserts unique authority");

        const string marker = "must-not-leak-private-content";
        address.Value = "https://support.8westit.com/agent.php?secret=" + marker;
        root.Children = new[] { document, address };
        result = BrowserAddress.Read(root, true, () => true);
        var lines = new List<string>(); var previousSink = CompanionDiagnostics.Sink;
        try
        {
            CompanionDiagnostics.Sink = lines.Add;
            CompanionDiagnostics.RecordBrowserAddress(result, new string('a', 32), 123, 45, "chrome", true);
            check(lines.Count == 1 && lines[0].Contains("window=123 process_id=45 application=chrome foreground_match=true")
                && lines[0].Contains("decision=Document") && lines[0].Contains("first_controller_source=OmniboxClass"),
                "passive record joins observation and native target to exact metadata decision");
            CompanionDiagnostics.RecordBrowserAddress(result, marker, 456, 67, marker, false);
            check(lines[1].Contains("application=other foreground_match=false") && !lines[1].Contains(" observation="),
                "untrusted observation/application strings cannot enter browser diagnostics");
            check(lines.All(line => line.Length < 1024 && !line.Contains(marker) && !line.Contains("http")
                && !line.Contains("support.8westit.com") && !line.Contains("example.com")),
                "browser diagnostics contain no URLs, hosts or arbitrary values and remain bounded");
            CompanionDiagnostics.Record("observation", "recovered", new string('b', 32), status: 207);
            check(lines[2].EndsWith(" operation=observation reason=recovered task=" + new string('b', 32) + " http_status=207"),
                "existing companion diagnostic format is unchanged");
            CompanionDiagnostics.Sink = line => throw new InvalidOperationException(marker);
            CompanionDiagnostics.RecordBrowserAddress(result, null, 123, 45, "chrome", true);
            check(true, "diagnostic sink failure never interrupts an observation");
        }
        finally { CompanionDiagnostics.Sink = previousSink; }
    }
}

using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Linq;

namespace EightWest.Desktop
{
    // This seam reads only browser-owned chrome and top-level document metadata.
    // Never descend into a page: page controls can imitate an address-bar ID.
    public interface IBrowserAddressNode
    {
        string Role { get; }
        string Id { get; }
        string ClassName { get; }
        bool Visible { get; }
        bool HasKeyboardFocus { get; }
        string Value { get; }
        IEnumerable<IBrowserAddressNode> Children { get; }
    }

    internal enum BrowserAddressSource { None, Document, AddressEditBox, View1022, OmniboxClass, ToolbarEdit, ToolbarComboBox }
    internal enum BrowserAddressDecision { Unavailable, Inactive, Incomplete, ControllerDocument, ControllerFocusedAddress, ControllerAmbiguous, Document, Address }

    public sealed class BrowserAddress
    {
        public string Url { get; private set; }
        public string Origin { get; private set; }
        public string Reason { get; private set; }

        // Fixed classifications and counts only. No URL, title or page content
        // enters these facts, including on a refused or incomplete observation.
        internal bool Complete { get; private set; }
        internal int VisitedNodes { get; private set; }
        internal int DocumentUrls { get; private set; }
        internal int KnownAddressUrls { get; private set; }
        internal int ToolbarAddressUrls { get; private set; }
        internal int ControllerDocuments { get; private set; }
        internal int ControllerKnownAddresses { get; private set; }
        internal int ControllerToolbarAddresses { get; private set; }
        internal int FocusedControllerAddresses { get; private set; }
        internal BrowserAddressSource FirstControllerSource { get; private set; }
        internal int FirstControllerNode { get; private set; }
        internal BrowserAddressSource FirstFocusedControllerSource { get; private set; }
        internal int FirstFocusedControllerNode { get; private set; }
        internal BrowserAddressDecision Decision { get; private set; }

        private static bool ValidValue(string value)
            => value != null && value.Length <= 2048 && !value.Any(char.IsControl);
        private static string OriginOf(string value, bool general)
            // Chromium exposes its rendered NTP URL, which differs from the
            // virtual chrome://newtab/ shown by browser navigation chrome.
            => general && (value == "" || value == "about:blank" || value == "chrome://newtab/" || value == "edge://newtab/"
                || value == "chrome://new-tab-page/" || value == "chrome://new-tab-page-third-party/")
                ? "browser:blank" : general ? DesktopContract.BrowserOrigin(value) : DesktopContract.Origin(value);

        public static BrowserAddress Read(IBrowserAddressNode root, bool general, Func<bool> allowed)
        {
            var result = new BrowserAddress();
            var documents = new HashSet<string>(StringComparer.Ordinal);
            var addresses = new HashSet<string>(StringComparer.Ordinal);
            var knownAddresses = new HashSet<string>(StringComparer.Ordinal);
            var toolbarAddresses = new HashSet<string>(StringComparer.Ordinal);
            var queue = new Queue<Tuple<IBrowserAddressNode, bool>>();
            queue.Enqueue(Tuple.Create(root, false));
            var watch = Stopwatch.StartNew(); var visited = 0; var truncated = false;
            while (queue.Count > 0 && visited++ < 240 && watch.ElapsedMilliseconds < 500 && allowed())
            {
                var entry = queue.Dequeue(); var node = entry.Item1;
                if (!node.Visible) continue;
                var role = node.Role;
                if (role == "ControlType.Document")
                {
                    // Chromium's RootWebArea value is the actual document URL,
                    // including its scheme; the omnibox value may be elided or
                    // currently edited. Nested frames/page-authored IDs never enter.
                    if (node.Id == "RootWebArea")
                    {
                        var value = node.Value;
                        if (Add(documents, value, general) && DesktopContract.IsControllerUrl(value))
                            result.NoteController(BrowserAddressSource.Document, visited, false);
                    }
                    continue;
                }
                var toolbar = entry.Item2 || role == "ControlType.ToolBar";
                if (role == "ControlType.Edit" || role == "ControlType.ComboBox")
                {
                    var known = node.Id == "addressEditBox" || node.Id == "view_1022" || node.ClassName == "OmniboxViewViews";
                    if (known || toolbar)
                    {
                        var value = node.Value;
                        // An unrelated empty toolbar search field is not a new tab.
                        if ((known || !string.IsNullOrEmpty(value)) && Add(addresses, value, general))
                        {
                            (known ? knownAddresses : toolbarAddresses).Add(value);
                            if (DesktopContract.IsControllerUrl(value))
                            {
                                var source = node.Id == "addressEditBox" ? BrowserAddressSource.AddressEditBox
                                    : node.Id == "view_1022" ? BrowserAddressSource.View1022
                                    : known ? BrowserAddressSource.OmniboxClass
                                    : role == "ControlType.Edit" ? BrowserAddressSource.ToolbarEdit : BrowserAddressSource.ToolbarComboBox;
                                result.NoteController(source, visited, node.HasKeyboardFocus);
                            }
                        }
                    }
                }
                foreach (var child in node.Children)
                {
                    if (queue.Count + visited >= 240 || !allowed()) { truncated = true; break; }
                    queue.Enqueue(Tuple.Create(child, toolbar));
                }
            }
            result.VisitedNodes = Math.Min(visited, 240);
            result.DocumentUrls = documents.Count;
            result.KnownAddressUrls = knownAddresses.Count;
            result.ToolbarAddressUrls = toolbarAddresses.Count;
            if (!allowed()) return result.Refuse("inactive", BrowserAddressDecision.Inactive);
            if (truncated || queue.Count > 0) return result.Refuse("browser_origin_unavailable", BrowserAddressDecision.Incomplete);
            result.Complete = true;
            if (result.ControllerDocuments > 0)
                return result.Refuse("controller_surface", BrowserAddressDecision.ControllerDocument);
            // A focused controller address can be submitted with Enter even before
            // navigation changes the document. Unfocused chrome is not the page.
            if (result.FocusedControllerAddresses > 0)
                return result.Refuse("controller_surface", BrowserAddressDecision.ControllerFocusedAddress);
            if (documents.Count != 1 && result.ControllerKnownAddresses + result.ControllerToolbarAddresses > 0)
                return result.Refuse("controller_surface", BrowserAddressDecision.ControllerAmbiguous);
            // A single visible top-level document is authoritative over displayed
            // or edited omnibox text. Multiple browser surfaces require a unique
            // chrome address; never select an arbitrary frame or page title.
            var url = documents.Count == 1 ? documents.Single() : addresses.Count == 1 ? addresses.Single() : null;
            if (url == null) return result.Refuse("browser_origin_unavailable", BrowserAddressDecision.Unavailable);
            result.Url = url; result.Origin = OriginOf(url, general);
            result.Decision = documents.Count == 1 ? BrowserAddressDecision.Document : BrowserAddressDecision.Address;
            return result;
        }
        private BrowserAddress Refuse(string reason, BrowserAddressDecision decision)
        {
            Reason = reason; Decision = decision; return this;
        }
        private void NoteController(BrowserAddressSource source, int node, bool focused)
        {
            if (source == BrowserAddressSource.Document) ControllerDocuments++;
            else if (source == BrowserAddressSource.ToolbarEdit || source == BrowserAddressSource.ToolbarComboBox) ControllerToolbarAddresses++;
            else ControllerKnownAddresses++;
            if (FirstControllerSource == BrowserAddressSource.None) { FirstControllerSource = source; FirstControllerNode = node; }
            if (!focused) return;
            FocusedControllerAddresses++;
            if (FirstFocusedControllerSource == BrowserAddressSource.None) { FirstFocusedControllerSource = source; FirstFocusedControllerNode = node; }
        }
        private static bool Add(HashSet<string> values, string value, bool general)
        {
            if (!ValidValue(value) || OriginOf(value, general) == "") return false;
            values.Add(value); return true;
        }
    }
}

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
        string Value { get; }
        IEnumerable<IBrowserAddressNode> Children { get; }
    }

    public sealed class BrowserAddress
    {
        public string Url { get; private set; }
        public string Origin { get; private set; }
        public string Reason { get; private set; }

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
            var documents = new HashSet<string>(StringComparer.Ordinal);
            var addresses = new HashSet<string>(StringComparer.Ordinal);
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
                    if (node.Id == "RootWebArea") Add(documents, node.Value, general);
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
                        if (known || !string.IsNullOrEmpty(value)) Add(addresses, value, general);
                    }
                }
                foreach (var child in node.Children)
                {
                    if (queue.Count + visited >= 240 || !allowed()) { truncated = true; break; }
                    queue.Enqueue(Tuple.Create(child, toolbar));
                }
            }
            if (!allowed()) return new BrowserAddress { Reason = "inactive" };
            if (truncated || queue.Count > 0) return new BrowserAddress { Reason = "browser_origin_unavailable" };
            if (documents.Concat(addresses).Any(DesktopContract.IsControllerUrl))
                return new BrowserAddress { Reason = "controller_surface" };
            // A single visible top-level document is authoritative over displayed
            // or edited omnibox text. Multiple browser surfaces require a unique
            // chrome address; never select an arbitrary frame or page title.
            var url = documents.Count == 1 ? documents.Single() : addresses.Count == 1 ? addresses.Single() : null;
            return url == null ? new BrowserAddress { Reason = "browser_origin_unavailable" }
                : new BrowserAddress { Url = url, Origin = OriginOf(url, general) };
        }
        private static void Add(HashSet<string> values, string value, bool general)
        {
            if (ValidValue(value) && OriginOf(value, general) != "") values.Add(value);
        }
    }
}

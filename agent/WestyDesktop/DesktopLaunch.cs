using System;
using System.Collections.Generic;
using System.Linq;

namespace EightWest.Desktop
{
    internal static class DesktopLaunch
    {
        // Called only after the inventory-bound launch claim. Resolve a bare
        // executable from a matching live window's actual process image. Explicit
        // paths and unresolved/ambiguous names keep normal CreateProcess behavior.
        internal static string ResolveApplication(string application, DesktopWindowInventory inventory,
            Func<DesktopWindow, string> readExecutable)
        {
            if (!DesktopContract.IsApplication(application) || application.IndexOfAny(new[] { ':', '\\', '/' }) >= 0
                || inventory?.windows == null) return application;
            var name = application.Substring(0, application.Length - 4);
            var paths = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
            foreach (var window in inventory.windows)
            {
                if (window == null || !string.Equals(window.application, name, StringComparison.OrdinalIgnoreCase)) continue;
                var path = readExecutable(window);
                if (!DesktopContract.IsApplication(path) || path.IndexOfAny(new[] { ':', '\\', '/' }) < 0) continue;
                var basename = path.Substring(path.LastIndexOfAny(new[] { '\\', '/' }) + 1);
                if (string.Equals(basename, application, StringComparison.OrdinalIgnoreCase)) paths.Add(path);
            }
            return paths.Count == 1 ? paths.First() : application;
        }
    }
}

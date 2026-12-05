using System;
using System.IO;
using EightWest.Endpoint;
using System.Runtime.InteropServices;
using System.Text;
using System.Text.RegularExpressions;
using System.Xml;

namespace EightWest.Agent
{
    internal static class PackageCache
    {
        private const string UpgradeCode = "{7B3F2A14-9C6E-4D2B-AE51-8F0C2D6A1E90}";
        private static readonly Regex AttemptName = new Regex(@"\Amilepost-package-[0-9a-fA-F]{64}-[0-9a-fA-F]{32}\z");

        private static bool Same(string left, string right) =>
            left != null && right != null && string.Equals(left.TrimEnd('\\'), right.TrimEnd('\\'), StringComparison.OrdinalIgnoreCase);

        private static bool Attempt(string root, string path) => !string.IsNullOrEmpty(path)
            && Same(Path.GetDirectoryName(path), root) && AttemptName.IsMatch(Path.GetFileName(path));

        internal static void RequireMediaPath(string path)
        {
            if (string.IsNullOrEmpty(path) || path.Contains("\"") || !Same(path, Path.GetFullPath(path))
                || !string.Equals(Path.GetFileName(path), "download.msi", StringComparison.OrdinalIgnoreCase)
                || !Attempt(WindowsPackageUpdate.CacheRoot, Path.GetDirectoryName(path)))
                throw new ArgumentException("The installer path must be inside the verified package cache.");
        }

        internal static void DeleteAttempt(string directory)
        {
            if (directory == null) return;
            WindowsPackageUpdate.CheckCache();
            if (!Attempt(WindowsPackageUpdate.CacheRoot, directory)) throw new IOException("Unknown package directory.");
            try { RemoveEntry(directory); }
            catch (DirectoryNotFoundException) { }
            catch (FileNotFoundException) { }
        }

        internal static void RemoveEntry(string path)
        {
            // Open the entry itself. While walking children, this directory cannot be
            // replaced with a junction between the attribute check and enumeration.
            using (var pin = ModuleImage.OpenEntry(path, true, 0x81, 1))
            {
                var attr = ModuleImage.Inspect(pin).Attributes;
                if ((attr & FileAttributes.Directory) == 0)
                {
                    pin.Dispose();
                    File.Delete(path);
                    return;
                }
                if (MayEnter(attr))
                    foreach (var child in Directory.EnumerateFileSystemEntries(path)) RemoveEntry(child);
            }
            Directory.Delete(path, false);
        }

        internal static bool MayEnter(FileAttributes attributes) =>
            (attributes & (FileAttributes.Directory | FileAttributes.ReparsePoint)) == FileAttributes.Directory;

        internal static void Sweep(string root, string installSource, string repair, string current,
            string launched, bool taskActive, DateTime now)
        {
            if (string.IsNullOrEmpty(installSource)) return;
            foreach (var path in Directory.EnumerateDirectories(root))
            {
                if (!Attempt(root, path) || Same(path, installSource) ||
                    installSource?.StartsWith(path + "\\", StringComparison.OrdinalIgnoreCase) == true ||
                    Same(path, repair) || Same(path, current) || (taskActive && Same(path, launched))) continue;
                if (now - Directory.GetCreationTimeUtc(path) < TimeSpan.FromDays(1)) continue;
                RemoveEntry(path);
            }
        }

        internal static void SweepOldFiles(string directory, DateTime now)
        {
            foreach (var path in Directory.EnumerateFiles(directory))
            {
                var name = Path.GetFileName(path);
                if (!(name.Equals("run-update.cmd", StringComparison.OrdinalIgnoreCase) ||
                    name.Equals("upgrade-task.xml", StringComparison.OrdinalIgnoreCase) ||
                    name.Equals("self-heal-restart.cmd", StringComparison.OrdinalIgnoreCase) ||
                    (name.StartsWith("agent-", StringComparison.OrdinalIgnoreCase) && name.EndsWith(".msi", StringComparison.OrdinalIgnoreCase)))) continue;
                if ((File.GetAttributes(path) & FileAttributes.ReparsePoint) != 0 ||
                    now - File.GetLastWriteTimeUtc(path) < TimeSpan.FromDays(1)) continue;
                try
                {
                    using (var handle = ModuleImage.OpenEntry(path, false, 0x00010081, 0))
                    {
                        var file = ModuleImage.Inspect(handle);
                        var lastWrite = ((long)file.Write.dwHighDateTime << 32) | (uint)file.Write.dwLowDateTime;
                        if ((file.Attributes & (FileAttributes.Directory | FileAttributes.ReparsePoint)) != 0 ||
                            now - DateTime.FromFileTimeUtc(lastWrite) < TimeSpan.FromDays(1)) continue;
                        int remove = 1;
                        if (!SetFileInformationByHandle(handle, 4, ref remove, sizeof(int))) throw new IOException("Could not remove the old update file.");
                    }
                }
                catch (IOException) { }
            }
        }

        internal static void Daily(AgentState state, string current, bool awaitingInstaller)
        {
            RemoveFinishedTask(SystemTask.Heal);
            RemoveFinishedTask(SystemTask.Update);
            var now = DateTime.UtcNow;
            string source = InstallSource();
            if (source == null) return;
            if (Directory.Exists(WindowsPackageUpdate.CacheRoot))
            {
                WindowsPackageUpdate.CheckCache();
                Sweep(WindowsPackageUpdate.CacheRoot, source, state.RepairSourceDirectory, current,
                    state.LaunchedUpdateDirectory, awaitingInstaller, now);
            }
            var common = Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData);
            var vendor = Path.Combine(common, "8WestIT");
            var agent = Path.Combine(vendor, "Agent");
            var old = Path.Combine(agent, "update");
            if (Directory.Exists(old))
            {
                WindowsPackageUpdate.CheckDirectory(common, true);
                foreach (var path in new[] { vendor, agent, old }) WindowsPackageUpdate.CheckDirectory(path, false);
                SweepOldFiles(old, now);
            }
        }

        internal static void RemoveFinishedTask(string name, Func<string, TaskInfo> query = null, Func<string, bool> remove = null)
        {
            try
            {
                var task = (query ?? SystemTask.Query)(name);
                if (!task.Exists || !task.Idle || !task.SystemPrincipal || task.LastRunUtc.Year < 2000 || task.LastResult == 0x41303) return;
                if (IsOldTask(task.Definition) || (name == SystemTask.Heal && IsSelfHeal(task.Definition)))
                    (remove ?? SystemTask.TryDelete)(name);
            }
            catch { Log.Warn("Task Scheduler could not check the finished service task."); }
        }

        private static XmlNodeList Actions(string definition)
        {
            var xml = new XmlDocument { XmlResolver = null };
            xml.LoadXml(definition);
            var ns = new XmlNamespaceManager(xml.NameTable);
            ns.AddNamespace("t", "http://schemas.microsoft.com/windows/2004/02/mit/task");
            return xml.SelectNodes("/t:Task/t:Actions/*", ns);
        }

        internal static bool IsOldTask(string definition)
        {
            var actions = Actions(definition);
            var command = actions.Count == 1 && actions[0].LocalName == "Exec" ? actions[0]["Command"]?.InnerText : null;
            return string.Equals(Path.GetFileName(command), "cmd.exe", StringComparison.OrdinalIgnoreCase);
        }

        private static bool IsSelfHeal(string definition)
        {
            var actions = Actions(definition);
            bool Matches(XmlNode action, string argument) => action.LocalName == "Exec" &&
                string.Equals(action["Command"]?.InnerText, Path.Combine(Environment.SystemDirectory, "net.exe"), StringComparison.OrdinalIgnoreCase) &&
                action["Arguments"]?.InnerText == argument + " " + Program.ServiceName;
            return actions.Count == 2 && Matches(actions[0], "stop") && Matches(actions[1], "start");
        }

        // Multiple products or a source we cannot resolve leave the whole cache intact.
        private static string InstallSource()
        {
            var product = new StringBuilder(39);
            if (MsiEnumRelatedProducts(UpgradeCode, 0, 0, product) != 0) return null;
            if (MsiEnumRelatedProducts(UpgradeCode, 0, 1, new StringBuilder(39)) != 259) return null;
            var source = new StringBuilder(32768);
            uint size = (uint)source.Capacity;
            if (MsiGetProductInfoEx(product.ToString(), null, 4, "InstallSource", source, ref size) != 0 || size == 0) return null;
            var longPath = new StringBuilder(32768);
            var length = GetLongPathName(source.ToString(), longPath, (uint)longPath.Capacity);
            if (length == 0 || length >= longPath.Capacity) return null;
            var path = Path.GetFullPath(longPath.ToString());
            if (!Directory.Exists(path)) return null;
            for (var dir = new DirectoryInfo(path); dir != null; dir = dir.Parent)
                if ((dir.Attributes & FileAttributes.ReparsePoint) != 0) return null;
            return path;
        }

        [DllImport("kernel32.dll", SetLastError = true)] private static extern bool SetFileInformationByHandle(Microsoft.Win32.SafeHandles.SafeFileHandle handle, int infoClass, ref int info, int size);
        [DllImport("msi.dll", CharSet = CharSet.Unicode)] private static extern uint MsiEnumRelatedProducts(string upgrade, uint reserved, uint index, StringBuilder product);
        [DllImport("msi.dll", CharSet = CharSet.Unicode)] private static extern uint MsiGetProductInfoEx(string product, string sid, uint context, string property, StringBuilder value, ref uint size);
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode)] private static extern uint GetLongPathName(string path, StringBuilder result, uint size);
    }
}

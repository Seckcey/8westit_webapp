using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Security.AccessControl;
using System.Security.Principal;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Endpoint
{
    internal sealed class ModuleFailure : IOException
    {
        internal readonly int RetryAfter;
        internal readonly bool LocalDamage;
        internal ModuleFailure(string slug, int retryAfter = 0) : base(slug) { RetryAfter = retryAfter; }
        internal ModuleFailure(string slug, Exception cause) : base(slug, cause) { }
        internal ModuleFailure(InvalidDataException localDamage) : base(localDamage.Message, localDamage) { LocalDamage = true; }
    }

    internal sealed class ModuleDirectories : IDisposable
    {
        internal readonly List<SafeFileHandle> Handles = new List<SafeFileHandle>();
        public void Dispose()
        {
            for (int i = Handles.Count - 1; i >= 0; i--) Handles[i].Dispose();
            Handles.Clear();
        }
    }

    internal sealed class ModuleStore
    {
        internal readonly string Install, Root;
        private readonly string vendor, fixtureOwner;
        private const uint Mutation = (uint)(FileSystemRights.Write | FileSystemRights.Delete |
            FileSystemRights.DeleteSubdirectoriesAndFiles | FileSystemRights.ChangePermissions | FileSystemRights.TakeOwnership)
            | 0x10000000u | 0x40000000u;
        internal ModuleStore(string install, string fixtureOwner = null)
        {
            Install = Path.GetFullPath(install).TrimEnd(Path.DirectorySeparatorChar);
            vendor = Directory.GetParent(Install).FullName;
            Root = Path.Combine(Install, "modules");
            this.fixtureOwner = fixtureOwner;
        }
        internal static bool MachineOwner(string sid) => string.Equals(sid, "S-1-5-18", StringComparison.OrdinalIgnoreCase)
            || string.Equals(sid, "S-1-5-32-544", StringComparison.OrdinalIgnoreCase)
            || string.Equals(sid, "S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464", StringComparison.OrdinalIgnoreCase);
        private bool Trusted(SecurityIdentifier sid) => sid != null && (MachineOwner(sid.Value) || sid.Value == fixtureOwner);
        private void CheckSecurity(RawSecurityDescriptor raw)
        {
            if (!Trusted(raw.Owner) || raw.DiscretionaryAcl == null) throw new ModuleFailure("store_acl");
            foreach (GenericAce ace in raw.DiscretionaryAcl)
            {
                if (!(ace is QualifiedAce rule)) throw new ModuleFailure("store_acl");
                if (rule.AceQualifier != AceQualifier.AccessAllowed || Trusted(rule.SecurityIdentifier)) continue;
                // An inherited CREATOR OWNER placeholder is substituted with the actual owner
                // when the service creates a child. Every existing child gets its own ACL check.
                if ((ace.AceFlags & AceFlags.InheritOnly) != 0 && rule.SecurityIdentifier.Value == "S-1-3-0") continue;
                if ((unchecked((uint)rule.AccessMask) & Mutation) != 0) throw new ModuleFailure("store_acl");
            }
        }
        internal bool Contains(string path) => Path.GetFullPath(path).StartsWith(Root + Path.DirectorySeparatorChar, StringComparison.OrdinalIgnoreCase);
        internal ModuleDirectories OpenTree(string directory, bool create)
        {
            directory = Path.GetFullPath(directory);
            if (!string.Equals(directory, Root, StringComparison.OrdinalIgnoreCase) && !Contains(directory))
                throw new ModuleFailure("store_acl");
            return HoldPath(directory, create);
        }

        private ModuleDirectories HoldPath(string directory, bool create)
        {
            var held = new ModuleDirectories();
            try
            {
                var components = new Stack<string>();
                for (var d = new DirectoryInfo(directory); d != null; d = d.Parent) components.Push(d.FullName);
                bool strict = false;
                while (components.Count != 0)
                {
                    var path = components.Pop();
                    if (string.Equals(path, vendor, StringComparison.OrdinalIgnoreCase)) strict = true;
                    SafeFileHandle handle;
                    try { handle = ModuleImage.HoldDirectory(path, strict); }
                    catch (IOException e) when ((e is FileNotFoundException || e is DirectoryNotFoundException)
                        && create && (path == Root || Contains(path)))
                    {
                        // Only the immediate child of the held and trusted parent can be created.
                        Directory.CreateDirectory(path);
                        handle = ModuleImage.HoldDirectory(path, strict);
                    }
                    held.Handles.Add(handle);
                    if (strict) CheckSecurity(ModuleImage.ReadSecurity(handle));
                }
                return held;
            }
            catch (FileNotFoundException) { held.Dispose(); throw; }
            catch (DirectoryNotFoundException) { held.Dispose(); throw; }
            catch (Exception error) { held.Dispose(); throw new ModuleFailure("store_acl", error); }
        }

        internal ModuleDirectories Open(ModulePin pin, bool create)
        {
            string final = pin.StorePath(Install);
            var held = OpenTree(Path.GetDirectoryName(final), create);
            try
            {
                foreach (var path in Directory.EnumerateFileSystemEntries(Path.GetDirectoryName(final)))
                {
                    bool partial = string.Equals(path, final + ".part", StringComparison.OrdinalIgnoreCase);
                    if (!partial && !string.Equals(path, final, StringComparison.OrdinalIgnoreCase)) throw new ModuleFailure("store_content");
                    var attrs = File.GetAttributes(path);
                    if ((attrs & (FileAttributes.ReparsePoint | FileAttributes.Directory | FileAttributes.Device)) != 0)
                        throw new ModuleFailure(partial ? "range" : "store_acl");
                    using (var file = ModuleImage.OpenEntry(path, false, (uint)FileSystemRights.ReadPermissions, 7))
                    {
                        var info = ModuleImage.Inspect(file);
                        if ((info.Attributes & (FileAttributes.ReparsePoint | FileAttributes.Directory | FileAttributes.Device)) != 0
                            || (partial && info.Links != 1)) throw new ModuleFailure(partial ? "range" : "store_acl");
                        CheckSecurity(ModuleImage.ReadSecurity(file));
                    }
                }
                return held;
            }
            catch (ModuleFailure) { held.Dispose(); throw; }
            catch (Exception error) { held.Dispose(); throw new ModuleFailure("store_acl", error); }
        }
        internal string Resolve(ModulePin own, string bundled)
        {
            var path = own.StorePath(Install);
            try
            {
                if (File.Exists(path)) using (HoldLaunch(own, path)) return path;
            }
            catch (IOException) { }
            catch (UnauthorizedAccessException) { }
            catch (System.Security.SecurityException) { }
            // The runtime lock handles the bundled image, including the existing missing-file path.
            return bundled;
        }
        internal static bool IsQuarantined(FileSecurity acl) => IsQuarantined(new RawSecurityDescriptor(acl.GetSecurityDescriptorBinaryForm(), 0));
        private static bool IsQuarantined(RawSecurityDescriptor acl) =>
            acl.DiscretionaryAcl.OfType<QualifiedAce>().Any(rule => !rule.IsInherited &&
                rule.SecurityIdentifier.Value == "S-1-1-0" && rule.AceQualifier == AceQualifier.AccessDenied &&
                (rule.AccessMask & (int)FileSystemRights.ExecuteFile) != 0);
        internal ModuleDirectories HoldLaunch(ModulePin pin, string path)
        {
            if (string.Equals(path, pin.BundledPath(Install), StringComparison.OrdinalIgnoreCase)) return null;
            if (!string.Equals(path, pin.StorePath(Install), StringComparison.OrdinalIgnoreCase)) throw new ModuleFailure("store_acl");
            var held = Open(pin, false);
            try
            {
                var file = ModuleImage.OpenEntry(path, false, (uint)FileSystemRights.Read, (uint)FileShare.Read);
                held.Handles.Add(file);
                var acl = ModuleImage.ReadSecurity(file);
                CheckSecurity(acl);
                if ((ModuleImage.Inspect(file).Attributes & (FileAttributes.ReparsePoint | FileAttributes.Directory | FileAttributes.Device)) != 0 ||
                    IsQuarantined(acl)) throw new ModuleFailure("store_acl");
                return held;
            }
            catch { held.Dispose(); throw; }
        }
        internal ModuleDirectories HoldBundled(ModulePin pin)
        {
            var path = pin.BundledPath(Install);
            var held = HoldPath(Path.GetDirectoryName(path), false);
            try
            {
                using (var file = ModuleImage.OpenEntry(path, false, (uint)FileSystemRights.ReadPermissions, 7))
                    CheckSecurity(ModuleImage.ReadSecurity(file));
                return held;
            }
            catch (Exception e) { held.Dispose(); throw new ModuleFailure("store_acl", e); }
        }

        // Only fixed pin paths and direct children enumerated beneath held directories enter here.
        internal void RemoveEntry(string path)
        {
            if (!Contains(path)) throw new ModuleFailure("store_acl");
            using (OpenTree(Path.GetDirectoryName(path), false))
            {
                FileAttributes attrs;
                try { attrs = File.GetAttributes(path); }
                catch (FileNotFoundException) { return; }
                catch (DirectoryNotFoundException) { return; }
                if ((attrs & FileAttributes.Directory) == 0) { File.Delete(path); return; }
                if ((attrs & FileAttributes.ReparsePoint) == 0)
                    using (OpenTree(path, false))
                        foreach (string child in Directory.EnumerateFileSystemEntries(path)) RemoveEntry(child);
                Directory.Delete(path, false);
            }
        }
    }
}

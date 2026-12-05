using System;
using System.Collections;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using EightWest.Endpoint;
using System.Net;
using System.Runtime.InteropServices;
using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;
using System.Web.Script.Serialization;

namespace EightWest.Agent
{
    /// <summary>Windows package media only. No enrollment, job, entitlement or runtime execution changes.</summary>
    public static class WindowsPackageUpdate
    {
        private const long MaximumBytes = 536870912;
        private static readonly string[] FeatureHashes = { "agent_exe_sha256", "companion_exe_sha256", "executor_sha256", "source_inventory_sha256" };
        private static readonly string[] PayloadFields = { "module", "filename", "bytes", "sha256" };
        private static readonly SecurityIdentifier SystemSid = new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null);
        private static readonly SecurityIdentifier AdminSid = new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null);
        private static readonly SecurityIdentifier CreatorSid = new SecurityIdentifier(WellKnownSidType.CreatorOwnerSid, null);

        private static Dictionary<string, object> Object(Dictionary<string, object> d, string key)
        { return d.TryGetValue(key, out var v) && v is Dictionary<string, object> result ? result : throw new InvalidDataException("package_shape"); }
        private static string Text(Dictionary<string, object> d, string key)
        { return d.TryGetValue(key, out var v) && v is string s ? s : throw new InvalidDataException("package_shape"); }
        private static IList List(Dictionary<string, object> d, string key)
        { return d.TryGetValue(key, out var v) && v is IList result ? result : throw new InvalidDataException("package_shape"); }
        private static long Size(Dictionary<string, object> d, string key)
        {
            if (!d.TryGetValue(key, out var v) || !(v is int || v is long)) throw new InvalidDataException("package_size");
            var size = Convert.ToInt64(v);
            return size > 0 && size <= MaximumBytes ? size : throw new InvalidDataException("package_size");
        }
        private static bool Digest(string value) => Regex.IsMatch(value, "\\A[a-f0-9]{64}\\z");
        private static void Require(bool condition) { if (!condition) throw new InvalidDataException("package_verification"); }
        private static void Require(bool condition, string reason) { if (!condition) throw new UpdateFailure(reason); }
        private static void Exact(Dictionary<string,object> value, params string[] keys)
            => Require(value != null && value.Count == keys.Length && keys.All(value.ContainsKey));
        internal static bool Core(Dictionary<string,object> directive) =>
            directive != null && directive.TryGetValue("package", out var package) && package is Dictionary<string,object> p
            && p.TryGetValue("schema", out var schema) && schema as string == "milepost.windows-packages.v2";
        internal static ModulePin[] CoreModules(Dictionary<string,object> directive, string portal)
        {
            Validate(directive, portal);
            Require(Core(directive));
            return ReadModules(List(Object(directive, "package"), "modules"));
        }
        private static ModulePin[] ReadModules(IList modules)
        {
            Require(modules.Count == ModulePins.Current.Count);
            var result = new List<ModulePin>();
            foreach (var entry in modules)
            {
                var m = entry as Dictionary<string,object>;
                Exact(m, "name", "version", "bytes", "sha256");
                var pin = ModulePins.FromDirective(Text(m,"name"), Text(m,"version"), Size(m,"bytes"), Text(m,"sha256"));
                Require(!result.Any(other => other.Name == pin.Name));
                result.Add(pin);
            }
            return ModulePins.Current.Select(own => result.Single(pin => own.Name == pin.Name)).ToArray();
        }
        private static readonly string[] CoreHashes = { "agent_exe_sha256", "companion_exe_sha256", "source_inventory_sha256" };
        private static void CheckCoreFeatures(Dictionary<string,object> f)
        {
            Exact(f, "included", CoreHashes[0], CoreHashes[1], CoreHashes[2]);
            Require(List(f,"included").Cast<object>().SequenceEqual(new object[] { "agent", "companion", "remote" }));
            foreach (var field in CoreHashes) Require(Digest(Text(f, field)));
        }
        private static void CheckAuthenticodePolicy(Dictionary<string,object> directive)
        {
            var auth = Object(directive,"authenticode");
            Require(auth.TryGetValue("required", out var required) && required is bool && (bool)required
                && !string.IsNullOrWhiteSpace(Text(auth,"expected_publisher")));
            var thumbs = List(auth,"allowed_thumbprints"); Require(thumbs.Count > 0);
            foreach (var thumb in thumbs) Require(thumb is string s && Regex.IsMatch(s,"\\A[A-F0-9]{40}\\z"));
        }
        private static string Url(string portal, Dictionary<string, object> p, string module)
        { return portal.TrimEnd('/') + "/api/agent_update.php?catalog=" + Text(p,"catalog_sha256") + "&layout=" + Text(p,"layout") + "&variant=" + Text(p,"variant") + "&module=" + module; }

        /// <summary>Pure validation. There is no fallback from a malformed package to a single-MSI launch.</summary>
        public static bool IsValid(Dictionary<string, object> directive, string portal)
        {
            try { Validate(directive, portal); return true; } catch { return false; }
        }
        private static void Validate(Dictionary<string, object> directive, string portal)
        {
            Require(Uri.TryCreate(portal, UriKind.Absolute, out var origin) && origin.Scheme == "https"
                && origin.UserInfo == "" && origin.Query == "" && origin.Fragment == "");
            var p = Object(directive,"package");
            if (Core(directive))
            {
                Exact(p, "schema", "layout", "variant", "catalog_sha256", "source_commit", "features", "versions", "bytes", "modules", "payloads");
                Require(Text(p,"layout") == "core" && Text(p,"variant") == "core" && Text(directive,"variant") == "core"
                    && Digest(Text(p,"catalog_sha256")) && Digest(Text(directive,"sha256"))
                    && Regex.IsMatch(Text(p,"source_commit"), @"\A[a-f0-9]{40}\z")
                    && Text(directive,"url") == Url(portal,p,"core") && Size(p,"bytes") < 60000000 && List(p,"payloads").Count == 0);
                var v = Object(p,"versions"); Exact(v,"agent","msi","companion");
                foreach (var field in new[] { "agent", "companion" }) Require(Regex.IsMatch(Text(v,field), @"\A[0-9]+\.[0-9]+\.[0-9]+\z"));
                Require(Text(v,"agent") == Text(directive,"target_version") && Text(v,"msi") == Text(v,"agent") + ".0"
                    && Version.Parse(Text(v,"agent")) >= new Version(1,26,19));
                CheckCoreFeatures(Object(p,"features")); ReadModules(List(p,"modules")); CheckAuthenticodePolicy(directive);
                return;
            }
            Require(Text(p,"schema") == "milepost.windows-packages.v1" && Digest(Text(p,"catalog_sha256"))
                && Regex.IsMatch(Text(p,"source_commit"), "\\A[a-f0-9]{40}\\z") && Digest(Text(directive,"sha256")));
            var layout = Text(p,"layout"); var variant = Text(p,"variant");
            Require((layout == "modular" || layout == "embedded") && (variant == "lite" || variant == "full")
                && Text(directive,"variant") == variant && Text(directive,"url") == Url(portal,p,"core"));
            var size = Size(p,"bytes"); Require(layout != "modular" || size < 25000000);
            var versions = Object(p,"versions");
            foreach (var name in new[] { "agent", "companion", "executor" }) Require(Regex.IsMatch(Text(versions,name), "\\A[0-9]+\\.[0-9]+\\.[0-9]+\\z"));
            Require(Text(versions,"agent") == Text(directive,"target_version") && Text(versions,"msi") == Text(versions,"agent") + ".0"
                && Version.Parse(Text(versions,"agent")) >= new Version(1,26,19));
            var features = Object(p,"features"); var included = List(features,"included");
            Require(included.Count == 3 && Equals(included[0],"agent") && Equals(included[1],"westy") && Equals(included[2],"execution"));
            foreach (var name in FeatureHashes) Require(Digest(Text(features,name)));
            CheckAuthenticodePolicy(directive);
            var payloads = List(p,"payloads"); var count = layout == "embedded" ? 0 : variant == "full" ? 2 : 1;
            Require(payloads.Count == count);
            for (var i=0; i<count; i++) {
                var a = payloads[i] as Dictionary<string,object>; Require(a != null);
                var name = i == 0 ? "execution" : "remote";
                Require(Text(a,"module") == name && Text(a,"filename") == "milepost-" + name + ".cab"
                    && Digest(Text(a,"sha256")) && Text(a,"url") == Url(portal,p,name)); Size(a,"bytes");
            }
        }

        internal static string CacheRoot => Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "8WestIT", "InstallerCache");

        internal static void CheckCache()
        {
            var root = new DirectoryInfo(CacheRoot);
            CheckDirectory(root.Parent.Parent.FullName, true);
            CheckDirectory(root.Parent.FullName, false);
            CheckDirectory(root.FullName, false);
        }

        internal static string Prepare(Dictionary<string, object> directive, string portal, string bearer,
            CancellationToken stop, Action<string> created)
        {
            Validate(directive, portal);
            stop.ThrowIfCancellationRequested();
            var p = Object(directive,"package");
            var root = CacheRoot;
            PrepareCache(root);
            var payloads = List(p, "payloads").Cast<Dictionary<string,object>>().ToArray();
            var total = checked(Size(p, "bytes") + payloads.Sum(a => Size(a, "bytes")));
            Require(new DriveInfo(Path.GetPathRoot(root)).AvailableFreeSpace >= checked(2 * total + 200L * 1024 * 1024),
                "There is not enough disk space for the update.");
            var directory = Path.Combine(root, "milepost-package-" + Text(p, "catalog_sha256") + "-" + Guid.NewGuid().ToString("N"));
            if (Directory.Exists(directory) || File.Exists(directory)) throw new IOException("Package directory already exists.");
            Directory.CreateDirectory(directory, NewAcl());
            created(directory);
            CheckDirectory(directory, false);
            var msi = Path.Combine(directory, "download.msi");
            using (var deadline = CancellationTokenSource.CreateLinkedTokenSource(stop))
            {
                deadline.CancelAfter(TimeSpan.FromMinutes(45));
                Download(Text(directive, "url"), bearer, msi, Size(p, "bytes"), Text(directive, "sha256"), deadline.Token);
                VerifySignature(msi, Object(directive, "authenticode"));
                VerifySeal(msi, p);
                foreach (var a in payloads)
                    Download(Text(a, "url"), bearer, Path.Combine(directory, Text(a, "filename")), Size(a, "bytes"), Text(a, "sha256"), deadline.Token);
                deadline.Token.ThrowIfCancellationRequested();
            }
            return msi;
        }

        internal static void PrepareCache(string root, Action<string, bool> check = null, Action<string> protectParent = null,
            Action<string> create = null)
        {
            check = check ?? CheckDirectory;
            create = create ?? (path => Directory.CreateDirectory(path, NewAcl()));
            var vendor = Directory.GetParent(root);
            try
            {
                check(vendor.Parent.FullName, true);
                if (!vendor.Exists) create(vendor.FullName);
                check(vendor.FullName, true);
                // Check the original entry before changing permissions on a legacy parent.
                bool replace = false;
                bool missing = false;
                try
                {
                    using (var entry = ModuleImage.OpenEntry(root, true, 0x81, 1))
                    {
                        var attributes = ModuleImage.Inspect(entry).Attributes;
                        if ((attributes & FileAttributes.Directory) == 0) throw new IOException();
                        if ((attributes & FileAttributes.ReparsePoint) != 0) replace = true;
                        else
                        {
                            try { check(root, false); }
                            catch (UpdateFailure) { replace = true; }
                            catch (UnauthorizedAccessException) { replace = true; }
                        }
                    }
                }
                catch (FileNotFoundException) { missing = true; }
                catch (DirectoryNotFoundException) { missing = true; }
                catch (UnauthorizedAccessException) { replace = true; }
                catch (IOException ex) when (ex.InnerException is System.ComponentModel.Win32Exception native && native.NativeErrorCode == 5)
                { replace = true; }

                try { check(vendor.FullName, false); }
                catch (UpdateFailure)
                {
                    (protectParent ?? ProtectVendor)(vendor.FullName);
                    check(vendor.FullName, false);
                }
                if (replace) Directory.Move(root, root + ".untrusted-" + Guid.NewGuid().ToString("N"));
                if (replace || missing) create(root);
                check(root, false);
                if (replace) Log.Info("The unprotected installer cache was moved aside and a protected cache was created.");
            }
            catch (Exception) { throw new UpdateFailure(UpdateFailure.Cache); }
        }

        private static void ProtectVendor(string path)
        {
            // SetSecurityInfo on a MAXIMUM_ALLOWED handle changes this directory only.
            using (var parent = ModuleImage.OpenEntry(path, true, 0x02000000, 1))
            {
                Require(PackageCache.MayEnter(ModuleImage.Inspect(parent).Attributes), UpdateFailure.Cache);
                var original = ModuleImage.ReadSecurity(parent);
                var bytes = new byte[original.BinaryLength];
                original.GetBinaryForm(bytes, 0);
                var current = new DirectorySecurity();
                current.SetSecurityDescriptorBinaryForm(bytes);
                CheckDirectoryAccess(current, true);
                var descriptor = new RawSecurityDescriptor(NewAcl().GetSecurityDescriptorBinaryForm(), 0);
                var dacl = new byte[descriptor.DiscretionaryAcl.BinaryLength];
                descriptor.DiscretionaryAcl.GetBinaryForm(dacl, 0);
                const uint protectedDacl = 0x80000004;
                Require(SetSecurityInfo(parent, 1, protectedDacl, IntPtr.Zero, IntPtr.Zero, dacl, IntPtr.Zero) == 0, UpdateFailure.Cache);
            }
        }

        [DllImport("advapi32.dll")]
        private static extern uint SetSecurityInfo(Microsoft.Win32.SafeHandles.SafeFileHandle handle, int type, uint information,
            IntPtr owner, IntPtr group, byte[] dacl, IntPtr sacl);

        internal static FileStream HoldFile(string path)
        {
            var handle = ModuleImage.OpenEntry(path, false, 0x80000000, 1);
            try
            {
                var file = ModuleImage.Inspect(handle);
                Require((file.Attributes & (FileAttributes.Directory | FileAttributes.ReparsePoint)) == 0 && file.Links == 1, UpdateFailure.Cache);
                return new FileStream(handle, FileAccess.Read);
            }
            catch { handle.Dispose(); throw; }
        }

        internal static void WithVerifiedMedia(Dictionary<string, object> directive, string msi, Action launch)
        {
            PackageCache.RequireMediaPath(msi);
            CheckCache();
            CheckDirectory(Path.GetDirectoryName(msi), false);
            var p = Object(directive, "package");
            var files = new List<IDisposable>();
            try
            {
                files.Add(ModuleImage.HoldDirectory(CacheRoot, true));
                files.Add(ModuleImage.HoldDirectory(Path.GetDirectoryName(msi), true));
                files.Add(HoldFile(msi));
                VerifyBytes(msi, Size(p, "bytes"), Text(directive, "sha256"));
                VerifySignature(msi, Object(directive, "authenticode"));
                VerifySeal(msi, p);
                foreach (Dictionary<string,object> a in List(p, "payloads"))
                {
                    var cab = Path.Combine(Path.GetDirectoryName(msi), Text(a, "filename"));
                    files.Add(HoldFile(cab));
                    VerifyBytes(cab, Size(a, "bytes"), Text(a, "sha256"));
                }
                launch();
            }
            finally { foreach (var file in files) file.Dispose(); }
        }

        internal static DirectorySecurity NewAcl()
        {
            var acl = new DirectorySecurity(); acl.SetOwner(SystemSid); acl.SetAccessRuleProtection(true,false);
            foreach (var sid in new[] { SystemSid, AdminSid }) acl.AddAccessRule(new FileSystemAccessRule(sid,FileSystemRights.FullControl,
                InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit,PropagationFlags.None,AccessControlType.Allow));
            return acl;
        }
        internal static void CheckDirectory(string path, bool sharedParent)
        {
            var d = new DirectoryInfo(path); Require(d.Exists && (d.Attributes & FileAttributes.ReparsePoint) == 0, UpdateFailure.Cache);
            for (var ancestor=d.Parent; ancestor!=null; ancestor=ancestor.Parent) Require((ancestor.Attributes & FileAttributes.ReparsePoint) == 0, UpdateFailure.Cache);
            CheckDirectoryAccess(d.GetAccessControl(), sharedParent);
        }
        internal static void CheckDirectoryAccess(DirectorySecurity acl, bool sharedParent)
        {
            var owner = (SecurityIdentifier)acl.GetOwner(typeof(SecurityIdentifier));
            Require(SystemSid.Equals(owner) || AdminSid.Equals(owner), UpdateFailure.Cache);
            Require(new RawSecurityDescriptor(acl.GetSecurityDescriptorBinaryForm(), 0).DiscretionaryAcl != null, UpdateFailure.Cache);
            long mutation = (long)(FileSystemRights.Delete | FileSystemRights.DeleteSubdirectoriesAndFiles | FileSystemRights.ChangePermissions | FileSystemRights.TakeOwnership) | 0x10000000;
            if (!sharedParent) mutation |= (long)FileSystemRights.Write | 0x40000000;
            foreach (FileSystemAccessRule rule in acl.GetAccessRules(true,true,typeof(SecurityIdentifier))) {
                if (rule.AccessControlType != AccessControlType.Allow) continue;
                var sid = (SecurityIdentifier)rule.IdentityReference;
                if (sid.Equals(SystemSid) || sid.Equals(AdminSid) || sid.Equals(CreatorSid)) continue;
                bool applies = (rule.PropagationFlags & PropagationFlags.InheritOnly) == 0;
                bool propagates = rule.InheritanceFlags != InheritanceFlags.None;
                Require(!(applies || propagates) || ((long)rule.FileSystemRights & mutation) == 0, UpdateFailure.Cache);
            }
        }
        private static void Download(string url, string bearer, string path, long expectedSize, string digest, CancellationToken stop)
        {
            ServicePointManager.SecurityProtocol |= SecurityProtocolType.Tls12;
            var request = (HttpWebRequest)WebRequest.Create(url);
            request.Method="GET"; request.AllowAutoRedirect=false; request.Timeout=120000; request.ReadWriteTimeout=120000;
            request.UserAgent="EightWestAgent/" + Worker.Version;
            request.Headers["Authorization"]="Bearer " + bearer;
            stop.ThrowIfCancellationRequested();
            using (stop.Register(request.Abort))
            using (var response=(HttpWebResponse)request.GetResponse()) {
                Require(response.StatusCode == HttpStatusCode.OK, "The portal refused the package download.");
                Require(response.ContentLength < 0 || response.ContentLength == expectedSize, UpdateFailure.Bytes);
                using (var input=response.GetResponseStream())
                using (var output=new FileStream(path,FileMode.CreateNew,FileAccess.Write,FileShare.None))
                    CopyDownload(input, output, expectedSize, stop);
            }
            VerifyBytes(path,expectedSize,digest);
        }

        internal static void CopyDownload(Stream input, Stream output, long expectedSize, CancellationToken stop)
        {
            Require(input != null, "The portal returned an empty download.");
            var buffer = new byte[65536];
            long total = 0;
            int read;
            while ((read = input.Read(buffer, 0, buffer.Length)) > 0)
            {
                stop.ThrowIfCancellationRequested();
                total += read;
                Require(total <= expectedSize, UpdateFailure.Bytes);
                output.Write(buffer, 0, read);
            }
            Require(total == expectedSize, UpdateFailure.Bytes);
        }
        internal static void VerifyBytes(string path, long size, string expected)
        {
            Require((File.GetAttributes(path) & FileAttributes.ReparsePoint)==0, UpdateFailure.Cache);
            using (var input=new FileStream(path,FileMode.Open,FileAccess.Read,FileShare.Read))
            using (var hash=SHA256.Create()) Require(input.Length==size && BitConverter.ToString(hash.ComputeHash(input)).Replace("-","").ToLowerInvariant()==expected, UpdateFailure.Bytes);
        }
        internal static void VerifyCoreSeal(Dictionary<string,object> p, Func<string,string> property)
        {
            var json = new JavaScriptSerializer { MaxJsonLength = 65536 };
            Require(property("MP_PACKAGE_SOURCE") == Text(p,"source_commit") && property("MP_PACKAGE_LAYOUT") == "core-v2");
            var versions = json.Deserialize<Dictionary<string,object>>(property("MP_PACKAGE_VERSIONS"));
            Exact(versions,"agent","msi","companion");
            Require(property("ProductVersion") == Text(versions,"msi"));
            foreach (var key in versions.Keys) Require(Text(versions,key) == Text(Object(p,"versions"),key));
            var features = json.Deserialize<Dictionary<string,object>>(property("MP_PACKAGE_FEATURES"));
            CheckCoreFeatures(features);
            foreach (var key in CoreHashes) Require(Text(features,key) == Text(Object(p,"features"),key));
            var payloads = json.DeserializeObject(property("MP_PACKAGE_PAYLOADS")) as IList;
            Require(payloads != null && payloads.Count == 0);
            var modules = json.DeserializeObject(property("MP_PACKAGE_MODULES")) as IList;
            Require(modules != null);
            var actual = ReadModules(modules);
            var expected = ReadModules(List(p,"modules"));
            for (int i = 0; i < actual.Length; i++)
                Require(actual[i].Version == expected[i].Version && actual[i].SameContent(expected[i]));
        }
        private static void VerifySeal(string msi, Dictionary<string,object> p)
        {
            try { CheckSeal(msi, p); }
            catch (Exception) { throw new UpdateFailure("The package seal differs from the update offer or could not be read."); }
        }
        private static void CheckSeal(string msi, Dictionary<string,object> p)
        {
            if (Text(p,"schema") == "milepost.windows-packages.v2")
            {
                VerifyCoreSeal(p, name => Property(msi,name));
                return;
            }
            Require(Property(msi,"MP_PACKAGE_SOURCE")==Text(p,"source_commit"));
            var json=new JavaScriptSerializer { MaxJsonLength=65536 };
            var versions=json.Deserialize<Dictionary<string,object>>(Property(msi,"MP_PACKAGE_VERSIONS"));
            foreach(var name in new[] { "agent", "msi", "companion", "executor" }) Require(Text(versions,name)==Text(Object(p,"versions"),name));
            Require(Property(msi,"ProductVersion")==Text(versions,"msi")
                && Property(msi,"MP_PACKAGE_LAYOUT")== (Text(p,"layout")=="modular" ? "modular-v1" : "embedded"));
            var payloads=json.DeserializeObject(Property(msi,"MP_PACKAGE_PAYLOADS")) as IList;
            var expected=List(p,"payloads"); Require(payloads!=null && payloads.Count==expected.Count);
            for(var i=0;i<expected.Count;i++) {
                var a=payloads[i] as Dictionary<string,object>; var b=(Dictionary<string,object>)expected[i]; Require(a!=null);
                foreach(var key in PayloadFields) Require(a.ContainsKey(key) && Convert.ToString(a[key],System.Globalization.CultureInfo.InvariantCulture)==Convert.ToString(b[key],System.Globalization.CultureInfo.InvariantCulture));
            }
            var features=json.Deserialize<Dictionary<string,object>>(Property(msi,"MP_PACKAGE_FEATURES"));
            foreach(var key in FeatureHashes) Require(Text(features,key)==Text(Object(p,"features"),key));
            var included=List(features,"included"); Require(included.Count==3 && Equals(included[0],"agent") && Equals(included[1],"westy") && Equals(included[2],"execution"));
        }
        internal static string Property(string path,string name)
        {
            uint db=0,view=0,row=0;
            try {
                Require(MsiOpenDatabase(path,IntPtr.Zero,out db)==0);
                Require(MsiDatabaseOpenView(db,"SELECT `Value` FROM `Property` WHERE `Property`='"+name+"'",out view)==0 && MsiViewExecute(view,0)==0 && MsiViewFetch(view,out row)==0);
                uint length=65536; var value=new StringBuilder((int)length); Require(MsiRecordGetString(row,1,value,ref length)==0); return value.ToString();
            } finally { if(row!=0)MsiCloseHandle(row); if(view!=0)MsiCloseHandle(view); if(db!=0)MsiCloseHandle(db); }
        }
        [DllImport("msi.dll",CharSet=CharSet.Unicode,EntryPoint="MsiOpenDatabaseW")] private static extern uint MsiOpenDatabase(string path,IntPtr persist,out uint db);
        [DllImport("msi.dll",CharSet=CharSet.Unicode,EntryPoint="MsiDatabaseOpenViewW")] private static extern uint MsiDatabaseOpenView(uint db,string query,out uint view);
        [DllImport("msi.dll")] private static extern uint MsiViewExecute(uint view,uint record);
        [DllImport("msi.dll")] private static extern uint MsiViewFetch(uint view,out uint record);
        [DllImport("msi.dll",CharSet=CharSet.Unicode,EntryPoint="MsiRecordGetStringW")] private static extern uint MsiRecordGetString(uint record,uint field,StringBuilder value,ref uint length);
        [DllImport("msi.dll")] private static extern uint MsiCloseHandle(uint handle);

        private static void VerifySignature(string path, Dictionary<string,object> policy)
            => PackageSignerPolicy.VerifyFile(path, List(policy, "allowed_thumbprints").Cast<string>());
    }
}

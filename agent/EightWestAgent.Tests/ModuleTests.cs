using System;
using System.IO;
using System.Collections.Generic;
using System.Linq;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Threading;
using EightWest.Agent;
using EightWest.Endpoint;

namespace EightWest.Agent.Tests
{
    internal static class ModuleTests
    {
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CreateHardLink(string link, string existing, IntPtr security);

        internal static void Run(Action<bool, string> check)
        {
            DirectiveCases(check);
            check(ModuleFetcher.Delay("network", 1, 0, 0) == TimeSpan.FromMinutes(5)
                && ModuleFetcher.Delay("io", 2, 0, 0) == TimeSpan.FromMinutes(10)
                && ModuleFetcher.Delay("not_published", 99, 0, 0) == TimeSpan.FromHours(6), "ordinary backoff doubles to six hours");
            check(ModuleFetcher.Delay("hash_mismatch", 1, 0, 0) == TimeSpan.FromHours(1)
                && ModuleFetcher.Delay("size_mismatch", 99, 0, 0) == TimeSpan.FromHours(24), "integrity backoff doubles to one day");
            check(ModuleFetcher.Delay("busy", 99, 5000, 60) == TimeSpan.FromMinutes(16)
                && ModuleFetcher.Delay("busy", 1, 1, 0) == TimeSpan.FromMinutes(1), "busy bounds Retry-After and jitter independently");
            var first = new DateTime(2026, 1, 1, 0, 0, 0, DateTimeKind.Utc);
            check(!ModuleFetcher.StartDue(first, first.AddMinutes(4), false)
                && ModuleFetcher.StartDue(first, first.AddMinutes(5), false)
                && ModuleFetcher.StartDue(first, first, true), "RustDesk completion or five minutes opens the fetch cycle");
            var root = Directory.CreateDirectory(Path.Combine(Environment.CurrentDirectory, "milepost-module-" + Guid.NewGuid().ToString("N")));
            var bundled = Path.Combine(root.FullName, "bundled.dat");
            var stored = Path.Combine(root.FullName, "stored.dat");
            var bytes = Encoding.ASCII.GetBytes("inert module fixture");
            try
            {
                File.WriteAllBytes(bundled, bytes);
                string digest;
                using (var sha = SHA256.Create())
                    digest = BitConverter.ToString(sha.ComputeHash(bytes)).Replace("-", "").ToLowerInvariant();
                // Same access and sharing flags as the production terminal's image lease.
                using (File.Open(bundled, FileMode.Open, FileAccess.Read, FileShare.Read))
                {
                    var linked = CreateHardLink(stored, bundled, IntPtr.Zero);
                    var error = Marshal.GetLastWin32Error();
                    Console.WriteLine("  hard-link creation during bundled read lease: " + linked + " (Win32 " + (linked ? 0 : error) + ")");
                    if (!linked)
                        check(error == 32 || error == 5, "link refusal during a lease has a sharing or access error");
                }
                if (!File.Exists(stored) && !CreateHardLink(stored, bundled, IntPtr.Zero))
                    throw new IOException("hard-link fixture could not be created: " + Marshal.GetLastWin32Error());
                using (var held = File.Open(stored, FileMode.Open, FileAccess.Read, FileShare.Read))
                {
                    using (var source = File.OpenRead(bundled))
                        check(ModuleImage.SameFile(held.SafeFileHandle, source.SafeFileHandle), "fixture names share the volume and file index");
                    try { File.Delete(stored); check(false, "deleting the held store name must fail"); }
                    catch (IOException e) { check((e.HResult & 0xffff) == 32, "deleting the held store name fails with sharing violation 32"); }
                    try
                    {
                        File.Delete(bundled);
                        check(!File.Exists(bundled) && File.Exists(stored) && held.ReadByte() == bytes[0],
                            "deleting the other name succeeds and the store lease still reads the same file");
                    }
                    catch (IOException e)
                    {
                        check((e.HResult & 0xffff) == 32 && File.Exists(bundled) && File.Exists(stored),
                            "the filesystem refuses removal of the other name with sharing violation 32; both names remain");
                    }
                }
                File.Delete(bundled);
                check(File.Exists(stored), "removing the released bundled name preserves the store file");
                using (ModuleImage.OpenVerified(stored, bytes.Length, digest))
                {
                    try { using (File.Open(stored, FileMode.Open, FileAccess.Write, FileShare.ReadWrite)) { }
                        check(false, "verified image denies writes"); }
                    catch (IOException e) { check((e.HResult & 0xffff) == 32, "verified image denies writes for the lease lifetime"); }
                }
                bytes[0] ^= 1;
                File.WriteAllBytes(stored, bytes);
                try { using (ModuleImage.OpenVerified(stored, bytes.Length, digest)) { } check(false, "one byte changed"); }
                catch (InvalidDataException e) { check(e.Message == "hash_mismatch", "one changed byte is refused before use"); }
                try { using (ModuleImage.OpenVerified(stored, bytes.Length + 1, digest)) { } check(false, "size mismatch"); }
                catch (InvalidDataException e) { check(e.Message == "size_mismatch", "size is checked before the digest"); }
                StoreCases(root, check);
            }
            finally { ClearFixture(root); }
        }

        private static void ClearFixture(DirectoryInfo directory)
        {
            if ((directory.Attributes & FileAttributes.ReparsePoint) == 0)
                foreach (var item in directory.GetFileSystemInfos())
                    if (item is DirectoryInfo child) ClearFixture(child); else item.Delete();
            directory.Delete();
        }

        private static void StoreCases(DirectoryInfo root, Action<bool, string> check)
        {
            var owner = WindowsIdentity.GetCurrent().User;
            // The only additional owner trusted by this instance is the test identity. The DACL
            // is real, inheritance is cut at our fixture, and the production ACE checks still run.
            var acl = new DirectorySecurity();
            acl.SetAccessRuleProtection(true, false);
            acl.AddAccessRule(new FileSystemAccessRule(owner, FileSystemRights.FullControl,
                InheritanceFlags.ObjectInherit | InheritanceFlags.ContainerInherit, PropagationFlags.None, AccessControlType.Allow));
            var vendor = Directory.CreateDirectory(Path.Combine(root.FullName, "Vendor"), acl);
            var install = vendor.CreateSubdirectory("Agent");
            var store = new ModuleStore(install.FullName, owner.Value);
            var pin = ModulePins.ComputerUse;
            string leaf = pin.StorePath(install.FullName);
            try
            {
                using (store.Open(pin, true)) { }
                var bundleDir = install.CreateSubdirectory(pin.BundledDirectory);
                var bundle = pin.BundledPath(install.FullName);
                File.WriteAllText(bundle, "bundled fixture");
                check(store.Resolve(pin, bundle) == bundle, "resolver falls back to the bundled name");
                File.WriteAllText(leaf + ".part", "unfinished fixture");
                check(store.Resolve(pin, bundle) == bundle, "partial files cannot be selected");
                File.Move(leaf + ".part", leaf);
                check(store.Resolve(pin, bundle) == leaf, "resolver selects only the final store name");
                string neighbor = Path.Combine(Path.GetDirectoryName(leaf), "unexpected.txt");
                File.WriteAllText(neighbor, "inert sibling");
                try
                {
                    Expect("store_content", () => store.CheckLaunch(pin, leaf), check);
                    check(store.Resolve(pin, bundle) == bundle, "an unsafe store with a final file resolves to the bundled runtime");
                    store.CheckLaunch(pin, bundle);
                }
                finally { File.Delete(neighbor); }
                var deny = new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.WorldSid, null),
                    FileSystemRights.ExecuteFile, AccessControlType.Deny);
                var fileAcl = File.GetAccessControl(leaf);
                fileAcl.AddAccessRule(deny); File.SetAccessControl(leaf, fileAcl);
                check(store.Resolve(pin, bundle) == bundle, "an execute-denied store file resolves to the bundled runtime");
                Expect("store_acl", () => store.CheckLaunch(pin, leaf), check);
                File.Delete(leaf);
                SetUsersModify(bundleDir, true);
                try
                {
                    Expect("store_acl", () => store.CheckBundled(pin), check);
                    check(store.Resolve(pin, bundle) == bundle, "a bundle that cannot be adopted is still selected without a store file");
                    store.CheckLaunch(pin, bundle);
                    check(true, "the bundled launch leaves image verification to the runtime lock");
                }
                finally { SetUsersModify(bundleDir, false); }
                File.Delete(bundle); bundleDir.Delete();
                string stray = Path.Combine(Path.GetDirectoryName(leaf), "version.dll");
                File.WriteAllText(stray, "inert text");
                Expect("store_content", () => { using (store.Open(pin, false)) { } }, check);
                File.Delete(stray);
                var changed = vendor.GetAccessControl();
                changed.AddAccessRule(new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.BuiltinUsersSid, null),
                    FileSystemRights.Modify, AccessControlType.Allow));
                vendor.SetAccessControl(changed);
                Expect("store_acl", () => { using (store.Open(pin, false)) { } }, check);
                vendor.SetAccessControl(acl);
                using (store.Open(pin, false)) check(true, "restoring vendor ACL recovers without intervention");
                JunctionCases(store, root, check);
                TransferCases(store, check);
                FetcherCases(store, root, check);
            }
            finally { ClearFixture(vendor); }
        }

        private static void Expect(string slug, Action run, Action<bool, string> check)
        {
            try { run(); check(false, "expected " + slug); }
            catch (ModuleFailure error) { check(error.Message == slug, "rejected with " + slug); }
        }

        private static void SetUsersModify(DirectoryInfo directory, bool allow)
        {
            var rule = new FileSystemAccessRule(new SecurityIdentifier(WellKnownSidType.BuiltinUsersSid, null),
                FileSystemRights.Modify, AccessControlType.Allow);
            var acl = directory.GetAccessControl();
            if (allow) acl.AddAccessRule(rule); else acl.RemoveAccessRuleSpecific(rule);
            directory.SetAccessControl(acl);
        }

        private static void JunctionCases(ModuleStore store, DirectoryInfo root, Action<bool, string> check)
        {
            var canary = root.CreateSubdirectory("outside");
            var witness = Path.Combine(canary.FullName, "preserve.txt");
            File.WriteAllText(witness, "untouched");
            var leaf = ModulePins.ComputerUse.StorePath(store.Install);
            string version = Path.GetDirectoryName(leaf);
            var links = new List<string>();
            foreach (string level in new[] { Directory.GetParent(store.Install).FullName, store.Install, store.Root,
                Path.GetDirectoryName(version), version })
            {
                string saved = level + ".saved";
                Directory.Move(level, saved);
                try
                {
                    LanDeployLowTests.Junction(level, canary.FullName, links);
                    Expect("store_acl", () => { using (store.Open(ModulePins.ComputerUse, true)) { } }, check);
                    check(File.ReadAllText(witness) == "untouched" && canary.GetFileSystemInfos().Length == 1,
                        "junction denied without changing the target at " + Path.GetFileName(level));
                }
                finally { if (links.Remove(level)) Directory.Delete(level); Directory.Move(saved, level); }
            }
            var partial = leaf + ".part";
            LanDeployLowTests.Junction(partial, canary.FullName, links);
            Expect("range", () => new ModuleTransfer(store).Ensure(ModulePins.ComputerUse,
                off => throw new Exception("partial junction caused a request"), (s,p) => { }, () => false), check);
            check(!Directory.Exists(partial) && File.ReadAllText(witness) == "untouched", "only the partial junction is removed");
            LanDeployLowTests.Junction(Path.Combine(store.Root, "obsolete"), canary.FullName, links);
            using (var stop = new ManualResetEvent(false))
            {
                var fetcher = new ModuleFetcher(new AgentState(), store, (p,n) => null, () => false, stop);
                fetcher.Cleanup(ModulePins.Current.ToArray());
            }
            check(!Directory.Exists(Path.Combine(store.Root, "obsolete")) && File.ReadAllText(witness) == "untouched",
                "startup cleanup unlinks obsolete junctions and preserves the canary");
        }

        private static void FetcherCases(ModuleStore store, DirectoryInfo root, Action<bool, string> check)
        {
            var clock = new DateTime(2026, 1, 1, 0, 0, 0, DateTimeKind.Utc);
            string oldStorage = AgentState.StorageDirectoryOverrideForTests;
            AgentState.StorageDirectoryOverrideForTests = root.CreateSubdirectory("state").FullName;
            try
            {
                using (var stop = new ManualResetEvent(false))
                {
                    var own = ModulePins.Execution;
                    var damaged = own.StorePath(store.Install);
                    foreach (bool reportFromPeer in new[] { true, false })
                    {
                        using (store.Open(own, true)) File.WriteAllText(damaged, "damaged local cache");
                        var local = new AgentState();
                        int requests = 0;
                        var repair = new ModuleFetcher(local, store, (p,n) => {
                            if (p == own) requests++;
                            throw new ModuleFailure("not_published");
                        }, () => false, stop, () => clock);
                        if (reportFromPeer) repair.BadImage(damaged);
                        repair.Cycle();
                        var failed = local.ModuleStates.Single(r => r.Name == own.Name);
                        check(!File.Exists(damaged) && failed.Error == "size_mismatch" && failed.IntegrityFailures == 0
                            && failed.NextTicks <= clock.Ticks, "discarding a damaged store file leaves local recovery due immediately");
                        repair.Cycle();
                        check(requests == 1, "the next cycle can repair a damaged store without advancing the clock");
                    }
                    int calls = 0;
                    var badDownload = new AgentState();
                    var online = new ModuleFetcher(badDownload, store, (p,n) =>
                        new ModuleResponse(200, 1, null, null, null, new MemoryStream(new byte[1])),
                        () => false, stop, () => clock);
                    online.Cycle();
                    var afterRestart = new ModuleFetcher(AgentState.Load(), store, (p,n) => {
                        calls++; throw new ModuleFailure("network");
                    }, () => false, stop, () => clock);
                    afterRestart.Cycle();
                    check(calls == 0 && badDownload.ModuleStates.All(r => r.Error == "size_mismatch"
                        && r.NextTicks == clock.AddHours(1).Ticks && r.IntegrityFailures == 1),
                        "an invalid download length retains its one-hour network deadline across restart");
                    ModuleResponse Request(ModulePin p, long offset) { calls++; throw new InvalidOperationException("inert failure"); }
                    var state = new AgentState();
                    var fetcher = new ModuleFetcher(state, store, Request, () => false, stop, () => clock);
                    fetcher.Cycle();
                    check(calls == 2 && state.ModuleStates.Length == 2 && state.ModuleStates.All(r => r.Error == "io"
                        && r.NextTicks == clock.AddMinutes(5).Ticks), "an unexpected transfer exception is isolated and persisted for each module");
                    var worker = new Worker();
                    var fields = System.Reflection.BindingFlags.Instance | System.Reflection.BindingFlags.NonPublic;
                    typeof(Worker).GetField("_state", fields).SetValue(worker, state);
                    typeof(Worker).GetField("_modules", fields).SetValue(worker, fetcher);
                    int beats = 0;
                    worker.SetRuntimeTestHooksForTests(new WorkerRuntimeTestHooks {
                        Heartbeat = () => { beats++; return 0; }, StartRealtime = () => { }, QueueSecurityPreflight = () => { }
                    });
                    try
                    {
                        worker.RunCoreAndRustDeskCycleForTests();
                        worker.RunCoreAndRustDeskCycleForTests();
                        var body = (Dictionary<string,object>)typeof(Worker).GetMethod("BuildHeartbeatBody", fields).Invoke(worker, null);
                        var json = new System.Web.Script.Serialization.JavaScriptSerializer();
                        var wire = json.Deserialize<List<Dictionary<string,object>>>(json.Serialize(body["modules"]));
                        check(beats == 2 && wire.Count == 2 && wire.All(r => (string)r["state"] == "failed" && (string)r["error"] == "io"),
                            "two healthy core heartbeat cycles survive the throwing fetcher and report both failures");
                    }
                    finally { worker.ResetRuntimeTestHooksForTests(); }
                    var resumed = new ModuleFetcher(AgentState.Load(), store, Request, () => false, stop, () => clock);
                    resumed.Cycle();
                    check(calls == 2 && resumed.Heartbeat().Length == 2 && !resumed.Ready(ModulePins.Current.ToArray()),
                        "restart preserves backoff, produces a heartbeat, and cannot apply an unverified update");
                    clock = clock.AddMinutes(5);
                    resumed.Cycle();
                    check(calls == 4 && AgentState.Load().ModuleStates.All(r => r.Failures == 2
                        && r.NextTicks == clock.AddMinutes(10).Ticks), "retry doubles across process state reload");
                    var data = Encoding.ASCII.GetBytes("inert pending data");
                    string digest;
                    using (var sha = SHA256.Create()) digest = BitConverter.ToString(sha.ComputeHash(data)).Replace("-", "").ToLowerInvariant();
                    ModulePin[] Plan(string version) => ModulePins.Current.Select(pin =>
                        ModulePins.FromDirective(pin.Name, version, data.Length, digest)).ToArray();
                    var next = Plan("7.8.9");
                    var replacement = Plan("7.8.10");
                    var active = new ModuleFetcher(AgentState.Load(), store, (p,n) =>
                        new ModuleResponse(200, data.Length, null, null, null, new MemoryStream(data)), () => false, stop, () => clock);
                    active.SetPending(next);
                    active.Start();
                    try
                    {
                        active.CoreHealthy(clock);
                        check(SpinWait.SpinUntil(() => active.Ready(next), 12000), "only fully verified prefetched data opens the core update gate");
                        active.SetPending(replacement);
                        check(!active.Ready(next) && !active.Ready(replacement), "replacing the directive immediately closes the old and new gates");
                        check(SpinWait.SpinUntil(() => active.Ready(replacement), 12000) && next.All(p =>
                            !Directory.Exists(Path.GetDirectoryName(p.StorePath(store.Install)))), "only one pending set survives cleanup and verification");
                        var resized = replacement.Select(p => ModulePins.FromDirective(p.Name, p.Version, p.Size + 1, p.Sha256)).ToArray();
                        active.SetPending(resized);
                        check(!active.Ready(replacement) && !active.Ready(resized), "a size-only directive change invalidates the previous proof");
                        active.SetPending(replacement);
                        check(SpinWait.SpinUntil(() => active.Ready(replacement), 12000), "a corrected pending size can recover");
                    }
                    finally
                    {
                        active.Stop();
                        foreach (var p in replacement) if (File.Exists(p.StorePath(store.Install)))
                            check(SpinWait.SpinUntil(() =>
                            {
                                try { using (File.Open(p.StorePath(store.Install), FileMode.Open, FileAccess.Read, FileShare.None)) return true; }
                                catch (IOException) { return false; }
                            }, 10000), "stopping the worker releases the prefetched file");
                    }
                    var bad = new DirectoryInfo(Path.GetDirectoryName(ModulePins.Execution.StorePath(store.Install)));
                    SetUsersModify(bad, true);
                    try
                    {
                        var isolated = new AgentState();
                        var partial = new ModuleFetcher(isolated, store, (p,n) => throw new ModuleFailure("not_published"), () => false, stop);
                        partial.Cycle();
                        check(isolated.ModuleStates.Any(r => r.Name == "execution" && r.Error == "store_acl")
                            && isolated.ModuleStates.Any(r => r.Name == "computer_use" && r.Error == "not_published"),
                            "an unsafe retained version cannot prevent the other module from checking its own store");
                    }
                    finally { SetUsersModify(bad, false); }
                }
            }
            finally { AgentState.StorageDirectoryOverrideForTests = oldStorage; }
        }

        private static void DirectiveCases(Action<bool, string> check)
        {
            const string portal = "https://localhost";
            var digest = new string('a', 64);
            var modules = ModulePins.Current.Select(pin => new Dictionary<string, object> { ["name"] = pin.Name,
                ["version"] = pin.Version, ["bytes"] = pin.Size, ["sha256"] = pin.Sha256 }).ToArray();
            var versions = new Dictionary<string, object> { ["agent"] = "1.29.0", ["msi"] = "1.29.0.0", ["companion"] = "0.1.23" };
            var features = new Dictionary<string, object> { ["included"] = new[] { "agent", "companion", "remote" },
                ["agent_exe_sha256"] = digest, ["companion_exe_sha256"] = digest, ["source_inventory_sha256"] = digest };
            var p = new Dictionary<string, object> { ["schema"] = "milepost.windows-packages.v2", ["layout"] = "core",
                ["variant"] = "core", ["catalog_sha256"] = digest, ["source_commit"] = new string('b', 40),
                ["features"] = features, ["versions"] = versions, ["bytes"] = 29000000, ["modules"] = modules, ["payloads"] = new object[0] };
            var d = new Dictionary<string, object> { ["package"] = p, ["target_version"] = "1.29.0", ["variant"] = "core",
                ["url"] = portal + "/api/agent_update.php?catalog=" + digest + "&layout=core&variant=core&module=core",
                ["authenticode"] = new Dictionary<string, object> { ["required"] = true, ["expected_publisher"] = "fixture",
                    ["allowed_thumbprints"] = new[] { new string('A', 40) } }, ["sha256"] = digest };
            bool Valid() => WindowsPackageUpdate.IsValid(d, portal);
            check(Valid(), "exact v2 core directive is accepted");
            var json = new System.Web.Script.Serialization.JavaScriptSerializer();
            var seal = new Dictionary<string,string> { ["MP_PACKAGE_LAYOUT"] = "core-v2", ["ProductVersion"] = "1.29.0.0",
                ["MP_PACKAGE_SOURCE"] = (string)p["source_commit"], ["MP_PACKAGE_VERSIONS"] = json.Serialize(versions),
                ["MP_PACKAGE_FEATURES"] = json.Serialize(features), ["MP_PACKAGE_MODULES"] = json.Serialize(modules), ["MP_PACKAGE_PAYLOADS"] = "[]" };
            WindowsPackageUpdate.VerifyCoreSeal(p, k => seal[k]);
            check(true, "all sealed core properties equal the directive");
            foreach (var field in seal.Keys.ToArray())
            {
                string kept = seal[field];
                seal[field] = field == "MP_PACKAGE_FEATURES" ? kept.Replace("remote", "other") :
                    field == "MP_PACKAGE_MODULES" ? kept.Replace(ModulePins.ExecutionVersion, "9.9.9") :
                    field == "MP_PACKAGE_VERSIONS" ? kept.Replace("0.1.23", "0.1.9") :
                    field == "MP_PACKAGE_PAYLOADS" ? "[1]" : "different";
                try { WindowsPackageUpdate.VerifyCoreSeal(p, k => seal[k]); check(false, "mismatched " + field); }
                catch (InvalidDataException) { check(true, "mismatched MSI property refused: " + field); }
                seal[field] = kept;
            }
            foreach (var level in new[] { p, versions, features, modules[0] })
            {
                level.Add("extra", 1); check(!Valid(), "unrecognized core package field rejected"); level.Remove("extra");
            }
            var original = modules[0]["version"];
            foreach (var version in new[] { "..", "C:\\x", "1.2.3/4", "1.2.3\n", new string('1', 300) + ".2.3" })
            { modules[0]["version"] = version; check(!Valid(), "version with unsafe path syntax refused"); }
            modules[0]["version"] = original;
            modules[0]["sha256"] = digest; check(!Valid(), "own name and version require the compiled digest");
            modules[0]["version"] = "0.200.0"; check(Valid(), "changed version is admitted only as prefetched data");
            p["bytes"] = 30000000; check(!Valid(), "core MSI ceiling is strict"); p["bytes"] = 29999999;
            modules[0]["name"] = modules[1]["name"]; check(!Valid(), "duplicate module refused");
        }

        private static void TransferCases(ModuleStore store, Action<bool, string> check)
        {
            var content = Encoding.ASCII.GetBytes("tested module bytes; inert data");
            string digest;
            using (var sha = SHA256.Create())
                digest = BitConverter.ToString(sha.ComputeHash(content)).Replace("-", "").ToLowerInvariant();
            var pin = new ModulePin("execution", "1.2.3", "fixture.dat", "Runtime", content.Length, digest);
            var path = pin.StorePath(store.Install);
            using (store.Open(pin, true)) { }
            var part = path + ".part";
            var xfer = new ModuleTransfer(store, () => long.MaxValue, compiled: p => p == pin);
            ModuleResponse Response(int status, byte[] data, string range = null, long? length = null) =>
                new ModuleResponse(status, length ?? data.Length, range, null, null, new MemoryStream(data));
            void Fetch(Func<long, ModuleResponse> read) => xfer.Ensure(pin, read, (state, pct) => { }, () => false);
            void Reset() { File.Delete(path); File.Delete(part); }
            try
            {
                var wrong = (byte[])content.Clone(); wrong[1] ^= 1;
                Expect("hash_mismatch", () => Fetch(offset => Response(200, wrong)), check);
                check(!File.Exists(path) && !File.Exists(part), "wrong bytes have no final or resumable name");
                File.WriteAllBytes(part, new byte[] { content[0] });
                Expect("range", () => Fetch(offset => Response(206, content, "bytes 0-0/1")), check);
                check(!File.Exists(part), "malformed range discards partial");
                var tail = new byte[content.Length - 1]; Array.Copy(content, 1, tail, 0, tail.Length);
                File.WriteAllBytes(part, new byte[] { content[0] });
                Fetch(offset => { check(offset == 1, "resumes at the persisted length");
                    return Response(206, tail, "bytes 1-" + (content.Length - 1) + "/" + content.Length); });
                check(File.ReadAllText(path) == Encoding.ASCII.GetString(content), "verified range promoted"); Reset();
                File.WriteAllBytes(part, new byte[] { 99 });
                Fetch(offset => Response(200, content));
                check(File.ReadAllBytes(path)[0] == content[0], "200 resets and verifies the whole file"); Reset();
                Expect("size_mismatch", () => Fetch(offset => Response(200, new byte[content.Length + 1], null, content.Length)), check);
                check(!File.Exists(path) && !File.Exists(part), "oversized stream leaves no bytes");
                Expect("size_mismatch", () => Fetch(offset => Response(200, tail, null, content.Length)), check);
                Expect("disk_space", () => new ModuleTransfer(store, () => 1).Ensure(pin,
                    offset => throw new Exception("low disk made a request"), (s,p) => { }, () => false), check);
                File.WriteAllBytes(part, new byte[] { content[0] });
                Expect("busy", () => Fetch(offset => new ModuleResponse(503, 0, null, null, "120", Stream.Null)), check);
                check(new FileInfo(part).Length == 1, "busy preserves the partial"); Reset();
                Expect("http", () => { using (ModuleResponse.Request("http://localhost", "fixture", pin, 0)) { } }, check);
                Expect("http", () => Fetch(off => Response(302, content)), check);
                Expect("not_published", () => Fetch(off => Response(404, content)), check);
                Expect("range", () => Fetch(off => new ModuleResponse(200, content.Length, null, "gzip", null, Stream.Null)), check);
                File.WriteAllBytes(part, content);
                Expect("range", () => Fetch(off => throw new Exception("full partial made a request")), check);
                File.WriteAllBytes(part, new byte[] { 99 });
                Expect("hash_mismatch", () => Fetch(off => Response(206, tail, "bytes 1-" + (content.Length - 1) + "/" + content.Length)), check);
                var canary = Path.Combine(store.Install, "keep.dat");
                File.WriteAllText(canary, "unchanged");
                if (!CreateHardLink(part, canary, IntPtr.Zero)) throw new IOException("could not create partial hard link");
                Expect("range", () => Fetch(off => throw new Exception("hard-linked partial made a request")), check);
                check(!File.Exists(part) && File.ReadAllText(canary) == "unchanged", "partial hard-link alias cannot change the other file");
                var dataOnly = new ModuleTransfer(store, () => long.MaxValue);
                dataOnly.Ensure(pin, off => Response(200, content), (s,p) => { }, () => false);
                try { using (ModuleImage.OpenEntry(path, false, 0x20, 1)) { } check(false, "future bytes are executable"); }
                catch (IOException e) { check(e.Message == "module_open_5", "Windows denies execute access to future bytes"); }
                var otherPin = new ModulePin(pin.Name, pin.Version, pin.Filename, pin.BundledDirectory, pin.Size, new string('b', 64));
                Expect("hash_mismatch", () => new ModuleTransfer(store, () => long.MaxValue, compiled: p => true)
                    .Ensure(otherPin, off => throw new Exception("bad prefetched image fetched too early"), (s,p) => { }, () => false), check);
                check(!File.Exists(path), "the new build removes prefetched bytes that do not match its compiled pin");
                dataOnly.Ensure(pin, off => Response(200, content), (s,p) => { }, () => false);
                Fetch(off => throw new Exception("matching prefetched bytes were requested again"));
                using (ModuleImage.OpenEntry(path, false, 0x20, 1)) check(true, "the new matching pin activates verified data without a download");
                Reset();
                var dir = new DirectoryInfo(Path.GetDirectoryName(path));
                try
                {
                    Expect("store_acl", () => Fetch(off => { SetUsersModify(dir, true); return Response(200, content); }), check);
                    check(!File.Exists(part), "a directory loosened while waiting for headers receives no new file");
                    SetUsersModify(dir, false);
                    Reset();
                    bool changed = false;
                    Expect("store_acl", () => xfer.Ensure(pin, off => new ModuleResponse(200, content.Length, null, null, null,
                        new TwoPieceStream(content)), (s,p) =>
                    {
                        if (s == "downloading" && p > 0 && p < 100) { SetUsersModify(dir, true); changed = true; }
                    }, () => false), check);
                    check(changed && new FileInfo(part).Length == content.Length / 2, "loosening the directory stops the next write");
                }
                finally { SetUsersModify(dir, false); Reset(); }
                var bundled = pin.BundledPath(store.Install);
                check(!xfer.Ensure(pin, off => throw new Exception("backoff made a request"), (s,p) => { },
                    () => false, allowDownload: false), "no local image during download backoff leaves the transfer waiting");
                Directory.CreateDirectory(Path.GetDirectoryName(bundled)); File.WriteAllBytes(bundled, content);
                try
                {
                    check(xfer.Ensure(pin, off => throw new Exception("adoption made a request"), (s,p) => { },
                        () => false, allowDownload: false), "a verified bundle can be adopted during download backoff");
                    using (var a = File.OpenRead(bundled)) using (var b = File.OpenRead(path))
                        check(ModuleImage.SameFile(a.SafeFileHandle, b.SafeFileHandle), "adoption uses the verified hard link");
                    Reset();
                    new ModuleTransfer(store, () => long.MaxValue, (dest, src) => false, p => p == pin).Ensure(pin,
                        off => throw new Exception("copy made a request"), (s,p) => { }, () => false);
                    using (var a = File.OpenRead(bundled)) using (var b = File.OpenRead(path))
                        check(!ModuleImage.SameFile(a.SafeFileHandle, b.SafeFileHandle) && a.Length == b.Length, "link refusal copies and verifies");
                }
                finally { File.Delete(bundled); Reset(); }
            }
            finally { Reset(); }
        }
        private sealed class TwoPieceStream : MemoryStream
        {
            internal TwoPieceStream(byte[] bytes) : base(bytes) { }
            public override int Read(byte[] buffer, int offset, int count) =>
                base.Read(buffer, offset, Math.Min(count, (int)Length / 2));
        }
    }
}

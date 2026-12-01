using System;
using System.ComponentModel;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Net;
using System.Net.Http;
using System.Net.Http.Headers;
using System.Runtime.InteropServices;
using System.Security.Authentication;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using EightWest.Endpoint;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Agent
{
    internal sealed class ModuleResponse : IDisposable
    {
        private static readonly HttpClient Client = new HttpClient(new HttpClientHandler
        {
            AllowAutoRedirect = false, AutomaticDecompression = DecompressionMethods.None, UseCookies = false,
            SslProtocols = SslProtocols.Tls12 | SslProtocols.Tls13
        }) { Timeout = TimeSpan.FromSeconds(120) };
        internal readonly int Status;
        internal readonly long Length;
        internal readonly string Range, Encoding, RetryAfter;
        internal readonly Stream Body;
        private readonly IDisposable owner;
        internal ModuleResponse(int status, long length, string range, string encoding, string retryAfter, Stream body, IDisposable owner = null)
        { Status = status; Length = length; Range = range; Encoding = encoding; RetryAfter = retryAfter; Body = body; this.owner = owner; }
        public void Dispose() { try { Body?.Dispose(); } finally { owner?.Dispose(); } }
        internal int Read(byte[] buffer, int offset, int count)
        {
            if (owner == null || Body.CanTimeout) return Body.Read(buffer, offset, count);
            // Some framework HTTP streams do not expose ReadTimeout. Disposing the
            // owning response aborts an outstanding read when this bound elapses.
            var read = Body.ReadAsync(buffer, offset, count);
            try
            {
                if (!read.Wait(TimeSpan.FromSeconds(120))) { owner.Dispose(); throw new ModuleFailure("network"); }
            }
            catch (AggregateException) { return read.GetAwaiter().GetResult(); }
            return read.GetAwaiter().GetResult();
        }

        internal static ModuleResponse Request(string portal, string bearer, ModulePin pin, long offset)
        {
            if (!Uri.TryCreate(portal, UriKind.Absolute, out var origin) || origin.Scheme != Uri.UriSchemeHttps
                || origin.UserInfo.Length != 0 || origin.Query.Length != 0 || origin.Fragment.Length != 0)
                throw new ModuleFailure("http");
            var url = origin.AbsoluteUri.TrimEnd('/') + "/api/agent_module.php?name=" + pin.Name + "&sha256=" + pin.Sha256;
            using (var request = new HttpRequestMessage(HttpMethod.Get, url))
            {
                request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", bearer);
                if (offset != 0) request.Headers.Range = new RangeHeaderValue(offset, null);
                HttpResponseMessage response;
                try { response = Client.SendAsync(request, HttpCompletionOption.ResponseHeadersRead).GetAwaiter().GetResult(); }
                catch (Exception e) when (e is HttpRequestException || e is OperationCanceledException) { throw new ModuleFailure("network"); }
                try
                {
                    var headers = response.Content.Headers;
                    int status = (int)response.StatusCode;
                    var body = status == 200 || status == 206 ? response.Content.ReadAsStreamAsync().GetAwaiter().GetResult() : Stream.Null;
                    if (body.CanTimeout) body.ReadTimeout = 120000;
                    return new ModuleResponse(status, headers.ContentLength ?? -1,
                        headers.TryGetValues("Content-Range", out var ranges) ? string.Join(",", ranges) : null,
                        headers.Contains("Content-Encoding") ? "encoded" : null, response.Headers.RetryAfter?.ToString(), body, response);
                }
                catch { response.Dispose(); throw; }
            }
        }
    }

    internal sealed class ModuleTransfer
    {
        private readonly ModuleStore store;
        private readonly Func<long> free;
        private readonly Func<string, string, bool> link;
        private readonly Func<ModulePin, bool> compiled;
        private static readonly FileSystemAccessRule NoExecute = new FileSystemAccessRule(
            new SecurityIdentifier(WellKnownSidType.WorldSid, null), FileSystemRights.ExecuteFile, AccessControlType.Deny);
        internal ModuleTransfer(ModuleStore store, Func<long> free = null, Func<string, string, bool> link = null,
            Func<ModulePin, bool> compiled = null)
        {
            this.store = store;
            this.free = free ?? (() => new DriveInfo(Path.GetPathRoot(store.Install)).AvailableFreeSpace);
            this.link = link ?? ((dest, source) => CreateHardLink(dest, source, IntPtr.Zero));
            this.compiled = compiled ?? (pin => ModulePins.Current.Any(own => own.Name == pin.Name && own.SameContent(pin)));
        }

        internal bool Ensure(ModulePin pin, Func<long, ModuleResponse> request, Action<string, int> progress, Func<bool> stopped,
            bool allowDownload = true)
        {
            string path = pin.StorePath(store.Install), part = path + ".part";
            try
            {
                using (store.Open(pin, true))
                {
                    if (File.Exists(path))
                    {
                        try
                        {
                            using (var existing = ModuleImage.OpenVerified(path, pin.Size, pin.Sha256))
                            {
                                bool quarantined = IsQuarantined(existing.Stream);
                                if (compiled(pin) != quarantined) return true;
                            }
                            // Activation of inert prefetched data needs a fresh write-denying
                            // verification. Never change execute access through a hard link.
                            if (compiled(pin))
                            {
                                using (var existing = OpenWritable(path))
                                {
                                    ModuleImage.VerifyStream(existing, pin.Size, pin.Sha256);
                                    var acl = existing.GetAccessControl(); acl.RemoveAccessRuleSpecific(NoExecute);
                                    existing.SetAccessControl(acl);
                                }
                                return true;
                            }
                        }
                        catch (InvalidDataException error)
                        {
                            store.RemoveEntry(path);
                            throw new ModuleFailure(error);
                        }
                        store.RemoveEntry(path);
                    }
                    var bundled = pin.BundledPath(store.Install);
                    if (compiled(pin) && File.Exists(bundled))
                    {
                        if (allowDownload) progress("adopting", 0);
                        ModuleImage source = null;
                        try
                        {
                            store.CheckBundled(pin);
                            source = ModuleImage.OpenVerified(bundled, pin.Size, pin.Sha256);
                        }
                        catch (InvalidDataException) { } // A trusted download can repair a damaged bundled image.
                        using (source)
                        {
                            if (source != null)
                            using (store.Open(pin, false))
                            {
                                store.CheckBundled(pin);
                                if (link(path, bundled))
                                {
                                    try
                                    {
                                        using (var handle = ModuleImage.OpenEntry(path, false, 0, 7))
                                            if ((ModuleImage.Inspect(handle).Attributes & FileAttributes.ReparsePoint) != 0
                                                || !ModuleImage.SameFile(handle, source.Stream.SafeFileHandle)) throw new ModuleFailure("io");
                                    }
                                    catch { store.RemoveEntry(path); throw; }
                                    if (File.Exists(part)) store.RemoveEntry(part);
                                    return true;
                                }
                                RequireSpace(pin.Size);
                                if (File.Exists(part)) store.RemoveEntry(part);
                                using (store.Open(pin, false))
                                using (var output = NewPart(part))
                                    WriteAndPromote(pin, output, source.Stream.Read, path, progress, stopped, false);
                                return true;
                            }
                        }
                    }
                    if (!allowDownload) return false;
                    long offset = File.Exists(part) ? new FileInfo(part).Length : 0;
                    if (offset >= pin.Size) throw new ModuleFailure("range");
                    RequireSpace(pin.Size - offset);
                    progress("downloading", (int)(offset * 100 / pin.Size));
                    if (stopped()) throw new OperationCanceledException();
                    using (var response = request(offset))
                    {
                        if (response.Status == 429 || response.Status == 503)
                            throw new ModuleFailure("busy", RetrySeconds(response.RetryAfter));
                        if (response.Status == 404) throw new ModuleFailure("not_published");
                        if (response.Status == 416) throw new ModuleFailure("range");
                        if (response.Status != 200 && response.Status != 206) throw new ModuleFailure("http");
                        if (response.Encoding != null) throw new ModuleFailure("range");
                        if (response.Status == 206)
                        {
                            string range = string.Format(CultureInfo.InvariantCulture, "bytes {0}-{1}/{2}", offset, pin.Size - 1, pin.Size);
                            if (offset == 0 || response.Range != range || response.Length != pin.Size - offset) throw new ModuleFailure("range");
                        }
                        else
                        {
                            if (response.Length != pin.Size) throw new ModuleFailure("size_mismatch");
                            if (offset != 0) RequireSpace(pin.Size);
                            offset = 0;
                        }
                        // The request may have waited for two minutes. Recheck the
                        // DACL and sibling entries before creating or truncating anything.
                        using (store.Open(pin, false))
                        using (var output = File.Exists(part) ? OpenWritable(part) : NewPart(part))
                        {
                            if (offset != 0 && output.Length != offset) throw new ModuleFailure("range");
                            if (offset == 0) output.SetLength(0);
                            output.Position = offset;
                            WriteAndPromote(pin, output, response.Read, path, progress, stopped, true);
                            return true;
                        }
                    }
                }
            }
            catch (ModuleFailure error) when (error.Message == "range" || error.Message == "size_mismatch" || error.Message == "hash_mismatch")
            { store.RemoveEntry(part); throw; }
            catch (IOException error) when ((error.HResult & 0xffff) == 112 || (error.HResult & 0xffff) == 39)
            { store.RemoveEntry(part); throw new ModuleFailure("disk_space"); }
        }

        private void RequireSpace(long bytes) { if (free() < bytes + 500L * 1024 * 1024) throw new ModuleFailure("disk_space"); }
        internal static int RetrySeconds(string header)
        {
            if (long.TryParse(header, NumberStyles.None, CultureInfo.InvariantCulture, out var n)) return (int)Math.Max(60, Math.Min(900, n));
            if (DateTimeOffset.TryParseExact(header, "r", CultureInfo.InvariantCulture, DateTimeStyles.AssumeUniversal, out var date))
                return (int)Math.Max(60, Math.Min(900, (date - DateTimeOffset.UtcNow).TotalSeconds));
            return 120;
        }
        private static FileStream NewPart(string path)
        {
            // Inherit the verified directory ACL. We own this empty file exclusively for
            // writing; WriteAndPromote sets the execute deny before the first content byte.
            return new FileStream(path, FileMode.CreateNew, FileSystemRights.Read | FileSystemRights.Write |
                FileSystemRights.Delete | FileSystemRights.ChangePermissions, FileShare.Read, 65536, FileOptions.None);
        }
        private static bool IsQuarantined(FileStream stream) => ModuleStore.IsQuarantined(stream.GetAccessControl());
        private static FileStream OpenWritable(string path)
        {
            // Read data, write data, DELETE for the atomic rename, READ_CONTROL and WRITE_DAC.
            // Do not request GENERIC_EXECUTE; this handle must work on a quarantined file.
            var handle = ModuleImage.OpenEntry(path, false, 0xC0050000, 1);
            try
            {
                var info = ModuleImage.Inspect(handle);
                if ((info.Attributes & (FileAttributes.ReparsePoint | FileAttributes.Directory | FileAttributes.Device)) != 0 || info.Links != 1)
                    throw new ModuleFailure("range");
                return new FileStream(handle, FileAccess.ReadWrite, 65536);
            }
            catch { handle.Dispose(); throw; }
        }
        private void WriteAndPromote(ModulePin pin, FileStream output, Func<byte[], int, int, int> read, string path,
            Action<string, int> progress, Func<bool> stopped, bool network)
        {
            if (!IsQuarantined(output)) { var acl = output.GetAccessControl(); acl.AddAccessRule(NoExecute); output.SetAccessControl(acl); }
            var buffer = new byte[256 * 1024];
            for (;;)
            {
                if (stopped()) throw new OperationCanceledException();
                int count;
                try { count = read(buffer, 0, buffer.Length); }
                catch (Exception e) when (network && (e is IOException || e is WebException || e is HttpRequestException ||
                    e is ObjectDisposedException || e is OperationCanceledException)) { throw new ModuleFailure("network"); }
                if (count == 0) break;
                if (output.Position + count > pin.Size) throw new ModuleFailure("size_mismatch");
                // Holding directories prevents renames, but their owner can change
                // an ACL while a read is pending. Stop before the next write.
                using (store.Open(pin, false)) output.Write(buffer, 0, count);
                progress(network ? "downloading" : "adopting", (int)(100 * output.Position / pin.Size));
            }
            progress("verifying", 100);
            output.Flush(true);
            try { ModuleImage.VerifyStream(output, pin.Size, pin.Sha256); }
            catch (InvalidDataException e) { throw network ? new ModuleFailure(e.Message) : new ModuleFailure(e); }
            using (store.Open(pin, false))
            {
                RenameHeld(output.SafeFileHandle, path);
                if (compiled(pin))
                {
                    var acl = output.GetAccessControl();
                    acl.RemoveAccessRuleSpecific(NoExecute);
                    output.SetAccessControl(acl);
                }
            }
        }
        private static void RenameHeld(SafeFileHandle file, string path)
        {
            var name = Encoding.Unicode.GetBytes(path);
            int lengthOffset = 2 * IntPtr.Size, nameOffset = lengthOffset + sizeof(int);
            var bytes = new byte[nameOffset + name.Length + 2];
            Array.Copy(BitConverter.GetBytes(name.Length), 0, bytes, lengthOffset, sizeof(int));
            Array.Copy(name, 0, bytes, nameOffset, name.Length);
            // FILE_RENAME_INFO: ReplaceIfExists = false, RootDirectory = NULL, absolute UTF-16 name.
            if (!SetFileInformationByHandle(file, 3, bytes, (uint)bytes.Length))
                throw new IOException("module_promote", new Win32Exception(Marshal.GetLastWin32Error()));
        }
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)]
        private static extern bool CreateHardLink(string link, string file, IntPtr security);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool SetFileInformationByHandle(SafeFileHandle file, int kind, byte[] info, uint length);
    }
}

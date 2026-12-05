using System;
using System.Collections.Generic;
using System.ComponentModel;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Net;
using System.Net.Http;
using System.Net.Http.Headers;
using System.Runtime.InteropServices;
using System.Security.Authentication;
using System.Text.RegularExpressions;
using System.Threading;
using EightWest.Endpoint;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Agent
{
    internal static class LanInstallPackage
    {
        private const string Changed = "package_changed";
        private const string Untrusted = "package_untrusted";
        private const string DownloadFailed = "download_failed";
        private static readonly HashSet<CacheReservation> ActiveJobs = new HashSet<CacheReservation>();

        private sealed class CacheReservation : IDisposable
        {
            internal readonly string Prefix;
            internal CacheReservation(int jobId) { Prefix = "lan-install-" + jobId.ToString(CultureInfo.InvariantCulture) + "-"; }
            public void Dispose() { lock (ActiveJobs) ActiveJobs.Remove(this); }
        }

        // Reserve before Fetch can create its unique directory. Keep the reservation until local cleanup ends.
        internal static IDisposable ReserveJobCache(int jobId)
        {
            var reservation = new CacheReservation(jobId);
            lock (ActiveJobs) ActiveJobs.Add(reservation);
            return reservation;
        }
        internal static bool IsJobDirectoryName(string name) =>
            name != null && Regex.IsMatch(name, @"\Alan-install-[0-9]{1,10}-[a-f0-9]{32}\z", RegexOptions.CultureInvariant);

        internal static void Remove(string msiPath)
        {
            if (string.IsNullOrEmpty(msiPath) || !string.Equals(Path.GetFullPath(msiPath), msiPath, StringComparison.OrdinalIgnoreCase)
                || Path.GetFileName(msiPath) != "download.msi") return;
            string directory = Path.GetDirectoryName(msiPath);
            if (!IsJobDirectoryName(Path.GetFileName(directory))) return;
            RemoveFailedStaging(() => {
                using (LanDeployStaging.PinDirectories(Path.GetDirectoryName(directory))) RemoveJobDirectory(directory);
            });
        }

        internal static void CleanStaleCache(string cacheRoot)
        {
            if (string.IsNullOrEmpty(cacheRoot) || !Directory.Exists(cacheRoot)) return;
            using (LanDeployStaging.PinDirectories(cacheRoot))
            {
                int otherEntries = 0;
                foreach (var entry in Directory.EnumerateFileSystemEntries(cacheRoot))
                {
                    string name = Path.GetFileName(entry);
                    if (IsJobDirectoryName(name))
                    {
                        lock (ActiveJobs)
                            if (ActiveJobs.Any(job => name.StartsWith(job.Prefix, StringComparison.Ordinal))) continue;
                        RemoveFailedStaging(() => RemoveJobDirectory(entry));
                    }
                    else otherEntries++;
                }
                if (otherEntries > 0) Log.Info("LAN install cache retained other entries " + otherEntries);
            }
        }

        private static void RemoveJobDirectory(string directory)
        {
            const uint deleteAndReadAttributes = 0x10080;
            // Keep the checked directory open without delete sharing until its contents are gone.
            using (var parent = ModuleImage.OpenEntry(directory, true, deleteAndReadAttributes | 1, 1))
            {
                if (!PackageCache.MayEnter(ModuleImage.Inspect(parent).Attributes))
                    throw new InvalidDataException("Unexpected LAN cache entry.");
                var entries = Directory.EnumerateFileSystemEntries(directory).Take(2).ToArray();
                if (entries.Length > 1 || entries.Length == 1 && Path.GetFileName(entries[0]) != "download.msi")
                    throw new InvalidDataException("Unexpected LAN cache contents.");
                if (entries.Length == 1)
                {
                    using (var msi = ModuleImage.OpenEntry(entries[0], false, deleteAndReadAttributes, 1))
                    {
                        var info = ModuleImage.Inspect(msi);
                        if (info.Links != 1 || (info.Attributes & (FileAttributes.Directory | FileAttributes.ReparsePoint | FileAttributes.Device)) != 0)
                            throw new InvalidDataException("Unexpected LAN cache file.");
                        DeleteByHandle(msi);
                    }
                }
                DeleteByHandle(parent);
            }
        }

        private static void DeleteByHandle(SafeFileHandle handle)
        {
            int delete = 1;
            if (!SetFileInformationByHandle(handle, 4, ref delete, sizeof(int)))
                throw new Win32Exception(Marshal.GetLastWin32Error());
        }

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool SetFileInformationByHandle(SafeFileHandle handle, int kind, ref int data, int size);

        private static readonly HttpClient Client = new HttpClient(new HttpClientHandler
        {
            AllowAutoRedirect = false, AutomaticDecompression = DecompressionMethods.None, UseCookies = false,
            SslProtocols = SslProtocols.Tls12
        }) { Timeout = TimeSpan.FromSeconds(120) };

        internal static string ReasonForTrustStatus(int winTrustStatus)
        {
            switch (unchecked((uint)winTrustStatus))
            {
                case 0: return null;
                case 0x80092013: // CRYPT_E_REVOCATION_OFFLINE
                case 0x800B010E: // CERT_E_REVOCATION_FAILURE
                case 0x80092012: // CRYPT_E_NO_REVOCATION_CHECK
                    return "package_revocation_offline";
                default: return Untrusted;
            }
        }

        internal static Uri PackageUrl(string portalUrl, int jobId)
        {
            if (jobId < 1 || !LanInstallPayload.TryPortalBase(portalUrl, out var origin))
                throw new InvalidDataException("Invalid portal or job ID.");
            return new Uri(origin.AbsoluteUri.TrimEnd('/') + "/api/lan_install_package.php?job=" + jobId.ToString(CultureInfo.InvariantCulture));
        }

        internal static FileStream Fetch(string portalUrl, string bearer, int jobId, PackagePin pin,
            CancellationToken stop, out string path, out string reason)
        {
            path = null;
            reason = DownloadFailed;
            string createdDirectory = null;
            try
            {
                stop.ThrowIfCancellationRequested();
                if (string.IsNullOrEmpty(bearer) || pin == null || pin.Bytes < 1 || pin.Bytes > LanDeployer.MaxMsiBytes) return null;
                var url = PackageUrl(portalUrl, jobId);
                string root = WindowsPackageUpdate.CacheRoot;
                WindowsPackageUpdate.PrepareCache(root);
                using (ModuleImage.HoldDirectory(root, true))
                {
                    string directory = Path.Combine(root, "lan-install-" + jobId.ToString(CultureInfo.InvariantCulture) + "-" + Guid.NewGuid().ToString("N"));
                    if (Directory.Exists(directory) || File.Exists(directory)) return null;
                    Directory.CreateDirectory(directory, WindowsPackageUpdate.NewAcl());
                    createdDirectory = directory;
                    using (ModuleImage.HoldDirectory(directory, true))
                    using (var deadline = CancellationTokenSource.CreateLinkedTokenSource(stop))
                    {
                        WindowsPackageUpdate.CheckDirectory(directory, false);
                        deadline.CancelAfter(TimeSpan.FromMinutes(45)); // Same download budget as WindowsPackageUpdate.Prepare.
                        return FetchToFile(Path.Combine(directory, "download.msi"), pin, deadline.Token,
                            () => Download(url, bearer, deadline.Token),
                            file => PackageSignerPolicy.VerifyFile(file, Array.Empty<string>()), WindowsPackageUpdate.Property,
                            out path, out reason);
                    }
                }
            }
            catch (Exception) { reason = DownloadFailed; return null; }
            finally
            {
                if (path == null && createdDirectory != null)
                    RemoveFailedStaging(() => Directory.Delete(createdDirectory, false));
            }
        }

        private static ModuleResponse Download(Uri url, string bearer, CancellationToken stop)
        {
            using (var request = new HttpRequestMessage(HttpMethod.Get, url))
            {
                request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", bearer);
                var response = Client.SendAsync(request, HttpCompletionOption.ResponseHeadersRead, stop).GetAwaiter().GetResult();
                try
                {
                    var content = response.Content;
                    var body = response.StatusCode == HttpStatusCode.OK ? content.ReadAsStreamAsync().GetAwaiter().GetResult() : Stream.Null;
                    if (body.CanTimeout) body.ReadTimeout = 120000;
                    return new ModuleResponse((int)response.StatusCode, content?.Headers.ContentLength ?? -1, null, null, null, body, response);
                }
                catch { response.Dispose(); throw; }
            }
        }

        internal static FileStream FetchToFile(string file, PackagePin pin, CancellationToken stop,
            Func<ModuleResponse> download, Func<string, SignerRoute> signer, Func<string, string, string> property,
            out string path, out string reason)
        {
            path = null;
            reason = DownloadFailed;
            FileStream held = null;
            bool created = false;
            try
            {
                stop.ThrowIfCancellationRequested();
                using (var response = download())
                {
                    if (response.Status == (int)HttpStatusCode.Gone) { reason = Changed; return null; }
                    if (response.Status != (int)HttpStatusCode.OK) return null;
                    if (response.Length >= 0 && response.Length != pin.Bytes) { reason = Changed; return null; }
                    using (stop.Register(response.Dispose))
                    using (var output = new FileStream(file, FileMode.CreateNew, FileAccess.Write, FileShare.None))
                    {
                        created = true;
                        WindowsPackageUpdate.CopyDownload(response.Body, output, pin.Bytes, stop);
                    }
                }
                stop.ThrowIfCancellationRequested();
                held = WindowsPackageUpdate.HoldFile(file);
                WindowsPackageUpdate.VerifyBytes(file, pin.Bytes, pin.Sha256);
                stop.ThrowIfCancellationRequested();
                reason = VerifySignerAndLayout(file, signer, property);
                if (reason != null) return null;
                stop.ThrowIfCancellationRequested();
                path = file;
                return held;
            }
            catch (UpdateFailure e) when (e.Message == UpdateFailure.Bytes && !stop.IsCancellationRequested)
            { reason = Changed; return null; }
            catch (Exception) { reason = DownloadFailed; return null; }
            finally
            {
                if (path == null)
                {
                    try { held?.Dispose(); }
                    finally { if (created) RemoveFailedStaging(() => File.Delete(file)); }
                }
            }
        }

        private static void RemoveFailedStaging(Action remove)
        {
            for (int attempt = 0; ; attempt++)
            {
                try { remove(); return; }
                catch (DirectoryNotFoundException) { return; }
                catch (FileNotFoundException) { return; }
                catch (Exception e) when (attempt < 3 && (e is IOException && (e.HResult & 0xffff) == 32
                    || (e as Win32Exception ?? e.InnerException as Win32Exception)?.NativeErrorCode == 32))
                {
                    Thread.Sleep(100); // A concurrent reader may still be releasing its file handle.
                }
                catch (Exception e) when (e is IOException || e is UnauthorizedAccessException || e is Win32Exception || e is InvalidDataException)
                {
                    Log.Warn("LAN install cache entry retained " + e.GetType().Name + " " + e.HResult);
                    return;
                }
            }
        }

        private static string VerifySignerAndLayout(string file, Func<string, SignerRoute> signer, Func<string, string, string> property)
        {
            SignerRoute route;
            try { route = signer(file); }
            catch (UpdateFailure e) when (e.WinTrustStatus.HasValue) { return ReasonForTrustStatus(e.WinTrustStatus.Value) ?? Untrusted; }
            catch (Exception) { return Untrusted; }
            if (route != SignerRoute.Identity && route != SignerRoute.SameSigner) return Untrusted;
            try { return property(file, "MP_PACKAGE_LAYOUT") == "core-v2" ? null : Untrusted; }
            catch (Exception) { return Untrusted; }
        }
    }
}

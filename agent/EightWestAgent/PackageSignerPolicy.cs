using System;
using System.Collections.Generic;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.Security.Cryptography.X509Certificates;

namespace EightWest.Agent
{
    internal enum SignerRoute { None, Identity, ReleaseThumbprint, SameSigner }

    internal static class PackageSignerPolicy
    {
        internal const string CommonName = "8 West Ventures, LLC";
        internal const string Organization = "8 West Ventures, LLC";
        internal const string IdentityEku = "1.3.6.1.4.1.311.97.54029777.674671753.350979685.720445093";
        internal const string RootThumbprint = "F40042E2E5F7E8EF8189FED15519AECE42C3BFA2";

        private static readonly Lazy<string> AgentSigner = new Lazy<string>(() =>
        {
            try
            {
                return WithVerifiedSigner(typeof(Worker).Assembly.Location, (leaf, chain) => leaf.Thumbprint);
            }
            catch { return null; }
        });

        internal static SignerRoute Decide(X509Certificate2 leaf, X509Certificate2 chainRoot,
            IEnumerable<string> directiveThumbprints, string agentSignerThumbprint)
        {
            if (leaf == null) return SignerRoute.None;
            if (string.Equals(chainRoot?.Thumbprint, RootThumbprint, StringComparison.OrdinalIgnoreCase) && HasSubject(leaf))
            {
                if (leaf.Extensions.OfType<X509EnhancedKeyUsageExtension>()
                    .Any(ext => ext.EnhancedKeyUsages.Cast<System.Security.Cryptography.Oid>().Any(oid => oid.Value == IdentityEku)))
                    return SignerRoute.Identity;
                // S7 removes this fallback one release after the first release carrying S6.
                if (directiveThumbprints != null && directiveThumbprints.Contains(leaf.Thumbprint, StringComparer.OrdinalIgnoreCase))
                    return SignerRoute.ReleaseThumbprint;
            }
            return string.Equals(leaf.Thumbprint, agentSignerThumbprint, StringComparison.OrdinalIgnoreCase)
                ? SignerRoute.SameSigner : SignerRoute.None;
        }

        internal static SignerRoute VerifyFile(string path, IEnumerable<string> directiveThumbprints) =>
            WithVerifiedSigner(path, (leaf, extra) =>
            {
                using (var root = ChainRoot(leaf, extra))
                {
                    var route = Decide(leaf, root, directiveThumbprints, AgentSigner.Value);
                    if (route == SignerRoute.None) throw new UpdateFailure("The package signer is not accepted.");
                    string reason = route == SignerRoute.Identity ? "the verified 8 West identity" :
                        route == SignerRoute.ReleaseThumbprint ? "the approved release thumbprint" : "the running agent's signer";
                    Log.Info("Accepted the package signer using " + reason + " (" + route + "). Certificate " + leaf.Thumbprint + ".");
                    return route;
                }
            });

        internal static X509Certificate2 ChainRoot(X509Certificate2 leaf, X509Certificate2Collection extra)
        {
            using (var chain = new X509Chain())
            {
                chain.ChainPolicy.ExtraStore.AddRange(extra);
                chain.ChainPolicy.RevocationMode = X509RevocationMode.NoCheck;
                chain.ChainPolicy.VerificationFlags = X509VerificationFlags.IgnoreNotTimeValid |
                    X509VerificationFlags.IgnoreEndRevocationUnknown | X509VerificationFlags.IgnoreCertificateAuthorityRevocationUnknown |
                    X509VerificationFlags.IgnoreRootRevocationUnknown;
                const X509ChainStatusFlags allowed = X509ChainStatusFlags.NotTimeValid |
                    X509ChainStatusFlags.RevocationStatusUnknown | X509ChainStatusFlags.OfflineRevocation;
                if (!chain.Build(leaf) || chain.ChainElements.Count == 0 || chain.ChainStatus.Any(s => (s.Status & ~allowed) != 0))
                    return null;
                return new X509Certificate2(chain.ChainElements[chain.ChainElements.Count - 1].Certificate);
            }
        }

        // Decode each attribute of the distinguished name, including multi-valued RDNs.
        private static bool HasSubject(X509Certificate2 cert)
        {
            var raw = cert.SubjectName.RawData;
            uint length = 0;
            if (!CryptDecodeObjectEx(1, new IntPtr(20), raw, (uint)raw.Length, 0x8000, IntPtr.Zero, out var buffer, ref length))
                return false;
            try
            {
                var name = Marshal.PtrToStructure<NativeArray>(buffer);
                int cn = 0, organization = 0;
                for (var i = 0; i < name.Count; i++)
                {
                    var rdn = At<NativeArray>(name.Items, i);
                    for (var j = 0; j < rdn.Count; j++)
                    {
                        var attr = At<NameAttribute>(rdn.Items, j);
                        var oid = Marshal.PtrToStringAnsi(attr.Oid);
                        if (oid != "2.5.4.3" && oid != "2.5.4.10") continue;
                        var expected = oid == "2.5.4.3" ? CommonName : Organization;
                        if (attr.Type < 3 || attr.Value.Count != expected.Length * 2 ||
                            !string.Equals(Marshal.PtrToStringUni(attr.Value.Items, expected.Length), expected, StringComparison.Ordinal))
                            return false;
                        if (oid == "2.5.4.3") cn++; else organization++;
                    }
                }
                return cn == 1 && organization == 1;
            }
            finally { LocalFree(buffer); }
        }

        private static T At<T>(IntPtr start, int index) where T : struct =>
            Marshal.PtrToStructure<T>(IntPtr.Add(start, checked(index * Marshal.SizeOf<T>())));

        // Read the leaf from the signature Windows actually verified. Another signature or
        // a timestamp on the same file must never supply the identity for this decision.
        private static T WithVerifiedSigner<T>(string path, Func<X509Certificate2, X509Certificate2Collection, T> inspect)
        {
            using (var hold = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.Read))
            {
                var file = new TrustFile { Size = (uint)Marshal.SizeOf<TrustFile>(), Path = path, File = hold.SafeFileHandle.DangerousGetHandle() };
                var pointer = Marshal.AllocHGlobal(Marshal.SizeOf<TrustFile>());
                Marshal.StructureToPtr(file, pointer, false);
                var data = new TrustData { Size = (uint)Marshal.SizeOf<TrustData>(), UI = 2, Revocation = 1, Choice = 1,
                    File = pointer, StateAction = 1, Flags = 0x80 };
                var action = new Guid("00AAC56B-CD44-11d0-8CC2-00C04FC295EE");
                var certs = new X509Certificate2Collection();
                try
                {
                    int status = WinVerifyTrust(new IntPtr(-1), ref action, ref data);
                    if (status != 0)
                        throw new UpdateFailure("Windows could not verify the file signature.", status);
                    var provider = WTHelperProvDataFromStateData(data.State);
                    var signer = provider == IntPtr.Zero ? IntPtr.Zero : WTHelperGetProvSignerFromChain(provider, 0, false, 0);
                    if (signer == IntPtr.Zero) throw new UpdateFailure("Windows did not identify the package signer.");
                    var count = Marshal.PtrToStructure<SignerHeader>(signer).CertificateCount;
                    if (count == 0 || count > 128) throw new UpdateFailure("Windows reported an invalid signer chain.");
                    for (uint i = 0; i < count; i++)
                    {
                        var item = WTHelperGetProvCertFromChain(signer, i);
                        if (item == IntPtr.Zero) throw new UpdateFailure("Windows did not supply a signer certificate.");
                        var context = Marshal.PtrToStructure<ProviderCertificate>(item).Context;
                        certs.Add(new X509Certificate2(context));
                    }
                    // The leaf context also carries the signature's certificate store. An
                    // embedded intermediate may be absent from the path selected by Windows.
                    var leafContext = Marshal.PtrToStructure<CertContext>(certs[0].Handle);
                    if (leafContext.Store != IntPtr.Zero)
                    {
                        using (var embedded = new X509Store(leafContext.Store))
                            certs.AddRange(embedded.Certificates);
                    }
                    return inspect(certs[0], certs);
                }
                finally
                {
                    foreach (var cert in certs) cert.Dispose();
                    data.StateAction = 2;
                    WinVerifyTrust(new IntPtr(-1), ref action, ref data);
                    Marshal.DestroyStructure<TrustFile>(pointer);
                    Marshal.FreeHGlobal(pointer);
                }
            }
        }

        [StructLayout(LayoutKind.Sequential)] private struct NativeArray { public int Count; public IntPtr Items; }
        [StructLayout(LayoutKind.Sequential)] private struct NameAttribute { public IntPtr Oid; public uint Type; public NativeArray Value; }
        [StructLayout(LayoutKind.Sequential)] private struct CertContext { public uint Encoding; public IntPtr Encoded; public uint Size; public IntPtr Info, Store; }
        [StructLayout(LayoutKind.Sequential)] private struct SignerHeader { public uint Size, TimeLow, TimeHigh, CertificateCount; }
        [StructLayout(LayoutKind.Sequential)] private struct ProviderCertificate { public uint Size; public IntPtr Context; }
        [StructLayout(LayoutKind.Sequential, CharSet = CharSet.Unicode)] private struct TrustFile
        { public uint Size; [MarshalAs(UnmanagedType.LPWStr)] public string Path; public IntPtr File, Subject; }
        [StructLayout(LayoutKind.Sequential)] private struct TrustData
        { public uint Size; public IntPtr Policy, Sip; public uint UI, Revocation, Choice; public IntPtr File; public uint StateAction; public IntPtr State, Url; public uint Flags, Context; public IntPtr Signature; }
        [DllImport("wintrust.dll", ExactSpelling = true)] private static extern int WinVerifyTrust(IntPtr window, ref Guid action, ref TrustData data);
        [DllImport("wintrust.dll")] private static extern IntPtr WTHelperProvDataFromStateData(IntPtr state);
        [DllImport("wintrust.dll")] private static extern IntPtr WTHelperGetProvSignerFromChain(IntPtr data, uint index, bool counter, uint counterIndex);
        [DllImport("wintrust.dll")] private static extern IntPtr WTHelperGetProvCertFromChain(IntPtr signer, uint index);
        [DllImport("crypt32.dll")] private static extern bool CryptDecodeObjectEx(uint encoding, IntPtr type, byte[] input, uint size, uint flags, IntPtr parameters, out IntPtr decoded, ref uint length);
        [DllImport("kernel32.dll")] private static extern IntPtr LocalFree(IntPtr memory);
    }
}

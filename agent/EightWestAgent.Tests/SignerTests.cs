using System;
using System.IO;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;

namespace EightWest.Agent.Tests
{
    internal static class SignerTests
    {
        private const string Subject = "CN=\"8 West Ventures, LLC\", O=\"8 West Ventures, LLC\"";

        private static X509Certificate2 Fixture(string name) => new X509Certificate2(
            Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "fixtures", "signer", name + ".pem"));

        private static X509Certificate2 Make(RSA key, string subject, bool identity, X509Certificate2 issuer = null)
        {
            var request = new CertificateRequest(new X500DistinguishedName(subject), key, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
            var usages = new OidCollection { new Oid("1.3.6.1.5.5.7.3.3") };
            if (identity) usages.Add(new Oid(PackageSignerPolicy.IdentityEku));
            request.CertificateExtensions.Add(new X509EnhancedKeyUsageExtension(usages, false));
            return issuer == null ? request.CreateSelfSigned(DateTimeOffset.UtcNow.AddDays(-1), DateTimeOffset.UtcNow.AddDays(1)) :
                request.Create(issuer, DateTimeOffset.UtcNow.AddHours(-1), DateTimeOffset.UtcNow.AddHours(1), Guid.NewGuid().ToByteArray());
        }

        private static X509Certificate2 Authority(RSA key, X509Certificate2 issuer = null)
        {
            var request = new CertificateRequest("CN=Updater " + Guid.NewGuid().ToString("N"), key, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
            request.CertificateExtensions.Add(new X509BasicConstraintsExtension(true, false, 0, true));
            request.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.KeyCertSign, true));
            if (issuer == null) return request.CreateSelfSigned(DateTimeOffset.UtcNow.AddDays(-2), DateTimeOffset.UtcNow.AddDays(2));
            using (var cert = request.Create(issuer, DateTimeOffset.UtcNow.AddDays(-1), DateTimeOffset.UtcNow.AddDays(1), Guid.NewGuid().ToByteArray()))
                return cert.CopyWithPrivateKey(key);
        }

        private static void RealChain(Action<bool, string> check, X509Certificate2 leaf, X509Certificate2 ca,
            X509Certificate2 pca, X509Certificate2 fixtureRoot)
        {
            if (fixtureRoot.Thumbprint != PackageSignerPolicy.RootThumbprint) throw new InvalidDataException("Wrong public root fixture.");
            using (var roots = new X509Store(StoreName.Root, StoreLocation.LocalMachine))
            {
                roots.Open(OpenFlags.ReadOnly);
                bool missing = roots.Certificates.Find(X509FindType.FindByThumbprint, fixtureRoot.Thumbprint, false).Count == 0;
                if (missing)
                {
                    if (Environment.GetEnvironmentVariable("RUNNER_ENVIRONMENT") != "github-hosted")
                        throw new InvalidOperationException("H1 needs the Microsoft Identity Verification Root 2020. The disposable GitHub runner installs the public fixture when missing.");
                    roots.Close();
                    roots.Open(OpenFlags.ReadWrite);
                    roots.Add(fixtureRoot);
                }
                try
                {
                    using (var actual = PackageSignerPolicy.ChainRoot(leaf, new X509Certificate2Collection(new[] { ca, pca })))
                        check(actual?.Thumbprint == fixtureRoot.Thumbprint &&
                            PackageSignerPolicy.Decide(leaf, actual, Array.Empty<string>(), null) == SignerRoute.Identity,
                            "H1 shipped chain builder accepts Identity with two intermediates and " + (missing ? "the fixture root on the disposable runner" : "the machine root"));
                }
                finally { if (missing) roots.Remove(fixtureRoot); }
            }
        }

        internal static void Run(Action<bool, string> check)
        {
            using (var leaf = Fixture("leaf-2026-11-15"))
            using (var ca = Fixture("intermediate-eoc-ca-03"))
            using (var pca = Fixture("intermediate-pca-2021"))
            using (var root = Fixture("root-2020"))
            using (var key = RSA.Create(2048))
            using (var issuerKey = RSA.Create(2048))
            using (var issuer = Authority(issuerKey))
            using (var intermediateKey = RSA.Create(2048))
            using (var intermediate = Authority(intermediateKey, issuer))
            using (var alternate = Make(key, Subject, true, intermediate))
            using (var plain = Make(key, Subject, false))
            using (var other = Make(key, "CN=Other, O=Elsewhere", true))
            using (var wrongCn = Make(key, "CN=\"x 8 West Ventures, LLC y\", O=\"8 West Ventures, LLC\"", true))
            using (var wrongO = Make(key, "CN=\"8 West Ventures, LLC\", O=Elsewhere", true))
            {
                RealChain(check, leaf, ca, pca, root);
                void Route(X509Certificate2 signer, X509Certificate2 anchor, string pin, string agent, SignerRoute want, string name) =>
                    check(PackageSignerPolicy.Decide(signer, anchor, new[] { pin }, agent) == want, "H1 " + name);
                using (var incomplete = PackageSignerPolicy.ChainRoot(alternate, new X509Certificate2Collection(issuer)))
                    check(incomplete == null, "H1 the missing, freshly generated intermediate cannot be supplied by a machine cache");
                using (var untrusted = PackageSignerPolicy.ChainRoot(alternate, new X509Certificate2Collection(new[] { intermediate, issuer })))
                    check(untrusted == null, "H1 a complete chain to an untrusted root is refused");
                var kernel = Path.Combine(Environment.SystemDirectory, "ntoskrnl.exe");
                var embedded = new X509Certificate2Collection();
                embedded.Import(kernel);
                try
                {
                    using (var windows = new X509Certificate2(X509Certificate.CreateFromSignedFile(kernel)))
                    using (var otherRoot = PackageSignerPolicy.ChainRoot(windows, embedded))
                    {
                        check(otherRoot != null && otherRoot.Thumbprint != PackageSignerPolicy.RootThumbprint, "H1 Windows chains to a different trusted root");
                        Route(alternate, otherRoot, alternate.Thumbprint, null, SignerRoute.None, "matching identity details and release pin with another root");
                    }
                }
                finally { foreach (var cert in embedded) cert.Dispose(); }
                Route(plain, root, null, null, SignerRoute.None, "identity EKU required");
                Route(other, root, null, null, SignerRoute.None, "other publisher");
                Route(wrongCn, root, null, null, SignerRoute.None, "exact common name");
                Route(wrongO, root, null, null, SignerRoute.None, "exact organization");
                Route(leaf, other, null, null, SignerRoute.None, "identity under other root");
                Route(plain, root, plain.Thumbprint, null, SignerRoute.ReleaseThumbprint, "release rollover");
                Route(wrongCn, root, wrongCn.Thumbprint, null, SignerRoute.None, "release common name");
                Route(wrongO, root, wrongO.Thumbprint, null, SignerRoute.None, "release organization");
                Route(plain, other, plain.Thumbprint, null, SignerRoute.None, "release under other root");
                Route(plain, root, other.Thumbprint, null, SignerRoute.None, "missing release pin");
                Route(leaf, null, leaf.Thumbprint, null, SignerRoute.None, "unclean chain");
                Route(other, null, null, other.Thumbprint, SignerRoute.SameSigner, "trusted agent leaf");
                Route(other, null, null, plain.Thumbprint, SignerRoute.None, "different agent signer");
                Route(other, null, null, null, SignerRoute.None, "unsigned agent");
            }
        }
    }
}

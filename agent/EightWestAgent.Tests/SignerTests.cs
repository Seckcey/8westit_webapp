using System;
using System.IO;
using System.Linq;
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

        private static X509Certificate2 Authority(RSA key)
        {
            var request = new CertificateRequest("CN=Updater fixture authority", key, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
            request.CertificateExtensions.Add(new X509BasicConstraintsExtension(true, false, 0, true));
            request.CertificateExtensions.Add(new X509KeyUsageExtension(X509KeyUsageFlags.KeyCertSign, true));
            return request.CreateSelfSigned(DateTimeOffset.UtcNow.AddDays(-1), DateTimeOffset.UtcNow.AddDays(1));
        }

        internal static void Run(Action<bool, string> check)
        {
            using (var leaf = Fixture("leaf-2026-11-15"))
            using (var ca = Fixture("intermediate-eoc-ca-03"))
            using (var pca = Fixture("intermediate-pca-2021"))
            using (var root = Fixture("root-2020"))
            using (var chain = new X509Chain())
            using (var key = RSA.Create(2048))
            using (var issuerKey = RSA.Create(2048))
            using (var issuer = Authority(issuerKey))
            using (var alternate = Make(key, Subject, true, issuer))
            using (var plain = Make(key, Subject, false))
            using (var other = Make(key, "CN=Other, O=Elsewhere", true))
            using (var wrongCn = Make(key, "CN=\"x 8 West Ventures, LLC y\", O=\"8 West Ventures, LLC\"", true))
            using (var wrongO = Make(key, "CN=\"8 West Ventures, LLC\", O=Elsewhere", true))
            {
                chain.ChainPolicy.RevocationMode = X509RevocationMode.NoCheck;
                chain.ChainPolicy.VerificationTime = leaf.NotBefore.AddHours(1);
                chain.ChainPolicy.ExtraStore.AddRange(new[] { ca, pca, root });
                // A test computer need not have the supplied public root in its own trust store.
                chain.ChainPolicy.VerificationFlags = X509VerificationFlags.AllowUnknownCertificateAuthority;
                check(chain.Build(leaf) && chain.ChainElements.Cast<X509ChainElement>().Select(x => x.Certificate.Thumbprint)
                    .SequenceEqual(new[] { leaf.Thumbprint, ca.Thumbprint, pca.Thumbprint, root.Thumbprint }), "H1 supplied four-certificate path");
                void Route(X509Certificate2 signer, X509Certificate2 anchor, string pin, string agent, SignerRoute want, string name) =>
                    check(PackageSignerPolicy.Decide(signer, anchor, new[] { pin }, agent) == want, "H1 " + name);
                Route(leaf, root, null, null, SignerRoute.Identity, "real identity");
                using (var alternateChain = new X509Chain())
                {
                    alternateChain.ChainPolicy.RevocationMode = X509RevocationMode.NoCheck;
                    alternateChain.ChainPolicy.VerificationFlags = X509VerificationFlags.AllowUnknownCertificateAuthority;
                    alternateChain.ChainPolicy.ExtraStore.Add(issuer);
                    check(alternateChain.Build(alternate) && alternateChain.ChainElements.Count == 2, "H1 synthetic alternate chain");
                    Route(alternate, alternateChain.ChainElements[1].Certificate, alternate.Thumbprint, null,
                        SignerRoute.None, "same name and EKU under a different issuing root");
                }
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

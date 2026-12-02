using System;
using System.Collections.Generic;
using System.IO;

namespace EightWest.Agent.Tests
{
    internal static class InstallIntakeTests
    {
        // The fake has the same commit boundary as the transacted 64-bit key.
        private sealed class FakeKey : IInstallIntakeKey
        {
            internal readonly Dictionary<string, object> Values;
            private readonly Dictionary<string, object> staged;
            internal string FailAt;

            internal FakeKey(string property, string path, string credential)
            {
                Values = new Dictionary<string, object> {
                    ["EnrollToken"] = property, ["InstallSource"] = path, ["EnrollKey"] = credential, ["InstallReported"] = 31
                };
                staged = new Dictionary<string, object>(Values);
            }

            private void Check(string operation)
            {
                if (FailAt == operation) throw new IOException("private file name or value");
            }

            public string Read(string name) { Check("read " + name); return staged[name] as string; }
            public void Write(string name, object value) { Check("write " + name); staged[name] = value; }
            public void Commit()
            {
                Check("commit");
                foreach (var pair in staged) Values[pair.Key] = pair.Value;
            }
            public void Dispose() { }
        }

        internal static void Run(Action<bool, string> check)
        {
            var token = "k1z-" + new string('a', 26);
            var other = "k1z141z3-" + new string('x', 26);
            var key = new string('a', 64);
            var source = @"C:\Downloads\Milepost-Client-" + token + ".msi";
            foreach (var noToken in new[] { null, "renamed.msi", @"C:\Downloads\" + token + @"\renamed.msi",
                "Milepost-" + token.Substring(1) + ".msi", "x" + token + ".msi", token + "y.msi" })
                check(EnrollToken.FromFileName(noToken) == null, "row 18 tokenless, broken or directory-only name");
            foreach (var suffix in new[] { ".msi", " (1).msi", " - Copy.msi" })
                check(EnrollToken.FromFileName(@"C:\Downloads\Acme-" + token + "-" + other.ToUpperInvariant() + suffix) == other,
                    "row 18 last candidate in the basename, case folded, browser suffix preserved");
            check(EnrollToken.FromFileName("Acme-" + token + "-" + other.Replace("141z3", "141z4") + ".msi") == null,
                "row 18 invalid final id cannot select an earlier token from the customer name");

            check(EnrollKeyGuard.IsRealKey(token) && EnrollKeyGuard.IsRealKey(other.ToUpperInvariant()) && EnrollKeyGuard.IsRealKey(key),
                "row 23 accepts the two credential forms including the maximum unsigned id");
            foreach (var bad in new[] { " " + token, token + "\n", token + "\0", token.Replace("k1z-", "k01z-"),
                other.Replace("141z3", "141z4"), token.Substring(0, token.Length - 1), token + "a",
                token.Replace('a', 'i'), token.Replace('a', 'l'), token.Replace('a', 'o'), token.Replace('a', 'u'),
                token.Replace('k', '\u212a'), EnrollKeyGuard.Placeholder })
                check(!EnrollKeyGuard.IsRealKey(bad), "row 23 rejects noncanonical, malformed and out-of-range credentials");
            check(EnrollKeyGuard.Decide(EnrollKeyGuard.Placeholder, token) == EnrollKeyGuard.Action.RestoreRegistry
                && EnrollKeyGuard.Decide(other, token) == EnrollKeyGuard.Action.SaveLastGood, "row 23 token survives the existing restore/save decisions");

            void Intake(string property, string path, string slot, string lastGood, string expected, string reason,
                        string expanded = null, int expectedExpansions = 0)
            {
                var registry = new FakeKey(property, path, slot);
                int expansions = 0;
                var summary = InstallIntake.Apply(lastGood, () => registry, p => { ++expansions; return expanded; });
                check(summary == reason && (string)registry.Values["EnrollKey"] == expected && expansions == expectedExpansions,
                    "row 18 install instruction precedence and expansion: " + reason);
                check((string)registry.Values["EnrollToken"] == "" && (string)registry.Values["InstallSource"] == ""
                    && (int)registry.Values["InstallReported"] == (reason == "none" ? 31 : 0), "row 15 one-shot cleanup and stage marker");
            }
            Intake(" " + other.ToUpperInvariant() + " ", source, key, null, other, "from the property");
            Intake("bad", source, EnrollKeyGuard.Placeholder, key, token, "from the file name");
            Intake("", source, key, other, key, "none");
            Intake("", source, key.ToUpperInvariant(), key, token, "from the file name");
            Intake("", source, other, token, other, "none");
            Intake(token, source, token, token, token, "from the property");
            Intake(null, @"C:\Cache\update.msi", key, key, key, "none");
            Intake(null, @"C:\DOWNLO~1\MILEPO~1.MSI", "", null, token, "from the file name", source, 1);
            Intake(null, @"C:\DOWNLO~1\MILEPO~1.MSI", null, null, null, "none", null, 1);
            Intake(null, @"C:\DOWNLO~1\MILEPO~1.MSI", key, null, key, "none");
            foreach (var failure in new[] { "read EnrollKey", "read InstallSource", "read EnrollToken", "write EnrollKey",
                "write EnrollToken", "write InstallSource", "write InstallReported", "commit" })
            {
                var registry = new FakeKey(other, source, key) { FailAt = failure };
                var result = InstallIntake.Apply(key, () => registry, p => null);
                check(result == "failed:IOException" && (string)registry.Values["EnrollKey"] == key
                    && (string)registry.Values["EnrollToken"] == other && (string)registry.Values["InstallSource"] == source
                    && (int)registry.Values["InstallReported"] == 31, "row 15 failure leaves every value intact and reports only the exception type");
            }
        }
    }
}

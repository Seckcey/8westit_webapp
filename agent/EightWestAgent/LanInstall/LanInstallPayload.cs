using System;
using System.Collections;
using System.Collections.Generic;
using System.Text.RegularExpressions;
using System.Web.Script.Serialization;

namespace EightWest.Agent
{
    internal sealed class LanTarget
    {
        internal readonly string Ip, Mac, Name;

        internal LanTarget(string ip, string mac, string name)
        {
            Ip = ip;
            Mac = mac;
            Name = name;
        }
    }

    internal sealed class PackagePin
    {
        internal readonly string CatalogSha256, Sha256, Version;
        internal readonly long Bytes;

        internal PackagePin(string catalogSha256, string sha256, long bytes, string version)
        {
            CatalogSha256 = catalogSha256;
            Sha256 = sha256;
            Bytes = bytes;
            Version = version;
        }
    }

    internal sealed class LanInstallPayload
    {
        private static readonly Regex MacForm = new Regex(@"\A(?:[0-9A-F]{2}:){5}[0-9A-F]{2}\z");
        private static readonly Regex DigestForm = new Regex(@"\A[a-f0-9]{64}\z");
        private static readonly Regex VersionForm = new Regex(@"\A[0-9]+\.[0-9]+\.[0-9]+\z");
        // JavaScriptSerializer treats the key "__type" as CLR metadata, even when escaped.
        // Match only that object member name. Its value is ordinary unknown claim data.
        private static readonly Regex SerializerTypeKey = new Regex(
            @"(?<!\\)""(?:_|\\u005[fF]){2}(?:t|\\u0074)(?:y|\\u0079)(?:p|\\u0070)(?:e|\\u0065)""(?=[ \t\r\n]*:)");

        internal int JobId { get; set; }
        internal List<LanTarget> Targets { get; private set; }
        internal PackagePin Package { get; private set; }
        internal string AccountMode { get; private set; }
        internal char[] CredUser { get; private set; }
        internal char[] CredPass { get; private set; }
        internal char[] EnrollToken { get; private set; }

        internal void Clear()
        {
            if (CredUser != null) Array.Clear(CredUser, 0, CredUser.Length);
            if (CredPass != null) Array.Clear(CredPass, 0, CredPass.Length);
            if (EnrollToken != null) Array.Clear(EnrollToken, 0, EnrollToken.Length);
            CredUser = CredPass = EnrollToken = null;
        }

        internal static bool TryPortalBase(string value, out Uri uri)
        {
            return Uri.TryCreate(value?.TrimEnd('/'), UriKind.Absolute, out uri) && uri.IsWellFormedOriginalString()
                && uri.Scheme == Uri.UriSchemeHttps && uri.Query.Length == 0 && uri.Fragment.Length == 0
                && uri.GetComponents(UriComponents.UserInfo | UriComponents.KeepDelimiter, UriFormat.UriEscaped).Length == 0;
        }

        private static string RawPath(Uri uri)
        {
            int start = uri.OriginalString.IndexOf('/', uri.Scheme.Length + Uri.SchemeDelimiter.Length);
            return start < 0 ? "" : uri.OriginalString.Substring(start);
        }

        internal static bool TryParse(string json, string portalUrl, out LanInstallPayload p, out string error)
        {
            p = null;
            error = "Invalid install payload.";
            Dictionary<string, object> job;
            // Serializer exceptions can quote the input, including credentials.
            try
            {
                var serializer = new JavaScriptSerializer();
                if (json == null || json.Length > serializer.MaxJsonLength) return false;
                // A literal slash has the same JSON value as an escaped slash. Using it here
                // keeps the framework from converting a quoted /Date(...)/ credential to DateTime.
                string data = SerializerTypeKey.Replace(json, "\"_type\"").Replace("\"\\/Date(", "\"/Date(");
                job = serializer.DeserializeObject(data) as Dictionary<string, object>;
            }
            catch (Exception) { return false; }
            if (job == null) return false;

            if (job.TryGetValue("base_url", out var supplied)
                && (!TryPortalBase(supplied as string, out var claimed) || !TryPortalBase(portalUrl, out var own)
                    || !own.Equals(claimed) || RawPath(own) != RawPath(claimed)))
            { error = "Invalid portal address."; return false; }

            var targets = ReadTargets(job.GetValueOrDefaultSafe("targets") as IList);
            if (targets == null) { error = "Invalid install targets."; return false; }
            var package = ReadPackage(job.GetValueOrDefaultSafe("package") as Dictionary<string, object>);
            if (package == null) { error = "Invalid installer pin."; return false; }

            var account = job.GetValueOrDefaultSafe("account") as Dictionary<string, object>;
            string mode = account.GetValueOrDefaultSafe("mode") as string;
            string user = job.GetValueOrDefaultSafe("cred_user") as string;
            string pass = job.GetValueOrDefaultSafe("cred_pass") as string;
            switch (mode)
            {
                case "machine":
                    if (job.ContainsKey("cred_user") || job.ContainsKey("cred_pass"))
                    { error = "Unexpected credentials for the machine account."; return false; }
                    break;
                case "stored":
                case "once":
                    if (string.IsNullOrEmpty(user) || string.IsNullOrEmpty(pass))
                    { error = "Missing deploy account credentials."; return false; }
                    break;
                default:
                    error = "Invalid deploy account mode.";
                    return false;
            }

            string token = EightWest.Agent.EnrollToken.Parse(job.GetValueOrDefaultSafe("enroll_token") as string);
            if (token == null) { error = "Invalid enrollment token."; return false; }

            // Make wipeable copies only after all fields pass. The claim JSON belongs to the caller.
            p = new LanInstallPayload
            {
                Targets = targets, Package = package, AccountMode = mode,
                CredUser = user?.ToCharArray(), CredPass = pass?.ToCharArray(), EnrollToken = token.ToCharArray()
            };
            error = null;
            return true;
        }

        private static List<LanTarget> ReadTargets(IList rows)
        {
            if (rows == null || rows.Count < 1 || rows.Count > LanDeployer.MaxTargets) return null;
            var targets = new List<LanTarget>(rows.Count);
            var seen = new HashSet<string>(StringComparer.Ordinal);
            foreach (var item in rows)
            {
                if (!(item is Dictionary<string, object> row)) return null;
                string ip = row.GetValueOrDefaultSafe("ip") as string;
                if (!LanDeployer.TryNormalizeTarget(ip, out var canonical) || canonical != ip || !seen.Add(ip)) return null;
                object mac = row.GetValueOrDefaultSafe("mac"), name = row.GetValueOrDefaultSafe("name");
                if (mac != null && (!(mac is string m) || !MacForm.IsMatch(m))) return null;
                if (name != null && (!(name is string n) || n.Length > 255)) return null;
                targets.Add(new LanTarget(ip, (string)mac, (string)name));
            }
            return targets;
        }

        private static PackagePin ReadPackage(Dictionary<string, object> package)
        {
            string catalog = package.GetValueOrDefaultSafe("catalog_sha256") as string;
            string sha = package.GetValueOrDefaultSafe("sha256") as string;
            string version = package.GetValueOrDefaultSafe("version") as string;
            object bytes = package.GetValueOrDefaultSafe("bytes");
            if (catalog == null || !DigestForm.IsMatch(catalog) || sha == null || !DigestForm.IsMatch(sha)
                || version == null || !VersionForm.IsMatch(version) || !(bytes is int || bytes is long)) return null;
            long size = Convert.ToInt64(bytes);
            return size >= 1 && size <= LanDeployer.MaxMsiBytes ? new PackagePin(catalog, sha, size, version) : null;
        }
    }
}

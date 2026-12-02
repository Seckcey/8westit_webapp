using System;
using System.Text.RegularExpressions;

namespace EightWest.Agent
{
    // The agent recognizes the wire form. Only the portal verifies its MAC.
    public static class EnrollToken
    {
        private const string Form = @"[kK]([1-9a-zA-Z][0-9a-zA-Z]{0,6})-[0-9a-hA-HjJkKmMnNp-tP-Tv-zV-Z]{26}";
        private static readonly Regex Whole = new Regex(@"\A" + Form + @"\z");
        private static readonly Regex InName = new Regex(@"(?<![a-zA-Z0-9])" + Form + @"(?![a-zA-Z0-9])");

        private static string Candidate(Match match)
        {
            if (!match.Success) return null;
            long id = 0;
            foreach (var ch in match.Groups[1].Value.ToLowerInvariant())
                id = id * 36 + (ch <= '9' ? ch - '0' : ch - 'a' + 10);
            return id <= uint.MaxValue ? match.Value.ToLowerInvariant() : null;
        }

        public static string Parse(string value)
        {
            return value == null || value.Length < 29 || value.Length > 35 ? null : Candidate(Whole.Match(value));
        }

        public static string FromFileName(string path)
        {
            if (string.IsNullOrEmpty(path)) return null;
            var basename = path.Substring(Math.Max(path.LastIndexOf('\\'), path.LastIndexOf('/')) + 1);
            var matches = InName.Matches(basename);
            return matches.Count == 0 ? null : Candidate(matches[matches.Count - 1]);
        }
    }
}

using System;

namespace EightWest.Agent
{
    /// <summary>
    /// Pure, side-effect-free self-update guard predicates, extracted from <see cref="Updater"/>
    /// so the anti-brick decisions are unit-testable without a live install or any I/O.
    ///
    /// These are the two structural guards that keep a bad or hostile update directive from ever
    /// reaching the download path: version-INCREASE-ONLY (no downgrade / no same-version reinstall)
    /// and https-on-the-pinned-portal-host (no plaintext, no off-host token leak). Every ambiguous
    /// input (unparseable version, malformed url) resolves to <c>false</c> — fail closed.
    /// </summary>
    public static class UpdateGuards
    {
        /// <summary>
        /// True only when both versions parse as a <see cref="Version"/> AND the target is strictly
        /// greater than the current running version. Unparseable on either side → false, so the
        /// agent never acts on an ambiguous version string. Blocks downgrades and same-version
        /// reinstalls (recovery from a bad build is fix-forward: ship a newer good version).
        /// </summary>
        public static bool IsVersionUpgrade(string current, string target)
        {
            // Behaviour-identical to the original inline check: no trimming, so a whitespace-padded
            // version string fails to parse and skips (fail closed), exactly as before.
            if (!Version.TryParse(target ?? "", out var t)) return false;
            if (!Version.TryParse(current ?? "", out var c)) return false;
            return t > c;
        }

        /// <summary>
        /// True only when the update url is a well-formed ABSOLUTE https url whose host equals the
        /// configured portal host (case-insensitive). Rejects http, relative/malformed urls, and
        /// any off-host target. The pin is host-based by design (the portal serves the MSI itself,
        /// so no redirect and no third-party host is ever legitimate). An unparseable portal url
        /// refuses everything — the agent cannot decide a host it cannot determine.
        /// </summary>
        public static bool IsAllowedUpdateUrl(string url, string portalUrl)
        {
            if (string.IsNullOrEmpty(url) || string.IsNullOrEmpty(portalUrl)) return false;
            if (!Uri.TryCreate(url, UriKind.Absolute, out var u)) return false;
            if (!Uri.TryCreate(portalUrl, UriKind.Absolute, out var p)) return false;
            if (!string.Equals(u.Scheme, "https", StringComparison.OrdinalIgnoreCase)) return false;
            return string.Equals(u.Host, p.Host, StringComparison.OrdinalIgnoreCase);
        }
    }
}

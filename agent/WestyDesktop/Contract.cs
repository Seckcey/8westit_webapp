using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.Linq;
using System.Security.Cryptography;
using System.Text;
using System.Text.RegularExpressions;

namespace EightWest.Desktop
{
    // Authenticated server time plus the full measured round trip. Once sampled,
    // local wall-clock changes cannot extend a grant or make observations stale.
    public sealed class DesktopServerClock
    {
        private readonly object sync = new object();
        private readonly Func<long> ticks;
        private readonly long frequency;
        private long anchor;
        private double epochMilliseconds;
        private bool sampled;
        private string pairing;
        public DesktopServerClock(Func<long> ticks = null, long? frequency = null)
        {
            this.ticks = ticks ?? Stopwatch.GetTimestamp; this.frequency = frequency ?? Stopwatch.Frequency;
            if (this.frequency <= 0) throw new ArgumentOutOfRangeException(nameof(frequency));
        }
        public void Bind(string value)
        {
            if (!DesktopContract.IsId(value)) throw new InvalidOperationException("desktop_clock_invalid");
            lock (sync) { if (pairing != value) { pairing = value; sampled = false; anchor = 0; } }
        }
        public void Sample(string expectedPairing, long serverMilliseconds, long started, long received)
        {
            if (serverMilliseconds < 1600000000000L || serverMilliseconds > 4102444800000L || started < 0 || received < started)
                throw new InvalidOperationException("desktop_clock_invalid");
            var elapsed = (received - started) * 1000d / frequency;
            if (elapsed > 3000) throw new InvalidOperationException("desktop_clock_invalid");
            lock (sync)
            {
                if (pairing == null || pairing != expectedPairing) throw new InvalidOperationException("desktop_clock_invalid");
                var candidate = serverMilliseconds + elapsed;
                if (sampled)
                {
                    if (received < anchor) throw new InvalidOperationException("desktop_clock_invalid");
                    candidate = Math.Max(candidate, epochMilliseconds + (received - anchor) * 1000d / frequency);
                }
                epochMilliseconds = candidate; anchor = received; sampled = true;
            }
        }
        public long Now
        {
            get
            {
                lock (sync)
                {
                    if (!sampled) return DateTimeOffset.UtcNow.ToUnixTimeSeconds();
                    var current = ticks(); if (current < anchor) throw new InvalidOperationException("desktop_clock_invalid");
                    return checked((long)Math.Floor((epochMilliseconds + (current - anchor) * 1000d / frequency) / 1000d));
                }
            }
        }
    }
    // These are data contracts, never code or scripts. The server owns the user/task
    // binding; the native consent gate independently owns permission to inject input.
    public static class DesktopContract
    {
        public const string Version = "westy-desktop-v1";
        public const string ControlVersion = "westy-desktop-v2";
        public const int MaxActions = 120;
        public const int MaxSessionSeconds = 900;
        public const int MaxObservationAgeSeconds = 15;
        public const int MaxTextLength = 2000;
        public const int MaxImageBytes = 2 * 1024 * 1024;
        private static readonly Regex IdPattern = new Regex(@"\A[a-f0-9]{32}\z", RegexOptions.CultureInvariant);
        public static bool IsId(string value) => value != null && IdPattern.IsMatch(value);
        public static bool IsApplication(string value)
        {
            return !string.IsNullOrEmpty(value) && value.Length <= 2048 && value.EndsWith(".exe", StringComparison.OrdinalIgnoreCase)
                && !value.Any(c => char.IsControl(c) || "\"<>|?*".Contains(c))
                && (value.IndexOfAny(new[] { ':', '\\', '/' }) < 0 || Regex.IsMatch(value, @"\A[a-zA-Z]:[\\/]")
                    || value.StartsWith(@"\\", StringComparison.Ordinal));
        }
        public static ushort[] KeyChord(string value)
        {
            if (string.IsNullOrEmpty(value) || value.Length > 64) return null;
            var parts = value.Split('+'); var codes = new List<ushort>();
            var modifiers = new Dictionary<string, ushort> { ["CTRL"] = 17, ["SHIFT"] = 16, ["ALT"] = 18, ["WIN"] = 91 };
            foreach (var part in parts.Take(parts.Length - 1))
            {
                if (!modifiers.TryGetValue(part, out var modifier) || codes.Contains(modifier)) return null;
                codes.Add(modifier);
            }
            var key = parts.Last();
            var names = new Dictionary<string, ushort> { ["TAB"] = 9, ["ENTER"] = 13, ["ESC"] = 27, ["SPACE"] = 32,
                ["UP"] = 38, ["DOWN"] = 40, ["LEFT"] = 37, ["RIGHT"] = 39, ["HOME"] = 36, ["END"] = 35,
                ["PAGEUP"] = 33, ["PAGEDOWN"] = 34, ["BACKSPACE"] = 8, ["DELETE"] = 46, ["INSERT"] = 45,
                ["PRINTSCREEN"] = 44, ["PAUSE"] = 19, ["CAPSLOCK"] = 20 };
            ushort code;
            if (key.Length == 1 && ((key[0] >= 'A' && key[0] <= 'Z') || (key[0] >= '0' && key[0] <= '9'))) code = key[0];
            else if (Regex.IsMatch(key, @"\AF(?:[1-9]|1[0-9]|2[0-4])\z")) code = (ushort)(111 + int.Parse(key.Substring(1)));
            else if (!names.TryGetValue(key, out code)) return null;
            codes.Add(code); return codes.ToArray();
        }
        public static string NewId()
        {
            var bytes = new byte[16];
            using (var random = RandomNumberGenerator.Create()) random.GetBytes(bytes);
            return BitConverter.ToString(bytes).Replace("-", "").ToLowerInvariant();
        }
        internal static readonly DesktopServerClock Clock = new DesktopServerClock();
        public static long Now => Clock.Now;
        public static bool IsHttpsOrigin(string value)
        {
            return Uri.TryCreate(value, UriKind.Absolute, out var uri)
                && uri.Scheme == "https" && uri.IsDefaultPort && uri.UserInfo == ""
                && uri.AbsolutePath == "/" && uri.Query == "" && uri.Fragment == ""
                && !uri.IsLoopback && uri.HostNameType == UriHostNameType.Dns && uri.Host.Contains(".")
                && value == Origin(value);
        }
        public static string Origin(string url)
        {
            if (!Uri.TryCreate(url, UriKind.Absolute, out var uri) || uri.Scheme != "https"
                || !uri.IsDefaultPort || uri.UserInfo != "" || uri.IsLoopback
                || uri.HostNameType != UriHostNameType.Dns || !uri.Host.Contains(".")) return "";
            return uri.GetLeftPart(UriPartial.Authority).ToLowerInvariant();
        }
        public static string BrowserOrigin(string url)
        {
            if (!Uri.TryCreate(url, UriKind.Absolute, out var uri) || (uri.Scheme != "https" && uri.Scheme != "http")
                || uri.UserInfo != "" || string.IsNullOrEmpty(uri.Host) || url.Any(char.IsControl)) return "";
            return uri.GetLeftPart(UriPartial.Authority).ToLowerInvariant();
        }
        public static string Hash(string value)
        {
            using (var hash = SHA256.Create())
                return BitConverter.ToString(hash.ComputeHash(new UTF8Encoding(false, true).GetBytes(value)))
                    .Replace("-", "").ToLowerInvariant();
        }
        // Local controller inventory, never a page-provided label or model effect.
        // Other pages on these domains remain ordinary browser targets.
        public static bool IsControllerUrl(string value)
        {
            if (!Uri.TryCreate(value, UriKind.Absolute, out var uri)) return false;
            var host = uri.IdnHost.ToLowerInvariant();
            if (host != "safeharbor.8westit.com" && host != "support.8westit.com") return false;
            var path = uri.AbsolutePath;
            for (var i = 0; i < 3; i++) path = Uri.UnescapeDataString(path);
            path = path.Replace('\\', '/').ToLowerInvariant();
            var segments = new List<string>();
            foreach (var segment in path.Split(new[] { '/' }, StringSplitOptions.RemoveEmptyEntries))
            {
                if (segment == ".") continue;
                if (segment == "..") { if (segments.Count > 0) segments.RemoveAt(segments.Count - 1); }
                else segments.Add(segment);
            }
            path = "/" + string.Join("/", segments) + (segments.Count > 0 && path.EndsWith("/", StringComparison.Ordinal) ? "/" : "");
            if (host == "safeharbor.8westit.com")
                return new[] { "/portal", "/portal/", "/portal/index.php", "/portal/westy.php",
                    "/portal/device_help.php", "/portal/desktop.php", "/portal/desktop_authorize.php",
                    "/portal/desktop_sessions.php", "/portal/devices.php", "/portal/mobile.php",
                    "/portal/new.php", "/portal/reports.php", "/portal/requests.php", "/portal/security.php",
                    "/portal/ticket.php", "/portal/guide.php" }.Any(p => path == p || (p.EndsWith(".php", StringComparison.Ordinal) && path.StartsWith(p + "/", StringComparison.Ordinal)));
            return new[] { "/westy_diag.php", "/westy_queue.php", "/automation_approvals.php", "/agent.php" }
                .Any(p => path == p || path.StartsWith(p + "/", StringComparison.Ordinal));
        }
    }

    public sealed class DesktopGrant
    {
        public DesktopGrant Snapshot()
        {
            var copy = (DesktopGrant)MemberwiseClone();
            copy.allowed_origins = allowed_origins == null ? null : (string[])allowed_origins.Clone();
            return copy;
        }
        public string contract { get; set; }
        public string session_id { get; set; }
        public string task_id { get; set; }
        public string conversation_id { get; set; }
        public string origin_channel { get; set; }
        public string subject { get; set; }
        public string display_name { get; set; }
        public string device_name { get; set; }
        public string intent { get; set; }
        public string epoch { get; set; }
        public long expires_at { get; set; }
        public string[] allowed_origins { get; set; }
        public bool Valid(long now)
        {
            return (contract == DesktopContract.Version || contract == DesktopContract.ControlVersion) && DesktopContract.IsId(session_id)
                && DesktopContract.IsId(task_id) && DesktopContract.IsId(conversation_id)
                && DesktopContract.IsId(epoch) && (origin_channel == "portal" || origin_channel == "companion")
                && Regex.IsMatch(subject ?? "", @"\At[1-9][0-9]*u[1-9][0-9]*\z")
                && !string.IsNullOrWhiteSpace(intent) && intent.Length <= 2000
                && !string.IsNullOrWhiteSpace(display_name) && display_name.Length <= 200
                && !string.IsNullOrWhiteSpace(device_name) && device_name.Length <= 200
                && expires_at > now && expires_at <= now + DesktopContract.MaxSessionSeconds
                && allowed_origins != null && allowed_origins.Length <= 16
                && allowed_origins.All(DesktopContract.IsHttpsOrigin);
        }
    }

    public sealed class DesktopWindow
    {
        public string window { get; set; }
        public int process_id { get; set; }
        public string application { get; set; }
        public string title { get; set; }
    }
    public sealed class DesktopWindowInventory
    {
        public string inventory_id { get; set; }
        public long observed_at { get; set; }
        public DesktopWindow[] windows { get; set; }
    }
    // The answer to one windows request whose read could not run (observation_busy,
    // observation_timeout or observation_cancelled). Never an empty inventory: it has no
    // id, windows or titles, so no selection or launch can bind to it.
    public sealed class DesktopWindowsUnavailable
    {
        public bool available => false;
        public string reason { get; set; }
        public long observed_at { get; set; }
    }

    public class DesktopObservation
    {
        public string observation_id { get; set; }
        public long observed_at { get; set; }
        public string window { get; set; }
        public int process_id { get; set; }
        public string application { get; set; }
        public int left { get; set; }
        public int top { get; set; }
        public int width { get; set; }
        public int height { get; set; }
        public int dpi { get; set; }
        public string browser_origin { get; set; }
        public bool sensitive { get; set; }
        public bool available { get; set; }
        public string reason { get; set; }
        public DesktopElement[] elements { get; set; }
        public string image_png { get; set; }
    }

    public sealed class DesktopObservationV2 : DesktopObservation
    {
        public string browser_url { get; set; }
        public string focused_reference { get; set; }
        public bool complete { get; set; }
    }

    public sealed class DesktopElement
    {
        public string reference { get; set; }
        public string role { get; set; }
        public string name { get; set; }
        public bool password { get; set; }
        public int left { get; set; }
        public int top { get; set; }
        public int width { get; set; }
        public int height { get; set; }
    }

    public sealed class DesktopAction
    {
        public string contract { get; set; }
        public string action_id { get; set; }
        public string session_id { get; set; }
        public string task_id { get; set; }
        public string epoch { get; set; }
        public string observation_id { get; set; }
        public long expires_at { get; set; }
        public string kind { get; set; }
        public string window { get; set; }
        public int process_id { get; set; }
        public int x { get; set; }
        public int y { get; set; }
        public int amount { get; set; }
        public string text { get; set; }
        public string key { get; set; }
        public string url { get; set; }
        // effect is evidence supplied by the policy adapter, not an authorization.
        // Native checks the actual UI target; an unrecognized target needs review.
        public string effect { get; set; }
        public string approval_fingerprint { get; set; }
        public string review_decision { get; set; }
        public string review_reason { get; set; }
        public string Fingerprint()
        {
            var parts = new[] { contract, action_id, session_id, task_id, epoch, observation_id,
                expires_at.ToString(CultureInfo.InvariantCulture), kind, window,
                process_id.ToString(CultureInfo.InvariantCulture), x.ToString(CultureInfo.InvariantCulture),
                y.ToString(CultureInfo.InvariantCulture), amount.ToString(CultureInfo.InvariantCulture), text, key, url, effect };
            // Canonical v1: SHA256(UTF8("wd1|" + concatenated frames)). A null is
            // "-1:"; other values are invariant-decimal UTF8-BYTE-LENGTH + ":" +
            // exact value. No Unicode normalization; reject invalid surrogates.
            var utf8 = new UTF8Encoding(false, true);
            if (contract == DesktopContract.ControlVersion) parts = parts.Concat(new[] { review_decision, review_reason }).ToArray();
            return DesktopContract.Hash((contract == DesktopContract.ControlVersion ? "wd2|" : "wd1|") + string.Concat(parts.Select(v => v == null ? "-1:"
                : utf8.GetByteCount(v).ToString(CultureInfo.InvariantCulture) + ":" + v)));
        }
    }

    public sealed class DesktopResult
    {
        public string contract { get; set; } = DesktopContract.Version;
        public string session_id { get; set; }
        public string task_id { get; set; }
        public string epoch { get; set; }
        public string action_id { get; set; }
        public string state { get; set; }
        public string reason { get; set; }
        public long finished_at { get; set; }
        public DesktopObservation observation { get; set; }
    }
}

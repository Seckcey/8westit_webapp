using System;
using System.Diagnostics;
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
        // A held poll: the server waited heldMilliseconds before it answered and took its time
        // sample as the answer left. Only the rest of the round trip was the network, so only
        // the rest is charged. The server's own wait can never exceed the whole round trip.
        public void SampleHeld(string expectedPairing, long serverMilliseconds, long started, long received, long heldMilliseconds)
        {
            if (heldMilliseconds < 0 || heldMilliseconds > 60000 || received < started
                || heldMilliseconds > (received - started) * 1000d / frequency)
                throw new InvalidOperationException("desktop_clock_invalid");
            Sample(expectedPairing, serverMilliseconds, started + (long)(heldMilliseconds * (frequency / 1000d)), received);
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
    // Westy retains connection/task authority. Cua owns observation and input
    // contracts; no legacy desktop action, coordinate or approval model lives here.
    public static class DesktopContract
    {
        public const string Version = "westy-desktop-v1";
        public const string ControlVersion = "westy-desktop-v2";
        public const int MaxActions = 120;
        public const int MaxSessionSeconds = 900;
        private static readonly Regex IdPattern = new Regex(@"\A[a-f0-9]{32}\z", RegexOptions.CultureInvariant);
        public static bool IsId(string value) => value != null && IdPattern.IsMatch(value);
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
        public static string Hash(string value)
        {
            using (var hash = SHA256.Create())
                return BitConverter.ToString(hash.ComputeHash(new UTF8Encoding(false, true).GetBytes(value)))
                    .Replace("-", "").ToLowerInvariant();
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

}

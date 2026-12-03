using System;
using System.Globalization;
using System.Security.Cryptography;
using System.Text;

namespace EightWest.Agent
{
    internal static class EnrollmentRetry
    {
        internal static TimeSpan Wait(int status, int consecutive, int? retryAfter, double jitter)
        {
            if (status == 410)
            {
                double seconds = Math.Min(604800, Math.Max(3600, retryAfter ?? 259200));
                double fraction = double.IsNaN(jitter) ? .5 : Math.Max(0, Math.Min(1, jitter));
                return TimeSpan.FromSeconds(Math.Max(3600, Math.Min(604800, seconds * (.9 + .2 * fraction))));
            }
            int minutes = 2 << (Math.Max(1, Math.Min(consecutive, 6)) - 1);
            if (status >= 400 && status < 500)
                return TimeSpan.FromMinutes(Math.Min(60, Math.Max(status == 429 ? 10 : 2, minutes)));
            return TimeSpan.FromMinutes(Math.Min(15, minutes));
        }

        internal static string Fingerprint(string key)
        {
            using (var sha = SHA256.Create())
                return BitConverter.ToString(sha.ComputeHash(Encoding.UTF8.GetBytes("milepost/enroll-stop/v1\0" + key)), 0, 8)
                    .Replace("-", "").ToLowerInvariant();
        }

        internal static TimeSpan Remaining(AgentState state, string key, DateTime now)
        {
            if (!DateTime.TryParseExact(state.EnrollStopUntilUtc, "o", CultureInfo.InvariantCulture, DateTimeStyles.RoundtripKind,
                out var next) || next.Kind != DateTimeKind.Utc || next <= now || next - now > TimeSpan.FromDays(7)
                || state.EnrollStopFingerprint != Fingerprint(key)) return TimeSpan.Zero;
            return next - now;
        }
    }
}

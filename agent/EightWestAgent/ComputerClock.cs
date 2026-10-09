using System;
using System.Collections.Generic;
using System.Globalization;

namespace EightWest.Agent
{
    /// <summary>Read-only timezone evidence collected with routine inventory. Never sets the clock.</summary>
    public static class ComputerClock
    {
        public static Dictionary<string, object> Collect()
        {
            try
            {
                // Windows may have changed its zone since this long-running service started.
                TimeZoneInfo.ClearCachedData();
                return Snapshot(TimeZoneInfo.Local, DateTimeOffset.UtcNow);
            }
            catch { return null; } // Older/unknown evidence is not replaced with a guessed zone.
        }

        public static Dictionary<string, object> Snapshot(TimeZoneInfo zone, DateTimeOffset instant)
        {
            if (zone == null) return null;
            return new Dictionary<string, object>
            {
                ["schema"] = "milepost.computer_clock.v1",
                ["timezone_kind"] = "windows",
                ["timezone_id"] = zone.Id,
                ["utc_offset_seconds"] = (int)zone.GetUtcOffset(instant).TotalSeconds,
                ["supports_dst"] = zone.SupportsDaylightSavingTime,
                ["observed_at"] = instant.UtcDateTime.ToString("yyyy-MM-dd'T'HH:mm:ss'Z'", CultureInfo.InvariantCulture)
            };
        }
    }
}

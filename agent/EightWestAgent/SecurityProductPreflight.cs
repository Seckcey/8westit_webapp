using System;
using System.Collections.Generic;
using System.Linq;
using System.Management;
using System.ServiceProcess;

namespace EightWest.Agent
{
    /// <summary>
    /// Read-only local AV/EDR preflight. It queries documented inventory surfaces only and
    /// never invokes a product method, writes a registry value, changes a service, or creates
    /// an exclusion.
    /// </summary>
    public static class SecurityProductPreflight
    {
        public sealed class Result
        {
            public bool AvastDetected;
            public string[] ProductNames = new string[0];
            public string[] MatchingServiceNames = new string[0];
        }

        public static bool IsAvastProductName(string value)
        {
            if (string.IsNullOrWhiteSpace(value)) return false;
            return value.IndexOf("avast", StringComparison.OrdinalIgnoreCase) >= 0
                || value.IndexOf("cloudcare", StringComparison.OrdinalIgnoreCase) >= 0;
        }

        public static Result Detect()
        {
            var products = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
            var services = new HashSet<string>(StringComparer.OrdinalIgnoreCase);

            try
            {
                using (var searcher = new ManagementObjectSearcher(
                    @"root\SecurityCenter2", "SELECT displayName FROM AntiVirusProduct"))
                foreach (ManagementObject product in searcher.Get())
                {
                    var name = CleanName(product["displayName"] as string);
                    if (name.Length > 0) products.Add(name);
                }
            }
            catch { /* namespace may be absent; service inventory remains */ }

            try
            {
                foreach (var service in ServiceController.GetServices())
                using (service)
                {
                    var display = CleanName(service.DisplayName);
                    var serviceName = CleanName(service.ServiceName);
                    if (IsAvastProductName(display) || IsAvastProductName(serviceName))
                        services.Add(display.Length > 0 ? display : serviceName);
                }
            }
            catch { }

            return new Result
            {
                AvastDetected = products.Any(IsAvastProductName) || services.Count > 0,
                ProductNames = products.OrderBy(x => x, StringComparer.OrdinalIgnoreCase).ToArray(),
                MatchingServiceNames = services.OrderBy(x => x, StringComparer.OrdinalIgnoreCase).ToArray(),
            };
        }

        public static string Describe(Result result)
        {
            if (result == null) return "avast=unknown";
            var matchedProducts = result.ProductNames.Where(IsAvastProductName).Take(4);
            var matchedServices = result.MatchingServiceNames.Take(4);
            var names = matchedProducts.Concat(matchedServices).Distinct(StringComparer.OrdinalIgnoreCase).ToArray();
            return "avast=" + (result.AvastDetected ? "detected" : "not_detected")
                 + " matches=" + (names.Length == 0 ? "none" : string.Join(",", names));
        }

        private static string CleanName(string value)
        {
            if (string.IsNullOrWhiteSpace(value)) return "";
            var clean = new string(value.Where(ch => !char.IsControl(ch)).Take(100).ToArray()).Trim();
            return clean;
        }
    }
}

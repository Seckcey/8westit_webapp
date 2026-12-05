using System;
using System.Net;
using System.Runtime.InteropServices;
using System.Text.RegularExpressions;

namespace EightWest.Agent
{
    // Target lookups follow the caller's LanDeployer.IsOnSenderSubnet check.
    internal static class LanInstallTargetCheck
    {
        private static readonly Regex HostLabel = new Regex(@"\A[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\z");

        internal static string ChooseAddress(string ip, string name, Func<string, IPAddress[]> resolve)
        {
            if (string.IsNullOrEmpty(name) || name.Length > 253 || IPAddress.TryParse(name, out _)) return ip;
            foreach (string label in name.Split('.'))
                if (!HostLabel.IsMatch(label)) return ip;
            try
            {
                var addresses = resolve(name);
                return addresses != null && addresses.Length == 1 && addresses[0] != null && addresses[0].ToString() == ip
                    ? name : ip;
            }
            catch (Exception) { return ip; }
        }

        internal static bool MacMatches(string expectedMac, Func<string, byte[]> arp, string ip)
        {
            if (string.IsNullOrEmpty(expectedMac)) return true;
            try
            {
                var mac = arp(ip);
                return mac != null && mac.Length == 6 && BitConverter.ToString(mac).Replace('-', ':') == expectedMac;
            }
            catch (Exception) { return false; }
        }

        internal static IPAddress[] ResolveName(string name) => Dns.GetHostAddresses(name);

        internal static byte[] ResolveMac(string ip)
        {
            if (!LanDeployer.TryNormalizeTarget(ip, out var canonical)) return null;
            uint destination = BitConverter.ToUInt32(IPAddress.Parse(canonical).GetAddressBytes(), 0);
            var buffer = new byte[8]; // SendARP takes a buffer of at least two ULONGs.
            uint length = (uint)buffer.Length;
            if (SendARP(destination, 0, buffer, ref length) != 0 || length != 6) return null;
            Array.Resize(ref buffer, (int)length);
            return buffer;
        }

        [DllImport("iphlpapi.dll", ExactSpelling = true)]
        private static extern uint SendARP(uint destination, uint source, [Out] byte[] mac, ref uint length);
    }
}

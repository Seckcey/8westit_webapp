using System;
using System.Collections.Generic;
using System.Net;
using System.Net.Sockets;

namespace EightWest.Agent
{
    /// <summary>
    /// Wake-on-LAN (Phase 5): builds and sends magic packets (job_type "wol_send",
    /// payload = the target MAC in any common form). The packet goes 3× to the limited
    /// broadcast 255.255.255.255:9 AND 3× to each local subnet-DIRECTED broadcast —
    /// many switches/NICs drop the limited broadcast but forward a directed one, and
    /// sending 3× absorbs routine UDP loss (WoL has no ack, so redundancy is the only
    /// reliability we have). This is pure LAN egress with no target feedback, so the
    /// job result honestly reports "packets sent", never "machine woke" — the portal
    /// learns that from the target's next heartbeat. Never throws.
    /// </summary>
    public static class Wol
    {
        /// <summary>Discard port — the conventional WoL destination port.</summary>
        public const int WolPort = 9;

        /// <summary>
        /// Normalize a MAC to "AA:BB:CC:DD:EE:FF" (uppercase, colon-separated). Accepts
        /// colon, dash, or bare-hex input, either case. Anything else (wrong length,
        /// non-hex characters) is rejected — the job payload is operator-typed, so fail
        /// closed rather than guess.
        /// </summary>
        public static bool TryNormalizeMac(string s, out string normalized)
        {
            normalized = "";
            if (string.IsNullOrWhiteSpace(s)) return false;
            var t = s.Trim();
            string[] parts;
            if (t.IndexOf(':') >= 0 || t.IndexOf('-') >= 0)
            {
                parts = t.Split(':', '-');
                if (parts.Length != 6) return false;
            }
            else
            {
                if (t.Length != 12) return false;
                parts = new string[6];
                for (int i = 0; i < 6; i++) parts[i] = t.Substring(i * 2, 2);
            }
            for (int i = 0; i < 6; i++)
            {
                if (parts[i].Length != 2 || !IsHex(parts[i])) return false;
                parts[i] = parts[i].ToUpperInvariant();
            }
            normalized = string.Join(":", parts);
            return true;
        }

        /// <summary>
        /// The 102-byte magic packet: a 6 × 0xFF sync stream, then the target MAC
        /// repeated 16×. Throws ArgumentException on an unparseable MAC — callers
        /// validate first via <see cref="TryNormalizeMac"/> (Send does).
        /// </summary>
        public static byte[] BuildMagicPacket(string mac)
        {
            string norm;
            if (!TryNormalizeMac(mac, out norm))
                throw new ArgumentException("Invalid MAC address: " + (mac ?? "<null>"));
            var macBytes = new byte[6];
            for (int i = 0; i < 6; i++)
                macBytes[i] = Convert.ToByte(norm.Substring(i * 3, 2), 16);
            var packet = new byte[102];
            for (int i = 0; i < 6; i++) packet[i] = 0xFF;
            for (int rep = 0; rep < 16; rep++)
                Buffer.BlockCopy(macBytes, 0, packet, 6 + rep * 6, 6);
            return packet;
        }

        /// <summary>
        /// Send the magic packet for `mac` (the "wol_send" job entry point). Validates
        /// the payload, then broadcasts 3× to 255.255.255.255:9 and 3× to every local
        /// subnet-directed broadcast. Never throws — the JobResult carries the outcome.
        /// </summary>
        public static JobResult Send(string mac)
        {
            string norm;
            if (!TryNormalizeMac(mac, out norm))
                return new JobResult { Success = false, ExitCode = 1,
                    Output = "Invalid MAC address '" + (mac ?? "") + "'. Use AA:BB:CC:DD:EE:FF (colon, dash, or bare hex)." };

            byte[] packet;
            try { packet = BuildMagicPacket(norm); }
            catch (Exception ex) { return new JobResult { Success = false, ExitCode = 1, Output = "WoL packet build failed: " + ex.Message }; }

            // Limited broadcast first, then each subnet-directed broadcast (a switch
            // that filters one often forwards the other). Deduped by endpoint.
            var targets = new List<IPEndPoint> { new IPEndPoint(IPAddress.Broadcast, WolPort) };
            foreach (var b in LanScanner.DirectedBroadcasts())
            {
                IPAddress addr;
                if (IPAddress.TryParse(b, out addr) && !targets.Exists(ep => ep.Address.Equals(addr)))
                    targets.Add(new IPEndPoint(addr, WolPort));
            }

            try
            {
                using (var udp = new UdpClient { EnableBroadcast = true })
                    foreach (var ep in targets)
                        for (int i = 0; i < 3; i++)
                            udp.Send(packet, packet.Length, ep);
            }
            catch (Exception ex)
            {
                Log.Warn("WoL send failed: " + ex.Message);
                return new JobResult { Success = false, ExitCode = -1, Output = "WoL send failed: " + ex.Message };
            }
            Log.Info("WoL magic packet sent for " + norm + " (" + targets.Count + " broadcast address(es), 3x each).");
            return new JobResult { Success = true, ExitCode = 0,
                Output = "WoL packet sent for " + norm + " (" + targets.Count + " broadcasts)" };
        }

        private static bool IsHex(string s)
        {
            foreach (var c in s)
                if (!((c >= '0' && c <= '9') || (c >= 'a' && c <= 'f') || (c >= 'A' && c <= 'F')))
                    return false;
            return s.Length > 0;
        }
    }
}

using System;
using System.Collections.Concurrent;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.Linq;
using System.Management;
using System.Net;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Runtime.InteropServices;
using System.Threading;
using System.Threading.Tasks;

namespace EightWest.Agent
{
    /// <summary>
    /// LAN discovery (Phase 5): sweeps the agent's local /24 subnet(s) and POSTs the
    /// discovered hosts to /api/lan_report.php — periodically (heartbeat "lan_scan"
    /// directive) and on demand ("lan_scan" job). The agent runs as LocalSystem on one
    /// endpoint per site, which makes it the natural network sensor: ICMP ping sweep →
    /// ARP harvest (IP→MAC, no cooperation needed from the remote host) → best-effort
    /// reverse DNS → TCP connect probes on 445/3389/22/5900 for a coarse OS guess.
    ///
    /// Threat model / budget: the sweep only ever touches the /24 containing a local
    /// interface IP (see <see cref="HostsForScan"/>) and the whole scan is capped at
    /// <see cref="TotalBudgetMs"/>. A slow or dead segment must NEVER stall the caller —
    /// the heartbeat loop must keep breathing, and the on-demand job has its own
    /// portal-side 15-min expiry — so when the budget runs out a PARTIAL report
    /// (truncated=true) is posted instead of blocking for completeness. Never throws:
    /// any failure is logged and returned as a short summary string (the job output for
    /// on-demand scans).
    /// </summary>
    public static class LanScanner
    {
        private const int PingTimeoutMs = 400;        // per host, at ~32-way concurrency
        private const int PingConcurrency = 32;
        private const int PingBudgetMs = 120 * 1000;  // phase-1 cap (a full 4×/24 sweep is normally ~15 s)
        private const int TcpProbeTimeoutMs = 300;    // per port; few hosts are up, so probes stay sequential
        private const int DnsBudgetMs = 1000;         // reverse DNS is best-effort — never wait longer per host
        private const int TotalBudgetMs = 5 * 60 * 1000;
        private const int MaxSubnets = 4;             // a VPN/Hyper-V-heavy box can enumerate a dozen NICs
        private const int MaxNodes = 1024;            // payload guard (4×/24 yields at most 1016 anyway)
        private static readonly int[] ProbePorts = { 445, 3389, 22, 5900 };

        // Set once by Worker (after enroll) so a scan (timer or job) can self-report to the portal.
        private static string _portalUrl;
        private static Func<string> _token;
        public static void Init(string portalUrl, Func<string> tokenProvider) { _portalUrl = portalUrl; _token = tokenProvider; }

        /// <summary>One local IPv4 interface (from WMI Win32_NetworkAdapterConfiguration, IPEnabled=True).</summary>
        public class NicInfo
        {
            public string Ip = "";
            public string Mask = "";
            public string Gateway = "";   // first IPv4 DefaultIPGateway entry ("" when none)
            public string Mac = "";       // normalized AA:BB:… form ("" when unknown)
        }

        /// <summary>One discovered host. The sweep fills this in; BuildReport renders it.</summary>
        public class LanNode
        {
            public string Ip = "";
            public string Mac = "";        // any common form; BuildReport normalizes it
            public string Hostname = "";
            public string OsGuess = "other";
            public List<int> OpenPorts = new List<int>();
            public bool IsOnline = true;   // the report lists responding hosts only
            public bool IsSelf;
            public bool IsGateway;
        }

        /* ================= scan orchestration (network-touching) ================= */

        /// <summary>
        /// Derive the scan range, sweep, build the report, POST it. Returns a one-line
        /// summary ("LAN scan: 23 hosts up, 4 Windows, 1 gateway (2.1s)") used as the job
        /// output for on-demand scans. NEVER throws — a failure logs and returns a
        /// failure summary instead of crashing the worker.
        /// </summary>
        public static string ScanAndReport(bool onDemand)
        {
            var sw = Stopwatch.StartNew();
            var deadline = DateTime.UtcNow.AddMilliseconds(TotalBudgetMs);
            try
            {
                var allNics = EnumLocalNics();
                var primary = PrimaryIp();
                var nics = SelectSubnets(allNics, primary);
                var selfIps = new HashSet<string>(allNics.Where(n => IsIpv4(n.Ip)).Select(n => n.Ip));
                var gateways = new HashSet<string>(allNics.Where(n => IsIpv4(n.Gateway)).Select(n => n.Gateway));
                var subnets = nics.Select(n => UIntToIp(IpToUInt(n.Ip) & 0xFFFFFF00u) + "/24").ToList();
                var scannerIp = primary.Length > 0 ? primary : (nics.Count > 0 ? nics[0].Ip : "");

                var hosts = nics.SelectMany(n => HostsForScan(n.Ip, n.Mask)).Distinct().ToList();
                if (hosts.Count == 0)
                {
                    // No scannable IPv4 subnet (e.g. only VPN/APIPA NICs): still POST the
                    // empty report so the portal shows "0 hosts" rather than a missing scan.
                    Report(BuildReport(scannerIp, subnets, new List<LanNode>(), false));
                    return "LAN scan: 0 hosts up (no scannable IPv4 subnet).";
                }

                var truncated = false;

                // Phase 1 — ICMP sweep. 400 ms/host at ~32-way concurrency keeps a full
                // 4×/24 sweep around 15 s; the phase has its own 2-min cap inside the
                // overall 5-min budget, and a cancelled phase still yields a (partial) report.
                var upHosts = new ConcurrentDictionary<string, byte>();
                try
                {
                    using (var cts = new CancellationTokenSource(PingBudgetMs))
                        Parallel.ForEach(hosts,
                            new ParallelOptions { MaxDegreeOfParallelism = PingConcurrency, CancellationToken = cts.Token },
                            host => { if (PingUp(host, PingTimeoutMs)) upHosts[host] = 0; });
                }
                catch (OperationCanceledException) { truncated = true; }

                // Phase 2 — ARP harvest: the ping attempts populated this machine's ARP
                // cache, so hosts that BLOCK ICMP but answered at layer 2 still show up,
                // and every responder gets its MAC without any remote cooperation.
                var macs = ArpTable();
                var hostSet = new HashSet<string>(hosts);
                foreach (var kv in macs)
                    if (hostSet.Contains(kv.Key)) upHosts.TryAdd(kv.Key, 0);

                // Phase 3 — enrich the responding hosts (usually a handful): reverse DNS
                // (1 s budget each) + TCP connect probes. Sequential is fine at this
                // scale; the deadline guard keeps a pathological segment inside budget.
                var nodes = new List<LanNode>();
                foreach (var ip in upHosts.Keys.OrderBy(k => IpToUInt(k)))
                {
                    if (nodes.Count >= MaxNodes) { truncated = true; break; }
                    var node = new LanNode { Ip = ip, IsOnline = true };
                    string mac; node.Mac = macs.TryGetValue(ip, out mac) ? mac : "";
                    if (DateTime.UtcNow < deadline)
                    {
                        node.Hostname = ReverseDns(ip, DnsBudgetMs);
                        foreach (var port in ProbePorts)
                        {
                            if (DateTime.UtcNow >= deadline) { truncated = true; break; }
                            if (TcpOpen(ip, port, TcpProbeTimeoutMs)) node.OpenPorts.Add(port);
                        }
                    }
                    else truncated = true;
                    node.OsGuess = ClassifyOs(node.OpenPorts);
                    node.IsSelf = selfIps.Contains(ip);
                    node.IsGateway = gateways.Contains(ip);
                    nodes.Add(node);
                }

                Report(BuildReport(scannerIp, subnets, nodes, truncated));
                sw.Stop();
                int windows = nodes.Count(n => n.OsGuess != null && n.OsGuess.StartsWith("windows"));
                int gw = nodes.Count(n => n.IsGateway);
                var summary = "LAN scan: " + nodes.Count + " hosts up, " + windows + " Windows, " + gw
                    + " gateway (" + sw.Elapsed.TotalSeconds.ToString("0.0", CultureInfo.InvariantCulture) + "s)"
                    + (truncated ? " [truncated]" : "");
                Log.Info(summary + (onDemand ? " (on-demand)" : ""));
                return summary;
            }
            catch (Exception ex)
            {
                // Contract: a scan failure must NEVER crash the worker. Log + honest summary.
                Log.Warn("LAN scan failed: " + ex.Message);
                return "LAN scan failed: " + ex.Message;
            }
        }

        private static void Report(Dictionary<string, object> report)
        {
            if (string.IsNullOrEmpty(_portalUrl) || _token == null) return;
            try { new ApiClient(_portalUrl, _token()).Post("/api/lan_report.php", report); }
            catch (Exception ex) { Log.Warn("LAN report failed: " + ex.Message); }   // next scan retries; a 401 re-enrolls via the heartbeat loop
        }

        /* ================= pure range math (unit-tested) ================= */

        /// <summary>True when s parses as an IPv4 dotted-quad (never IPv6).</summary>
        public static bool IsIpv4(string s)
        {
            IPAddress a;
            return IPAddress.TryParse(s, out a) && a.AddressFamily == AddressFamily.InterNetwork;
        }

        /// <summary>IPv4 dotted-quad → uint as a&lt;&lt;24|b&lt;&lt;16|c&lt;&lt;8|d. 0 on parse failure.</summary>
        public static uint IpToUInt(string ip)
        {
            if (string.IsNullOrWhiteSpace(ip)) return 0;
            var parts = ip.Trim().Split('.');
            if (parts.Length != 4) return 0;
            uint v = 0;
            foreach (var p in parts)
            {
                byte b;
                if (!byte.TryParse(p, out b)) return 0;
                v = (v << 8) | b;
            }
            return v;
        }

        /// <summary>Inverse of <see cref="IpToUInt"/>.</summary>
        public static string UIntToIp(uint v) =>
            ((v >> 24) & 0xFF) + "." + ((v >> 16) & 0xFF) + "." + ((v >> 8) & 0xFF) + "." + (v & 0xFF);

        /// <summary>
        /// CIDR prefix length of a dotted-quad netmask (255.255.255.0 → 24);
        /// -1 when the mask is unparseable or non-contiguous (e.g. 255.255.0.255).
        /// </summary>
        public static int PrefixLength(string mask)
        {
            if (!IsIpv4(mask)) return -1;
            uint m = IpToUInt(mask);
            uint inv = ~m;
            if ((inv & (inv + 1)) != 0) return -1;   // not a run of ones followed by zeros
            int prefix = 0;
            for (uint bit = 0x80000000; (m & bit) != 0; bit >>= 1) prefix++;
            return prefix;
        }

        /// <summary>
        /// The host list to sweep: .1–.254 of the /24 CONTAINING the interface IP.
        /// A mask of /24 or longer maps to exactly that /24. A mask describing a LARGER
        /// subnet than /24 (e.g. /23, /16) still yields only the interface's own /24 —
        /// sweeping a whole /16 (65k hosts) would take minutes of airtime and light up
        /// every IDS on the segment, while the operationally interesting hosts share the
        /// interface's immediate broadcast domain. Empty when ip/mask don't parse.
        /// </summary>
        public static List<string> HostsForScan(string localIp, string mask)
        {
            var hosts = new List<string>();
            if (!IsIpv4(localIp) || PrefixLength(mask) < 0) return hosts;
            uint net24 = IpToUInt(localIp) & 0xFFFFFF00u;
            for (uint h = 1; h <= 254; h++)
                hosts.Add(UIntToIp(net24 | h));
            return hosts;
        }

        /// <summary>
        /// Choose which local interfaces to sweep, and in what order. IPv4 only; loopback
        /// and APIPA (169.254.* — a NIC that never got DHCP has nothing worth scanning)
        /// are dropped; two NICs on the same /24 collapse to one range; the subnet
        /// containing the agent's primary IP (Worker.LocalIp — the one heartbeats
        /// report) scans FIRST; at most <see cref="MaxSubnets"/> ranges, so a
        /// misconfigured or NIC-heavy host can't turn the agent into a broad scanner.
        /// </summary>
        public static List<NicInfo> SelectSubnets(List<NicInfo> nics, string preferredIp)
        {
            var valid = (nics ?? new List<NicInfo>())
                .Where(n => n != null && IsIpv4(n.Ip) && PrefixLength(n.Mask) >= 0)
                .Where(n => !IsLoopbackOrApipa(IpToUInt(n.Ip)))
                .ToList();
            if (IsIpv4(preferredIp))
            {
                // Stable partition: the primary subnet first, everything else in
                // enumeration order.
                uint pref = IpToUInt(preferredIp) & 0xFFFFFF00u;
                valid = valid.Where(n => (IpToUInt(n.Ip) & 0xFFFFFF00u) == pref)
                             .Concat(valid.Where(n => (IpToUInt(n.Ip) & 0xFFFFFF00u) != pref))
                             .ToList();
            }
            var seen = new HashSet<uint>();
            var result = new List<NicInfo>();
            foreach (var n in valid)
            {
                if (result.Count >= MaxSubnets) break;
                if (seen.Add(IpToUInt(n.Ip) & 0xFFFFFF00u)) result.Add(n);
            }
            return result;
        }

        /// <summary>
        /// Subnet-directed broadcast address (ip | ~mask), e.g. 192.168.1.10/24 →
        /// 192.168.1.255. "" on bad input. Used by WoL (directed broadcasts reach
        /// hosts whose switches drop the limited 255.255.255.255 broadcast).
        /// </summary>
        public static string DirectedBroadcast(string ip, string mask)
        {
            if (!IsIpv4(ip) || PrefixLength(mask) < 0) return "";
            return UIntToIp(IpToUInt(ip) | ~IpToUInt(mask));
        }

        /// <summary>Distinct subnet-directed broadcast addresses of the scannable local NICs (WoL).</summary>
        public static List<string> DirectedBroadcasts()
        {
            var list = new List<string>();
            foreach (var n in EnumLocalNics())
            {
                if (!IsIpv4(n.Ip) || PrefixLength(n.Mask) < 0 || IsLoopbackOrApipa(IpToUInt(n.Ip))) continue;
                var addr = DirectedBroadcast(n.Ip, n.Mask);
                if (addr.Length > 0 && !list.Contains(addr)) list.Add(addr);
            }
            return list;
        }

        /// <summary>
        /// Coarse OS guess from which probe ports answered. 445 (SMB) is Windows-only in
        /// practice ⇒ "windows"; 3389 (RDP) without SMB ⇒ "windows?"; 22 (SSH) without
        /// either ⇒ "linux/ssh"; anything else (incl. only-5900 VNC, printers, silent
        /// hosts) ⇒ "other".
        /// </summary>
        public static string ClassifyOs(ICollection<int> openPorts)
        {
            var p = openPorts ?? new List<int>();
            if (p.Contains(445)) return "windows";
            if (p.Contains(3389)) return "windows?";
            if (p.Contains(22)) return "linux/ssh";
            return "other";
        }

        /// <summary>Any common MAC form → "AA:BB:CC:DD:EE:FF"; "" when not 12 hex digits.</summary>
        public static string NormalizeMac(string raw)
        {
            string norm;
            return Wol.TryNormalizeMac(raw, out norm) ? norm : "";
        }

        /// <summary>
        /// Assemble the /api/lan_report.php body. Pure: nodes with an empty IP are
        /// dropped and MACs are normalized to AA:BB:CC:DD:EE:FF ("" when unknown) — the
        /// portal keys node identity on (ip, mac), so shape discipline lives in exactly
        /// one place.
        /// </summary>
        public static Dictionary<string, object> BuildReport(string scannerIp, List<string> subnets,
            List<LanNode> nodes, bool truncated)
        {
            var nodeList = new List<object>();
            foreach (var n in nodes ?? new List<LanNode>())
            {
                if (n == null || string.IsNullOrWhiteSpace(n.Ip)) continue;
                nodeList.Add(new Dictionary<string, object>
                {
                    ["ip"]         = n.Ip,
                    ["mac"]        = NormalizeMac(n.Mac),
                    ["hostname"]   = n.Hostname ?? "",
                    ["os_guess"]   = string.IsNullOrEmpty(n.OsGuess) ? "other" : n.OsGuess,
                    ["open_ports"] = n.OpenPorts ?? new List<int>(),
                    ["is_online"]  = n.IsOnline,
                    ["is_self"]    = n.IsSelf,
                    ["is_gateway"] = n.IsGateway,
                });
            }
            return new Dictionary<string, object>
            {
                ["generated_at"] = DateTime.UtcNow.ToString("o"),   // ISO-8601 UTC, house convention
                ["scanner_ip"]   = scannerIp ?? "",
                ["subnets"]      = subnets ?? new List<string>(),
                ["nodes"]        = nodeList,
                ["truncated"]    = truncated,
            };
        }

        /* ================= network primitives (fail-soft, untested) ================= */

        // The same source the heartbeat uses, so scanner_ip and the preferred scan subnet
        // match the local_ip the portal already shows for this agent.
        private static string PrimaryIp()
        {
            try { return Worker.LocalIp() ?? ""; } catch { return ""; }
        }

        private static bool IsLoopbackOrApipa(uint ip) =>
            (ip & 0xFF000000u) == 0x7F000000u ||    // 127.0.0.0/8
            (ip & 0xFFFF0000u) == 0xA9FE0000u;      // 169.254.0.0/16

        /// <summary>Local IPv4 interfaces via WMI (same source as Inventory). Fail-soft: empty list on any WMI error.</summary>
        public static List<NicInfo> EnumLocalNics()
        {
            var list = new List<NicInfo>();
            try
            {
                foreach (ManagementObject n in new ManagementObjectSearcher(
                             "SELECT IPAddress, IPSubnet, DefaultIPGateway, MACAddress FROM Win32_NetworkAdapterConfiguration WHERE IPEnabled=True").Get())
                {
                    string FirstV4(object raw)
                    {
                        var arr = raw as string[];
                        return arr?.FirstOrDefault(x => x != null && !x.Contains(":")) ?? "";
                    }
                    var nic = new NicInfo();
                    try { nic.Ip = FirstV4(n["IPAddress"]); } catch { }
                    try { nic.Mask = FirstV4(n["IPSubnet"]); } catch { }
                    try { nic.Gateway = FirstV4(n["DefaultIPGateway"]); } catch { }
                    try { nic.Mac = NormalizeMac(n["MACAddress"]?.ToString()); } catch { }
                    list.Add(nic);
                }
            }
            catch (Exception ex) { Log.Warn("LAN scan: NIC enumeration failed: " + ex.Message); }
            return list;
        }

        private static bool PingUp(string ip, int timeoutMs)
        {
            try
            {
                using (var p = new Ping())
                {
                    var r = p.Send(ip, timeoutMs);
                    return r != null && r.Status == IPStatus.Success;
                }
            }
            catch { return false; }   // PingException on unreachable interfaces etc. — the host is simply "down"
        }

        /// <summary>TCP connect with a hard timeout; false on any failure (closed/filtered/timeout).</summary>
        private static bool TcpOpen(string ip, int port, int timeoutMs)
        {
            try
            {
                using (var c = new TcpClient())
                {
                    var ar = c.BeginConnect(ip, port, null, null);
                    if (!ar.AsyncWaitHandle.WaitOne(timeoutMs))
                    {
                        try { c.Close(); } catch { }   // abort the pending connect; never leak it
                        return false;
                    }
                    c.EndConnect(ar);
                    return true;
                }
            }
            catch { return false; }
        }

        /// <summary>Reverse-DNS with a hard per-host budget; "" on failure/timeout (best-effort only).</summary>
        private static string ReverseDns(string ip, int budgetMs)
        {
            try
            {
                var t = Dns.GetHostEntryAsync(ip);
                // Observe faults so a late-failing lookup never surfaces as an unobserved task exception.
                t.ContinueWith(done => { _ = done.Exception; }, TaskContinuationOptions.OnlyOnFaulted);
                if (t.Wait(budgetMs) && t.Status == TaskStatus.RanToCompletion)
                    return t.Result.HostName ?? "";
            }
            catch { }
            return "";
        }

        // ── ARP harvest (iphlpapi GetIpNetTable) ────────────────────────────────────
        // After the ping sweep, every host that answered at layer 2 — including ones
        // that BLOCK ICMP — has an ARP entry on this machine. Reading the table is how
        // we get IP→MAC with zero cooperation from the remote side. Fail-soft: any
        // P/Invoke/buffer problem yields an empty map (nodes simply report mac "") — a
        // missing MAC must never sink the report.
        [DllImport("iphlpapi.dll", SetLastError = true)]
        private static extern int GetIpNetTable(IntPtr pIpNetTable, ref int pdwSize, bool bOrder);

        // MIB_IPNETROW: dwIndex(4) dwPhysAddrLen(4) bPhysAddr(8) dwAddr(4) dwType(4) = 24 bytes.
        private const int ArpRowSize = 24;

        private static Dictionary<string, string> ArpTable()
        {
            var map = new Dictionary<string, string>();
            IntPtr buf = IntPtr.Zero;
            try
            {
                int size = 0;
                GetIpNetTable(IntPtr.Zero, ref size, false);   // sizing call (ERROR_INSUFFICIENT_BUFFER)
                if (size <= 4) return map;
                buf = Marshal.AllocHGlobal(size);
                int rc = GetIpNetTable(buf, ref size, false);
                if (rc != 0) { Log.Warn("LAN scan: GetIpNetTable rc=" + rc); return map; }
                int entries = Marshal.ReadInt32(buf);
                for (int i = 0; i < entries; i++)
                {
                    var row = IntPtr.Add(buf, 4 + i * ArpRowSize);
                    int physLen = Marshal.ReadInt32(row, 4);
                    var macBytes = new byte[8];
                    Marshal.Copy(IntPtr.Add(row, 8), macBytes, 0, 8);
                    var addrBytes = new byte[4];
                    Marshal.Copy(IntPtr.Add(row, 16), addrBytes, 0, 4);   // already network byte order
                    int type = Marshal.ReadInt32(row, 20);
                    if (type == 2 || physLen < 6) continue;               // invalid / not an ethernet neighbour
                    if (addrBytes[0] >= 224) continue;                    // multicast/reserved
                    var ip = new IPAddress(addrBytes).ToString();
                    var mac = string.Join(":", macBytes.Take(6).Select(b => b.ToString("X2")));
                    if (mac == "00:00:00:00:00:00" || mac == "FF:FF:FF:FF:FF:FF") continue;
                    map[ip] = mac;
                }
            }
            catch (Exception ex) { Log.Warn("LAN scan: ARP harvest failed: " + ex.Message); }
            finally { if (buf != IntPtr.Zero) Marshal.FreeHGlobal(buf); }
            return map;
        }
    }
}

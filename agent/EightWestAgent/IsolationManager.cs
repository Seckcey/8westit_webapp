using System;
using System.Collections;
using System.Collections.Generic;
using System.Linq;
using System.Net;
using System.Net.NetworkInformation;
using System.Net.Sockets;
using System.Reflection;
using System.Runtime.InteropServices;

namespace EightWest.Agent
{
    /// <summary>
    /// Phase 6.1c (i2) — governed host isolation. Design: docs/PHASE_6_1C_GOVERNED_HOST_ISOLATION.md
    /// (D1–D5 founder-ruled 2026-07-31); build plan: docs/PHASE_6_1C_IMPLEMENTATION_SPEC.md §3.
    ///
    /// This is the ONLY file in the agent that may touch the Windows Firewall (design §9 — a
    /// static repo guard pins that confinement; nothing else in agent/ may reference the firewall
    /// API or the firewall CLI). It speaks the NATIVE firewall COM API (the INetFwPolicy2 surface,
    /// ProgIDs "HNetCfg.FwPolicy2" / "HNetCfg.FWRule") through late-bound reflection — no interop
    /// assembly, no generated wrappers, and NO process spawning of any kind. Typed rules, atomic
    /// group operations, nothing parsed from CLI output.
    ///
    /// It owns exactly ONE named rule group — "Milepost Isolation" — and never touches any other
    /// rule, group, or profile default. Lift = delete the group, nothing else, which is what makes
    /// the byte-identical prior state provable without snapshot/restore machinery (design §4/§11).
    ///
    /// Boundaries (design §9, pinned by the harness + static guards):
    ///   - Isolation is applied ONLY on a portal-minted host_isolate job. There is no local
    ///     trigger, no sensor hook, no schedule anywhere in this file.
    ///   - The ONE agent-initiated firewall change ever permitted is the dead-man SELF-LIFT
    ///     (design §6.2): 15 continuous minutes (D1, ruled) with neither portal nor RT reachable
    ///     while isolated → lift. Self-reversal only ever REDUCES the platform's control.
    ///   - Before any block is written, the §6.1 self-check must pass (founder-ruled ABSOLUTE):
    ///     portal-or-RT reachable through the candidate allowlist, else REFUSE with zero rules
    ///     written. While our system is down, no computer gets quarantined.
    ///   - Apply is all-or-nothing (§6.4): any failure mid-apply rolls back to NO isolation.
    ///
    /// All decision logic is pure and harness-tested WITHOUT the firewall (BuildRuleSet /
    /// DeadManDue / AllowlistChanged / ParseReason / SelfCheckPassed / FormatPorts). The COM shell
    /// is a thin impure layer over those decisions and never invents policy of its own.
    /// </summary>
    public static class IsolationManager
    {
        /// <summary>The one and only firewall group this agent may create or delete.</summary>
        public const string RuleGroup = "Milepost Isolation";

        /// <summary>D1 (founder-ruled): continuous portal+RT unreachability while isolated before self-lift.</summary>
        public const int DeadManWindowMinutes = 15;

        /// <summary>D4 (founder-ruled): management-plane re-resolve cadence while isolated.</summary>
        public const int ReResolveMinutes = 5;

        /// <summary>i4 (take-five repair): orphan-rule sweep cadence when NOT isolated (fail-open).</summary>
        public const int OrphanCheckMinutes = 5;

        // NET_FW_* constant values (the COM surface is late-bound, so these are plain ints):
        private const int ProtocolTcp = 6;
        private const int ProtocolUdp = 17;
        private const int ProtocolAny = 256;
        private const int DirIn = 1;
        private const int DirOut = 2;
        private const int ActBlock = 0;
        private const int ActAllow = 1;
        private const int ProfilesAll = 0x7FFFFFFF;   // domain | private | public (+ future)

        /// <summary>
        /// One management-plane endpoint the allowlist must keep alive. Assembled by the Worker
        /// from the agent's OWN configuration (portal URL, RT URL, RustDesk relay host) — NEVER
        /// from a job payload (payloads carry only a human reason string; the agent takes no
        /// firewall instructions from the wire, design §9).
        /// </summary>
        public sealed class Endpoint
        {
            public string Key = "";                 // "portal" | "rt" | "relay" (stable; used in rule names)
            public string Host = "";                // hostname — resolved-and-pinned at apply time (D4)
            public int[] TcpPorts = new int[0];
            public int[] UdpPorts = new int[0];
        }

        /// <summary>One fully-specified firewall rule. The pure builder emits these; the COM shell writes them verbatim.</summary>
        public sealed class RuleSpec
        {
            public string Name = "";
            public int Direction;
            public int Action;
            public int Protocol;
            public string RemoteAddresses = "*";
            public string RemotePorts = "";
            public int Profiles = ProfilesAll;

            public bool IsBlock => Action == ActBlock;
            public bool IsAllow => Action == ActAllow;
        }

        /* ====================================================================================
           PURE DECISION SEAMS (harness-pinned; no firewall, no network, no DNS, no clock)
           ==================================================================================== */

        /// <summary>
        /// THE PURE RULE-SET BUILDER (harness-pinned). allowlist → the exact ordered rule list.
        /// The allow set is EXACTLY the management plane (only endpoints with pinned IPs) plus
        /// DNS/53 to the system's own resolvers; the single block rule covers INBOUND on all
        /// profiles (D3: "lock both ways" — outbound is locked at the PROFILE level, see below).
        /// An endpoint that failed to resolve contributes NO allow entry — the §6.1 self-check
        /// is what decides whether isolation may proceed at all.
        ///
        /// i5 (take-six repair, 2026-08-01): there is deliberately NO "block all outbound" RULE.
        /// WFAS precedence is authenticated-bypass → BLOCK → ALLOW → profile default: an explicit
        /// block rule BEATS every allow that matches the same packet, so the pre-1.11.5
        /// "MP-ISO Block All Outbound (*)" silently nullified the entire management-plane
        /// allowlist (take-five stranded the laptop; take-six's §6.5 commit check proved
        /// portal/rt/dns all dead through the live rules and rolled back in seconds). The
        /// correct default-deny is the profile's DEFAULT OUTBOUND ACTION (Block) — default
        /// actions lose to allow rules, so the allowlist actually wins. Apply flips
        /// Domain/Private/Public default-outbound to Block after the allows verify; Remove
        /// restores the captured pre-isolation values FIRST (fail-open).
        /// </summary>
        public static List<RuleSpec> BuildRuleSet(
            Endpoint[] endpoints, IReadOnlyDictionary<string, List<string>> pinnedIps, List<string> dnsResolvers)
        {
            var rules = new List<RuleSpec>();
            foreach (var ep in endpoints ?? new Endpoint[0])
            {
                if (ep == null || ep.Key.Length == 0) continue;
                List<string> ips;
                if (pinnedIps == null || !pinnedIps.TryGetValue(ep.Key, out ips)) continue;
                var addrs = SanitizeIpTokens(ips).Kept;
                if (addrs.Count == 0) continue;   // unresolvable: no allow entry (self-check decides)
                var joined = string.Join(",", addrs);
                if (ep.TcpPorts != null && ep.TcpPorts.Length > 0)
                    rules.Add(new RuleSpec
                    {
                        Name = AllowName(ep.Key, "TCP", ep.TcpPorts),
                        Direction = DirOut, Action = ActAllow, Protocol = ProtocolTcp,
                        RemoteAddresses = joined, RemotePorts = FormatPorts(ep.TcpPorts),
                    });
                if (ep.UdpPorts != null && ep.UdpPorts.Length > 0)
                    rules.Add(new RuleSpec
                    {
                        Name = AllowName(ep.Key, "UDP", ep.UdpPorts),
                        Direction = DirOut, Action = ActAllow, Protocol = ProtocolUdp,
                        RemoteAddresses = joined, RemotePorts = FormatPorts(ep.UdpPorts),
                    });
            }
            var dns = SanitizeIpTokens(dnsResolvers).Kept;
            if (dns.Count > 0)
            {
                var joined = string.Join(",", dns);
                rules.Add(new RuleSpec
                {
                    Name = AllowName("dns", "UDP", new[] { 53 }),
                    Direction = DirOut, Action = ActAllow, Protocol = ProtocolUdp,
                    RemoteAddresses = joined, RemotePorts = "53",
                });
                rules.Add(new RuleSpec
                {
                    Name = AllowName("dns", "TCP", new[] { 53 }),
                    Direction = DirOut, Action = ActAllow, Protocol = ProtocolTcp,
                    RemoteAddresses = joined, RemotePorts = "53",
                });
            }
            // The INBOUND block — LAST, always, on ALL profiles (D3). OUTBOUND default-deny is
            // NOT a rule: it is the profile default action, flipped by Apply after these allows
            // verify (i5 — an explicit outbound block rule would beat every allow, take-six).
            rules.Add(new RuleSpec
            {
                Name = "MP-ISO Block All Inbound",
                Direction = DirIn, Action = ActBlock, Protocol = ProtocolAny, RemoteAddresses = "*",
            });
            return rules;
        }

        /* ---------- profile default-outbound capture (i5): pure serialization seams ---------- */

        /// <summary>The WFAS profiles we default-deny on isolation: domain | private | public.</summary>
        public static readonly int[] ManagedProfiles = new[] { 1, 2, 4 };

        /// <summary>
        /// THE CAPTURE SERIALIZER (harness-pinned): {profile: action} → "1=1;2=1;4=1" — sorted
        /// by profile, one segment each. The captured pre-isolation DefaultOutboundAction values
        /// ride AgentState so Remove can restore them byte-identically after any restart.
        /// </summary>
        public static string SerializeOutboundActions(IReadOnlyDictionary<int, int> captured)
        {
            if (captured == null || captured.Count == 0) return "";
            return string.Join(";", captured.OrderBy(kv => kv.Key)
                .Select(kv => kv.Key.ToString() + "=" + kv.Value.ToString()).ToArray());
        }

        /// <summary>
        /// THE CAPTURE PARSER (harness-pinned): the inverse of SerializeOutboundActions.
        /// Malformed segments are skipped (never throws); an entirely-unparseable string yields
        /// an EMPTY map — and an empty map means Remove restores NOTHING (fail-open by
        /// construction: we only ever restore what we verifiably captured).
        /// </summary>
        public static Dictionary<int, int> ParseOutboundActions(string s)
        {
            var map = new Dictionary<int, int>();
            if (string.IsNullOrWhiteSpace(s)) return map;
            foreach (var seg in s.Split(new[] { ';' }, StringSplitOptions.RemoveEmptyEntries))
            {
                var eq = seg.IndexOf('=');
                if (eq <= 0 || eq == seg.Length - 1) continue;
                int profile, action;
                if (!int.TryParse(seg.Substring(0, eq), out profile)) continue;
                if (!int.TryParse(seg.Substring(eq + 1), out action)) continue;
                map[profile] = action;
            }
            return map;
        }

        /// <summary>The deterministic rule name for an allow entry (re-resolution finds rules by it).</summary>
        public static string AllowName(string key, string proto, int[] ports)
            => "MP-ISO Allow " + key + " " + proto + " " + FormatPorts(ports);

        /// <summary>Compact port list: sorted, deduped, contiguous runs collapsed ("21115-21117").</summary>
        public static string FormatPorts(int[] ports)
        {
            if (ports == null || ports.Length == 0) return "";
            var p = ports.Distinct().OrderBy(x => x).ToList();
            var parts = new List<string>();
            int start = p[0], prev = p[0];
            for (int i = 1; i <= p.Count; i++)
            {
                if (i < p.Count && p[i] == prev + 1) { prev = p[i]; continue; }
                parts.Add(start == prev ? start.ToString() : start + "-" + prev);
                if (i < p.Count) { start = p[i]; prev = p[i]; }
            }
            return string.Join(",", parts);
        }

        /// <summary>Distinct, trimmed, ordinal-sorted IP strings (canonical form for comparisons).</summary>
        public static List<string> NormalizeIps(IEnumerable<string> ips)
            => (ips ?? Enumerable.Empty<string>())
                .Where(s => !string.IsNullOrWhiteSpace(s))
                .Select(s => s.Trim())
                .Distinct()
                .OrderBy(s => s, StringComparer.Ordinal)
                .ToList();

        /// <summary>The sanitizer's honest ledger: what survived (canonical) and what was refused (named).</summary>
        public sealed class IpSanitizeResult
        {
            public List<string> Kept = new List<string>();    // canonical, deduped, ordinal-sorted
            public List<string> Dropped = new List<string>(); // original tokens, input order, deduped
        }

        /// <summary>
        /// THE PURE IP SANITIZER (harness-pinned; drill-2 root-cause repair, 2026-08-01). Every
        /// address token from a DNS answer or the resolver inventory must be one WFAS will ACCEPT:
        ///   - zone ids are stripped ("fe80::1%12" → "fe80::1" — WFAS address fields reject %zone);
        ///   - anything IPAddress.TryParse refuses is DROPPED (junk never reaches a rule);
        ///   - deprecated RFC 3879 site-local fec0::/10 is DROPPED — WFAS rejects it outright
        ///     (HRESULT 0x80070057 "The address is invalid", reproduced on 8WV-FRANKIE: rules 1-2
        ///     wrote, rule 3 — the DNS allow carrying fec0 junk from 8 adapters — refused, §6.4
        ///     rolled back). Link-local fe80::/10 is KEPT (valid, zone-stripped).
        /// Kept tokens are canonicalized via IPAddress.ToString(); dropped tokens are reported
        /// verbatim so the apply receipt can name exactly what was refused.
        /// </summary>
        public static IpSanitizeResult SanitizeIpTokens(IEnumerable<string> tokens)
        {
            var r = new IpSanitizeResult();
            var dropped = new List<string>();
            foreach (var raw in tokens ?? Enumerable.Empty<string>())
            {
                var s = (raw ?? "").Trim();
                if (s.Length == 0) continue;
                var zi = s.IndexOf('%');
                if (zi >= 0) s = s.Substring(0, zi);          // strip the IPv6 zone id
                IPAddress addr;
                if (s.Length == 0 || !IPAddress.TryParse(s, out addr)) { dropped.Add(s.Length > 0 ? s : raw.Trim()); continue; }
                if (addr.AddressFamily == AddressFamily.InterNetworkV6)
                {
                    var b = addr.GetAddressBytes();
                    if (b[0] == 0xFE && (b[1] & 0xC0) == 0xC0) { dropped.Add(s); continue; }  // fec0::/10 site-local
                }
                r.Kept.Add(addr.ToString());
            }
            r.Kept = r.Kept.Distinct().OrderBy(x => x, StringComparer.Ordinal).ToList();
            r.Dropped = dropped.Distinct().ToList();
            return r;
        }

        /// <summary>
        /// THE PURE WFAS READ-BACK PARSER (harness-pinned; drill take-four repair, 2026-08-01).
        /// WFAS does not store the RemoteAddresses string we write — it stores its own canonical
        /// expansion, evidenced verbatim by the take-four production receipt:
        ///   single IPv4 104.21.22.8       → "104.21.22.8/255.255.255.255"                    (dotquad mask)
        ///   single IPv6 2606:4700:3033::* → "2606:4700:3033::ac43:c9b0-2606:4700:3033::ac43:c9b0" (range)
        /// So a live token may be: plain IP · ip/dotquad-mask · ip/prefix · ip-ip range. We only
        /// ever WRITE plain single IPs (the sanitizer guarantees it), so a rule matching our
        /// intent reads back as single-host forms ONLY. Returns the canonical single-host set,
        /// or NULL when any token denotes more than one address or is unparseable — a genuinely
        /// widened rule (a real subnet, a real range) can never false-match; it fails closed.
        /// </summary>
        public static List<string> ParseWfasAddressSet(string csv)
        {
            var ips = new List<string>();
            foreach (var raw in (csv ?? "").Split(new[] { ',' }, StringSplitOptions.RemoveEmptyEntries))
            {
                var s = raw.Trim();
                var zi = s.IndexOf('%');
                if (zi >= 0) s = s.Substring(0, zi);          // strip any IPv6 zone id
                string single = null;
                var dash = s.IndexOf('-');
                var slash = s.IndexOf('/');
                if (dash > 0 && slash < 0)
                {
                    // Range form "a-b": single host only when both ends are the SAME address.
                    IPAddress x, y;
                    if (IPAddress.TryParse(s.Substring(0, dash).Trim(), out x)
                        && IPAddress.TryParse(s.Substring(dash + 1).Trim(), out y)
                        && x.Equals(y))
                        single = x.ToString();
                }
                else if (slash > 0 && dash < 0)
                {
                    // Mask form "ip/mask": single host only at /32 (IPv4, dotquad or prefix) or /128 (IPv6).
                    IPAddress addr;
                    if (IPAddress.TryParse(s.Substring(0, slash).Trim(), out addr))
                    {
                        var m = s.Substring(slash + 1).Trim();
                        int prefix;
                        if (addr.AddressFamily == AddressFamily.InterNetwork)
                        {
                            IPAddress mask;
                            if ((IPAddress.TryParse(m, out mask) && mask.GetAddressBytes().SequenceEqual(new byte[] { 255, 255, 255, 255 }))
                                || (int.TryParse(m, out prefix) && prefix == 32))
                                single = addr.ToString();
                        }
                        else if (int.TryParse(m, out prefix) && prefix == 128)
                        {
                            single = addr.ToString();
                        }
                    }
                }
                else if (dash < 0 && slash < 0)
                {
                    IPAddress addr;
                    if (IPAddress.TryParse(s, out addr)) single = addr.ToString();
                }
                if (single == null) return null;   // widened or unparseable token: NOT our intended set
                ips.Add(single);
            }
            return ips.Distinct().OrderBy(x => x, StringComparer.Ordinal).ToList();
        }

        /// <summary>
        /// THE PURE ADDRESS-SET COMPARATOR (harness-pinned; drill take-three/four repairs,
        /// 2026-08-01). WFAS is free to canonicalize what it stores — expand "::" compression,
        /// change hex case, reorder the list, and (take-four) render single hosts in its own
        /// dotquad-mask / range dialect — so a BYTE compare of "what we wrote" vs "what we read
        /// back" false-negatives against an identical address set. Parse the live side with the
        /// WFAS read-back parser and the want side with the write-side sanitizer, then compare
        /// canonical single-host sets. Rendering differences can never fabricate a mismatch; a
        /// genuinely different (or widened) set still fails closed.
        /// </summary>
        public static bool AddressSetMatches(string liveCsv, string wantCsv)
        {
            var live = ParseWfasAddressSet(liveCsv);
            if (live == null) return false;
            return live.SequenceEqual(
                SanitizeIpTokens((wantCsv ?? "").Split(new[] { ',' }, StringSplitOptions.RemoveEmptyEntries)).Kept);
        }

        /// <summary>
        /// THE PURE DEAD-MAN PREDICATE (D1, harness-pinned at the ruled 15-minute boundary).
        /// The control channel is alive when EITHER side answered recently — a portal heartbeat
        /// OR an open RT socket — so the clock runs from the LATER of the two contacts, falling
        /// back to the moment isolation was applied. Fires only at/after the FULL window, never
        /// early; with no history at all it never fabricates a trigger.
        /// </summary>
        public static bool DeadManDue(string lastPortalContactUtc, string lastRtContactUtc,
                                      string isolatedSinceUtc, DateTime nowUtc)
        {
            var last = MaxTimestamp(ParseUtc(lastPortalContactUtc), ParseUtc(lastRtContactUtc),
                                    ParseUtc(isolatedSinceUtc));
            if (!last.HasValue) return false;
            return (nowUtc - last.Value) >= TimeSpan.FromMinutes(DeadManWindowMinutes);
        }

        /// <summary>
        /// THE PURE RE-RESOLVE DIFFER (D4): old pins × new answers → rewrite? True when any
        /// endpoint's normalized IP set changed or an endpoint appeared/disappeared.
        /// </summary>
        public static bool AllowlistChanged(IReadOnlyDictionary<string, List<string>> oldPins,
                                            IReadOnlyDictionary<string, List<string>> newPins)
        {
            var a = oldPins ?? new Dictionary<string, List<string>>();
            var b = newPins ?? new Dictionary<string, List<string>>();
            var keys = new HashSet<string>(a.Keys, StringComparer.Ordinal);
            keys.UnionWith(b.Keys);
            foreach (var k in keys)
            {
                List<string> x, y;
                var xa = a.TryGetValue(k, out x) ? NormalizeIps(x) : new List<string>();
                var yb = b.TryGetValue(k, out y) ? NormalizeIps(y) : new List<string>();
                if (!xa.SequenceEqual(yb)) return true;
            }
            return false;
        }

        /// <summary>
        /// THE PURE SELF-CHECK VERDICT (design §6.1, founder-ruled ABSOLUTE): at least one side
        /// of the management plane must answer through the candidate allowlist, else isolation
        /// is REFUSED. There is no override, no payload flag, no config escape.
        /// </summary>
        public static bool SelfCheckPassed(bool portalReachable, bool rtReachable)
            => portalReachable || rtReachable;

        /// <summary>
        /// THE PURE POST-WRITE COMMIT VERDICT (harness-pinned; i4 take-five repair, 2026-08-01).
        /// After the rules are live, isolation may only COMMIT when the management plane provably
        /// survives them: portal-or-RT still answers through the allow rules AND name resolution
        /// still works through the DNS allow. Take-five evidence: the 1.11.3 apply committed with
        /// the portal/RT allows ineffective AND UDP/53 dead — the Windows DNS client cache masked
        /// it for ~6 minutes, then the host went fully dark (including the portal) until the D1
        /// dead-man self-lifted at 15 minutes. DNS is REQUIRED (not optional): every agent
        /// channel dials by hostname, so a dead resolver is a dead management plane within one
        /// cache TTL. A false verdict rolls the whole apply back to NO isolation within seconds —
        /// a host is never left isolated behind a management plane it cannot reach (§6.4/§6.5).
        /// </summary>
        public static bool CommitCheckPassed(bool portalOk, bool rtOk, bool dnsOk)
            => (portalOk || rtOk) && dnsOk;

        /// <summary>
        /// THE PURE DNS WIRE-QUERY BUILDER (harness-pinned; i4 take-five repair). A standard
        /// recursive A-record query per RFC 1035: TXID (2 bytes, big-endian), flags 0x0100 (RD),
        /// QDCOUNT=1 (all other counts 0), QNAME (length-prefixed labels, root zero), QTYPE=A(1),
        /// QCLASS=IN(1). Building the packet
        /// ourselves is what lets the post-write check test the LIVE network path to the system
        /// resolver instead of the Windows DNS client cache — the exact thing the cache masked
        /// in take-five. Throws ArgumentException on an over-long/invalid host (the caller's
        /// hosts come from the agent's own config, never the wire).
        /// </summary>
        public static byte[] BuildDnsQuery(string host, int txid)
        {
            if (string.IsNullOrEmpty(host) || host.Length > 253)
                throw new ArgumentException("invalid host for a DNS query", "host");
            var labels = host.TrimEnd('.').Split('.');
            var ms = new System.IO.MemoryStream();
            void W16(int v) { ms.WriteByte((byte)((v >> 8) & 0xFF)); ms.WriteByte((byte)(v & 0xFF)); }
            W16(txid & 0xFFFF);            // transaction id (matched in the response)
            W16(0x0100);                   // standard query, recursion desired
            W16(1); W16(0); W16(0); W16(0); // QD=1, AN=0, NS=0, AR=0
            foreach (var raw in labels)
            {
                var b = System.Text.Encoding.ASCII.GetBytes(raw);
                if (b.Length == 0 || b.Length > 63) throw new ArgumentException("invalid DNS label", "host");
                ms.WriteByte((byte)b.Length);
                ms.Write(b, 0, b.Length);
            }
            ms.WriteByte(0);               // root label terminates QNAME
            W16(1);                        // QTYPE = A
            W16(1);                        // QCLASS = IN
            return ms.ToArray();
        }

        /// <summary>
        /// THE PURE DNS RESPONSE VERDICT (harness-pinned; i4). A response proves the live DNS
        /// path when it carries OUR transaction id, has the QR bit set, and RCODE==0 (NOERROR).
        /// A mismatched txid, a refusal (RCODE 5/3), or a truncated/garbled datagram all answer
        /// FALSE — the commit verdict then fails closed and the apply rolls back. We do not
        /// parse answers: a NOERROR from the system resolver is enough to prove UDP/53 both ways.
        /// </summary>
        public static bool DnsResponseOk(byte[] resp, int txid)
        {
            if (resp == null || resp.Length < 12) return false;
            var rx = (resp[0] << 8) | resp[1];
            if (rx != (txid & 0xFFFF)) return false;      // not answering our query
            var flags = (resp[2] << 8) | resp[3];
            if ((flags & 0x8000) == 0) return false;      // QR bit: must be a response
            return (flags & 0x000F) == 0;                 // RCODE == NOERROR
        }

        /// <summary>
        /// Extract the optional human reason (≤200 chars, D2) from a job payload — the ONLY use
        /// a payload may have in this subsystem. Malformed payloads yield "", never an error,
        /// and nothing here is ever interpreted as a firewall instruction.
        /// </summary>
        public static string ParseReason(string payload)
        {
            if (string.IsNullOrEmpty(payload)) return "";
            try
            {
                var d = new System.Web.Script.Serialization.JavaScriptSerializer()
                            .Deserialize<Dictionary<string, object>>(payload);
                object r;
                if (d != null && d.TryGetValue("reason", out r) && r != null)
                {
                    var s = r.ToString().Trim();
                    return s.Length > 200 ? s.Substring(0, 200) : s;
                }
            }
            catch { }
            return "";
        }

        private static DateTime? ParseUtc(string s)
        {
            DateTime t;
            if (!string.IsNullOrEmpty(s) &&
                DateTime.TryParse(s, null, System.Globalization.DateTimeStyles.RoundtripKind, out t))
                return t.ToUniversalTime();
            return null;
        }

        private static DateTime? MaxTimestamp(params DateTime?[] ts)
        {
            DateTime? max = null;
            foreach (var t in ts)
                if (t.HasValue && (!max.HasValue || t.Value > max.Value)) max = t;
            return max;
        }

        /* ====================================================================================
           IMPURE SHELL (late-bound firewall COM + DNS + one TCP self-check). Thin: it executes
           the pure decisions above and reports honestly. Public methods never throw.
           ==================================================================================== */

        /// <summary>
        /// Apply isolation, ALL-OR-NOTHING (design §6.4): resolve-and-pin (D4) → §6.1 self-check
        /// → clean slate → allows + inbound block → verify rules → PROFILE DEFAULT-DENY flip (i5)
        /// → verify flip → §6.5 post-write COMMIT CHECK (i4). ANY failure rolls back to NO
        /// isolation — captured profile actions restored FIRST, then rules removed — and returns
        /// false with an honest receipt. Idempotent: re-applying while isolated rebuilds the
        /// identical group (a twice-delivered job is a no-op, spec §3.2).
        ///
        /// <paramref name="capturedOutbound"/> is the pre-isolation DefaultOutboundAction per
        /// managed profile, captured by the caller and persisted to AgentState BEFORE this call
        /// (so any crash/wedge mid-apply still has a restorable receipt). An empty map REFUSES
        /// the apply: we never default-deny a host whose prior state we cannot restore (§6.4).
        /// </summary>
        public static bool Apply(Endpoint[] endpoints, IReadOnlyDictionary<int, int> capturedOutbound, out string receipt)
        {
            receipt = "";
            try
            {
                // Resolve-and-pin (D4): hostnames → IPs at apply time.
                var pins = ResolveAll(endpoints);
                var dns = SystemDnsResolvers();

                // Drill-2 ledger (2026-08-01): name every token the sanitizer refuses, so the
                // receipt says exactly what WFAS would have choked on (e.g. fec0::/10 junk).
                var droppedTokens = new List<string>();
                foreach (var kv in pins) droppedTokens.AddRange(SanitizeIpTokens(kv.Value).Dropped);
                droppedTokens.AddRange(SanitizeIpTokens(dns).Dropped);
                droppedTokens = droppedTokens.Distinct().ToList();

                // §6.1 self-check BEFORE anything is written: portal-or-RT must answer through
                // the candidate allowlist. Founder-ruled ABSOLUTE — while our system is down,
                // NO computer gets quarantined until it is back online.
                bool portalOk, rtOk;
                ProbeManagementPlane(endpoints, pins, out portalOk, out rtOk);
                if (!SelfCheckPassed(portalOk, rtOk))
                {
                    receipt = "REFUSED (design §6.1): management plane unreachable through the candidate allowlist "
                            + "(portal=" + (portalOk ? "ok" : "unreachable") + ", rt=" + (rtOk ? "ok" : "unreachable")
                            + "). ZERO rules written; the host stays fully online.";
                    return false;
                }

                // i5: refuse without a restorable capture — default-denying a host whose prior
                // profile state we cannot put back would be a strand-by-design (§6.4).
                if (capturedOutbound == null || capturedOutbound.Count == 0)
                {
                    receipt = "REFUSED (§6.4/i5): no captured pre-isolation profile state — the default-deny "
                            + "flip would be unrestorable. ZERO rules written; the host stays fully online.";
                    return false;
                }

                var specs = BuildRuleSet(endpoints, pins, dns);
                object policy = null;
                var written = 0;
                try
                {
                    policy = NewFwPolicy();
                    RemoveGroupRules(policy);                 // clean slate (idempotent apply)
                    foreach (var spec in specs) { AddRuleGuarded(policy, spec); written++; }
                    string vdetail;
                    if (!Verify(policy, specs, out vdetail))
                    {
                        RemoveGroupRules(policy);             // §6.4 rollback to NO isolation
                        receipt = "verify failed after writing " + written + " rules; rolled back to NO isolation (§6.4). "
                                + vdetail + " The host was never left half-isolated.";
                        return false;
                    }

                    // i5 (take-six repair): THE DEFAULT-DENY IS THE PROFILE DEFAULT ACTION, not
                    // a block rule — an explicit outbound block would beat every allow (WFAS
                    // precedence) and kill the management plane. Flip Domain/Private/Public
                    // default-outbound to Block ONLY after the allowlist verified, and read the
                    // flip back. Any failure restores the captured actions FIRST (fail-open),
                    // then removes the rules — the host is never left half-isolated.
                    string fdetail;
                    if (!SetOutboundDefaultBlock(policy, capturedOutbound, out fdetail))
                    {
                        RestoreDefaultOutbound(policy, capturedOutbound);
                        RemoveGroupRules(policy);             // §6.4 rollback to NO isolation
                        receipt = "profile default-deny flip failed after writing " + written
                                + " rules; rolled back to NO isolation (§6.4/i5). " + fdetail
                                + " The host was never left half-isolated.";
                        return false;
                    }

                    // §6.5 POST-WRITE COMMIT CHECK (i4 take-five repair, 2026-08-01): the rules
                    // are LIVE now — prove the management plane actually survives them before
                    // committing. Two probes through the live rules: TCP to the pinned
                    // portal/RT addresses, and a RAW DNS wire query to the system's own
                    // resolvers (bypassing the Windows DNS client cache — the cache masked a
                    // dead UDP/53 for ~6 minutes in take-five, and every agent channel dials
                    // by hostname). ANY negative → roll back within seconds; a host is never
                    // left isolated behind a management plane it cannot reach.
                    bool portalLive, rtLive;
                    ProbeManagementPlane(endpoints, pins, out portalLive, out rtLive);
                    var dnsLive = DnsWireProbe(DnsProbeHost(endpoints), SanitizeIpTokens(dns).Kept, 3000);
                    if (!CommitCheckPassed(portalLive, rtLive, dnsLive))
                    {
                        RestoreDefaultOutbound(policy, capturedOutbound);   // fail-open FIRST (i5)
                        RemoveGroupRules(policy);                           // §6.4/§6.5 rollback
                        receipt = "post-write commit check failed after writing " + written
                                + " rules; rolled back to NO isolation (§6.4/§6.5). Through the live rules: portal="
                                + (portalLive ? "ok" : "unreachable") + ", rt=" + (rtLive ? "ok" : "unreachable")
                                + ", dns=" + (dnsLive ? "ok" : "unreachable")
                                + ". The management plane did not survive the candidate rules — the host was isolated for seconds, never stranded.";
                        return false;
                    }
                }
                catch (Exception ex)
                {
                    try { if (policy != null) RestoreDefaultOutbound(policy, capturedOutbound); } catch { }
                    try { if (policy != null) RemoveGroupRules(policy); } catch { }
                    receipt = "apply error after " + written + " rules; rolled back to NO isolation (§6.4): " + ex.Message;
                    return false;
                }
                finally { TryRelease(policy); }

                receipt = "rules_written=" + specs.Count
                        + " self_check=ok(portal=" + (portalOk ? "ok" : "no") + ",rt=" + (rtOk ? "ok" : "no") + ")"
                        + " allowlist=" + AllowlistSummary(pins, dns)
                        + (droppedTokens.Count > 0
                            ? " sanitized=" + droppedTokens.Count + "(" + string.Join(",", droppedTokens.Take(4).ToArray())
                              + (droppedTokens.Count > 4 ? ",..." : "") + ")"
                            : "");
                return true;
            }
            catch (Exception ex)
            {
                receipt = "apply error before any rule was written: " + ex.Message;
                return false;
            }
        }

        /// <summary>
        /// Lift (design §4): restore the captured profile default-outbound actions FIRST
        /// (fail-open — i5), then delete the group, NOTHING else. Idempotent: a null/empty
        /// <paramref name="capturedOutbound"/> means "nothing was ever flipped" (a pre-1.11.5
        /// isolation or a refused apply) and no profile is touched; already-lifted → 0/0.
        /// </summary>
        public static bool Remove(out string receipt, IReadOnlyDictionary<int, int> capturedOutbound)
        {
            object policy = null;
            try
            {
                policy = NewFwPolicy();
                int restored = RestoreDefaultOutbound(policy, capturedOutbound);   // fail-open FIRST
                int removed = RemoveGroupRules(policy);
                int residual = GroupRules(policy).Count;
                receipt = "removed=" + removed + " residual=" + residual
                        + (restored > 0 ? " profiles_restored=" + restored : "")
                        + " (group '" + RuleGroup + "' fully gone; no other rule/group/profile was touched)";
                return residual == 0;
            }
            catch (Exception ex)
            {
                receipt = "remove error: " + ex.Message;
                return false;
            }
            finally { TryRelease(policy); }
        }

        /// <summary>
        /// i5: read the current DefaultOutboundAction for every managed profile. The Worker
        /// persists this to AgentState BEFORE Apply flips anything, so a crash/wedge mid-apply
        /// still has a restorable receipt. COM failure → EMPTY map (and Apply refuses without
        /// a capture — we never default-deny what we cannot restore). Never throws.
        /// </summary>
        public static Dictionary<int, int> CaptureDefaultOutboundActions()
        {
            var map = new Dictionary<int, int>();
            object policy = null;
            try
            {
                policy = NewFwPolicy();
                foreach (var p in ManagedProfiles)
                    map[p] = Convert.ToInt32(
                        policy.GetType().InvokeMember("DefaultOutboundAction", BindingFlags.GetProperty, null, policy, new object[] { p }));
            }
            catch { map.Clear(); }
            finally { TryRelease(policy); }
            return map;
        }

        /// <summary>
        /// i5: flip every managed profile's default-outbound to Block, then READ IT BACK — the
        /// flip is the actual default-deny (default actions lose to allow rules, so the
        /// management-plane allowlist keeps working). Any failure restores the captured values
        /// before returning false; <paramref name="detail"/> names the failing profile.
        /// </summary>
        private static bool SetOutboundDefaultBlock(object policy, IReadOnlyDictionary<int, int> capturedOutbound, out string detail)
        {
            detail = "";
            try
            {
                foreach (var p in ManagedProfiles)
                    policy.GetType().InvokeMember("DefaultOutboundAction", BindingFlags.SetProperty, null, policy, new object[] { p, ActBlock });
                foreach (var p in ManagedProfiles)
                {
                    var live = Convert.ToInt32(policy.GetType().InvokeMember("DefaultOutboundAction", BindingFlags.GetProperty, null, policy, new object[] { p }));
                    if (live != ActBlock) { detail = "profile " + p + " default-outbound read-back is " + live + ", want Block(0)"; return false; }
                }
                return true;
            }
            catch (Exception ex) { detail = "default-outbound flip error: " + ex.Message; return false; }
        }

        /// <summary>
        /// i5: put each captured DefaultOutboundAction back. Only profiles present in the
        /// capture are touched (we only ever restore what we verifiably captured). Returns the
        /// number of profiles restored; never throws — a restore failure is logged into the
        /// receipt path by the caller, never masked behind an exception here.
        /// </summary>
        private static int RestoreDefaultOutbound(object policy, IReadOnlyDictionary<int, int> capturedOutbound)
        {
            if (capturedOutbound == null || capturedOutbound.Count == 0) return 0;
            int restored = 0;
            foreach (var p in ManagedProfiles)
            {
                int action;
                if (!capturedOutbound.TryGetValue(p, out action)) continue;
                try
                {
                    policy.GetType().InvokeMember("DefaultOutboundAction", BindingFlags.SetProperty, null, policy, new object[] { p, action });
                    restored++;
                }
                catch { }
            }
            return restored;
        }

        /// <summary>
        /// The external-removal watch (design §6.3 break-glass / §2.3 tamper): is our group
        /// present at all? A COM failure answers TRUE — a hiccup must never fabricate a
        /// tamper signal.
        /// </summary>
        public static bool GroupPresent()
        {
            object policy = null;
            try
            {
                policy = NewFwPolicy();
                return GroupRules(policy).Count > 0;
            }
            catch { return true; }
            finally { TryRelease(policy); }
        }

        /// <summary>
        /// D4 maintenance while isolated: re-resolve the management plane and rewrite ALLOW
        /// entries ONLY where an answer actually moved (a missing rule for a now-resolvable
        /// endpoint is added). The two block rules are never touched. Returns true when any
        /// rule changed; details in <paramref name="note"/> ("error: …" on failure — the
        /// current pins stay in force).
        /// </summary>
        public static bool Reconcile(Endpoint[] endpoints, out string note)
        {
            note = "";
            object policy = null;
            try
            {
                var pins = ResolveAll(endpoints);
                var dns = SystemDnsResolvers();
                var wanted = BuildRuleSet(endpoints, pins, dns).Where(s => s.IsAllow).ToList();

                policy = NewFwPolicy();
                var byName = new Dictionary<string, object>(StringComparer.Ordinal);
                foreach (var r in GroupRules(policy))
                {
                    string n;
                    try { n = Convert.ToString(GetProp(r, "Name")) ?? ""; } catch { continue; }
                    byName[n] = r;
                }
                var changes = new List<string>();
                foreach (var spec in wanted)
                {
                    object live;
                    if (byName.TryGetValue(spec.Name, out live))
                    {
                        var liveAddrs = Convert.ToString(GetProp(live, "RemoteAddresses")) ?? "";
                        if (!AddressSetMatches(liveAddrs, spec.RemoteAddresses))
                        {
                            SetProp(live, "RemoteAddresses", spec.RemoteAddresses);
                            changes.Add(spec.Name + " re-pinned to " + spec.RemoteAddresses);
                        }
                    }
                    else
                    {
                        AddRuleGuarded(policy, spec);
                        changes.Add(spec.Name + " added (" + spec.RemoteAddresses + ")");
                    }
                }
                note = changes.Count == 0 ? "no answer moved" : string.Join("; ", changes);
                return changes.Count > 0;
            }
            catch (Exception ex)
            {
                note = "error: " + ex.Message + " (current pins stay in force)";
                return false;
            }
            finally { TryRelease(policy); }
        }

        /* ---------- impure helpers ---------- */

        /// <summary>Resolve every endpoint hostname to its pinned IP set (failures → empty set, never throw).</summary>
        private static Dictionary<string, List<string>> ResolveAll(Endpoint[] endpoints)
        {
            var pins = new Dictionary<string, List<string>>(StringComparer.Ordinal);
            foreach (var ep in endpoints ?? new Endpoint[0])
            {
                if (ep == null || ep.Key.Length == 0 || ep.Host.Length == 0) continue;
                pins[ep.Key] = ResolveHost(ep.Host);
            }
            return pins;
        }

        /// <summary>Resolve one hostname to its pinned IPs (D4). Empty on any failure — never throws.</summary>
        public static List<string> ResolveHost(string host)
        {
            try
            {
                return Dns.GetHostAddresses(host).Select(a => a.ToString()).Distinct()
                          .OrderBy(s => s, StringComparer.Ordinal).ToList();
            }
            catch { return new List<string>(); }
        }

        /// <summary>The resolvers the system is ALREADY configured with (design §4) — read-only inventory.</summary>
        public static List<string> SystemDnsResolvers()
        {
            var list = new List<string>();
            try
            {
                foreach (var ni in NetworkInterface.GetAllNetworkInterfaces())
                {
                    if (ni.OperationalStatus != OperationalStatus.Up) continue;
                    if (ni.NetworkInterfaceType == NetworkInterfaceType.Loopback) continue;
                    IPAddressCollection addrs;
                    try { addrs = ni.GetIPProperties().DnsAddresses; } catch { continue; }
                    foreach (var a in addrs)
                    {
                        var s = a.ToString();
                        if (!list.Contains(s)) list.Add(s);
                    }
                }
            }
            catch { }
            list.Sort(StringComparer.Ordinal);
            return list;
        }

        /// <summary>The §6.1 probe: a short TCP connect to ANY of the pinned IPs on the endpoint's port.</summary>
        private static bool TcpReachableAny(IEnumerable<string> ips, int port, int timeoutMs)
        {
            foreach (var ip in ips ?? Enumerable.Empty<string>())
            {
                try
                {
                    using (var c = new TcpClient())
                    {
                        var ar = c.BeginConnect(ip, port, null, null);
                        if (ar.AsyncWaitHandle.WaitOne(timeoutMs) && c.Connected)
                        {
                            try { c.EndConnect(ar); } catch { }
                            return true;
                        }
                        try { c.Close(); } catch { }
                    }
                }
                catch { }
            }
            return false;
        }

        /// <summary>
        /// TCP-probe the portal/RT endpoints against their pinned IPs (used BEFORE writing —
        /// §6.1 — and again THROUGH the live rules at the §6.5 commit check). Never throws.
        /// </summary>
        private static void ProbeManagementPlane(Endpoint[] endpoints,
            IReadOnlyDictionary<string, List<string>> pins, out bool portalOk, out bool rtOk)
        {
            portalOk = false; rtOk = false;
            foreach (var ep in endpoints ?? new Endpoint[0])
            {
                if (ep == null || ep.TcpPorts == null || ep.TcpPorts.Length == 0) continue;
                List<string> ips;
                if (pins == null || !pins.TryGetValue(ep.Key, out ips) || ips.Count == 0) continue;
                if (ep.Key == "portal") portalOk = TcpReachableAny(ips, ep.TcpPorts[0], 3000);
                else if (ep.Key == "rt") rtOk = TcpReachableAny(ips, ep.TcpPorts[0], 3000);
            }
        }

        /// <summary>The hostname the DNS wire probe resolves: the portal's, else the RT's, else "".</summary>
        private static string DnsProbeHost(Endpoint[] endpoints)
        {
            string rt = "";
            foreach (var ep in endpoints ?? new Endpoint[0])
            {
                if (ep == null || ep.Host.Length == 0) continue;
                if (ep.Key == "portal") return ep.Host;
                if (ep.Key == "rt") rt = ep.Host;
            }
            return rt;
        }

        /// <summary>
        /// The §6.5 DNS probe (i4 take-five repair): a RAW DNS wire query (BuildDnsQuery) sent
        /// over UDP/53 to each sanitized system resolver THROUGH whatever rules are live right
        /// now. This deliberately bypasses the Windows DNS client cache — the cache is what
        /// masked a dead UDP/53 for ~6 minutes in take-five. True when any resolver returns a
        /// NOERROR response carrying our transaction id; false on any failure — never throws.
        /// </summary>
        private static bool DnsWireProbe(string host, List<string> resolvers, int timeoutMs)
        {
            if (string.IsNullOrEmpty(host) || resolvers == null || resolvers.Count == 0) return false;
            var txid = unchecked((ushort)Guid.NewGuid().GetHashCode());
            byte[] query;
            try { query = BuildDnsQuery(host, txid); } catch { return false; }
            foreach (var raw in resolvers)
            {
                try
                {
                    var ip = IPAddress.Parse(raw);
                    using (var udp = new UdpClient(ip.AddressFamily))
                    {
                        udp.Client.ReceiveTimeout = timeoutMs;
                        udp.Connect(new IPEndPoint(ip, 53));
                        udp.Send(query, query.Length);
                        var deadline = DateTime.UtcNow.AddMilliseconds(timeoutMs);
                        var remote = new IPEndPoint(
                            ip.AddressFamily == AddressFamily.InterNetworkV6 ? IPAddress.IPv6Any : IPAddress.Any, 0);
                        while (DateTime.UtcNow < deadline)
                        {
                            if (udp.Available <= 0) { System.Threading.Thread.Sleep(25); continue; }
                            byte[] resp;
                            try { resp = udp.Receive(ref remote); } catch { break; }
                            if (DnsResponseOk(resp, txid)) return true;
                            // A response that is not ours (txid/RCODE): ignore and keep waiting
                            // until the deadline — stray traffic must not fail the probe early.
                        }
                    }
                }
                catch { }
            }
            return false;
        }

        private static string AllowlistSummary(IReadOnlyDictionary<string, List<string>> pins, List<string> dns)
        {
            var parts = new List<string>();
            foreach (var k in new[] { "portal", "rt", "relay" })
            {
                List<string> ips;
                if (pins != null && pins.TryGetValue(k, out ips) && ips.Count > 0)
                    parts.Add(k + ":" + string.Join("+", NormalizeIps(ips)));
            }
            if (dns != null && dns.Count > 0) parts.Add("dns:" + string.Join("+", dns));
            var s = string.Join(" ", parts);
            return s.Length > 400 ? s.Substring(0, 400) : s;   // the receipt rides a job result; keep it bounded
        }

        /* ---------- late-bound COM plumbing (the ONLY firewall access in the agent) ---------- */

        private static object NewFwPolicy()
        {
            var t = Type.GetTypeFromProgID("HNetCfg.FwPolicy2");
            if (t == null) throw new InvalidOperationException("Windows Firewall policy object unavailable.");
            return Activator.CreateInstance(t);
        }

        private static object NewFwRule()
        {
            var t = Type.GetTypeFromProgID("HNetCfg.FWRule");
            if (t == null) throw new InvalidOperationException("Windows Firewall rule object unavailable.");
            return Activator.CreateInstance(t);
        }

        private static object GetProp(object com, string name)
            => com.GetType().InvokeMember(name, BindingFlags.GetProperty, null, com, null);

        private static void SetProp(object com, string name, object value)
            => com.GetType().InvokeMember(name, BindingFlags.SetProperty, null, com, new[] { value });

        /// <summary>Live rule objects in OUR group — and ONLY our group (we never enumerate into writes elsewhere).</summary>
        private static List<object> GroupRules(object policy)
        {
            var found = new List<object>();
            var rules = GetProp(policy, "Rules");
            foreach (var r in (IEnumerable)rules)
            {
                string g;
                try { g = Convert.ToString(GetProp(r, "Grouping")) ?? ""; }
                catch { continue; }
                if (string.Equals(g, RuleGroup, StringComparison.Ordinal)) found.Add(r);
            }
            return found;
        }

        private static int RemoveGroupRules(object policy)
        {
            var live = GroupRules(policy);
            var rules = GetProp(policy, "Rules");
            int n = 0;
            foreach (var r in live)
            {
                var name = Convert.ToString(GetProp(r, "Name"));
                rules.GetType().InvokeMember("Remove", BindingFlags.InvokeMethod, null, rules, new object[] { name });
                TryRelease(r);
                n++;
            }
            return n;
        }

        /// <summary>
        /// AddRule with drill-2 diagnosability (2026-08-01): a late-bound COM refusal arrives as
        /// TargetInvocationException whose Message hides the HRESULT. Unwrap it and name the
        /// RULE, so a receipt says "rule 'MP-ISO Allow dns UDP 53' … 0x80070057" instead of
        /// "Exception has been thrown by the target of an invocation."
        /// </summary>
        private static void AddRuleGuarded(object policy, RuleSpec spec)
        {
            try { AddRule(policy, spec); }
            catch (Exception rex)
            {
                throw new InvalidOperationException(
                    "rule '" + spec.Name + "' (addrs=" + spec.RemoteAddresses + " ports=" + spec.RemotePorts
                    + ") refused: " + (rex.InnerException != null ? rex.InnerException.Message : rex.Message), rex);
            }
        }

        private static void AddRule(object policy, RuleSpec spec)
        {
            var rule = NewFwRule();
            try
            {
                SetProp(rule, "Name", spec.Name);
                SetProp(rule, "Description",
                    "Milepost governed host isolation (6.1c). Managed ONLY by the 8 West agent. " +
                    "Break-glass lift: delete the entire '" + RuleGroup + "' group as local admin AND restore " +
                    "every profile's DefaultOutboundAction to Allow (the one-line command is in the isolation " +
                    "runbook's break-glass section).");
                SetProp(rule, "Grouping", RuleGroup);
                SetProp(rule, "Protocol", spec.Protocol);
                SetProp(rule, "Direction", spec.Direction);
                SetProp(rule, "Action", spec.Action);
                SetProp(rule, "Enabled", true);
                SetProp(rule, "Profiles", spec.Profiles);
                SetProp(rule, "InterfaceTypes", "All");
                if (spec.RemoteAddresses != "*") SetProp(rule, "RemoteAddresses", spec.RemoteAddresses);
                if (spec.RemotePorts != "") SetProp(rule, "RemotePorts", spec.RemotePorts);
                var rules = GetProp(policy, "Rules");
                rules.GetType().InvokeMember("Add", BindingFlags.InvokeMethod, null, rules, new object[] { rule });
            }
            finally { TryRelease(rule); }
        }

        /// <summary>
        /// Post-write proof (§6.4): the group exists, the INBOUND block is enabled on all
        /// profiles (outbound default-deny is verified separately by SetOutboundDefaultBlock's
        /// read-back — i5), and every allow entry is present with EXACTLY the intended
        /// address set (canonical compare — WFAS may re-render the string). Any mismatch → false
        /// → the caller rolls back to no isolation, and <paramref name="detail"/> names the first
        /// failing rule, the failed check, and the live-vs-want values, so a refusal is
        /// self-describing in the receipt (take-three diagnosability, 2026-08-01).
        /// </summary>
        private static bool Verify(object policy, List<RuleSpec> specs, out string detail)
        {
            detail = "";
            var byName = new Dictionary<string, object>(StringComparer.Ordinal);
            foreach (var r in GroupRules(policy))
            {
                string n;
                try { n = Convert.ToString(GetProp(r, "Name")) ?? ""; } catch { continue; }
                byName[n] = r;
            }
            foreach (var spec in specs)
            {
                object r;
                if (!byName.TryGetValue(spec.Name, out r))
                {
                    detail = "rule '" + spec.Name + "' missing from the live group";
                    return false;
                }
                try
                {
                    if (!Convert.ToBoolean(GetProp(r, "Enabled"))) { detail = "rule '" + spec.Name + "' is not enabled"; return false; }
                    if (Convert.ToInt32(GetProp(r, "Action")) != spec.Action) { detail = "rule '" + spec.Name + "' action mismatch"; return false; }
                    if (Convert.ToInt32(GetProp(r, "Direction")) != spec.Direction) { detail = "rule '" + spec.Name + "' direction mismatch"; return false; }
                    if (spec.IsBlock && (Convert.ToInt32(GetProp(r, "Profiles")) & 0x7) != 0x7) { detail = "rule '" + spec.Name + "' does not cover all profiles"; return false; }
                    if (spec.IsAllow)
                    {
                        var live = Convert.ToString(GetProp(r, "RemoteAddresses")) ?? "";
                        if (!AddressSetMatches(live, spec.RemoteAddresses))
                        {
                            detail = "rule '" + spec.Name + "' address mismatch: live=[" + live + "] want=[" + spec.RemoteAddresses + "]";
                            return false;
                        }
                    }
                }
                catch (Exception ex) { detail = "rule '" + spec.Name + "' verify read error: " + ex.Message; return false; }
            }
            return true;
        }

        private static void TryRelease(object com)
        {
            try { if (com != null && Marshal.IsComObject(com)) Marshal.ReleaseComObject(com); }
            catch { }
        }
    }
}

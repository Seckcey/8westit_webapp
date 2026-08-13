using System;
using System.Collections;
using System.Collections.Concurrent;
using System.Collections.Generic;
using System.Globalization;
using System.Linq;
using System.Net;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using Lextm.SharpSnmpLib;
using Lextm.SharpSnmpLib.Messaging;
using Lextm.SharpSnmpLib.Security;

namespace EightWest.Agent
{
    /// <summary>
    /// Default-off, lease-fenced SNMP discovery collector. Credentials and lease material exist
    /// only in memory for one cycle. The network surface is UDP/161 plus the fixed GET allowlist;
    /// this class contains no SET request path.
    /// </summary>
    public static class SnmpCollector
    {
        public const int HardMaxHosts = 4096;
        public const int HardMaxConcurrency = 32;
        public const int HardMaxTimeoutMs = 2000;
        public const int HardMaxRetries = 1;
        public const int HardMaxDeadlineSec = 150;
        public const int HardMaxReportDevices = 512;
        public const string FailureTimeout = "timeout";
        public const string FailureAuthReportRejected = "auth_report_rejected";
        public const string FailureTransportError = "transport_error";
        public const string FailureProtocolError = "protocol_error";

        public static readonly string[] AllowedOids =
        {
            "1.3.6.1.2.1.1.1.0",       // sysDescr.0
            "1.3.6.1.2.1.1.2.0",       // sysObjectID.0
            "1.3.6.1.2.1.1.3.0",       // sysUpTime.0 (reachability only; not reported)
            "1.3.6.1.2.1.1.5.0",       // sysName.0
            "1.3.6.1.6.3.10.2.1.1.0",  // snmpEngineID.0
            "1.3.6.1.2.1.17.1.1.0",    // dot1dBaseBridgeAddress.0
            "1.0.8802.1.1.2.1.3.2.0",  // lldpLocChassisId.0
        };

        private static readonly object Gate = new object();
        private static string _portalUrl = "";
        private static Func<string> _token = () => "";
        private static volatile bool _enabled;
        private static volatile bool _busy;
        private static volatile bool _cancel;
        private static string _leaseToken = "";
        private static int _leaseGeneration;

        public static void Init(string portalUrl, Func<string> token)
        {
            _portalUrl = (portalUrl ?? "").TrimEnd('/');
            _token = token ?? (() => "");
        }

        public static void SetEnabled(bool enabled)
        {
            _enabled = enabled;
            if (!enabled) CancelAndRelease();
        }

        public static void MaybeStart()
        {
            if (!_enabled || _busy || string.IsNullOrWhiteSpace(_portalUrl) || string.IsNullOrWhiteSpace(_token())) return;
            lock (Gate)
            {
                if (!_enabled || _busy) return;
                _busy = true; _cancel = false;
            }
            new Thread(RunCycle) { IsBackground = true, Name = "SnmpCollector" }.Start();
        }

        public static void Stop()
        {
            _enabled = false;
            CancelAndRelease();
        }

        private static void CancelAndRelease()
        {
            _cancel = true;
            string token; int generation;
            lock (Gate) { token = _leaseToken; generation = _leaseGeneration; }
            if (!string.IsNullOrEmpty(token) && generation > 0) ReleaseQuiet(token, generation);
        }

        private static void RunCycle()
        {
            string leaseToken = ""; int generation = 0;
            try
            {
                var claim = Client().Post("/api/snmp_collector.php", new Dictionary<string, object> { ["action"] = "claim" });
                if (!IsOk(claim) || !string.Equals(Str(claim, "status"), "assigned", StringComparison.Ordinal)) return;
                var lease = Dict(claim, "lease");
                leaseToken = Str(lease, "lease_token");
                generation = (int)Num(lease, "generation", 0);
                if (!TryParseAssignment(lease, _token(), out var assignment, out var credential))
                {
                    Log.Warn("SNMP assignment was refused by the local contract.");
                    return;
                }
                leaseToken = assignment.LeaseToken; generation = assignment.Generation;
                lock (Gate) { _leaseToken = leaseToken; _leaseGeneration = generation; }
                if (_cancel || !_enabled) return;

                var renewDone = new ManualResetEvent(false);
                var leaseAlive = true;
                var renewer = new Thread(() =>
                {
                    while (!renewDone.WaitOne(TimeSpan.FromSeconds(60)) && !_cancel)
                    {
                        var status = Renew(leaseToken, generation);
                        if (!string.Equals(status, "renewed", StringComparison.Ordinal)) { leaseAlive = false; _cancel = true; break; }
                    }
                }) { IsBackground = true, Name = "SnmpLeaseRenew" };
                renewer.Start();

                ScanResult result;
                try { result = Scan(assignment, credential); }
                catch (Exception ex)
                {
                    Log.Warn("SNMP collector cycle failed: " + SafeFailure(ex));
                    result = ScanResult.Failed("collector_error");
                }
                finally { credential.Clear(); }

                renewDone.Set();
                renewer.Join(TimeSpan.FromSeconds(3));
                if (_cancel || !leaseAlive || !string.Equals(Renew(leaseToken, generation), "renewed", StringComparison.Ordinal)) return;
                ReportWithRetry(assignment, result);
            }
            catch (ApiException ex) when (ex.StatusCode == 401) { Log.Warn("SNMP collector token rejected; heartbeat will re-enroll."); }
            catch (Exception ex) { Log.Warn("SNMP collector unavailable: " + SafeFailure(ex)); }
            finally
            {
                if (!string.IsNullOrEmpty(leaseToken) && generation > 0) ReleaseQuiet(leaseToken, generation);
                lock (Gate) { _leaseToken = ""; _leaseGeneration = 0; _busy = false; }
                _cancel = false;
            }
        }

        private static ScanResult Scan(Assignment assignment, Credential credential)
        {
            var targets = ExpandCidrs(assignment.Cidrs, assignment.MaxHosts);
            var devices = new ConcurrentBag<Dictionary<string, object>>();
            var failures = new ConcurrentBag<string>();
            int attempted = 0, reachable = 0, identified = 0;
            bool deadlineHit = false;
            var started = DateTime.UtcNow;
            var options = new ParallelOptions { MaxDegreeOfParallelism = assignment.MaxConcurrency };
            Parallel.ForEach(targets, options, (ip, state) =>
            {
                if (_cancel || (DateTime.UtcNow - started).TotalSeconds >= assignment.DeadlineSec)
                {
                    deadlineHit = true; state.Stop(); return;
                }
                Interlocked.Increment(ref attempted);
                var outcome = PollOne(ip, credential, assignment.TimeoutMs, assignment.Retries);
                if (outcome.Device == null) { failures.Add(outcome.FailureCode); return; }
                Interlocked.Increment(ref reachable);
                if (devices.Count >= assignment.MaxReportDevices) { deadlineHit = true; return; }
                devices.Add(outcome.Device); Interlocked.Increment(ref identified);
            });
            var status = DetermineScanStatus(deadlineHit, attempted, identified);
            var failureCode = deadlineHit ? "deadline" : status == "failed" ? SelectFailureCategory(failures) : "";
            return new ScanResult
            {
                Status = status,
                FailureCode = failureCode,
                HostsAttempted = attempted,
                HostsReachable = reachable,
                DevicesIdentified = Math.Min(identified, assignment.MaxReportDevices),
                Truncated = deadlineHit || identified > assignment.MaxReportDevices,
                Devices = devices.Take(assignment.MaxReportDevices).ToList(),
            };
        }

        private static PollOutcome PollOne(string ip, Credential credential, int timeoutMs, int retries)
        {
            string lastFailure = FailureProtocolError;
            for (var attempt = 0; attempt <= retries && !_cancel; attempt++)
            {
                try
                {
                    var endpoint = new IPEndPoint(IPAddress.Parse(ip), 161);
                    var variables = AllowedOids.Select(o => new Variable(new ObjectIdentifier(o))).ToList();
                    IList<Variable> response = credential.Protocol == "v2c"
                        ? Messenger.Get(VersionCode.V2, endpoint, new OctetString(credential.Community), variables, timeoutMs)
                        : GetV3(endpoint, variables, credential, timeoutMs);
                    return PollOutcome.Reachable(BuildDevice(ip, response));
                }
                catch (Exception ex)
                {
                    lastFailure = ClassifyFailure(ex);
                    if (attempt >= retries) return PollOutcome.Failed(lastFailure);
                }
            }
            return PollOutcome.Failed(lastFailure);
        }

        private static IList<Variable> GetV3(IPEndPoint endpoint, IList<Variable> variables, Credential credential, int timeoutMs)
        {
            IAuthenticationProvider auth = credential.AuthProtocol == "sha256"
                ? (IAuthenticationProvider)new SHA256AuthenticationProvider(new OctetString(credential.AuthSecret))
                : new SHA1AuthenticationProvider(new OctetString(credential.AuthSecret));
            IPrivacyProvider privacy = credential.SecurityLevel == "auth_priv"
                ? (IPrivacyProvider)new AESPrivacyProvider(new OctetString(credential.PrivacySecret), auth)
                : new DefaultPrivacyProvider(auth);
            var report = Messenger.GetNextDiscovery(SnmpType.GetRequestPdu).GetResponse(timeoutMs, endpoint);
            ISnmpMessage request = new GetRequestMessage(VersionCode.V3, Messenger.NextMessageId, Messenger.NextRequestId,
                new OctetString(credential.Username), new OctetString(""), variables, privacy, Messenger.MaxMessageSize, report);
            var reply = request.GetResponse(timeoutMs, endpoint);
            if (reply is ReportMessage && reply.Pdu().Variables.Count > 0 && reply.Pdu().Variables[0].Id == Messenger.NotInTimeWindow)
            {
                request = new GetRequestMessage(VersionCode.V3, Messenger.NextMessageId, Messenger.NextRequestId,
                    new OctetString(credential.Username), new OctetString(""), variables, privacy, Messenger.MaxMessageSize, reply);
                reply = request.GetResponse(timeoutMs, endpoint);
            }
            if (reply is ReportMessage) throw new AuthenticationReportRejectedException();
            if (reply.Pdu().ErrorStatus.ToInt32() != 0) throw new ProtocolResponseException();
            return reply.Pdu().Variables;
        }

        /// <summary>Maps every poll exception to one fixed, non-sensitive diagnostic category.</summary>
        public static string ClassifyFailure(Exception exception)
        {
            var sawTimeout = false;
            var sawTransport = false;
            var sawProtocol = false;
            for (var current = exception; current != null; current = current.InnerException)
            {
                if (current is AuthenticationReportRejectedException) return FailureAuthReportRejected;
                if (current is Lextm.SharpSnmpLib.Messaging.TimeoutException || current is System.TimeoutException)
                    sawTimeout = true;
                else if (current is SocketException) sawTransport = true;
                else if (current is ProtocolResponseException || current is SnmpException) sawProtocol = true;
            }
            if (sawTimeout) return FailureTimeout;
            if (sawTransport) return FailureTransportError;
            if (sawProtocol) return FailureProtocolError;
            return FailureProtocolError;
        }

        /// <summary>Deterministic strongest-signal selection; unknown values collapse to protocol_error.</summary>
        public static string SelectFailureCategory(IEnumerable<string> categories)
        {
            var values = new HashSet<string>(categories ?? Enumerable.Empty<string>(), StringComparer.Ordinal);
            if (values.Contains(FailureAuthReportRejected)) return FailureAuthReportRejected;
            if (values.Contains(FailureProtocolError)) return FailureProtocolError;
            if (values.Contains(FailureTransportError)) return FailureTransportError;
            if (values.Contains(FailureTimeout)) return FailureTimeout;
            return FailureProtocolError;
        }

        public static string DetermineScanStatus(bool deadlineHit, int attempted, int identified)
            => deadlineHit ? "partial" : attempted > 0 && identified == 0 ? "failed" : "completed";

        private static Dictionary<string, object> BuildDevice(string ip, IList<Variable> variables)
        {
            string descr = "", objectId = "", name = "", engine = "", mac = "", chassis = "";
            foreach (var variable in variables ?? new List<Variable>())
            {
                var oid = variable.Id.ToString();
                if (!AllowedOids.Contains(oid, StringComparer.Ordinal)) continue;
                if (oid == AllowedOids[0]) descr = TextData(variable.Data, 512);
                else if (oid == AllowedOids[1]) objectId = SafeText(variable.Data?.ToString(), 128);
                else if (oid == AllowedOids[3]) name = TextData(variable.Data, 255);
                else if (oid == AllowedOids[4]) engine = HexData(variable.Data, 32);
                else if (oid == AllowedOids[5]) mac = HexData(variable.Data, 6);
                else if (oid == AllowedOids[6]) chassis = HexData(variable.Data, 64);
            }
            return new Dictionary<string, object>
            {
                ["ip"] = ip, ["engine_id"] = engine, ["chassis_id"] = chassis, ["base_mac"] = mac,
                ["serial_number"] = "", ["sys_object_id"] = objectId, ["sys_name"] = name,
                ["sys_description"] = descr, ["vendor"] = "", ["model"] = "",
            };
        }

        private static string TextData(ISnmpData data, int max)
        {
            var octets = data as OctetString;
            return SafeText(octets != null ? octets.ToString() : data?.ToString(), max);
        }

        private static string HexData(ISnmpData data, int maxBytes)
        {
            var octets = data as OctetString;
            var value = octets != null ? octets.ToHexString() : "";
            return value.Length > maxBytes * 2 ? "" : value;
        }

        public static string SafeText(string value, int max)
        {
            if (string.IsNullOrWhiteSpace(value) || max < 1) return "";
            var clean = new string(value.Trim().Where(c => !char.IsControl(c)).ToArray());
            return clean.Length > max ? clean.Substring(0, max) : clean;
        }

        public static bool IsAllowedOid(string oid) => AllowedOids.Contains(oid ?? "", StringComparer.Ordinal);

        public sealed class AuthenticationReportRejectedException : Exception { }
        private sealed class ProtocolResponseException : Exception { }

        private sealed class PollOutcome
        {
            public Dictionary<string, object> Device;
            public string FailureCode = FailureProtocolError;
            public static PollOutcome Reachable(Dictionary<string, object> device)
                => new PollOutcome { Device = device };
            public static PollOutcome Failed(string failureCode)
                => new PollOutcome { FailureCode = SelectFailureCategory(new[] { failureCode }) };
        }

        public static List<string> ExpandCidrs(IEnumerable<string> cidrs, int maxHosts = HardMaxHosts)
        {
            if (cidrs == null || maxHosts < 1 || maxHosts > HardMaxHosts) return new List<string>();
            var targets = new List<string>(); var seen = new HashSet<uint>();
            foreach (var raw in cidrs)
            {
                var parts = (raw ?? "").Split('/');
                if (parts.Length != 2 || !IPAddress.TryParse(parts[0], out var ip) || ip.AddressFamily != System.Net.Sockets.AddressFamily.InterNetwork
                    || !int.TryParse(parts[1], out var prefix) || prefix < 16 || prefix > 32) return new List<string>();
                var value = ToUInt32(ip); var size = 1u << (32 - prefix); var mask = prefix == 32 ? uint.MaxValue : uint.MaxValue << (32 - prefix);
                var start = value & mask; var end = start + size - 1;
                if (!IsPrivateRange(start, end)) return new List<string>();
                for (uint current = start; current <= end; current++)
                {
                    if (seen.Add(current)) targets.Add(FromUInt32(current).ToString());
                    if (targets.Count > maxHosts) return new List<string>();
                    if (current == uint.MaxValue) break;
                }
            }
            return targets;
        }

        private static bool IsPrivateRange(uint start, uint end)
        {
            return In(start, end, "10.0.0.0", "10.255.255.255")
                || In(start, end, "172.16.0.0", "172.31.255.255")
                || In(start, end, "192.168.0.0", "192.168.255.255");
        }

        private static bool In(uint start, uint end, string low, string high)
            => start >= ToUInt32(IPAddress.Parse(low)) && end <= ToUInt32(IPAddress.Parse(high));

        private static uint ToUInt32(IPAddress ip)
        {
            var b = ip.GetAddressBytes(); return ((uint)b[0] << 24) | ((uint)b[1] << 16) | ((uint)b[2] << 8) | b[3];
        }

        private static IPAddress FromUInt32(uint value)
            => new IPAddress(new[] { (byte)(value >> 24), (byte)(value >> 16), (byte)(value >> 8), (byte)value });

        public static bool TryOpenCredentialEnvelope(Dictionary<string, object> envelope, string bearer, int profileId, int generation, out Credential credential)
        {
            credential = null;
            try
            {
                if (envelope == null || Str(envelope, "algorithm") != "A256CBC-HS256-HKDF" || string.IsNullOrEmpty(bearer)) return false;
                var expires = Str(envelope, "expires_at");
                if (!DateTime.TryParseExact(expires, "yyyy-MM-dd HH:mm:ss", CultureInfo.InvariantCulture,
                        DateTimeStyles.AssumeUniversal | DateTimeStyles.AdjustToUniversal, out var expiresAt)
                    || expiresAt <= DateTime.UtcNow.AddSeconds(-5)) return false;
                var salt = B64Url(Str(envelope, "salt")); var iv = B64Url(Str(envelope, "iv"));
                var ciphertext = B64Url(Str(envelope, "ciphertext")); var mac = B64Url(Str(envelope, "mac"));
                if (salt?.Length != 16 || iv?.Length != 16 || ciphertext == null || ciphertext.Length == 0 || mac?.Length != 32) return false;
                var aad = $"milepost:snmp-agent:v1|profile={profileId}|generation={generation}|expires={expires}";
                var keys = Hkdf(Encoding.UTF8.GetBytes(bearer), salt, Encoding.UTF8.GetBytes(aad), 64);
                using (var hmac = new HMACSHA256(keys.Skip(32).Take(32).ToArray()))
                {
                    var signed = Concat(Encoding.UTF8.GetBytes(aad), salt, iv, ciphertext);
                    if (!FixedEquals(hmac.ComputeHash(signed), mac)) return false;
                }
                string json;
                using (var aes = Aes.Create())
                {
                    aes.KeySize = 256; aes.Mode = CipherMode.CBC; aes.Padding = PaddingMode.PKCS7;
                    aes.Key = keys.Take(32).ToArray(); aes.IV = iv;
                    using (var decryptor = aes.CreateDecryptor())
                    {
                        var plain = decryptor.TransformFinalBlock(ciphertext, 0, ciphertext.Length);
                        json = Encoding.UTF8.GetString(plain);
                        Array.Clear(plain, 0, plain.Length);
                    }
                }
                var values = new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(json);
                credential = Credential.Parse(values);
                return credential != null;
            }
            catch { credential = null; return false; }
        }

        public static byte[] Hkdf(byte[] inputKey, byte[] salt, byte[] info, int length)
        {
            if (inputKey == null || salt == null || info == null || length < 1 || length > 255 * 32) throw new ArgumentException("invalid HKDF input");
            byte[] prk; using (var extract = new HMACSHA256(salt)) prk = extract.ComputeHash(inputKey);
            var output = new List<byte>(length); var prior = new byte[0];
            for (byte counter = 1; output.Count < length; counter++)
            {
                using (var expand = new HMACSHA256(prk)) prior = expand.ComputeHash(Concat(prior, info, new[] { counter }));
                output.AddRange(prior);
            }
            Array.Clear(prk, 0, prk.Length); return output.Take(length).ToArray();
        }

        private static byte[] Concat(params byte[][] parts)
        {
            var length = parts.Sum(p => p?.Length ?? 0); var output = new byte[length]; var offset = 0;
            foreach (var part in parts) { if (part == null) continue; Buffer.BlockCopy(part, 0, output, offset, part.Length); offset += part.Length; }
            return output;
        }

        private static bool FixedEquals(byte[] a, byte[] b)
        {
            if (a == null || b == null) return false; var diff = a.Length ^ b.Length;
            for (var i = 0; i < Math.Min(a.Length, b.Length); i++) diff |= a[i] ^ b[i];
            return diff == 0;
        }

        private static byte[] B64Url(string value)
        {
            if (string.IsNullOrEmpty(value) || value.Any(c => !(char.IsLetterOrDigit(c) || c == '-' || c == '_'))) return null;
            var normal = value.Replace('-', '+').Replace('_', '/'); normal += new string('=', (4 - normal.Length % 4) % 4);
            try { return Convert.FromBase64String(normal); } catch { return null; }
        }

        private static bool TryParseAssignment(Dictionary<string, object> lease, string bearer, out Assignment assignment, out Credential credential)
        {
            assignment = null; credential = null; if (lease == null) return false;
            var candidate = Assignment.Parse(lease); if (candidate == null) return false;
            if (!TryOpenCredentialEnvelope(Dict(lease, "credential"), bearer, candidate.ProfileId, candidate.Generation, out credential)) return false;
            assignment = candidate; return true;
        }

        private static void ReportWithRetry(Assignment assignment, ScanResult result)
        {
            var body = result.ToReport(assignment);
            for (var i = 0; i < 3 && !_cancel; i++)
            {
                try { Client().Post("/api/snmp_report.php", body); return; }
                catch { if (i < 2) Thread.Sleep(1000 * (i + 1)); }
            }
            Log.Warn("SNMP report could not be delivered before lease release.");
        }

        private static string Renew(string token, int generation)
        {
            try
            {
                var response = Client().Post("/api/snmp_collector.php", new Dictionary<string, object>
                    { ["action"] = "renew", ["lease_token"] = token, ["generation"] = generation });
                return Str(response, "status");
            }
            catch { return "unavailable"; }
        }

        private static void ReleaseQuiet(string token, int generation)
        {
            try { Client().Post("/api/snmp_collector.php", new Dictionary<string, object>
                { ["action"] = "release", ["lease_token"] = token, ["generation"] = generation }); }
            catch { }
        }

        private static ApiClient Client() => new ApiClient(_portalUrl, _token());
        private static bool IsOk(Dictionary<string, object> value) => value != null && value.ContainsKey("ok") && Convert.ToBoolean(value["ok"]);
        private static string Str(Dictionary<string, object> value, string key) => value != null && value.ContainsKey(key) ? Convert.ToString(value[key]) ?? "" : "";
        private static double Num(Dictionary<string, object> value, string key, double fallback) { try { return value != null && value.ContainsKey(key) ? Convert.ToDouble(value[key], CultureInfo.InvariantCulture) : fallback; } catch { return fallback; } }
        private static Dictionary<string, object> Dict(Dictionary<string, object> value, string key) => value != null && value.ContainsKey(key) ? value[key] as Dictionary<string, object> : null;
        private static List<string> Strings(object value) { var list = value as IEnumerable; var output = new List<string>(); if (list == null || value is string) return output; foreach (var item in list) if (item is string s) output.Add(s); return output; }
        private static string SafeFailure(Exception ex) => ex is ApiException api ? "portal HTTP " + api.StatusCode : ex.GetType().Name;

        public sealed class Credential
        {
            public string Protocol = "", SecurityLevel = "", Username = "", AuthProtocol = "", PrivacyProtocol = "";
            public string AuthSecret = "", PrivacySecret = "", Community = "";
            public static Credential Parse(Dictionary<string, object> values)
            {
                if (values == null) return null; var c = new Credential
                {
                    Protocol=Str(values,"protocol"),SecurityLevel=Str(values,"security_level"),Username=Str(values,"username"),
                    AuthProtocol=Str(values,"auth_protocol"),PrivacyProtocol=Str(values,"privacy_protocol"),
                    AuthSecret=Str(values,"auth_secret"),PrivacySecret=Str(values,"privacy_secret"),Community=Str(values,"community"),
                };
                if(c.Protocol=="v2c")return c.SecurityLevel=="community"&&c.Community.Length>=8&&c.Community.Length<=255?c:null;
                if(c.Protocol!="v3"||string.IsNullOrWhiteSpace(c.Username)||!(c.AuthProtocol=="sha256"||c.AuthProtocol=="sha1")||c.AuthSecret.Length<8)return null;
                if(c.SecurityLevel=="auth_no_priv")return c.PrivacyProtocol=="none"?c:null;
                return c.SecurityLevel=="auth_priv"&&c.PrivacyProtocol=="aes128"&&c.PrivacySecret.Length>=8?c:null;
            }
            public void Clear(){AuthSecret="";PrivacySecret="";Community="";Username="";}
        }

        private sealed class Assignment
        {
            public int ProfileId,RunId,Generation,MaxHosts,MaxConcurrency,TimeoutMs,Retries,DeadlineSec,MaxReportDevices;
            public string LeaseToken="";public List<string>Cidrs=new List<string>();
            public static Assignment Parse(Dictionary<string, object> lease)
            {
                if(lease==null)return null;var limits=Dict(lease,"limits");var a=new Assignment
                {
                    ProfileId=(int)Num(lease,"profile_id",0),RunId=(int)Num(lease,"run_id",0),Generation=(int)Num(lease,"generation",0),
                    LeaseToken=Str(lease,"lease_token"),Cidrs=Strings(lease.ContainsKey("cidrs")?lease["cidrs"]:null),
                    MaxHosts=Math.Min(HardMaxHosts,Math.Max(1,(int)Num(limits,"max_hosts",HardMaxHosts))),
                    MaxConcurrency=Math.Min(HardMaxConcurrency,Math.Max(1,(int)Num(limits,"max_concurrency",16))),
                    TimeoutMs=Math.Min(HardMaxTimeoutMs,Math.Max(250,(int)Num(limits,"timeout_ms",1000))),
                    Retries=Math.Min(HardMaxRetries,Math.Max(0,(int)Num(limits,"retries",0))),
                    DeadlineSec=Math.Min(HardMaxDeadlineSec,Math.Max(30,(int)Num(limits,"deadline_sec",120))),
                    MaxReportDevices=Math.Min(HardMaxReportDevices,Math.Max(1,(int)Num(limits,"max_report_devices",HardMaxReportDevices))),
                };
                return a.ProfileId>0&&a.RunId>0&&a.Generation>0&&a.LeaseToken.Length==43&&ExpandCidrs(a.Cidrs,a.MaxHosts).Count>0?a:null;
            }
        }

        private sealed class ScanResult
        {
            public string Status="failed",FailureCode="collector_error";public int HostsAttempted,HostsReachable,DevicesIdentified;public bool Truncated;
            public List<Dictionary<string,object>>Devices=new List<Dictionary<string,object>>();
            public static ScanResult Failed(string code)=>new ScanResult{Status="failed",FailureCode=code};
            public Dictionary<string,object>ToReport(Assignment a)=>new Dictionary<string,object>
            {
                ["run_id"]=a.RunId,["profile_id"]=a.ProfileId,["generation"]=a.Generation,["lease_token"]=a.LeaseToken,
                ["status"]=Status,["failure_code"]=FailureCode,["hosts_attempted"]=HostsAttempted,["hosts_reachable"]=HostsReachable,
                ["devices_identified"]=DevicesIdentified,["is_truncated"]=Truncated,["devices"]=Devices,
            };
        }
    }
}

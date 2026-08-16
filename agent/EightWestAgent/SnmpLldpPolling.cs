using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.Linq;
using System.Net;
using Lextm.SharpSnmpLib;
using Lextm.SharpSnmpLib.Messaging;
using Lextm.SharpSnmpLib.Security;

namespace EightWest.Agent
{
    /// <summary>
    /// Exact-device, full-snapshot IEEE LLDP-MIB polling. The request surface is compile-time
    /// fixed, SNMPv3 only, and bounded per request/page/row/cycle. Remote table numbers are used
    /// only to align one snapshot; lldpRemLocalPortNum is never treated as IF-MIB ifIndex.
    /// </summary>
    public static partial class SnmpCollector
    {
        public const string OperationLldpPoll = "lldp_poll";
        public const string LldpReportKind = "milepost-snmp-lldp-report-v1";
        public const int LldpMaxNeighbors = 256;
        public const int LldpMaxLocalPorts = 1024;
        public const int LldpBulkMaxRepetitions = 16;
        public const int LldpPageCeiling = 64;
        public const string FailureUnsupported = "unsupported";
        public const string FailureNeighborLimit = "neighbor_limit";

        public const string LldpLastChangeOid = "1.0.8802.1.1.2.1.2.1.0";
        public const string LldpLocalChassisSubtypeOid = "1.0.8802.1.1.2.1.3.1.0";
        public const string LldpLocalChassisIdOid = "1.0.8802.1.1.2.1.3.2.0";
        public const string LldpLocalPortSubtypeOid = "1.0.8802.1.1.2.1.3.7.1.2";
        public const string LldpLocalPortIdOid = "1.0.8802.1.1.2.1.3.7.1.3";
        public const string LldpLocalPortDescOid = "1.0.8802.1.1.2.1.3.7.1.4";
        public const string LldpRemoteChassisSubtypeOid = "1.0.8802.1.1.2.1.4.1.1.4";
        public const string LldpRemoteChassisIdOid = "1.0.8802.1.1.2.1.4.1.1.5";
        public const string LldpRemotePortSubtypeOid = "1.0.8802.1.1.2.1.4.1.1.6";
        public const string LldpRemotePortIdOid = "1.0.8802.1.1.2.1.4.1.1.7";
        public const string LldpRemotePortDescOid = "1.0.8802.1.1.2.1.4.1.1.8";
        public const string LldpRemoteSystemNameOid = "1.0.8802.1.1.2.1.4.1.1.9";
        public const string LldpRemoteSystemDescOid = "1.0.8802.1.1.2.1.4.1.1.10";
        public const string LldpRemoteCapabilitiesSupportedOid = "1.0.8802.1.1.2.1.4.1.1.11";
        public const string LldpRemoteCapabilitiesEnabledOid = "1.0.8802.1.1.2.1.4.1.1.12";

        public static readonly string[] LldpLocalColumnOids =
        {
            LldpLocalPortSubtypeOid,
            LldpLocalPortIdOid,
            LldpLocalPortDescOid,
        };

        public static readonly string[] LldpRemoteColumnOids =
        {
            LldpRemoteChassisSubtypeOid,
            LldpRemoteChassisIdOid,
            LldpRemotePortSubtypeOid,
            LldpRemotePortIdOid,
            LldpRemotePortDescOid,
            LldpRemoteSystemNameOid,
            LldpRemoteSystemDescOid,
            LldpRemoteCapabilitiesSupportedOid,
            LldpRemoteCapabilitiesEnabledOid,
        };

        public static readonly string[] LldpColumnOids =
            LldpLocalColumnOids.Concat(LldpRemoteColumnOids).ToArray();

        private static LldpPollResult LldpPoll(Assignment assignment, Credential credential)
        {
            if (assignment?.LldpTarget == null || credential == null || credential.Protocol != "v3")
                return null;
            var cycle = Stopwatch.StartNew();
            Func<bool> cancelled = () => _cancel;
            Func<int> remaining = () => InterfaceRemainingMilliseconds(cycle);
            var lastFailure = FailureProtocolError;
            for (var attempt = 0; attempt <= InterfaceRetries && !_cancel; attempt++)
            {
                try
                {
                    if (!InterfaceBudgetAvailable(cancelled, remaining, out var budgetFailure))
                        return budgetFailure == FailureCancelled ? null
                            : LldpPollResult.Failed(budgetFailure, cancelled, remaining);
                    var endpoint = new IPEndPoint(IPAddress.Parse(assignment.LldpTarget.Ip), 161);
                    var session = new LldpBulkNetworkSession(endpoint, credential, cycle);
                    if (!session.TryReadInitialFence(out var uptimeBefore, out var changeBefore,
                            out var chassisSubtype, out var chassisIdHex, out var initialFailure))
                        return initialFailure == FailureCancelled ? null
                            : LldpPollResult.Failed(initialFailure, cancelled, remaining);

                    var columns = new Dictionary<string, IList<Variable>>(StringComparer.Ordinal);
                    foreach (var oid in LldpColumnOids)
                    {
                        if (!TryPageLldpColumn(oid, session.FetchPage, cancelled, remaining,
                                out var values, out var pageFailure))
                            return pageFailure == FailureCancelled ? null
                                : LldpPollResult.Failed(pageFailure, cancelled, remaining);
                        columns[oid] = values;
                    }
                    if (!session.TryReadFinalFence(out var uptimeAfter, out var changeAfter,
                            out var finalFailure))
                        return finalFailure == FailureCancelled ? null
                            : LldpPollResult.Failed(finalFailure, cancelled, remaining);
                    if (!LldpFenceCoherent(uptimeBefore, uptimeAfter, changeBefore, changeAfter))
                        return LldpPollResult.Failed(FailureProtocolError, cancelled, remaining);
                    if (!TryBuildLldpNeighbors(columns, cancelled, remaining,
                            out var neighbors, out var buildFailure))
                        return buildFailure == FailureCancelled ? null
                            : LldpPollResult.Failed(buildFailure, cancelled, remaining);
                    return LldpPollResult.Completed(
                        uptimeAfter, changeAfter, chassisSubtype, chassisIdHex,
                        neighbors, cancelled, remaining);
                }
                catch (Exception ex)
                {
                    lastFailure = ReclassifyInterfaceFailureAfterException(
                        ClassifyFailure(ex), cancelled, remaining);
                    if (lastFailure == FailureCancelled) return null;
                    if (lastFailure == FailureDeadline || attempt >= InterfaceRetries)
                        return LldpPollResult.Failed(lastFailure, cancelled, remaining);
                }
            }
            return _cancel ? null : LldpPollResult.Failed(lastFailure, cancelled, remaining);
        }

        public static bool IsLldpPollOid(string oid)
            => string.Equals(oid, HealthUptimeOid, StringComparison.Ordinal)
                || string.Equals(oid, LldpLastChangeOid, StringComparison.Ordinal)
                || string.Equals(oid, LldpLocalChassisSubtypeOid, StringComparison.Ordinal)
                || string.Equals(oid, LldpLocalChassisIdOid, StringComparison.Ordinal)
                || LldpColumnOids.Contains(oid ?? "", StringComparer.Ordinal);

        public static bool LldpFenceCoherent(uint uptimeBefore, uint uptimeAfter,
            uint changeBefore, uint changeAfter)
            => uptimeAfter >= uptimeBefore && changeAfter == changeBefore;

        public static bool TryPageLldpColumn(
            string rootOid,
            InterfaceBulkPageFetcher fetchPage,
            Func<bool> cancelled,
            Func<int> remainingMilliseconds,
            out List<Variable> values,
            out string failureCode)
        {
            values = new List<Variable>();
            failureCode = FailureProtocolError;
            if (!LldpColumnOids.Contains(rootOid ?? "", StringComparer.Ordinal)
                || fetchPage == null || cancelled == null || remainingMilliseconds == null) return false;
            var maximum = LldpLocalColumnOids.Contains(rootOid, StringComparer.Ordinal)
                ? LldpMaxLocalPorts : LldpMaxNeighbors;
            var collected = new List<Variable>();
            var previous = new ObjectIdentifier(rootOid);
            var cursor = rootOid;
            for (var page = 0; page < LldpPageCeiling; page++)
            {
                if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode)) return false;
                failureCode = FailureProtocolError;
                var response = fetchPage(rootOid, cursor,
                    Math.Min(InterfaceTimeoutMs, remainingMilliseconds()));
                if (response == null || response.Variables == null)
                {
                    failureCode = NormalizeLldpFailure(response?.FailureCode);
                    return false;
                }
                if (response.Variables.Count < 1)
                {
                    values = collected;
                    failureCode = "none";
                    return true;
                }
                var ended = false;
                foreach (var variable in response.Variables)
                {
                    if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode)) return false;
                    failureCode = FailureProtocolError;
                    if (variable?.Id == null || variable.Data == null) return false;
                    if (IsInterfaceWalkTerminal(variable.Data)
                        || !IsOidWithinRoot(rootOid, variable.Id.ToString()))
                    {
                        ended = true;
                        break;
                    }
                    if (variable.Id.CompareTo(previous) <= 0) return false;
                    collected.Add(variable);
                    if (collected.Count > maximum)
                    {
                        failureCode = FailureNeighborLimit;
                        return false;
                    }
                    previous = variable.Id;
                    cursor = variable.Id.ToString();
                }
                if (ended)
                {
                    values = collected;
                    failureCode = "none";
                    return true;
                }
            }
            failureCode = FailureNeighborLimit;
            return false;
        }

        private static bool IsOidWithinRoot(string root, string candidate)
            => !string.IsNullOrEmpty(candidate)
                && candidate.StartsWith(root + ".", StringComparison.Ordinal);

        public static bool TryBuildLldpNeighbors(
            IDictionary<string, IList<Variable>> columns,
            out List<Dictionary<string, object>> neighbors,
            out string failureCode)
            => TryBuildLldpNeighbors(columns, () => false, () => int.MaxValue,
                out neighbors, out failureCode);

        public static bool TryBuildLldpNeighbors(
            IDictionary<string, IList<Variable>> columns,
            Func<bool> cancelled,
            Func<int> remainingMilliseconds,
            out List<Dictionary<string, object>> neighbors,
            out string failureCode)
        {
            neighbors = new List<Dictionary<string, object>>();
            failureCode = FailureProtocolError;
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode)) return false;
            failureCode = FailureProtocolError;
            if (columns == null || columns.Count != LldpColumnOids.Length
                || LldpColumnOids.Any(oid => !columns.ContainsKey(oid))) return false;

            if (!TryParseLldpLocalColumn(LldpLocalPortSubtypeOid, columns[LldpLocalPortSubtypeOid],
                    out var localSubtype)
                || !TryParseLldpLocalColumn(LldpLocalPortIdOid, columns[LldpLocalPortIdOid],
                    out var localId)
                || !TryParseLldpLocalColumn(LldpLocalPortDescOid, columns[LldpLocalPortDescOid],
                    out var localDesc)) return false;

            var remote = new Dictionary<string, Dictionary<LldpRemoteIndex, ISnmpData>>(StringComparer.Ordinal);
            foreach (var root in LldpRemoteColumnOids)
            {
                if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode)) return false;
                failureCode = FailureProtocolError;
                if (!TryParseLldpRemoteColumn(root, columns[root], out var parsed)) return false;
                remote[root] = parsed;
            }
            var mandatory = new[]
            {
                LldpRemoteChassisSubtypeOid, LldpRemoteChassisIdOid,
                LldpRemotePortSubtypeOid, LldpRemotePortIdOid,
            };
            var keys = remote[mandatory[0]].Keys.OrderBy(k => k).ToList();
            if (keys.Count > LldpMaxNeighbors)
            {
                failureCode = FailureNeighborLimit;
                return false;
            }
            if (mandatory.Skip(1).Any(root => !new HashSet<LldpRemoteIndex>(remote[root].Keys)
                    .SetEquals(keys))) return false;

            var built = new List<Dictionary<string, object>>();
            var stable = new HashSet<string>(StringComparer.Ordinal);
            foreach (var index in keys)
            {
                if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode)) return false;
                failureCode = FailureProtocolError;
                if (!localSubtype.TryGetValue(index.LocalPortNum, out var localSubtypeData)
                    || !localId.TryGetValue(index.LocalPortNum, out var localIdData)
                    || !(localSubtypeData is Integer32 localSubtypeValue)
                    || !LldpSubtypeValid(localSubtypeValue.ToInt32())
                    || !(localIdData is OctetString localIdValue)
                    || !TryLldpIdentifierHex(localIdValue, out var localIdHex)
                    || !(remote[LldpRemoteChassisSubtypeOid][index] is Integer32 chassisSubtypeValue)
                    || !LldpSubtypeValid(chassisSubtypeValue.ToInt32())
                    || !(remote[LldpRemoteChassisIdOid][index] is OctetString chassisValue)
                    || !TryLldpIdentifierHex(chassisValue, out var chassisHex)
                    || !(remote[LldpRemotePortSubtypeOid][index] is Integer32 portSubtypeValue)
                    || !LldpSubtypeValid(portSubtypeValue.ToInt32())
                    || !(remote[LldpRemotePortIdOid][index] is OctetString portValue)
                    || !TryLldpIdentifierHex(portValue, out var portHex)
                    || !TryLldpOptionalText(localDesc, index.LocalPortNum, out var localPortDesc)
                    || !TryLldpOptionalText(remote[LldpRemotePortDescOid], index, out var remotePortDesc)
                    || !TryLldpOptionalText(remote[LldpRemoteSystemNameOid], index, out var remoteSystemName)
                    || !TryLldpOptionalText(remote[LldpRemoteSystemDescOid], index, out var remoteSystemDesc)
                    || !TryLldpOptionalCapabilities(remote[LldpRemoteCapabilitiesSupportedOid], index,
                        out var capabilitiesSupported)
                    || !TryLldpOptionalCapabilities(remote[LldpRemoteCapabilitiesEnabledOid], index,
                        out var capabilitiesEnabled)) return false;
                var stableIdentity = index.LocalPortNum.ToString(CultureInfo.InvariantCulture) + ":"
                    + chassisSubtypeValue.ToInt32().ToString(CultureInfo.InvariantCulture) + ":" + chassisHex + ":"
                    + portSubtypeValue.ToInt32().ToString(CultureInfo.InvariantCulture) + ":" + portHex;
                if (!stable.Add(stableIdentity)) return false;
                built.Add(new Dictionary<string, object>
                {
                    ["local_port_num"] = index.LocalPortNum,
                    ["local_port_id_subtype"] = localSubtypeValue.ToInt32(),
                    ["local_port_id_hex"] = localIdHex,
                    ["local_port_desc"] = localPortDesc,
                    ["remote_chassis_id_subtype"] = chassisSubtypeValue.ToInt32(),
                    ["remote_chassis_id_hex"] = chassisHex,
                    ["remote_port_id_subtype"] = portSubtypeValue.ToInt32(),
                    ["remote_port_id_hex"] = portHex,
                    ["remote_port_desc"] = remotePortDesc,
                    ["remote_system_name"] = remoteSystemName,
                    ["remote_system_desc"] = remoteSystemDesc,
                    ["remote_capabilities_supported"] = capabilitiesSupported,
                    ["remote_capabilities_enabled"] = capabilitiesEnabled,
                });
            }
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode)) return false;
            neighbors = built;
            failureCode = "none";
            return true;
        }

        private static bool TryParseLldpLocalColumn(string root, IList<Variable> values,
            out Dictionary<int, ISnmpData> parsed)
        {
            parsed = new Dictionary<int, ISnmpData>();
            if (values == null || values.Count > LldpMaxLocalPorts) return false;
            foreach (var variable in values)
            {
                if (!TryReadSingleIndex(root, variable, 1, 4096, out var index)
                    || variable.Data == null || parsed.ContainsKey(index)) return false;
                parsed[index] = variable.Data;
            }
            return true;
        }

        private static bool TryParseLldpRemoteColumn(string root, IList<Variable> values,
            out Dictionary<LldpRemoteIndex, ISnmpData> parsed)
        {
            parsed = new Dictionary<LldpRemoteIndex, ISnmpData>();
            if (values == null || values.Count > LldpMaxNeighbors) return false;
            foreach (var variable in values)
            {
                if (!TryReadRemoteIndex(root, variable, out var index)
                    || variable.Data == null || parsed.ContainsKey(index)) return false;
                parsed[index] = variable.Data;
            }
            return true;
        }

        private static bool TryReadSingleIndex(string root, Variable variable, int minimum, int maximum,
            out int value)
        {
            value = 0;
            if (variable?.Id == null) return false;
            var prefix = root + ".";
            var oid = variable.Id.ToString();
            if (!oid.StartsWith(prefix, StringComparison.Ordinal)) return false;
            var suffix = oid.Substring(prefix.Length);
            return suffix.Length > 0 && suffix.All(char.IsDigit)
                && int.TryParse(suffix, NumberStyles.None, CultureInfo.InvariantCulture, out value)
                && value >= minimum && value <= maximum
                && string.Equals(suffix, value.ToString(CultureInfo.InvariantCulture), StringComparison.Ordinal);
        }

        private static bool TryReadRemoteIndex(string root, Variable variable, out LldpRemoteIndex index)
        {
            index = default(LldpRemoteIndex);
            if (variable?.Id == null) return false;
            var prefix = root + ".";
            var oid = variable.Id.ToString();
            if (!oid.StartsWith(prefix, StringComparison.Ordinal)) return false;
            var parts = oid.Substring(prefix.Length).Split('.');
            if (parts.Length != 3
                || !uint.TryParse(parts[0], NumberStyles.None, CultureInfo.InvariantCulture, out var timeMark)
                || !int.TryParse(parts[1], NumberStyles.None, CultureInfo.InvariantCulture, out var localPort)
                || !int.TryParse(parts[2], NumberStyles.None, CultureInfo.InvariantCulture, out var remoteIndex)
                || localPort < 1 || localPort > 4096 || remoteIndex < 1
                || !string.Equals(parts[0], timeMark.ToString(CultureInfo.InvariantCulture), StringComparison.Ordinal)
                || !string.Equals(parts[1], localPort.ToString(CultureInfo.InvariantCulture), StringComparison.Ordinal)
                || !string.Equals(parts[2], remoteIndex.ToString(CultureInfo.InvariantCulture), StringComparison.Ordinal))
                return false;
            index = new LldpRemoteIndex(timeMark, localPort, remoteIndex);
            return true;
        }

        private static bool TryLldpIdentifierHex(OctetString value, out string result)
        {
            result = value?.ToHexString()?.ToLowerInvariant() ?? "";
            return result.Length >= 2 && result.Length <= 510 && result.Length % 2 == 0
                && result.All(c => (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f'));
        }

        private static bool LldpSubtypeValid(int value) => value >= 1 && value <= 7;

        private static bool TryLldpOptionalText<TKey>(IDictionary<TKey, ISnmpData> values, TKey key,
            out string result)
        {
            result = "";
            if (!values.TryGetValue(key, out var value)) return true;
            if (!(value is OctetString octets)) return false;
            result = SafeText(octets.ToString(), 255);
            return true;
        }

        private static bool TryLldpOptionalCapabilities<TKey>(IDictionary<TKey, ISnmpData> values, TKey key,
            out string result)
        {
            result = "";
            if (!values.TryGetValue(key, out var value)) return true;
            if (!(value is OctetString octets)) return false;
            var hex = octets.ToHexString().ToLowerInvariant();
            if (hex.Length != 2) return false;
            result = hex;
            return true;
        }

        private static string NormalizeLldpFailure(string failureCode)
        {
            switch (failureCode)
            {
                case FailureUnsupported:
                case FailureTimeout:
                case FailureAuthReportRejected:
                case FailureTransportError:
                case FailureProtocolError:
                case FailureDeadline:
                case FailureNeighborLimit:
                case FailureCollectorError:
                case FailureCancelled:
                    return failureCode;
                default:
                    return FailureProtocolError;
            }
        }

        public static bool TryBuildLldpReport(
            long runId, long profileId, long deviceId, long generation, string leaseToken,
            string status, string lldpFailureCode, uint? uptime, uint? changeTime,
            int? chassisSubtype, string chassisIdHex, IList<Dictionary<string, object>> neighbors,
            Func<bool> cancelled, Func<int> remainingMilliseconds,
            out Dictionary<string, object> report, out string failureCode)
        {
            report = null;
            failureCode = FailureProtocolError;
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode)) return false;
            var completed = string.Equals(status, "completed", StringComparison.Ordinal)
                && uptime.HasValue && changeTime.HasValue && chassisSubtype.HasValue
                && LldpSubtypeValid(chassisSubtype.Value) && !string.IsNullOrEmpty(chassisIdHex)
                && neighbors != null && neighbors.Count <= LldpMaxNeighbors;
            var safeNeighbors = completed
                ? new List<Dictionary<string, object>>(neighbors)
                : new List<Dictionary<string, object>>();
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode)) return false;
            report = new Dictionary<string, object>
            {
                ["kind"] = LldpReportKind,
                ["run_id"] = runId,
                ["profile_id"] = profileId,
                ["device_id"] = deviceId,
                ["generation"] = generation,
                ["lease_token"] = leaseToken ?? "",
                ["status"] = completed ? "completed" : "failed",
                ["failure_code"] = completed ? "none" : NormalizeLldpFailure(lldpFailureCode),
                ["sys_uptime_ticks"] = completed ? (object)uptime.Value : null,
                ["remote_table_change_ticks"] = completed ? (object)changeTime.Value : null,
                ["local_chassis_id_subtype"] = completed ? (object)chassisSubtype.Value : null,
                ["local_chassis_id_hex"] = completed ? chassisIdHex : "",
                ["is_truncated"] = false,
                ["neighbors"] = safeNeighbors,
            };
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
            {
                report = null;
                return false;
            }
            failureCode = "none";
            return true;
        }

        private sealed class LldpBulkNetworkSession
        {
            private readonly IPEndPoint _endpoint;
            private readonly Credential _credential;
            private readonly Stopwatch _cycle;
            private readonly IPrivacyProvider _privacy;
            private ISnmpMessage _report;

            public LldpBulkNetworkSession(IPEndPoint endpoint, Credential credential, Stopwatch cycle)
            {
                _endpoint = endpoint;
                _credential = credential;
                _cycle = cycle;
                _privacy = InterfacePrivacy(credential);
            }

            public int RemainingMilliseconds() => InterfaceRemainingMilliseconds(_cycle);

            public bool TryReadInitialFence(out uint uptime, out uint changeTime,
                out int chassisSubtype, out string chassisIdHex, out string failureCode)
            {
                uptime = 0; changeTime = 0; chassisSubtype = 0; chassisIdHex = "";
                if (!TryGet(new[] { HealthUptimeOid, LldpLastChangeOid,
                        LldpLocalChassisSubtypeOid, LldpLocalChassisIdOid },
                        out var variables, out failureCode)) return false;
                if (variables.Count != 4 || !(variables[0].Data is TimeTicks uptimeTicks)
                    || !(variables[1].Data is TimeTicks changeTicks)
                    || !(variables[2].Data is Integer32 subtype)
                    || !(variables[3].Data is OctetString chassisId)
                    || !LldpSubtypeValid(subtype.ToInt32())
                    || !TryLldpIdentifierHex(chassisId, out chassisIdHex))
                {
                    failureCode = FailureUnsupported;
                    return false;
                }
                uptime = uptimeTicks.ToUInt32();
                changeTime = changeTicks.ToUInt32();
                chassisSubtype = subtype.ToInt32();
                failureCode = "none";
                return true;
            }

            public bool TryReadFinalFence(out uint uptime, out uint changeTime, out string failureCode)
            {
                uptime = 0; changeTime = 0;
                if (!TryGet(new[] { HealthUptimeOid, LldpLastChangeOid },
                        out var variables, out failureCode)) return false;
                if (variables.Count != 2 || !(variables[0].Data is TimeTicks uptimeTicks)
                    || !(variables[1].Data is TimeTicks changeTicks))
                {
                    failureCode = FailureUnsupported;
                    return false;
                }
                uptime = uptimeTicks.ToUInt32();
                changeTime = changeTicks.ToUInt32();
                failureCode = "none";
                return true;
            }

            public InterfaceBulkPage FetchPage(string rootOid, string cursorOid, int timeoutMs)
            {
                if (!LldpColumnOids.Contains(rootOid ?? "", StringComparer.Ordinal)
                    || string.IsNullOrEmpty(cursorOid)) return InterfaceBulkPage.Failed(FailureProtocolError);
                if (!EnsureDiscovery(out var failureCode)) return InterfaceBulkPage.Failed(failureCode);
                if (!TryRequestTimeout(out var budgetTimeout, out failureCode))
                    return InterfaceBulkPage.Failed(failureCode);
                var request = new GetBulkRequestMessage(
                    VersionCode.V3, Messenger.NextMessageId, Messenger.NextRequestId,
                    new OctetString(_credential.Username), new OctetString(""), 0,
                    LldpBulkMaxRepetitions,
                    new List<Variable> { new Variable(new ObjectIdentifier(cursorOid)) },
                    _privacy, Messenger.MaxMessageSize, _report);
                var reply = request.GetResponse(Math.Min(timeoutMs, budgetTimeout), _endpoint);
                if (!TryAcceptReply(reply, out failureCode)) return InterfaceBulkPage.Failed(failureCode);
                return InterfaceBulkPage.Success(reply.Pdu().Variables);
            }

            private bool TryGet(IEnumerable<string> oids, out IList<Variable> variables,
                out string failureCode)
            {
                variables = null;
                var requested = oids?.ToList() ?? new List<string>();
                if (requested.Count < 1 || requested.Any(oid => !IsLldpPollOid(oid)))
                {
                    failureCode = FailureProtocolError;
                    return false;
                }
                if (!EnsureDiscovery(out failureCode)
                    || !TryRequestTimeout(out var timeout, out failureCode)) return false;
                var request = new GetRequestMessage(
                    VersionCode.V3, Messenger.NextMessageId, Messenger.NextRequestId,
                    new OctetString(_credential.Username), new OctetString(""),
                    requested.Select(oid => new Variable(new ObjectIdentifier(oid))).ToList(),
                    _privacy, Messenger.MaxMessageSize, _report);
                var reply = request.GetResponse(timeout, _endpoint);
                if (!TryAcceptReply(reply, out failureCode)) return false;
                variables = reply.Pdu().Variables;
                if (variables.Count != requested.Count
                    || variables.Any(v => v?.Data is EndOfMibView
                        || v?.Data is NoSuchObject || v?.Data is NoSuchInstance))
                {
                    failureCode = FailureUnsupported;
                    return false;
                }
                failureCode = "none";
                return true;
            }

            private bool EnsureDiscovery(out string failureCode)
            {
                if (_report != null) { failureCode = "none"; return true; }
                if (!TryRequestTimeout(out var timeout, out failureCode)) return false;
                var discovery = Messenger.GetNextDiscovery(SnmpType.GetRequestPdu);
                var reply = discovery.GetResponse(timeout, _endpoint);
                if (_cancel) { failureCode = FailureCancelled; return false; }
                if (RemainingMilliseconds() <= 0) { failureCode = FailureDeadline; return false; }
                if (!(reply is ReportMessage) || reply.Pdu().Variables == null
                    || reply.Pdu().Variables.Count < 1
                    || !reply.Pdu().Variables.Any(variable => variable.Id == Messenger.UnknownEngineId))
                {
                    failureCode = reply is ReportMessage ? FailureAuthReportRejected : FailureProtocolError;
                    return false;
                }
                _report = reply;
                failureCode = "none";
                return true;
            }

            private bool TryRequestTimeout(out int timeout, out string failureCode)
            {
                timeout = 0;
                if (_cancel) { failureCode = FailureCancelled; return false; }
                var remaining = RemainingMilliseconds();
                if (remaining <= 0) { failureCode = FailureDeadline; return false; }
                timeout = Math.Min(InterfaceTimeoutMs, remaining);
                failureCode = "none";
                return true;
            }

            private bool TryAcceptReply(ISnmpMessage reply, out string failureCode)
            {
                if (reply is ReportMessage) { failureCode = FailureAuthReportRejected; return false; }
                if (reply?.Pdu() == null || reply.Pdu().ErrorStatus.ToInt32() != 0
                    || reply.Pdu().Variables == null)
                {
                    failureCode = FailureProtocolError;
                    return false;
                }
                _report = reply;
                if (_cancel) { failureCode = FailureCancelled; return false; }
                if (RemainingMilliseconds() <= 0) { failureCode = FailureDeadline; return false; }
                failureCode = "none";
                return true;
            }
        }

        private struct LldpRemoteIndex : IComparable<LldpRemoteIndex>, IEquatable<LldpRemoteIndex>
        {
            public readonly uint TimeMark;
            public readonly int LocalPortNum;
            public readonly int RemoteIndex;

            public LldpRemoteIndex(uint timeMark, int localPortNum, int remoteIndex)
            {
                TimeMark = timeMark;
                LocalPortNum = localPortNum;
                RemoteIndex = remoteIndex;
            }

            public int CompareTo(LldpRemoteIndex other)
            {
                var time = TimeMark.CompareTo(other.TimeMark);
                if (time != 0) return time;
                var port = LocalPortNum.CompareTo(other.LocalPortNum);
                return port != 0 ? port : RemoteIndex.CompareTo(other.RemoteIndex);
            }

            public bool Equals(LldpRemoteIndex other)
                => TimeMark == other.TimeMark && LocalPortNum == other.LocalPortNum
                    && RemoteIndex == other.RemoteIndex;

            public override bool Equals(object value)
                => value is LldpRemoteIndex other && Equals(other);

            public override int GetHashCode()
            {
                unchecked
                {
                    var hash = (int)TimeMark;
                    hash = hash * 397 ^ LocalPortNum;
                    return hash * 397 ^ RemoteIndex;
                }
            }
        }

        private sealed class LldpPollResult
        {
            private string Status = "failed";
            private string FailureCode = FailureProtocolError;
            private uint? Uptime;
            private uint? ChangeTime;
            private int? ChassisSubtype;
            private string ChassisIdHex = "";
            private List<Dictionary<string, object>> Neighbors = new List<Dictionary<string, object>>();
            private Func<bool> Cancelled = () => false;
            private Func<int> RemainingMilliseconds = () => int.MaxValue;

            public static LldpPollResult Completed(uint uptime, uint changeTime, int chassisSubtype,
                string chassisIdHex, List<Dictionary<string, object>> neighbors,
                Func<bool> cancelled, Func<int> remaining)
                => new LldpPollResult
                {
                    Status = "completed", FailureCode = "none", Uptime = uptime,
                    ChangeTime = changeTime, ChassisSubtype = chassisSubtype,
                    ChassisIdHex = chassisIdHex, Neighbors = neighbors,
                    Cancelled = cancelled, RemainingMilliseconds = remaining,
                };

            public static LldpPollResult Failed(string failureCode,
                Func<bool> cancelled = null, Func<int> remaining = null)
                => new LldpPollResult
                {
                    FailureCode = NormalizeLldpFailure(failureCode),
                    Cancelled = cancelled ?? (() => false),
                    RemainingMilliseconds = remaining ?? (() => int.MaxValue),
                };

            public bool CanReport() => InterfaceBudgetAvailable(Cancelled, RemainingMilliseconds, out _);
            public bool IsCancelled() { try { return Cancelled(); } catch { return true; } }
            public int ReportRemainingMilliseconds() { try { return RemainingMilliseconds(); } catch { return 0; } }

            public bool TryToReport(Assignment assignment, out Dictionary<string, object> report)
                => TryBuildLldpReport(
                    assignment.RunId, assignment.ProfileId, assignment.LldpTarget.DeviceId,
                    assignment.Generation, assignment.LeaseToken, Status, FailureCode,
                    Uptime, ChangeTime, ChassisSubtype, ChassisIdHex, Neighbors,
                    Cancelled, RemainingMilliseconds, out report, out _);
        }
    }
}

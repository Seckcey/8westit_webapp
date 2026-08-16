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
    /// Exact-device, full-snapshot interface polling for the lease-fenced SNMP collector.
    /// The request surface is compile-time fixed to sysUpTime plus selected IF-MIB/IF-X-MIB
    /// columns. It never requests 32-bit traffic counters and never emits a partial snapshot.
    /// </summary>
    public static partial class SnmpCollector
    {
        public const int InterfaceMaxInterfaces = 256;
        public const int InterfaceTimeoutMs = 1500;
        public const int InterfaceRetries = 1;
        public const int InterfaceDeadlineSec = 60;
        public const int InterfaceBulkMaxRepetitions = 16;
        public const int InterfacePageCeiling = 64;
        public const string InterfaceReportKind = "milepost-snmp-interface-report-v2";
        public const string FailureDeadline = "deadline";
        public const string FailureInterfaceLimit = "interface_limit";
        public const string FailureCollectorError = "collector_error";
        public const string FailureCancelled = "cancelled";

        public const string IfIndexOid = "1.3.6.1.2.1.2.2.1.1";
        public const string IfDescrOid = "1.3.6.1.2.1.2.2.1.2";
        public const string IfTypeOid = "1.3.6.1.2.1.2.2.1.3";
        public const string IfPhysAddressOid = "1.3.6.1.2.1.2.2.1.6";
        public const string IfAdminStatusOid = "1.3.6.1.2.1.2.2.1.7";
        public const string IfOperStatusOid = "1.3.6.1.2.1.2.2.1.8";
        public const string IfInDiscardsOid = "1.3.6.1.2.1.2.2.1.13";
        public const string IfInErrorsOid = "1.3.6.1.2.1.2.2.1.14";
        public const string IfOutDiscardsOid = "1.3.6.1.2.1.2.2.1.19";
        public const string IfOutErrorsOid = "1.3.6.1.2.1.2.2.1.20";
        public const string IfNameOid = "1.3.6.1.2.1.31.1.1.1.1";
        public const string IfHcInOctetsOid = "1.3.6.1.2.1.31.1.1.1.6";
        public const string IfHcOutOctetsOid = "1.3.6.1.2.1.31.1.1.1.10";
        public const string IfHighSpeedOid = "1.3.6.1.2.1.31.1.1.1.15";
        public const string IfAliasOid = "1.3.6.1.2.1.31.1.1.1.18";
        public const string IfCounterDiscontinuityTimeOid = "1.3.6.1.2.1.31.1.1.1.19";

        // Each entry is a column root walked WithinSubtree. Keeping this as a fixed array avoids
        // accidentally widening the collector to the full ifTable/ifXTable or caller-supplied OIDs.
        public static readonly string[] InterfaceColumnOids =
        {
            IfIndexOid,
            IfDescrOid,
            IfTypeOid,
            IfPhysAddressOid,
            IfAdminStatusOid,
            IfOperStatusOid,
            IfInDiscardsOid,
            IfInErrorsOid,
            IfOutDiscardsOid,
            IfOutErrorsOid,
            IfNameOid,
            IfHcInOctetsOid,
            IfHcOutOctetsOid,
            IfHighSpeedOid,
            IfAliasOid,
            IfCounterDiscontinuityTimeOid,
        };

        private static InterfacePollResult InterfacePoll(Assignment assignment, Credential credential)
        {
            if (assignment?.InterfaceTarget == null || credential == null
                || credential.Protocol != "v3") return null;

            var cycle = Stopwatch.StartNew();
            Func<bool> cancelled = () => _cancel;
            Func<int> remainingMilliseconds = () => InterfaceRemainingMilliseconds(cycle);
            var lastFailure = FailureProtocolError;
            for (var attempt = 0; attempt <= InterfaceRetries && !_cancel; attempt++)
            {
                try
                {
                    if (InterfaceRemainingMilliseconds(cycle) <= 0)
                        return InterfacePollResult.Failed(FailureDeadline, cancelled, remainingMilliseconds);

                    var endpoint = new IPEndPoint(IPAddress.Parse(assignment.InterfaceTarget.Ip), 161);
                    var session = new InterfaceBulkNetworkSession(endpoint, credential, cycle);
                    if (!session.TryReadUptime(out var uptimeBefore, out var uptimeFailure))
                        return uptimeFailure == FailureCancelled
                            ? null
                            : InterfacePollResult.Failed(uptimeFailure, cancelled, remainingMilliseconds);

                    var columns = new Dictionary<string, IList<Variable>>(StringComparer.Ordinal);
                    foreach (var oid in InterfaceColumnOids)
                    {
                        if (!TryPageInterfaceColumn(
                                oid,
                                session.FetchPage,
                                () => _cancel,
                                session.RemainingMilliseconds,
                                out var values,
                                out var pageFailure))
                            return pageFailure == FailureCancelled
                                ? null
                                : InterfacePollResult.Failed(pageFailure, cancelled, remainingMilliseconds);
                        columns[oid] = values;
                    }

                    if (_cancel) return null;
                    if (InterfaceRemainingMilliseconds(cycle) <= 0)
                        return InterfacePollResult.Failed(FailureDeadline, cancelled, remainingMilliseconds);
                    if (!session.TryReadUptime(out var uptimeAfter, out uptimeFailure))
                        return uptimeFailure == FailureCancelled
                            ? null
                            : InterfacePollResult.Failed(uptimeFailure, cancelled, remainingMilliseconds);
                    if (!IsInterfaceUptimeCoherent(uptimeBefore, uptimeAfter))
                        return InterfacePollResult.Failed(FailureProtocolError, cancelled, remainingMilliseconds);
                    if (InterfaceRemainingMilliseconds(cycle) <= 0)
                        return InterfacePollResult.Failed(FailureDeadline, cancelled, remainingMilliseconds);
                    if (!TryBuildInterfaceRows(columns, cancelled, remainingMilliseconds,
                            out var interfaces, out var failureCode))
                        return failureCode == FailureCancelled
                            ? null
                            : InterfacePollResult.Failed(failureCode, cancelled, remainingMilliseconds);
                    return InterfacePollResult.Completed(uptimeAfter, interfaces,
                        cancelled, remainingMilliseconds);
                }
                catch (Exception ex)
                {
                    lastFailure = ReclassifyInterfaceFailureAfterException(
                        ClassifyFailure(ex), cancelled, remainingMilliseconds);
                    if (lastFailure == FailureCancelled) return null;
                    if (lastFailure == FailureDeadline)
                        return InterfacePollResult.Failed(
                            FailureDeadline, cancelled, remainingMilliseconds);
                    if (attempt >= InterfaceRetries)
                        return InterfacePollResult.Failed(lastFailure, cancelled, remainingMilliseconds);
                }
            }
            return _cancel
                ? null
                : InterfacePollResult.Failed(lastFailure, cancelled, remainingMilliseconds);
        }

        private static IPrivacyProvider InterfacePrivacy(Credential credential)
        {
            IAuthenticationProvider authentication = credential.AuthProtocol == "sha256"
                ? (IAuthenticationProvider)new SHA256AuthenticationProvider(
                    new OctetString(credential.AuthSecret))
                : new SHA1AuthenticationProvider(new OctetString(credential.AuthSecret));
            return credential.SecurityLevel == "auth_priv"
                ? (IPrivacyProvider)new AESPrivacyProvider(
                    new OctetString(credential.PrivacySecret), authentication)
                : new DefaultPrivacyProvider(authentication);
        }

        private static int InterfaceRemainingMilliseconds(Stopwatch cycle)
        {
            if (cycle == null) return 0;
            var remaining = InterfaceDeadlineSec * 1000L - cycle.ElapsedMilliseconds;
            return remaining <= 0 ? 0 : (int)Math.Min(int.MaxValue, remaining);
        }

        /// <summary>
        /// Shared fail-closed budget seam for interface walk processing, snapshot assembly, and
        /// report delivery. Cancellation wins over deadline when both become observable together.
        /// </summary>
        public static bool InterfaceBudgetAvailable(
            Func<bool> cancelled,
            Func<int> remainingMilliseconds,
            out string failureCode)
        {
            failureCode = FailureProtocolError;
            if (cancelled == null || remainingMilliseconds == null) return false;
            try
            {
                if (cancelled())
                {
                    failureCode = FailureCancelled;
                    return false;
                }
                if (remainingMilliseconds() <= 0)
                {
                    failureCode = FailureDeadline;
                    return false;
                }
            }
            catch
            {
                return false;
            }
            failureCode = "none";
            return true;
        }

        /// <summary>
        /// Rechecks the hard cycle boundary after a request exception. A timeout raised by a
        /// request that consumed the last remaining milliseconds is a deadline, not a retryable
        /// transport outcome.
        /// </summary>
        public static string ReclassifyInterfaceFailureAfterException(
            string classifiedFailure,
            Func<bool> cancelled,
            Func<int> remainingMilliseconds)
        {
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out var budgetFailure))
                return budgetFailure;
            return NormalizePagerFailure(classifiedFailure);
        }

        public delegate InterfaceBulkPage InterfaceBulkPageFetcher(
            string rootOid,
            string cursorOid,
            int timeoutMs);

        public sealed class InterfaceBulkPage
        {
            public IList<Variable> Variables { get; }
            public string FailureCode { get; }

            private InterfaceBulkPage(IList<Variable> variables, string failureCode)
            {
                Variables = variables;
                FailureCode = failureCode ?? "";
            }

            public static InterfaceBulkPage Success(IList<Variable> variables)
                => new InterfaceBulkPage(variables, "");

            public static InterfaceBulkPage Failed(string failureCode)
                => new InterfaceBulkPage(null, failureCode);
        }

        /// <summary>
        /// Pure, injected GET BULK pager. It never exposes its working list on failure, validates
        /// progress and subtree membership for every varbind, and asks the caller for cancellation
        /// and remaining-cycle budget before every request and every returned item.
        /// </summary>
        public static bool TryPageInterfaceColumn(
            string rootOid,
            InterfaceBulkPageFetcher fetchPage,
            Func<bool> cancelled,
            Func<int> remainingMilliseconds,
            out List<Variable> values,
            out string failureCode)
        {
            values = new List<Variable>();
            failureCode = FailureProtocolError;
            if (!InterfaceColumnOids.Contains(rootOid ?? "", StringComparer.Ordinal)
                || fetchPage == null || cancelled == null || remainingMilliseconds == null) return false;

            var collected = new List<Variable>();
            var previous = new ObjectIdentifier(rootOid);
            var cursor = rootOid;
            for (var pageNumber = 0; pageNumber < InterfacePageCeiling; pageNumber++)
            {
                if (cancelled())
                {
                    failureCode = FailureCancelled;
                    return false;
                }
                var remaining = remainingMilliseconds();
                if (remaining <= 0)
                {
                    failureCode = FailureDeadline;
                    return false;
                }

                var page = fetchPage(rootOid, cursor, Math.Min(InterfaceTimeoutMs, remaining));
                if (page == null)
                {
                    failureCode = FailureProtocolError;
                    return false;
                }
                if (!string.IsNullOrEmpty(page.FailureCode))
                {
                    failureCode = NormalizePagerFailure(page.FailureCode);
                    return false;
                }
                if (page.Variables == null || page.Variables.Count == 0)
                {
                    failureCode = FailureProtocolError;
                    return false;
                }

                var ended = false;
                foreach (var variable in page.Variables)
                {
                    if (cancelled())
                    {
                        failureCode = FailureCancelled;
                        return false;
                    }
                    if (remainingMilliseconds() <= 0)
                    {
                        failureCode = FailureDeadline;
                        return false;
                    }
                    if (variable?.Id == null || variable.Data == null)
                    {
                        failureCode = FailureProtocolError;
                        return false;
                    }
                    if (IsInterfaceWalkTerminal(variable.Data))
                    {
                        ended = true;
                        break;
                    }
                    if (variable.Id.CompareTo(previous) <= 0)
                    {
                        failureCode = FailureProtocolError;
                        return false;
                    }
                    if (!TryReadColumnIndex(rootOid, variable, out _))
                    {
                        if (variable.Id.ToString().StartsWith(rootOid + ".", StringComparison.Ordinal))
                        {
                            failureCode = FailureProtocolError;
                            return false;
                        }
                        // A strictly advancing OID outside the fixed column is the normal
                        // end-of-subtree marker. It is never copied into the snapshot.
                        ended = true;
                        break;
                    }
                    if (collected.Count >= InterfaceMaxInterfaces)
                    {
                        failureCode = FailureInterfaceLimit;
                        return false;
                    }
                    collected.Add(variable);
                    previous = variable.Id;
                    cursor = previous.ToString();
                }

                if (ended)
                {
                    values = collected;
                    failureCode = "none";
                    return true;
                }
            }

            failureCode = FailureProtocolError;
            return false;
        }

        private static bool IsInterfaceWalkTerminal(ISnmpData data)
            => data is EndOfMibView || data is NoSuchObject || data is NoSuchInstance;

        private static string NormalizePagerFailure(string failureCode)
        {
            switch (failureCode)
            {
                case FailureTimeout:
                case FailureAuthReportRejected:
                case FailureTransportError:
                case FailureProtocolError:
                case FailureDeadline:
                case FailureInterfaceLimit:
                case FailureCancelled:
                    return failureCode;
                default:
                    return FailureProtocolError;
            }
        }

        private sealed class InterfaceBulkNetworkSession
        {
            private readonly IPEndPoint _endpoint;
            private readonly Credential _credential;
            private readonly Stopwatch _cycle;
            private readonly IPrivacyProvider _privacy;
            private ISnmpMessage _report;

            public InterfaceBulkNetworkSession(
                IPEndPoint endpoint,
                Credential credential,
                Stopwatch cycle)
            {
                _endpoint = endpoint;
                _credential = credential;
                _cycle = cycle;
                _privacy = InterfacePrivacy(credential);
            }

            public int RemainingMilliseconds() => InterfaceRemainingMilliseconds(_cycle);

            public bool TryReadUptime(out uint uptime, out string failureCode)
            {
                uptime = 0;
                if (!EnsureDiscovery(out failureCode)) return false;
                if (!TryRequestTimeout(out var timeout, out failureCode)) return false;

                var request = new GetRequestMessage(
                    VersionCode.V3,
                    Messenger.NextMessageId,
                    Messenger.NextRequestId,
                    new OctetString(_credential.Username),
                    new OctetString(""),
                    new List<Variable> { new Variable(new ObjectIdentifier(HealthUptimeOid)) },
                    _privacy,
                    Messenger.MaxMessageSize,
                    _report);
                var reply = request.GetResponse(timeout, _endpoint);
                if (!TryAcceptReply(reply, out failureCode)) return false;
                if (_cancel)
                {
                    failureCode = FailureCancelled;
                    return false;
                }
                if (RemainingMilliseconds() <= 0)
                {
                    failureCode = FailureDeadline;
                    return false;
                }
                if (!SnmpCollector.TryReadUptime(reply.Pdu().Variables, out uptime))
                {
                    failureCode = FailureProtocolError;
                    return false;
                }
                failureCode = "none";
                return true;
            }

            public InterfaceBulkPage FetchPage(string rootOid, string cursorOid, int timeoutMs)
            {
                if (!InterfaceColumnOids.Contains(rootOid ?? "", StringComparer.Ordinal)
                    || string.IsNullOrEmpty(cursorOid))
                    return InterfaceBulkPage.Failed(FailureProtocolError);
                if (!EnsureDiscovery(out var failureCode))
                    return InterfaceBulkPage.Failed(failureCode);
                if (!TryRequestTimeout(out var budgetTimeout, out failureCode))
                    return InterfaceBulkPage.Failed(failureCode);

                var request = new GetBulkRequestMessage(
                    VersionCode.V3,
                    Messenger.NextMessageId,
                    Messenger.NextRequestId,
                    new OctetString(_credential.Username),
                    new OctetString(""),
                    0,
                    InterfaceBulkMaxRepetitions,
                    new List<Variable> { new Variable(new ObjectIdentifier(cursorOid)) },
                    _privacy,
                    Messenger.MaxMessageSize,
                    _report);
                var reply = request.GetResponse(Math.Min(timeoutMs, budgetTimeout), _endpoint);
                if (!TryAcceptReply(reply, out failureCode))
                    return InterfaceBulkPage.Failed(failureCode);
                return InterfaceBulkPage.Success(reply.Pdu().Variables);
            }

            private bool EnsureDiscovery(out string failureCode)
            {
                if (_report != null)
                {
                    failureCode = "none";
                    return true;
                }
                if (!TryRequestTimeout(out var timeout, out failureCode)) return false;

                var discovery = Messenger.GetNextDiscovery(SnmpType.GetRequestPdu);
                var reply = discovery.GetResponse(timeout, _endpoint);
                if (_cancel)
                {
                    failureCode = FailureCancelled;
                    return false;
                }
                if (RemainingMilliseconds() <= 0)
                {
                    failureCode = FailureDeadline;
                    return false;
                }
                if (!(reply is ReportMessage) || reply.Pdu().Variables == null
                    || reply.Pdu().Variables.Count < 1
                    || !reply.Pdu().Variables.Any(variable => variable.Id == Messenger.UnknownEngineId))
                {
                    failureCode = reply is ReportMessage
                        ? FailureAuthReportRejected
                        : FailureProtocolError;
                    return false;
                }
                _report = reply;
                failureCode = "none";
                return true;
            }

            private bool TryRequestTimeout(out int timeout, out string failureCode)
            {
                timeout = 0;
                if (_cancel)
                {
                    failureCode = FailureCancelled;
                    return false;
                }
                var remaining = RemainingMilliseconds();
                if (remaining <= 0)
                {
                    failureCode = FailureDeadline;
                    return false;
                }
                timeout = Math.Min(InterfaceTimeoutMs, remaining);
                failureCode = "none";
                return true;
            }

            private bool TryAcceptReply(ISnmpMessage reply, out string failureCode)
            {
                if (reply is ReportMessage)
                {
                    failureCode = FailureAuthReportRejected;
                    return false;
                }
                if (reply?.Pdu() == null || reply.Pdu().ErrorStatus.ToInt32() != 0
                    || reply.Pdu().Variables == null)
                {
                    failureCode = FailureProtocolError;
                    return false;
                }
                _report = reply;
                failureCode = "none";
                return true;
            }
        }

        public static bool IsInterfaceUptimeCoherent(uint before, uint after) => after >= before;

        public static bool IsInterfacePollOid(string oid)
        {
            if (string.Equals(oid, HealthUptimeOid, StringComparison.Ordinal)) return true;
            return InterfaceColumnOids.Contains(oid ?? "", StringComparer.Ordinal);
        }

        public sealed class InterfaceTarget
        {
            public long DeviceId { get; }
            public string Ip { get; }

            public InterfaceTarget(long deviceId, string ip)
            {
                DeviceId = deviceId;
                Ip = ip;
            }
        }

        public static InterfaceTarget ParseInterfaceTarget(object value)
        {
            if (!(value is Dictionary<string, object> target) || target.Count != 2
                || !target.ContainsKey("device_id") || !target.ContainsKey("ip")
                || !TryPositiveLong(target["device_id"], out var deviceId)
                || !(target["ip"] is string ip) || !IsPrivateIpv4(ip)) return null;
            return new InterfaceTarget(deviceId, ip);
        }

        /// <summary>
        /// Converts fixed-column GET BULK page results to a deterministic, index-sorted full snapshot.
        /// Missing optional IF-X values stay unavailable (null counters/discontinuity evidence);
        /// Counter32 is never accepted as a substitute for Counter64. Any malformed, duplicate,
        /// foreign, or oversized walk fails.
        /// </summary>
        public static bool TryBuildInterfaceRows(
            IDictionary<string, IList<Variable>> columns,
            out List<Dictionary<string, object>> interfaces,
            out string failureCode)
            => TryBuildInterfaceRows(
                columns,
                () => false,
                () => int.MaxValue,
                out interfaces,
                out failureCode);

        /// <summary>
        /// Budget-aware snapshot assembly. Working rows remain local until every fixed column,
        /// every row, and the final completion boundary have passed cancellation/deadline checks.
        /// </summary>
        public static bool TryBuildInterfaceRows(
            IDictionary<string, IList<Variable>> columns,
            Func<bool> cancelled,
            Func<int> remainingMilliseconds,
            out List<Dictionary<string, object>> interfaces,
            out string failureCode)
        {
            interfaces = new List<Dictionary<string, object>>();
            failureCode = FailureProtocolError;
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                return false;
            if (columns == null || columns.Count != InterfaceColumnOids.Length
                || InterfaceColumnOids.Any(oid => !columns.ContainsKey(oid))) return false;

            if (!TryParseIfIndexes(columns[IfIndexOid], cancelled, remainingMilliseconds,
                    out var indexes, out failureCode)) return false;
            var allowedIndexes = new HashSet<int>(indexes);
            var parsed = new Dictionary<string, Dictionary<int, ISnmpData>>(StringComparer.Ordinal);
            foreach (var oid in InterfaceColumnOids.Skip(1))
            {
                if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode)
                    || !TryParseColumn(oid, columns[oid], allowedIndexes,
                        cancelled, remainingMilliseconds, out var values, out failureCode))
                    return false;
                parsed[oid] = values;
            }

            var built = new List<Dictionary<string, object>>();
            foreach (var index in indexes.OrderBy(value => value))
            {
                if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                    return false;
                if (!TryReadRequiredText(parsed[IfDescrOid], index, 255, out var ifDescr)
                    || !TryReadPositiveInteger(parsed[IfTypeOid], index, out var ifType)
                    || !TryReadMac(parsed[IfPhysAddressOid], index, out var macAddress)
                    || !TryReadRangedInteger(parsed[IfAdminStatusOid], index, 1, 3, out var adminStatus)
                    || !TryReadRangedInteger(parsed[IfOperStatusOid], index, 1, 7, out var operStatus)
                    || !TryReadCounter32(parsed[IfInDiscardsOid], index, out var inDiscards)
                    || !TryReadCounter32(parsed[IfInErrorsOid], index, out var inErrors)
                    || !TryReadCounter32(parsed[IfOutDiscardsOid], index, out var outDiscards)
                    || !TryReadCounter32(parsed[IfOutErrorsOid], index, out var outErrors)
                    || !TryMapAdminStatus(adminStatus, out var adminStatusWire)
                    || !TryMapOperStatus(operStatus, out var operStatusWire)
                    || !TryReadText(parsed[IfNameOid], index, 255, out var ifName)
                    || !TryReadCounter64(parsed[IfHcInOctetsOid], index, out var inOctets)
                    || !TryReadCounter64(parsed[IfHcOutOctetsOid], index, out var outOctets)
                    || !TryReadGauge32(parsed[IfHighSpeedOid], index, out var highSpeed)
                    || !TryReadText(parsed[IfAliasOid], index, 255, out var ifAlias)
                    || !TryReadTimeTicks(parsed[IfCounterDiscontinuityTimeOid], index,
                        out var counterDiscontinuityTicks))
                {
                    failureCode = FailureProtocolError;
                    return false;
                }

                built.Add(new Dictionary<string, object>
                {
                    ["if_index"] = index,
                    ["if_name"] = ifName,
                    ["if_descr"] = ifDescr,
                    ["if_alias"] = ifAlias,
                    ["if_type"] = ifType,
                    ["admin_status"] = adminStatusWire,
                    ["oper_status"] = operStatusWire,
                    ["high_speed_mbps"] = highSpeed.HasValue ? (object)highSpeed.Value : null,
                    ["mac_address"] = macAddress,
                    ["in_octets"] = inOctets,
                    ["out_octets"] = outOctets,
                    ["in_discards"] = inDiscards.HasValue ? (object)inDiscards.Value : null,
                    ["in_errors"] = inErrors.HasValue ? (object)inErrors.Value : null,
                    ["out_discards"] = outDiscards.HasValue ? (object)outDiscards.Value : null,
                    ["out_errors"] = outErrors.HasValue ? (object)outErrors.Value : null,
                    ["counter_discontinuity_ticks"] = counterDiscontinuityTicks.HasValue
                        ? (object)counterDiscontinuityTicks.Value
                        : null,
                });
                if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                    return false;
            }
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                return false;
            interfaces = built;
            failureCode = "none";
            return true;
        }

        private static bool TryParseIfIndexes(
            IList<Variable> variables,
            Func<bool> cancelled,
            Func<int> remainingMilliseconds,
            out List<int> indexes,
            out string failureCode)
        {
            indexes = new List<int>();
            failureCode = FailureProtocolError;
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                return false;
            if (variables == null || variables.Count < 1) return false;
            if (variables.Count > InterfaceMaxInterfaces)
            {
                failureCode = FailureInterfaceLimit;
                return false;
            }

            var seen = new HashSet<int>();
            foreach (var variable in variables)
            {
                if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                    return false;
                if (!TryReadColumnIndex(IfIndexOid, variable, out var index)
                    || !(variable.Data is Integer32 integer)
                    || integer.ToInt32() != index || !seen.Add(index)) return false;
                indexes.Add(index);
            }
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                return false;
            return true;
        }

        private static bool TryParseColumn(
            string root,
            IList<Variable> variables,
            ISet<int> allowedIndexes,
            Func<bool> cancelled,
            Func<int> remainingMilliseconds,
            out Dictionary<int, ISnmpData> values,
            out string failureCode)
        {
            values = new Dictionary<int, ISnmpData>();
            failureCode = FailureProtocolError;
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                return false;
            if (variables == null) return false;
            if (variables.Count > InterfaceMaxInterfaces)
            {
                failureCode = FailureInterfaceLimit;
                return false;
            }
            foreach (var variable in variables)
            {
                if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                    return false;
                if (!TryReadColumnIndex(root, variable, out var index)
                    || !allowedIndexes.Contains(index) || variable.Data == null
                    || values.ContainsKey(index)) return false;
                values[index] = variable.Data;
            }
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                return false;
            return true;
        }

        private static bool TryReadColumnIndex(string root, Variable variable, out int index)
        {
            index = 0;
            if (variable?.Id == null) return false;
            var prefix = root + ".";
            var oid = variable.Id.ToString();
            if (!oid.StartsWith(prefix, StringComparison.Ordinal)) return false;
            var suffix = oid.Substring(prefix.Length);
            return suffix.Length > 0 && suffix.All(char.IsDigit)
                && int.TryParse(suffix, NumberStyles.None, CultureInfo.InvariantCulture, out index)
                && index > 0
                && string.Equals(suffix, index.ToString(CultureInfo.InvariantCulture),
                    StringComparison.Ordinal);
        }

        private static bool TryReadText(IDictionary<int, ISnmpData> values, int index, int max,
            out string result)
        {
            result = "";
            if (!values.TryGetValue(index, out var data)) return true;
            if (!(data is OctetString octets)) return false;
            result = SafeText(octets.ToString(), max);
            return true;
        }

        private static bool TryReadRequiredText(IDictionary<int, ISnmpData> values, int index, int max,
            out string result)
        {
            result = "";
            if (!values.TryGetValue(index, out var data) || !(data is OctetString octets)) return false;
            result = SafeText(octets.ToString(), max);
            return true;
        }

        private static bool TryReadMac(IDictionary<int, ISnmpData> values, int index,
            out string result)
        {
            result = "";
            if (!values.TryGetValue(index, out var data)) return true;
            if (!(data is OctetString octets)) return false;
            var value = octets.ToHexString();
            result = value.Length == 12 ? value.ToLowerInvariant() : "";
            return true;
        }

        private static bool TryReadPositiveInteger(IDictionary<int, ISnmpData> values, int index,
            out int result)
        {
            result = 0;
            if (!values.TryGetValue(index, out var data)) return false;
            if (!(data is Integer32 integer) || integer.ToInt32() < 1) return false;
            result = integer.ToInt32();
            return true;
        }

        private static bool TryReadRangedInteger(IDictionary<int, ISnmpData> values, int index,
            int minimum, int maximum, out int result)
        {
            result = 0;
            if (!values.TryGetValue(index, out var data)) return false;
            if (!(data is Integer32 integer)) return false;
            var value = integer.ToInt32();
            if (value < minimum || value > maximum) return false;
            result = value;
            return true;
        }

        private static bool TryReadGauge32(IDictionary<int, ISnmpData> values, int index,
            out uint? result)
        {
            result = null;
            if (!values.TryGetValue(index, out var data)) return true;
            if (!(data is Gauge32 gauge)) return false;
            result = gauge.ToUInt32();
            return true;
        }

        private static bool TryReadCounter64(IDictionary<int, ISnmpData> values, int index,
            out string result)
        {
            result = null;
            if (!values.TryGetValue(index, out var data)) return true;
            if (!(data is Counter64 counter)) return false;
            result = counter.ToUInt64().ToString(CultureInfo.InvariantCulture);
            return true;
        }

        private static bool TryReadCounter32(IDictionary<int, ISnmpData> values, int index,
            out uint? result)
        {
            result = null;
            if (!values.TryGetValue(index, out var data)) return true;
            if (!(data is Counter32 counter)) return false;
            result = counter.ToUInt32();
            return true;
        }

        private static bool TryReadTimeTicks(IDictionary<int, ISnmpData> values, int index,
            out uint? result)
        {
            result = null;
            if (!values.TryGetValue(index, out var data)) return true;
            if (!(data is TimeTicks ticks)) return false;
            result = ticks.ToUInt32();
            return true;
        }

        private static bool TryMapAdminStatus(int value, out string result)
        {
            result = value == 1 ? "up" : value == 2 ? "down" : value == 3 ? "testing" : "";
            return result.Length > 0;
        }

        private static bool TryMapOperStatus(int value, out string result)
        {
            switch (value)
            {
                case 1: result = "up"; return true;
                case 2: result = "down"; return true;
                case 3: result = "testing"; return true;
                case 4: result = "unknown"; return true;
                case 5: result = "dormant"; return true;
                case 6: result = "not_present"; return true;
                case 7: result = "lower_layer_down"; return true;
                default: result = ""; return false;
            }
        }

        public static Dictionary<string, object> BuildInterfaceReport(
            long runId,
            long profileId,
            long deviceId,
            long generation,
            string leaseToken,
            string status,
            string failureCode,
            uint? uptime,
            IList<Dictionary<string, object>> interfaces)
        {
            TryBuildInterfaceReport(
                runId,
                profileId,
                deviceId,
                generation,
                leaseToken,
                status,
                failureCode,
                uptime,
                interfaces,
                () => false,
                () => int.MaxValue,
                out var report,
                out _);
            return report;
        }

        /// <summary>
        /// Budget-aware final wire assembly. No report object escapes unless row validation,
        /// snapshot copying, dictionary construction, and the post-construction boundary all
        /// complete before cancellation or the hard cycle deadline.
        /// </summary>
        public static bool TryBuildInterfaceReport(
            long runId,
            long profileId,
            long deviceId,
            long generation,
            string leaseToken,
            string status,
            string interfaceFailureCode,
            uint? uptime,
            IList<Dictionary<string, object>> interfaces,
            Func<bool> cancelled,
            Func<int> remainingMilliseconds,
            out Dictionary<string, object> report,
            out string failureCode)
        {
            report = null;
            failureCode = FailureProtocolError;
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                return false;

            var completed = string.Equals(status, "completed", StringComparison.Ordinal)
                && uptime.HasValue && interfaces != null && interfaces.Count > 0
                && interfaces.Count <= InterfaceMaxInterfaces;
            if (completed && !InterfaceRowsWireValid(
                    interfaces, cancelled, remainingMilliseconds, out var validationFailure))
            {
                if (validationFailure == FailureCancelled || validationFailure == FailureDeadline)
                {
                    failureCode = validationFailure;
                    return false;
                }
                completed = false;
            }

            var safeInterfaces = new List<Dictionary<string, object>>();
            if (completed)
            {
                foreach (var row in interfaces)
                {
                    if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                        return false;
                    safeInterfaces.Add(row);
                }
            }
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                return false;

            report = new Dictionary<string, object>
            {
                ["kind"] = InterfaceReportKind,
                ["run_id"] = runId,
                ["profile_id"] = profileId,
                ["device_id"] = deviceId,
                ["generation"] = generation,
                ["lease_token"] = leaseToken ?? "",
                ["status"] = completed ? "completed" : "failed",
                ["failure_code"] = completed ? "none" : NormalizeInterfaceFailure(interfaceFailureCode),
                ["sys_uptime_ticks"] = completed ? (object)uptime.Value : null,
                ["is_truncated"] = false,
                ["interfaces"] = safeInterfaces,
            };
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
            {
                report = null;
                return false;
            }
            failureCode = "none";
            return true;
        }

        private static bool InterfaceRowsWireValid(IList<Dictionary<string, object>> interfaces)
            => InterfaceRowsWireValid(
                interfaces,
                () => false,
                () => int.MaxValue,
                out _);

        private static bool InterfaceRowsWireValid(
            IList<Dictionary<string, object>> interfaces,
            Func<bool> cancelled,
            Func<int> remainingMilliseconds,
            out string failureCode)
        {
            failureCode = FailureProtocolError;
            if (interfaces == null
                || !InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                return false;
            var expectedKeys = new HashSet<string>(new[]
            {
                "if_index", "if_name", "if_descr", "if_alias", "if_type", "admin_status",
                "oper_status", "high_speed_mbps", "mac_address", "in_octets", "out_octets",
                "in_discards", "in_errors", "out_discards", "out_errors",
                "counter_discontinuity_ticks",
            }, StringComparer.Ordinal);
            var indexes = new HashSet<int>();
            var adminValues = new HashSet<string>(new[] { "up", "down", "testing" }, StringComparer.Ordinal);
            var operValues = new HashSet<string>(new[]
            {
                "up", "down", "testing", "unknown", "dormant", "not_present", "lower_layer_down",
            }, StringComparer.Ordinal);
            foreach (var row in interfaces)
            {
                if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                    return false;
                if (row == null || !expectedKeys.SetEquals(row.Keys)
                    || !(row["if_index"] is int index) || index < 1 || !indexes.Add(index)
                    || !(row["if_type"] is int ifType) || ifType < 1
                    || !(row["admin_status"] is string admin) || !adminValues.Contains(admin)
                    || !(row["oper_status"] is string oper) || !operValues.Contains(oper)
                    || !WireTextValid(row["if_name"], 255)
                    || !WireTextValid(row["if_descr"], 255)
                    || !WireTextValid(row["if_alias"], 255)
                    || !(row["mac_address"] is string mac) || !WireMacValid(mac)
                    || !(row["high_speed_mbps"] == null || row["high_speed_mbps"] is uint)
                    || !WireCounterValid(row["in_octets"])
                    || !WireCounterValid(row["out_octets"])
                    || !(row["in_discards"] == null || row["in_discards"] is uint)
                    || !(row["in_errors"] == null || row["in_errors"] is uint)
                    || !(row["out_discards"] == null || row["out_discards"] is uint)
                    || !(row["out_errors"] == null || row["out_errors"] is uint)
                    || !(row["counter_discontinuity_ticks"] == null
                        || row["counter_discontinuity_ticks"] is uint)) return false;
                if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                    return false;
            }
            if (!InterfaceBudgetAvailable(cancelled, remainingMilliseconds, out failureCode))
                return false;
            failureCode = "none";
            return true;
        }

        private static bool WireTextValid(object value, int maximum)
            => value is string text && text.Length <= maximum && text.All(c => !char.IsControl(c));

        private static bool WireMacValid(string value)
            => value.Length == 0 || (value.Length == 12
                && value.All(c => (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f')));

        private static bool WireCounterValid(object value)
        {
            if (value == null) return true;
            if (!(value is string text) || text.Length < 1
                || !ulong.TryParse(text, NumberStyles.None, CultureInfo.InvariantCulture, out var parsed))
                return false;
            return string.Equals(text, parsed.ToString(CultureInfo.InvariantCulture), StringComparison.Ordinal);
        }

        private static string NormalizeInterfaceFailure(string failureCode)
        {
            switch (failureCode)
            {
                case FailureTimeout:
                case FailureAuthReportRejected:
                case FailureTransportError:
                case FailureProtocolError:
                case FailureDeadline:
                case FailureInterfaceLimit:
                case FailureCollectorError:
                    return failureCode;
                default:
                    return FailureProtocolError;
            }
        }

        private sealed class InterfacePollResult
        {
            private string Status = "failed";
            private string FailureCode = FailureProtocolError;
            private uint? Uptime;
            private List<Dictionary<string, object>> Interfaces = new List<Dictionary<string, object>>();
            private Func<bool> Cancelled = () => false;
            private Func<int> RemainingMilliseconds = () => int.MaxValue;

            public static InterfacePollResult Completed(uint uptime,
                List<Dictionary<string, object>> interfaces,
                Func<bool> cancelled = null,
                Func<int> remainingMilliseconds = null)
                => new InterfacePollResult
                {
                    Status = "completed",
                    FailureCode = "none",
                    Uptime = uptime,
                    Interfaces = interfaces ?? new List<Dictionary<string, object>>(),
                    Cancelled = cancelled ?? (() => false),
                    RemainingMilliseconds = remainingMilliseconds ?? (() => int.MaxValue),
                };

            public static InterfacePollResult Failed(
                string failureCode,
                Func<bool> cancelled = null,
                Func<int> remainingMilliseconds = null)
                => new InterfacePollResult
                {
                    FailureCode = NormalizeInterfaceFailure(failureCode),
                    Cancelled = cancelled ?? (() => false),
                    RemainingMilliseconds = remainingMilliseconds ?? (() => int.MaxValue),
                };

            public bool CanReport()
                => InterfaceBudgetAvailable(Cancelled, RemainingMilliseconds, out _);

            public bool IsCancelled()
            {
                try { return Cancelled(); }
                catch { return true; }
            }

            public int ReportRemainingMilliseconds()
            {
                try { return RemainingMilliseconds(); }
                catch { return 0; }
            }

            public bool TryToReport(Assignment assignment, out Dictionary<string, object> report)
                => TryBuildInterfaceReport(
                    assignment.RunId,
                    assignment.ProfileId,
                    assignment.InterfaceTarget.DeviceId,
                    assignment.Generation,
                    assignment.LeaseToken,
                    Status,
                    FailureCode,
                    Uptime,
                    Interfaces,
                    Cancelled,
                    RemainingMilliseconds,
                    out report,
                    out _);

            public Dictionary<string, object> ToReport(Assignment assignment)
                => BuildInterfaceReport(
                    assignment.RunId,
                    assignment.ProfileId,
                    assignment.InterfaceTarget.DeviceId,
                    assignment.Generation,
                    assignment.LeaseToken,
                    Status,
                    FailureCode,
                    Uptime,
                    Interfaces);
        }
    }
}

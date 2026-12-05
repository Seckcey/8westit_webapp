using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.Linq;
using System.Text.RegularExpressions;

namespace EightWest.Agent
{
    internal sealed class LanInstallProgress : IProgressSink
    {
        private static readonly HashSet<string> States = new HashSet<string>(StringComparer.Ordinal) {
            LanState.Queued, LanState.Checking, LanState.Copying, LanState.Starting, LanState.Installing,
            LanState.Installed, LanState.Failed, LanState.Skipped
        };
        private static readonly HashSet<string> Reasons = new HashSet<string>(StringComparer.Ordinal) {
            LanReason.OutsideSubnet, LanReason.MacChanged, LanReason.Budget, LanReason.SmbUnreachable,
            LanReason.AuthFailed, LanReason.AuthLocalAccountFiltered, LanReason.CopyFailed, LanReason.TaskServiceBlocked,
            LanReason.TaskCreateFailed, LanReason.MsiBusy, LanReason.MsiExit, LanReason.Timeout,
            LanReason.PackageUntrusted, LanReason.PackageRevocationOffline, LanReason.PackageChanged
        };
        private static readonly Regex PublicDetail = new Regex(@"\A(?:in flight|credential rejected earlier|stage policy|staged hash mismatch|"
            + @"arguments|task acl|task not started|task missing|restart required|download failed|sender stopped|internal|"
            + @"(?:smb|share path|stage) win32 [0-9]{1,10}|(?:sched (?:connect|register|run|query) hr|task result) 0x[0-9A-Fa-f]{8})\z");
        private readonly string _portalUrl;
        private readonly Func<string> _bearer;
        private readonly Func<Dictionary<string, object>, bool> _post;

        internal LanInstallProgress(string portalUrl, Func<string> bearer)
        {
            _portalUrl = portalUrl;
            _bearer = bearer;
        }

        internal LanInstallProgress(Func<Dictionary<string, object>, bool> post) { _post = post; }

        public void Report(int jobId, TargetResult r)
        {
            var clock = Stopwatch.StartNew();
            int status = 0;
            try
            {
                var body = BuildBody(jobId, r);
                if (_post != null)
                {
                    if (_post(body)) return;
                }
                else if (LanInstallPayload.TryPortalBase(_portalUrl, out var origin))
                {
                    var bearer = _bearer?.Invoke();
                    if (!string.IsNullOrEmpty(bearer) && new ApiClient(origin.AbsoluteUri, bearer).TryPostBounded(
                        "/api/lan_install_progress.php", body, () => false,
                        () => (int)Math.Max(0L, 5000L - clock.ElapsedMilliseconds), out _)) return;
                }
            }
            catch (ApiException e) { status = e.StatusCode; }
            catch (Exception) { }
            Log.Warn("LAN install progress HTTP status " + status.ToString(CultureInfo.InvariantCulture));
        }

        internal static Dictionary<string, object> BuildBody(int jobId, TargetResult r)
        {
            if (jobId <= 0) throw new ArgumentOutOfRangeException(nameof(jobId));
            var fields = TargetFields(r, null);
            fields.Add("job_id", jobId);
            return fields;
        }

        internal static Dictionary<string, object> TargetFields(TargetResult r, string[] secrets)
        {
            if (r == null || !LanDeployer.TryNormalizeTarget(r.Ip, out var ip) || ip != r.Ip || !States.Contains(r.State))
                throw new ArgumentException("Invalid target result.");
            string detail = r.Detail;
            if (string.IsNullOrEmpty(detail) || detail.Length > 120 || !PublicDetail.IsMatch(detail) ||
                secrets != null && secrets.Any(s => !string.IsNullOrEmpty(s) && detail.IndexOf(s, StringComparison.Ordinal) >= 0))
                detail = "";
            return new Dictionary<string, object> {
                ["ip"] = ip, ["state"] = r.State, ["reason_code"] = Reasons.Contains(r.Reason) ? r.Reason : null,
                ["msi_exit"] = r.MsiExit >= 0 && r.MsiExit <= 65535 ? r.MsiExit : null,
                ["cleanup"] = r.Cleanup == "left" || r.Cleanup == "done" ? r.Cleanup : "none", ["detail"] = detail
            };
        }
    }
}

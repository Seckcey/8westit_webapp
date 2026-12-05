using System;
using System.Globalization;
using System.Linq;
using System.Security.AccessControl;
using System.Text.RegularExpressions;

namespace EightWest.Agent
{
    internal sealed class RemoteTaskStarter : IRemoteStarter
    {
        internal const string TaskPrefix = "Milepost install ";
        internal const string TaskSddl = "D:P(A;;FA;;;SY)(A;;FA;;;BA)";
        private const int CreateOnly = 2;
        private const string TriggerStart = "2000-01-01T00:00:00Z";
        private const string DeleteExpiredAfter = "PT0S";
        private readonly int _jobId;
        private static readonly Regex MsiPath = new Regex(@"\A[A-Za-z]:\\(?:[A-Za-z0-9 ._-]{1,64}\\){1,8}milepost-[a-f0-9]{32}\\"
            + Regex.Escape(LanDeployStaging.PackageName) + @"\z");
        private static readonly Regex PortalForm = new Regex(@"\Ahttps://[A-Za-z0-9.-]{1,253}(?::[0-9]{1,5})?(?:/[A-Za-z0-9._~/-]{0,200})?\z");

        internal RemoteTaskStarter(int jobId) { _jobId = jobId; }

        public RemoteSession Connect(string address, char[] user, char[] pass) => throw new NotImplementedException();
        internal static string BuildArguments(string localMsiPath, string enrollToken, string portalUrl)
        {
            if (localMsiPath == null || !MsiPath.IsMatch(localMsiPath) ||
                localMsiPath.Split('\\').Any(part => part.EndsWith(" ", StringComparison.Ordinal) || part.EndsWith(".", StringComparison.Ordinal)) ||
                string.IsNullOrEmpty(enrollToken) || EnrollToken.Parse(enrollToken) != enrollToken ||
                portalUrl == null || !PortalForm.IsMatch(portalUrl) || !LanInstallPayload.TryPortalBase(portalUrl, out _))
                throw new ArgumentException("Invalid installer arguments.");
            return "/i \"" + localMsiPath + "\" /qn /norestart ENROLLTOKEN=" + enrollToken + " PORTAL=" + portalUrl;
        }
        internal static string BuildTaskXml(string msiexecPath, string arguments, DateTime endUtc) => throw new NotImplementedException();
        internal static string TaskName(int jobId, Guid id) => TaskPrefix + jobId.ToString(CultureInfo.InvariantCulture) + "-" + id.ToString("N");

        internal static void SplitAccount(char[] user, out string name, out string domain)
        {
            name = null;
            domain = null;
            if (user == null) return;
            int slash = Array.IndexOf(user, '\\');
            if (slash < 0) { name = new string(user); return; }
            name = new string(user, slash + 1, user.Length - slash - 1);
            if (!(slash == 1 && user[0] == '.')) domain = new string(user, 0, slash);
        }

        internal static string ReasonForHResult(int hr, StartStage stage)
        {
            if (stage == StartStage.Query) return LanReason.TaskServiceBlocked;
            switch (unchecked((uint)hr))
            {
                case 0x800706BA: case 0x800706BE: case 0x800706BF: case 0x800706D9:
                case 0x800706BB: case 0x80070035: case 0x8007274C:
                    return LanReason.TaskServiceBlocked;
                case 0x80070005: case 0x8007052E: case 0x80070056: case 0x8007052F:
                case 0x80070533: case 0x80070775: case 0x80070721:
                    return stage == StartStage.Connect ? LanReason.AuthFailed : LanReason.TaskCreateFailed;
                default:
                    return stage == StartStage.Connect ? LanReason.TaskServiceBlocked : LanReason.TaskCreateFailed;
            }
        }

        internal static StartState ClassifyPoll(bool exists, int state, int lastTaskResult, out int taskResult)
        {
            taskResult = 0;
            if (!exists) return StartState.Missing;
            if (state == 4) return StartState.Running;
            if ((state != 3 && state != 1) || lastTaskResult == 0x41303) return StartState.Pending;
            if (lastTaskResult == 0x41301) return StartState.Running;
            taskResult = lastTaskResult;
            return StartState.Finished;
        }

        internal static bool SecurityMatches(string sddl)
        {
            if (string.IsNullOrWhiteSpace(sddl)) return false;
            RawSecurityDescriptor sd;
            try { sd = new RawSecurityDescriptor(sddl); }
            catch (ArgumentException) { return false; }
            if ((sd.ControlFlags & ControlFlags.DiscretionaryAclProtected) == 0 || sd.DiscretionaryAcl?.Count != 2) return false;
            bool system = false, admins = false;
            foreach (GenericAce entry in sd.DiscretionaryAcl)
            {
                if (!(entry is CommonAce ace) || ace.IsCallback || ace.AceQualifier != AceQualifier.AccessAllowed ||
                    (ace.AceFlags & AceFlags.InheritOnly) != 0 || ace.AccessMask == 0) return false;
                if (ace.SecurityIdentifier.Value == ProtectedRuntimeStaging.LocalSystemSid) system = true;
                else if (ace.SecurityIdentifier.Value == ProtectedRuntimeStaging.AdministratorsSid) admins = true;
                else return false;
            }
            return system && admins;
        }
    }
}

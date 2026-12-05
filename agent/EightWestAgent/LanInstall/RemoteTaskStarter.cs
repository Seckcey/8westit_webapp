using System;
using System.Globalization;
using System.Linq;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Security;
using System.Security.AccessControl;
using System.Text;
using System.Text.RegularExpressions;
using System.Threading;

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

        public RemoteSession Connect(string address, char[] user, char[] pass)
        {
            if (string.IsNullOrEmpty(address))
                throw Failure(unchecked((int)0x80070057), StartStage.Connect, "connect");
            object service = null;
            object folder = null;
            try
            {
                var progType = Type.GetTypeFromProgID("Schedule.Service", true);
                service = Activator.CreateInstance(progType);
                if (user == null)
                {
                    Call(service, "Connect", address, null, null, null);
                }
                else
                {
                    SplitAccount(user, out string accountName, out string domainName);
                    Call(service, "Connect", address, accountName, domainName, pass != null ? new string(pass) : null);
                }
                folder = Call(service, "GetFolder", @"\");
                return new ConnectedTaskSession(_jobId, service, folder);
            }
            catch (RemoteStartException)
            {
                Release(folder);
                Release(service);
                throw;
            }
            catch (Exception ex)
            {
                Release(folder);
                Release(service);
                throw Failure(ExtractHResult(ex), StartStage.Connect, "connect");
            }
        }

        private static object Call(object target, string method, params object[] args) =>
            target.GetType().InvokeMember(method, BindingFlags.InvokeMethod, null, target, args);

        private static object Get(object target, string property) =>
            target.GetType().InvokeMember(property, BindingFlags.GetProperty, null, target, null);

        private static void Release(object value)
        {
            if (value != null && Marshal.IsComObject(value)) Marshal.ReleaseComObject(value);
        }

        private static int ExtractHResult(Exception ex) => ex.GetBaseException().HResult;

        private static bool IsNotFound(int hr) =>
            hr == unchecked((int)0x80070002) || hr == unchecked((int)0x80070003);

        private static RemoteStartException Failure(int hr, StartStage stage, string verb, bool taskRemoved = true)
        {
            string reason = ReasonForHResult(hr, stage);
            string detail = "sched " + verb + " hr 0x" + unchecked((uint)hr).ToString("X8", CultureInfo.InvariantCulture);
            return new RemoteStartException(reason, detail, hr, taskRemoved);
        }
        internal static string BuildArguments(string localMsiPath, string enrollToken, string portalUrl)
        {
            if (localMsiPath == null || !MsiPath.IsMatch(localMsiPath) ||
                localMsiPath.Split('\\').Any(part => part.EndsWith(" ", StringComparison.Ordinal) || part.EndsWith(".", StringComparison.Ordinal)) ||
                string.IsNullOrEmpty(enrollToken) || EnrollToken.Parse(enrollToken) != enrollToken ||
                portalUrl == null || !PortalForm.IsMatch(portalUrl) || !LanInstallPayload.TryPortalBase(portalUrl, out _))
                throw new ArgumentException("Invalid installer arguments.");
            return "/i \"" + localMsiPath + "\" /qn /norestart ENROLLTOKEN=" + enrollToken + " PORTAL=" + portalUrl;
        }
        internal static string BuildTaskXml(string msiexecPath, string arguments, DateTime endUtc)
        {
            if (string.IsNullOrEmpty(msiexecPath)) throw new ArgumentException("Invalid executable path.");
            if (arguments == null) throw new ArgumentNullException(nameof(arguments));
            string end = endUtc.ToUniversalTime().ToString("yyyy-MM-ddTHH:mm:ssZ", CultureInfo.InvariantCulture);
            var sb = new StringBuilder();
            sb.Append("<Task version=\"1.2\" xmlns=\"http://schemas.microsoft.com/windows/2004/02/mit/task\">")
              .Append("<Triggers><TimeTrigger><StartBoundary>").Append(TriggerStart)
              .Append("</StartBoundary><EndBoundary>").Append(end)
              .Append("</EndBoundary><Enabled>true</Enabled></TimeTrigger></Triggers>")
              .Append("<Principals><Principal id=\"Service\"><UserId>S-1-5-18</UserId><RunLevel>HighestAvailable</RunLevel></Principal></Principals>")
              .Append("<Settings><MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy>")
              .Append("<DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries>")
              .Append("<StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>")
              .Append("<StartWhenAvailable>false</StartWhenAvailable>")
              .Append("<RunOnlyIfNetworkAvailable>false</RunOnlyIfNetworkAvailable>")
              .Append("<AllowStartOnDemand>true</AllowStartOnDemand>")
              .Append("<Enabled>true</Enabled><Hidden>true</Hidden>")
              .Append("<RunOnlyIfIdle>false</RunOnlyIfIdle>")
              .Append("<DeleteExpiredTaskAfter>").Append(DeleteExpiredAfter).Append("</DeleteExpiredTaskAfter>")
              .Append("<ExecutionTimeLimit>PT20M</ExecutionTimeLimit></Settings>")
              .Append("<Actions Context=\"Service\"><Exec><Command>").Append(SecurityElement.Escape(msiexecPath))
              .Append("</Command><Arguments>").Append(SecurityElement.Escape(arguments))
              .Append("</Arguments></Exec></Actions></Task>");
            return sb.ToString();
        }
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
                case 0x80070533: case 0x80070775: case 0x80070721: case 0x80070569:
                    return stage == StartStage.Connect ? LanReason.AuthFailed : LanReason.TaskCreateFailed;
                default:
                    return stage == StartStage.Connect ? LanReason.TaskServiceBlocked : LanReason.TaskCreateFailed;
            }
        }

        internal static bool IsCredentialRejected(int hr)
        {
            switch (unchecked((uint)hr))
            {
                case 0x8007052E:
                case 0x80070056:
                case 0x8007052F:
                case 0x80070533:
                case 0x80070775:
                case 0x80070569:
                    return true;
                default:
                    return false;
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
            catch (Exception) { return false; }
            // Task Scheduler can omit P on read-back. Check every effective grant and require both principals.
            if (sd.DiscretionaryAcl == null || sd.DiscretionaryAcl.Count < 2) return false;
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

        internal sealed class ConnectedTaskSession : RemoteSession
        {
            private readonly int _jobId;
            private object _service;
            private object _folder;

            internal ConnectedTaskSession(int jobId, object service, object folder)
            {
                _jobId = jobId;
                _service = service;
                _folder = folder;
            }

            internal override string StartInstall(string msiexecPath, string arguments, DateTime endUtc)
            {
                string taskId = TaskName(_jobId, Guid.NewGuid());
                string definition = BuildTaskXml(msiexecPath, arguments, endUtc);
                object registered = null;
                object instance = null;
                try
                {
                    try
                    {
                        registered = Call(_folder, "RegisterTask", taskId, definition, CreateOnly, null, null, 5, TaskSddl);
                    }
                    catch (Exception ex)
                    {
                        throw Failure(ExtractHResult(ex), StartStage.Register, "register");
                    }

                    string descriptor = null;
                    try { descriptor = Call(registered, "GetSecurityDescriptor", 4) as string; }
                    catch { descriptor = null; }

                    if (!SecurityMatches(descriptor))
                    {
                        Release(registered);
                        registered = null;
                        bool removed = Remove(taskId, false);
                        throw new RemoteStartException(LanReason.TaskCreateFailed, "task acl", 0, removed);
                    }

                    try
                    {
                        instance = Call(registered, "Run", (object)null);
                    }
                    catch (Exception ex)
                    {
                        int hr = ExtractHResult(ex);
                        Release(registered);
                        registered = null;
                        bool removed = Remove(taskId, true);
                        throw Failure(hr, StartStage.Run, "run", removed);
                    }

                    return taskId;
                }
                finally
                {
                    Release(instance);
                    Release(registered);
                }
            }

            internal override StartState Poll(string taskId, out int taskResult)
            {
                object registered = null;
                try
                {
                    try
                    {
                        registered = Call(_folder, "GetTask", taskId);
                    }
                    catch (Exception ex)
                    {
                        int hr = ExtractHResult(ex);
                        if (IsNotFound(hr)) return ClassifyPoll(false, 0, 0, out taskResult);
                        throw Failure(hr, StartStage.Query, "query");
                    }

                    if (registered == null) return ClassifyPoll(false, 0, 0, out taskResult);

                    int state = (int)Get(registered, "State");
                    int lastResult = 0;
                    if (state != 4)
                    {
                        lastResult = (int)Get(registered, "LastTaskResult");
                        state = (int)Get(registered, "State");
                    }
                    return ClassifyPoll(true, state, lastResult, out taskResult);
                }
                catch (RemoteStartException)
                {
                    throw;
                }
                catch (Exception ex)
                {
                    int hr = ExtractHResult(ex);
                    if (IsNotFound(hr)) return ClassifyPoll(false, 0, 0, out taskResult);
                    throw Failure(hr, StartStage.Query, "query");
                }
                finally
                {
                    Release(registered);
                }
            }

            internal override bool Remove(string taskId, bool stopFirst)
            {
                if (string.IsNullOrEmpty(taskId)) return true;
                object registered = null;
                try
                {
                    try
                    {
                        registered = Call(_folder, "GetTask", taskId);
                    }
                    catch (Exception ex)
                    {
                        if (IsNotFound(ExtractHResult(ex))) return true;
                        return false;
                    }

                    if (registered == null) return true;
                    if (stopFirst)
                    {
                        try { Call(registered, "Stop", 0); }
                        catch { }
                    }
                }
                finally
                {
                    Release(registered);
                }

                try
                {
                    Call(_folder, "DeleteTask", taskId, 0);
                    return true;
                }
                catch (Exception ex)
                {
                    return IsNotFound(ExtractHResult(ex));
                }
            }

            public override void Dispose()
            {
                var folder = Interlocked.Exchange(ref _folder, null);
                var service = Interlocked.Exchange(ref _service, null);
                Release(folder);
                Release(service);
            }
        }
    }
}

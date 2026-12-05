using System;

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

        internal RemoteTaskStarter(int jobId) { _jobId = jobId; }

        public RemoteSession Connect(string address, char[] user, char[] pass) => throw new NotImplementedException();
        internal static string BuildArguments(string localMsiPath, string enrollToken, string portalUrl) => throw new NotImplementedException();
        internal static string BuildTaskXml(string msiexecPath, string arguments, DateTime endUtc) => throw new NotImplementedException();
        internal static string TaskName(int jobId, Guid id) => throw new NotImplementedException();
        internal static void SplitAccount(char[] user, out string name, out string domain) => throw new NotImplementedException();
        internal static string ReasonForHResult(int hr, StartStage stage) => throw new NotImplementedException();
        internal static StartState ClassifyPoll(bool exists, int state, int lastTaskResult, out int taskResult) => throw new NotImplementedException();
        internal static bool SecurityMatches(string sddl) => throw new NotImplementedException();
    }
}

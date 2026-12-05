using System;
using System.Collections.Generic;

namespace EightWest.Agent
{
    internal sealed class LanInstallProgress : IProgressSink
    {
        private readonly string _portalUrl;
        private readonly Func<string> _bearer;
        private readonly Func<Dictionary<string, object>, bool> _post;

        internal LanInstallProgress(string portalUrl, Func<string> bearer)
        {
            _portalUrl = portalUrl;
            _bearer = bearer;
        }

        internal LanInstallProgress(Func<Dictionary<string, object>, bool> post) { _post = post; }

        public void Report(int jobId, TargetResult r) => throw new NotImplementedException();
        internal static Dictionary<string, object> BuildBody(int jobId, TargetResult r) => throw new NotImplementedException();
    }
}

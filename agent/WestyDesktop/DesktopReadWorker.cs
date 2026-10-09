using System;
using System.Web.Script.Serialization;

namespace EightWest.Desktop
{
    internal sealed class DesktopReadRequest
    {
        public string operation { get; set; }
        public string window { get; set; }
        public int process { get; set; }
        public string application { get; set; }
        public bool general { get; set; }
        public string text { get; set; }
        public DesktopAction action { get; set; }
        public DesktopObservation observation { get; set; }
    }

    internal static class DesktopReadWorker
    {
        internal static JavaScriptSerializer Serializer() => new JavaScriptSerializer {
            MaxJsonLength = DesktopReadProcess.ResponseLimit, RecursionLimit = 32 };

        internal static string Read(string wire)
        {
            var json = Serializer();
            var request = json.Deserialize<DesktopReadRequest>(wire);
            if (request == null) return null;
            if (request.operation == "review" && request.action != null && request.observation != null)
                return json.Serialize(DesktopInputExecutor.RequiresHumanReview(request.action, request.observation));
            if (request.operation != "observe" || !long.TryParse(request.window, out var handle) || handle <= 0
                || request.process <= 0 || string.IsNullOrEmpty(request.application)
                || request.application.Length > 80 || (request.text?.Length ?? 0) > DesktopContract.MaxTextLength) return null;
            var target = new WindowChoice { Handle = new IntPtr(handle), ProcessId = request.process, Application = request.application };
            var count = -1;
            // Cancellation is process lifetime. This entry point cannot capture
            // pixels, launch applications or dispatch input even with altered JSON.
            var observation = DesktopObserver.ReadAccessibility(target, () => true, request.general, request.text, value => count = value);
            return json.Serialize(new { observation, occurrences = count });
        }
    }
}

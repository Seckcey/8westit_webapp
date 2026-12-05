using System;
using System.IO;
using System.Net;

namespace EightWest.Agent
{
    // Only fixed explanations reach the service log. Network errors can contain the full request URL.
    internal sealed class UpdateFailure : IOException
    {
        internal const string Bytes = "The package size or hash differs from the update offer.";
        internal const string Cache = "The installer cache folder or file is not protected.";
        internal const string Cancelled = "The update was cancelled.";
        internal UpdateFailure(string reason) : base(reason) { }
        internal int? WinTrustStatus { get; }
        internal UpdateFailure(string reason, int winTrustStatus) : this(reason) { WinTrustStatus = winTrustStatus; }

        internal static string Explain(Exception error)
        {
            if (error is UpdateFailure) return error.Message;
            if (error is OperationCanceledException || (error is WebException cancelled && cancelled.Status == WebExceptionStatus.RequestCanceled))
                return Cancelled;
            if (error is WebException) return "The package download could not be completed.";
            if (error is UnauthorizedAccessException) return Cache;
            if (error is InvalidDataException) return "The update offer has invalid package details.";
            return "The agent could not read or save the update files.";
        }
    }
}

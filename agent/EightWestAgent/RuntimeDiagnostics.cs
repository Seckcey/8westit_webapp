using System;
using System.ComponentModel;
using System.Threading;
using System.Threading.Tasks;

namespace EightWest.Agent
{
    /// <summary>
    /// Fail-soft runtime checkpoints. The process-level handlers are diagnostic only: an
    /// AppDomain unhandled exception still terminates the CLR, and an external AV/EDR kill
    /// cannot run managed cleanup. In either case the last synchronously-flushed checkpoint
    /// in agent.log is the useful boundary.
    /// </summary>
    public static class RuntimeDiagnostics
    {
        private static int _handlersInstalled;

        // Assertion-harness seam. Null in production; avoids touching ProgramData in pure tests.
        public static Action<string> DiagnosticSinkForTests;

        public static void InstallProcessHandlers()
        {
            if (Interlocked.Exchange(ref _handlersInstalled, 1) != 0) return;

            try
            {
                AppDomain.CurrentDomain.UnhandledException += (sender, args) =>
                {
                    var ex = args.ExceptionObject as Exception;
                    Phase("managed_unhandled_exception",
                        DescribeException(ex) + " terminating=" + (args.IsTerminating ? "true" : "false"));
                };
            }
            catch { }

            try
            {
                TaskScheduler.UnobservedTaskException += (sender, args) =>
                {
                    Phase("managed_unobserved_task_exception", DescribeException(args.Exception));
                    try { args.SetObserved(); } catch { }
                };
            }
            catch { }
        }

        public static void Phase(string phase, string detail = "")
        {
            try
            {
                var name = SafeToken(phase, 80);
                var cleanDetail = SafeDetail(detail, 500);
                var line = "phase=" + name + (cleanDetail.Length == 0 ? "" : " " + cleanDetail);
                var sink = DiagnosticSinkForTests;
                if (sink != null) sink(line);
                else Log.Info(line);
            }
            catch { /* diagnostics must never become the failure */ }
        }

        /// <summary>
        /// Deliberately excludes Exception.Message and stack/argument text. Those strings can
        /// contain enrollment keys, bearer tokens, passwords, deployment tickets, or signed
        /// URLs supplied by a failed dependency. Type + HRESULT/native code identify the
        /// managed failure class without copying secrets into diagnostics.
        /// </summary>
        public static string DescribeException(Exception ex)
        {
            if (ex == null) return "type=unknown";
            try
            {
                var root = ex;
                while (root is AggregateException aggregate && aggregate.InnerExceptions.Count == 1)
                    root = aggregate.InnerExceptions[0];
                var text = "type=" + SafeToken(root.GetType().FullName, 160)
                         + " hresult=0x" + root.HResult.ToString("X8");
                if (root is Win32Exception win32)
                    text += " win32=" + win32.NativeErrorCode;
                return text;
            }
            catch { return "type=unknown"; }
        }

        /// <summary>
        /// Log-safe URL description. Only the normalized scheme, host, and non-default port
        /// survive; credentials, path, query, and fragment are never copied to diagnostics.
        /// Malformed/relative/hostless values collapse to a fixed token rather than echoing input.
        /// </summary>
        public static string DescribeUrl(string value)
        {
            try
            {
                Uri uri;
                if (!Uri.TryCreate(value, UriKind.Absolute, out uri)
                    || string.IsNullOrWhiteSpace(uri.Scheme)
                    || string.IsNullOrWhiteSpace(uri.Host))
                    return "unparseable";

                var scheme = uri.Scheme.ToLowerInvariant();
                var host = uri.IdnHost.ToLowerInvariant();
                if (host.IndexOf(':') >= 0 && !host.StartsWith("[", StringComparison.Ordinal))
                    host = "[" + host + "]";
                return scheme + "://" + host + (uri.IsDefaultPort ? "" : ":" + uri.Port);
            }
            catch { return "unparseable"; }
        }

        public static string SafeToken(string value, int max)
        {
            if (string.IsNullOrEmpty(value)) return "unknown";
            var chars = new char[Math.Min(value.Length, Math.Max(1, max))];
            int n = 0;
            foreach (var ch in value)
            {
                if (n >= chars.Length) break;
                chars[n++] = char.IsLetterOrDigit(ch) || ch == '.' || ch == '_' || ch == '-'
                    ? ch : '_';
            }
            return n == 0 ? "unknown" : new string(chars, 0, n);
        }

        private static string SafeDetail(string value, int max)
        {
            if (string.IsNullOrEmpty(value)) return "";
            var chars = new char[Math.Min(value.Length, Math.Max(1, max))];
            int n = 0;
            foreach (var ch in value)
            {
                if (n >= chars.Length) break;
                if (!char.IsControl(ch)) chars[n++] = ch;
            }
            return new string(chars, 0, n);
        }
    }
}

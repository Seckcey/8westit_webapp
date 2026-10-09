using System;
using System.Diagnostics;
using System.IO;
using System.Text;
using System.Threading;
using System.Threading.Tasks;

namespace EightWest.Desktop
{
    // One disposable reader, launched only inside BoundedDesktopReads. A UIA
    // provider may ignore cancellation; the parent never abandons its process.
    // Input, screenshots, pairing and task authority never run in this child.
    internal static class DesktopReadProcess
    {
        internal const int RequestLimit = 65536, ResponseLimit = 512 * 1024;

        internal static string Run(string request, Func<bool> allowed, string executable = null, string arguments = null,
            Action<int> startedProcess = null)
        {
            if (request == null || request.Length > RequestLimit) throw new InvalidOperationException("observation_unavailable");
            if (!allowed()) throw new InvalidOperationException("observation_cancelled");
            using (var child = new Process { StartInfo = new ProcessStartInfo(
                executable ?? typeof(DesktopReadProcess).Assembly.Location, arguments ?? "--desktop-read") {
                    UseShellExecute = false, CreateNoWindow = true, RedirectStandardInput = true, RedirectStandardOutput = true,
                    StandardOutputEncoding = new UTF8Encoding(false, true) } })
            {
                var started = false;
                try
                {
                    started = child.Start();
                    if (!started) throw new InvalidOperationException("observation_unavailable");
                    startedProcess?.Invoke(child.Id);
                    var output = ReadBounded(child.StandardOutput, ResponseLimit);
                    var input = WriteRequest(child.StandardInput.BaseStream, request);
                    ObserveFault(output); ObserveFault(input);
                    while (!output.IsCompleted || !child.HasExited || !input.IsCompleted)
                    {
                        if (!allowed()) throw new InvalidOperationException("observation_cancelled");
                        if (input.IsFaulted || output.IsFaulted) throw new InvalidOperationException("observation_unavailable");
                        Thread.Sleep(10);
                    }
                    if (!allowed()) throw new InvalidOperationException("observation_cancelled");
                    if (child.ExitCode != 0) throw new InvalidOperationException("observation_unavailable");
                    return output.GetAwaiter().GetResult();
                }
                finally
                {
                    if (started)
                    {
                        // Only the exact Process we started. Do not clear the read
                        // slot until Windows confirms this child has actually exited.
                        try { if (!child.HasExited) child.Kill(); }
                        finally { child.WaitForExit(); }
                    }
                }
            }
        }

        private static void ObserveFault(Task task)
            => task.ContinueWith(t => { var ignored = t.Exception; }, TaskContinuationOptions.OnlyOnFaulted);

        private static async Task WriteRequest(Stream stream, string request)
        {
            var bytes = new UTF8Encoding(false, true).GetBytes(request + "\n");
            await stream.WriteAsync(bytes, 0, bytes.Length).ConfigureAwait(false);
            await stream.FlushAsync().ConfigureAwait(false);
        }

        private static async Task<string> ReadBounded(TextReader reader, int limit)
        {
            var value = new StringBuilder(); var buffer = new char[4096]; int count;
            while ((count = await reader.ReadAsync(buffer, 0, buffer.Length).ConfigureAwait(false)) != 0)
            {
                if (value.Length + count > limit) throw new InvalidOperationException("observation_unavailable");
                value.Append(buffer, 0, count);
            }
            return value.ToString();
        }

        internal static void Serve(Func<string, string> read)
        {
            // Also bounds an orphan if the parent exits before it can cancel.
            // This is the read child's lifetime, never a longer observation budget.
            using (var expiry = new Timer(_ => Environment.Exit(124), null, 5000, Timeout.Infinite))
            using (var input = new StreamReader(Console.OpenStandardInput(), new UTF8Encoding(false, true), false))
            using (var output = new StreamWriter(Console.OpenStandardOutput(), new UTF8Encoding(false, true)))
            {
                try
                {
                    var request = new StringBuilder();
                    for (int c; (c = input.Read()) != -1 && c != '\n';)
                    {
                        if (request.Length >= RequestLimit) { Environment.ExitCode = 1; return; }
                        request.Append((char)c);
                    }
                    if (request.Length == 0) { Environment.ExitCode = 1; return; }
                    // No window or COM element crosses apartments. All UIA calls
                    // and their lifetimes remain on this one MTA worker thread.
                    var response = Task.Run(() => read(request.ToString())).GetAwaiter().GetResult();
                    if (response == null || response.Length > ResponseLimit) { Environment.ExitCode = 1; return; }
                    output.Write(response); output.Flush();
                }
                catch { Environment.ExitCode = 1; }
            }
        }
    }
}

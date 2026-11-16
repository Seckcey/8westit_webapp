using System;
using System.Collections.Generic;
using System.IO;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;

namespace EightWest.Desktop
{
    internal sealed class CuaStepOutcome
    {
        internal CuaResult Result;
        // This call ended the owned driver process. It cannot take another call.
        internal bool DriverLost;
    }

    // Runs one claimed call against the owned driver and says exactly what is known afterwards.
    // An action that did not answer may have happened: its outcome is unknown and is never
    // repeated. A read that did not answer changed nothing: it is a failed read, the driver is
    // replaced, and the task goes on.
    internal static class CuaStep
    {
        // A driver whose start has already failed will never be ready: replace it, do not wait on it.
        internal static bool StartFailed(Task ready) => ready != null && (ready.IsFaulted || ready.IsCanceled);

        // The tool a tools/call names, or null for any other method or unreadable parameters.
        internal static string Tool(CuaCommand command)
        {
            if (command == null || command.method != "tools/call" || command.params_json == null) return null;
            try
            {
                var parameters = new JavaScriptSerializer { MaxJsonLength = 60000, RecursionLimit = 64 }
                    .DeserializeObject(command.params_json) as Dictionary<string, object>;
                return parameters != null && parameters.TryGetValue("name", out var name) ? name as string : null;
            }
            catch (ArgumentException) { return null; }
            catch (InvalidOperationException) { return null; }
        }

        internal static async Task<CuaStepOutcome> Run(CuaMcpClient client, CuaCommand command, long remainingSeconds,
            CancellationToken stop, TimeSpan? limit = null)
        {
            var started = System.Diagnostics.Stopwatch.StartNew();
            var outcome = await Act(client, command, remainingSeconds, stop, limit).ConfigureAwait(false);
            // The read a v2 command carries runs only after an action the driver accepted. It
            // never changes what is known about the action: a read that fails, is refused by the
            // person's preference or runs out of time leaves the action's own result as it is.
            if (command.observe == null || outcome.Result.state != "returned" || outcome.DriverLost
                || CuaMcpClient.IsError(outcome.Result.response)) return outcome;
            try { await Task.Delay(command.observe.settle_ms, stop).ConfigureAwait(false); }
            catch (OperationCanceledException) { return outcome; }
            var left = remainingSeconds - (long)Math.Ceiling(started.Elapsed.TotalSeconds);
            if (left < 2) return outcome;
            var read = new CuaCommand { method = "tools/call", params_json = command.observe.params_json, permissions = command.permissions };
            // The server sends only reads here. Checked again locally, so this can never act.
            if (!CuaCommand.ReadOnly(read.method, Tool(read))) return outcome;
            using (var deadline = CancellationTokenSource.CreateLinkedTokenSource(stop))
            {
                deadline.CancelAfter(limit ?? TimeSpan.FromSeconds(CuaCommand.DeadlineSeconds(true, left)));
                try { outcome.Result.Observation = await client.Call(read, deadline.Token).ConfigureAwait(false); }
                catch (CuaPreferenceRefusal) { }
                catch (InvalidOperationException error) when (error.Message == "cua_parameters_invalid") { }
                catch (Exception) { outcome.DriverLost = true; }
            }
            return outcome;
        }

        private static async Task<CuaStepOutcome> Act(CuaMcpClient client, CuaCommand command, long remainingSeconds,
            CancellationToken stop, TimeSpan? limit)
        {
            var readOnly = CuaCommand.ReadOnly(command.method, Tool(command));
            using (var deadline = CancellationTokenSource.CreateLinkedTokenSource(stop))
            {
                deadline.CancelAfter(limit ?? TimeSpan.FromSeconds(CuaCommand.DeadlineSeconds(readOnly, remainingSeconds)));
                try
                {
                    var response = await client.Call(command, deadline.Token).ConfigureAwait(false);
                    return new CuaStepOutcome { Result = CuaResult.For(command, "returned", response) };
                }
                // Refused before anything was sent: the driver is untouched.
                catch (CuaPreferenceRefusal)
                { return new CuaStepOutcome { Result = CuaResult.For(command, "refused", reason: "tool_restriction") }; }
                catch (InvalidOperationException error) when (error.Message == "cua_parameters_invalid")
                { return new CuaStepOutcome { Result = CuaResult.For(command, "refused", reason: "cua_parameters_invalid") }; }
                catch (Exception error)
                {
                    // The call was sent and the client ended its driver. Stop and exit keep the
                    // existing rule for every call: the result is not delivered and nothing repeats.
                    if (readOnly && !stop.IsCancellationRequested)
                        return new CuaStepOutcome { DriverLost = true, Result = CuaResult.For(command, "refused",
                            reason: error is IOException && error.Message != null && error.Message.StartsWith("cua_", StringComparison.Ordinal)
                                ? error.Message : "cua_read_timeout") };
                    return new CuaStepOutcome { DriverLost = true, Result = CuaResult.For(command, "unknown", reason: "cua_interrupted") };
                }
            }
        }
    }
}

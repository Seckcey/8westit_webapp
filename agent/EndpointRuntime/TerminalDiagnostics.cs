using System;
using System.ComponentModel;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.Security;
using System.Security.Cryptography;

namespace EightWest.Endpoint
{
    public enum TerminalStage
    {
        Claim, ClaimSaved, StartSend, StartAccepted, ExecutorInit, ExecutorReady,
        InitialAuthority, ProcessStart, Execution, FinalReady, FinalSave, FinalAck, FinalRetire, Stop
    }
    public enum TerminalOutcome { Started, Succeeded, Failed, Running, Completed, Cancelled, Unknown, Other }

    // Only this fixed projection reaches a diagnostic sink. No grant, response,
    // exception object, command, output, path or arbitrary text crosses it.
    public sealed class TerminalDiagnostic
    {
        public string ActionId { get; }
        public TerminalStage Stage { get; }
        public TerminalOutcome Outcome { get; }
        public long ElapsedMilliseconds { get; }
        public string ErrorKind { get; }
        public int? HResult { get; }
        public int? NativeErrorCode { get; }
        public bool StartAccepted { get; }
        public bool InitialAuthorityAccepted { get; }
        public bool FinalSaved { get; }
        public bool FinalAcknowledged { get; }

        internal TerminalDiagnostic(string action, TerminalStage stage, TerminalOutcome outcome, long elapsed,
            Exception error, bool start, bool authority, bool saved, bool acknowledged)
        {
            ActionId = TerminalGrant.IsId(action) ? action : "unknown";
            Stage = stage; Outcome = outcome;
            ElapsedMilliseconds = Math.Min(int.MaxValue, Math.Max(0, elapsed));
            StartAccepted = start; InitialAuthorityAccepted = authority;
            FinalSaved = saved; FinalAcknowledged = acknowledged;
            ErrorKind = "none";
            if (error == null) return;
            HResult = error.HResult;
            ErrorKind = error is OperationCanceledException ? "cancelled"
                : error is UnauthorizedAccessException ? "access"
                : error is IOException ? "io"
                : error is Win32Exception ? "win32"
                : error is CryptographicException ? "crypto"
                : error is SecurityException ? "security"
                : error is ObjectDisposedException ? "disposed"
                : error is InvalidOperationException ? "invalid_state" : "other";
            // Storage wraps its numeric Windows failure in IOException. Only a
            // bounded inner walk for that code; never Message, StackTrace or type names.
            var inner = error;
            for (var count = 0; inner != null && count < 4; count++, inner = inner.InnerException)
                if (inner is Win32Exception native) { NativeErrorCode = native.NativeErrorCode; break; }
        }

        public string ToLogDetail()
        {
            string stage;
            switch (Stage)
            {
                case TerminalStage.Claim: stage = "claim"; break;
                case TerminalStage.ClaimSaved: stage = "claim_saved"; break;
                case TerminalStage.StartSend: stage = "start_send"; break;
                case TerminalStage.StartAccepted: stage = "start_accepted"; break;
                case TerminalStage.ExecutorInit: stage = "executor_init"; break;
                case TerminalStage.ExecutorReady: stage = "executor_ready"; break;
                case TerminalStage.InitialAuthority: stage = "initial_authority"; break;
                case TerminalStage.ProcessStart: stage = "process_start"; break;
                case TerminalStage.Execution: stage = "execution"; break;
                case TerminalStage.FinalReady: stage = "final_ready"; break;
                case TerminalStage.FinalSave: stage = "final_save"; break;
                case TerminalStage.FinalAck: stage = "final_ack"; break;
                case TerminalStage.FinalRetire: stage = "final_retire"; break;
                case TerminalStage.Stop: stage = "stop"; break;
                default: stage = "unknown"; break;
            }
            string outcome;
            switch (Outcome)
            {
                case TerminalOutcome.Started: outcome = "started"; break;
                case TerminalOutcome.Succeeded: outcome = "succeeded"; break;
                case TerminalOutcome.Failed: outcome = "failed"; break;
                case TerminalOutcome.Running: outcome = "running"; break;
                case TerminalOutcome.Completed: outcome = "completed"; break;
                case TerminalOutcome.Cancelled: outcome = "cancelled"; break;
                case TerminalOutcome.Unknown: outcome = "unknown"; break;
                default: outcome = "other"; break;
            }
            return "action=" + ActionId + " stage=" + stage + " outcome=" + outcome
                + " elapsed_ms=" + ElapsedMilliseconds.ToString(CultureInfo.InvariantCulture)
                + " error=" + ErrorKind + " hresult=" + (HResult.HasValue ? HResult.Value.ToString("X8", CultureInfo.InvariantCulture) : "none")
                + " win32=" + (NativeErrorCode.HasValue ? NativeErrorCode.Value.ToString(CultureInfo.InvariantCulture) : "none")
                + " start_accepted=" + (StartAccepted ? "1" : "0")
                + " initial_authority=" + (InitialAuthorityAccepted ? "1" : "0")
                + " final_saved=" + (FinalSaved ? "1" : "0") + " final_acknowledged=" + (FinalAcknowledged ? "1" : "0");
        }
    }

    // One trace belongs to one action. It is never serialized into the durable
    // receipt or used to decide execution, retry, recovery or cancellation.
    internal sealed class TerminalTrace
    {
        private readonly string action;
        private readonly Action<TerminalDiagnostic> sink;
        private readonly Stopwatch watch = Stopwatch.StartNew();
        private TerminalStage stage = TerminalStage.Claim;
        private bool failed, start, authority, saved, acknowledged;
        internal TerminalTrace(string action, Action<TerminalDiagnostic> sink)
        { this.action = action; this.sink = sink; }
        internal static TerminalOutcome State(string state)
        {
            switch (state)
            {
                case "running": return TerminalOutcome.Running;
                case "completed": return TerminalOutcome.Completed;
                case "cancelled": return TerminalOutcome.Cancelled;
                case "unknown": return TerminalOutcome.Unknown;
                default: return TerminalOutcome.Other;
            }
        }
        internal void Record(TerminalStage next, TerminalOutcome outcome)
        {
            stage = next; failed = false;
            if (next == TerminalStage.StartAccepted && outcome == TerminalOutcome.Succeeded) start = true;
            if (next == TerminalStage.InitialAuthority && outcome == TerminalOutcome.Succeeded) authority = true;
            if (next == TerminalStage.FinalSave && outcome == TerminalOutcome.Succeeded) saved = true;
            if (next == TerminalStage.FinalAck && outcome == TerminalOutcome.Completed) acknowledged = true;
            Emit(outcome, null);
        }
        internal void Failure(Exception error)
        {
            if (failed) return; // An executor exception may also pass through the peer catch.
            failed = true; Emit(TerminalOutcome.Failed, error);
        }
        internal void Executing() { stage = TerminalStage.Execution; failed = false; }
        private void Emit(TerminalOutcome outcome, Exception error)
        {
            if (sink == null) return;
            try { sink(new TerminalDiagnostic(action, stage, outcome, watch.ElapsedMilliseconds, error, start, authority, saved, acknowledged)); }
            catch { /* Diagnostics must not change the action or its truthful result. */ }
        }
    }
}

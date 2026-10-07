using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Text;
using System.Threading;
using System.Threading.Tasks;

namespace EightWest.Endpoint
{
    public sealed class TerminalReply
    {
        public string State, Effect;
        public bool ApprovalRequired;
        public TerminalGrant Grant;
        public TerminalInput Input;

        public static TerminalReply Parse(IDictionary<string, object> value, string operation, string context,
            string expectedSession, int elapsedMilliseconds)
        {
            var allowed = new[] { "ok", "state", "reason", "terminal", "server_unix_ms", "input" };
            if (value == null || value.Keys.Except(allowed).Any() || !value.TryGetValue("ok", out var ok) || !(ok is bool) || !(bool)ok
                || !value.TryGetValue("state", out var state) || !(state is string)) throw new InvalidOperationException("terminal_response_invalid");
            var reply = new TerminalReply { State = (string)state };
            if (value.TryGetValue("terminal", out var raw))
            {
                var frame = raw as IDictionary<string, object>;
                var keys = new[] { "contract", "payload_json", "fingerprint", "approval_required", "effect" };
                if (operation != "terminal_poll" || reply.State != "claimed" || frame == null || frame.Count != keys.Length || keys.Any(k => !frame.ContainsKey(k))
                    || frame["contract"] as string != TerminalExecution.Contract || !(frame["payload_json"] is string) || !(frame["fingerprint"] is string)
                    || !(frame["approval_required"] is bool) || !(frame["effect"] is string) || ((string)frame["effect"]).Length > 2000
                    || !value.TryGetValue("server_unix_ms", out var clock) || !(clock is long || clock is int)) throw new InvalidOperationException("terminal_response_invalid");
                reply.Grant = TerminalGrant.Parse((string)frame["payload_json"], (string)frame["fingerprint"], Convert.ToInt64(clock), elapsedMilliseconds);
                if (reply.Grant.execution_context != context || (expectedSession != null && reply.Grant.session_id != expectedSession))
                    throw new InvalidOperationException("terminal_peer_mismatch");
                reply.ApprovalRequired = (bool)frame["approval_required"]; reply.Effect = (string)frame["effect"];
            }
            else if (reply.State == "claimed") throw new InvalidOperationException("terminal_response_invalid");
            if (value.TryGetValue("input", out var input) && input != null)
            {
                var fields = input as IDictionary<string, object>;
                if (operation != "terminal_progress" || reply.State != "running" || fields == null || fields.Count != 3
                    || !fields.TryGetValue("sequence", out var seq) || !(seq is int || seq is long) || Convert.ToInt64(seq) < 1 || Convert.ToInt64(seq) > 120
                    || !fields.TryGetValue("write_id", out var id) || !TerminalGrant.IsId(id as string)
                    || !fields.TryGetValue("chars", out var chars) || !(chars is string) || Encoding.UTF8.GetByteCount((string)chars) > 16384)
                    throw new InvalidOperationException("terminal_input_contract");
                reply.Input = new TerminalInput { sequence = Convert.ToInt64(seq), write_id = (string)id, chars = (string)chars };
            }
            return reply;
        }
    }

    // Both Windows identities use this state machine. Only their authenticated
    // transport, storage root and human approval surface differ.
    public sealed class TerminalPeer : IDisposable
    {
        public static string InstalledRuntime => Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles), "8 West IT", "Agent", "Runtime", "codex.exe");
        private readonly string executable, storage;
        private readonly Func<string, object, CancellationToken, Task<TerminalReply>> send;
        private CancellationTokenSource active;
        private readonly object lifecycle = new object();
        private IDisposable image;
        private bool disposed;
        public TerminalGrant Current { get; private set; }
        public TerminalPeer(string executable, string storage, Func<string, object, CancellationToken, Task<TerminalReply>> send)
        { this.executable = executable; this.storage = storage; this.send = send; }
        public void Stop() { active?.Cancel(); }
        public void Dispose()
        {
            lock (lifecycle)
            {
                disposed = true; active?.Cancel(); image?.Dispose(); image = null;
            }
        }

        public async Task<string> RunOnce(Func<TerminalGrant, string, Task<bool>> approve, Action<TerminalGrant, string> changed,
            CancellationToken shutdown)
        {
            if (Current != null) throw new InvalidOperationException("terminal_peer_busy");
            // A valid pinned image must exist before any ready presence is sent.
            lock (lifecycle)
            {
                if (disposed) throw new ObjectDisposedException(nameof(TerminalPeer));
                if (image == null)
                {
                    try { image = CodexExecutionRuntime.LockVerifiedImage(executable); }
                    catch (Exception error) when (error is IOException || error is UnauthorizedAccessException || error is InvalidOperationException)
                    { return "unsupported"; }
                }
            }
            var claim = await send("terminal_poll", new { runtime = TerminalExecution.Runtime, tty_supported = CodexExecutionRuntime.SupportsTty }, shutdown);
            if (claim.Grant == null) return claim.State;
            var grant = claim.Grant; Current = grant;
            var dispatched = false;
            using (var cancellation = CancellationTokenSource.CreateLinkedTokenSource(shutdown))
            {
                lock (lifecycle)
                {
                    if (disposed) cancellation.Cancel();
                    active = cancellation;
                }
                cancellation.CancelAfter(grant.RemainingMilliseconds);
                try
                {
                    changed?.Invoke(grant, "claimed");
                    if (grant.tty && !CodexExecutionRuntime.SupportsTty) return "unsupported";
                    var approved = false;
                    if (claim.ApprovalRequired)
                    {
                        if (grant.execution_context == "system" || approve == null || !(approved = await approve(grant, claim.Effect)))
                            return "cancelled";
                    }
                    cancellation.Token.ThrowIfCancellationRequested(); grant.Validate();
                    TerminalStorage.PrivateDirectory(storage);
                    TerminalStorage.Claim(storage, grant);
                    var start = await send("terminal_start", new { action_id = grant.action_id, fingerprint = grant.fingerprint, approved,
                        tty_supported = CodexExecutionRuntime.SupportsTty }, cancellation.Token);
                    if (start.State != "running") throw new InvalidOperationException("terminal_start_refused");
                    dispatched = true;
                    changed?.Invoke(grant, "running");
                    var home = TerminalStorage.PrivateDirectory(Path.Combine(storage, "Runtime", grant.action_id));
                    var result = await Task.Run(() => new TerminalExecution(executable, home).Execute(grant, async (progress, token) =>
                    {
                        var reply = await send("terminal_progress", new { action_id = grant.action_id, fingerprint = grant.fingerprint, progress }, token);
                        return new TerminalControl { state = reply.State, input = reply.Input };
                    }, cancellation.Token), cancellation.Token);
                    // An immutable result may be delivered once after local Stop. This never
                    // repeats start/input; a lost receipt is an unknown outcome in the portal.
                    var final = await send("terminal_progress", new { action_id = grant.action_id, fingerprint = grant.fingerprint, progress = result }, shutdown);
                    changed?.Invoke(grant, final.State);
                    return final.State;
                }
                catch (Exception error) when (!(error is OutOfMemoryException) && !(error is StackOverflowException))
                {
                    changed?.Invoke(grant, dispatched ? "unknown" : "cancelled");
                    return dispatched ? "unknown" : "cancelled";
                }
                finally
                {
                    // Stop also settles claimed-but-not-started work. Completed actions are
                    // immutable, so this cannot replace a confirmed final result.
                    try { await send("terminal_stop", new { action_id = grant.action_id, fingerprint = grant.fingerprint }, shutdown); } catch { }
                    lock (lifecycle) { active = null; Current = null; }
                }
            }
        }
    }

    public static class TerminalStorage
    {
        public static string PrivateDirectory(string path)
        {
            if (!Path.IsPathRooted(path)) throw new InvalidOperationException("terminal_storage_invalid");
            var full = Path.GetFullPath(path);
            // Reject pre-existing redirections before creating any child, then check again.
            for (var item = new DirectoryInfo(full); item != null; item = item.Parent)
                if (item.Exists && (item.Attributes & FileAttributes.ReparsePoint) != 0) throw new InvalidOperationException("terminal_storage_invalid");
            var security = new DirectorySecurity(); security.SetAccessRuleProtection(true, false);
            using (var identity = WindowsIdentity.GetCurrent())
            {
                security.SetOwner(identity.User);
                security.AddAccessRule(new FileSystemAccessRule(identity.User, FileSystemRights.FullControl,
                    InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit, PropagationFlags.None, AccessControlType.Allow));
            }
            var directory = Directory.CreateDirectory(full, security);
            // Existing folders must have the same private ACL as newly created ones.
            directory.SetAccessControl(security);
            for (var item = directory; item != null; item = item.Parent)
                if ((item.Attributes & FileAttributes.ReparsePoint) != 0) throw new InvalidOperationException("terminal_storage_invalid");
            return full;
        }
        public static void Claim(string root, TerminalGrant grant)
        {
            grant.Validate();
            var folder = PrivateDirectory(Path.Combine(root, "Receipts"));
            using (var stream = new FileStream(Path.Combine(folder, grant.action_id + ".receipt"), FileMode.CreateNew,
                FileAccess.Write, FileShare.None, 4096, FileOptions.WriteThrough))
            {
                var bytes = Encoding.UTF8.GetBytes(grant.fingerprint + "\n" + grant.expires_at + "\n");
                stream.Write(bytes, 0, bytes.Length); stream.Flush(true);
            }
        }
    }
}

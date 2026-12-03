using Microsoft.Win32;
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Threading.Tasks;

namespace EightWest.Agent
{
    // One instruction, with ordered best-effort sends on dedicated threads. Only the background
    // callbacks touch the registry and network. Claim before sending, including on a refused POST.
    internal sealed class InstallFunnel
    {
        private const int StartBit = 1, ExchangeBit = 2, RustDeskBit = 4, ModuleBit = 8, CompleteBit = 16;
        // An early failed exchange can already have used its stage bit. A later acceptance still
        // permits the first good heartbeat to report completion, including after a service restart.
        private const int AcceptedBit = 32;
        private readonly string token, uid, origin;
        private readonly Func<string,int,int,bool> claim;
        private readonly Action<string,Dictionary<string,object>> send;
        private readonly object gate = new object();
        private readonly Stopwatch elapsed = Stopwatch.StartNew();
        private Task pending = Task.CompletedTask;
        private int queued, unanswered;

        internal InstallFunnel(string origin, string credential, string uid, Func<string,int,int,bool> claim,
            Action<string,Dictionary<string,object>> send)
        {
            token = EnrollToken.Parse(credential);
            this.origin = origin;
            this.uid = uid;
            this.claim = claim;
            this.send = send;
        }
        internal bool Matches(string portal, string credential, string device) => origin == portal && uid == device && token == credential;
        internal Task Pending { get { lock (gate) return pending; } }

        internal static readonly object RegistryGate = new object();

        internal static int? ClaimMask(string slot, object reported, string credential, int bit, int required)
        {
            if (!string.Equals(slot, credential, StringComparison.OrdinalIgnoreCase)
                || !(reported is int mask) || (mask & required) != required || (mask & bit) != 0) return null;
            return mask | bit;
        }

        internal static bool ClaimRegistry(string credential, int bit, int required)
        {
            lock (RegistryGate)
            using (var machine = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64))
            using (var key = machine.OpenSubKey(AgentRegistryAcl.KeyPath, writable: true))
            {
                if (key == null) return false;
                var mask = ClaimMask(key.GetValue("EnrollKey") as string, key.GetValue("InstallReported"), credential, bit, required);
                if (!mask.HasValue) return false;
                key.SetValue("InstallReported", mask.Value, RegistryValueKind.DWord);
                return true;
            }
        }

        // Called under gate. Never wait for earlier stages on an agent thread.
        private void Queue(int bit, Action work)
        {
            if (token == null || (queued & bit) != 0) return;
            queued |= bit;
            try { pending = pending.ContinueWith(_ => { try { work(); } catch { } }, System.Threading.CancellationToken.None, TaskContinuationOptions.LongRunning, TaskScheduler.Default); }
            catch { /* Optional telemetry cannot affect the service. */ }
        }
        private static int Milliseconds(long ms) => (int)Math.Max(0, Math.Min(86400000L, ms));

        private void Report(int bit, string stage, string status, int exit = 0, long duration = 0,
            int http = 0, string detail = null, long bytes = 0, int required = 0)
        {
            var at = Milliseconds(elapsed.ElapsedMilliseconds);
            lock (gate) Queue(bit, () =>
            {
                if (!claim(token, bit, required)) return;
                var body = new Dictionary<string,object> { ["v"] = 1, ["agent_uid"] = uid, ["stage"] = stage,
                    ["status"] = status, ["exit_code"] = exit };
                if (bit == StartBit) body["os_build"] = Math.Max(0, Math.Min(999999, Environment.OSVersion.Version.Build));
                if (bit == CompleteBit) body["elapsed_ms"] = at;
                if (bit == ModuleBit) body["bytes"] = Math.Min(2000000000L, Math.Max(0, bytes));
                if (bit == ExchangeBit) body["http_status"] = http;
                if (bit == ExchangeBit || bit == RustDeskBit || bit == ModuleBit) body["duration_ms"] = Milliseconds(duration);
                if (detail != null) body["detail"] = detail;
                send(token, body);
            });
        }

        internal void Start() => Report(StartBit,"agent_start","completed");
        internal void RustDesk(string status, int exit, long ms) => Report(RustDeskBit,"rustdesk_install",status,exit,ms);
        internal void Modules(bool ready, long bytes, long ms) => Report(ModuleBit,"module_fetch",ready ? "completed" : "failed",
            duration: ms, bytes: bytes, detail: ready ? null : "blocked");
        internal void Heartbeat() => Report(CompleteBit,"complete","completed",required: AcceptedBit);
        internal void Exchange(bool accepted, int http, long ms)
        {
            lock (gate)
            {
                if (accepted && (queued & AcceptedBit) == 0)
                {
                    queued &= ~CompleteBit;
                    Queue(AcceptedBit, () => claim(token, AcceptedBit, 0));
                }
                if (!accepted && http == 0 && ++unanswered < 3) return;
                var detail = accepted ? null : http == 0 ? "unreachable" : http == 410 ? "stopped"
                    : http == 429 ? "throttled" : http >= 500 ? "server" : "refused";
                Report(ExchangeBit,"enroll_exchange",accepted ? "completed" : "failed",duration: ms,http: http,detail: detail);
            }
        }
    }
}

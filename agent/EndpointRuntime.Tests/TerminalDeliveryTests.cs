using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.IO;
using System.Linq;
using System.Security.Cryptography;
using System.Text;
using System.Threading;
using System.Threading.Tasks;
using System.Web.Script.Serialization;
using EightWest.Endpoint;

internal static class TerminalDeliveryTests
{
    private static TerminalReply Ready() => new TerminalReply { State = "ready", DeliveryVersion = 1 };
    private static Task<TerminalReply> NoLegacy(string operation, object data, CancellationToken token)
        => throw new Exception("Versioned fixture unexpectedly used legacy transport: " + operation);
    private static TerminalReply Grant(object data, string wrongId = null, string command = "Write-Output 'unexecuted delivery fixture'", string directory = null)
    {
        var id = (string)((IDictionary<string, object>)data)["delivery_id"];
        var now = DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
        var payload = new JavaScriptSerializer().Serialize(new { action_id = Guid.NewGuid().ToString("N"), run_id = Guid.NewGuid().ToString("N"),
            session_id = Guid.NewGuid().ToString("N"), command, working_directory = directory,
            execution_context = "system", runtime = TerminalExecution.Runtime, tty = false, timeout_seconds = 60, expires_at = now / 1000 + 60 });
        string fingerprint;
        using (var sha = SHA256.Create()) fingerprint = BitConverter.ToString(sha.ComputeHash(Encoding.UTF8.GetBytes(TerminalExecution.Contract + "\n" + payload))).Replace("-", "").ToLowerInvariant();
        var grant = TerminalGrant.Parse(payload, fingerprint, now, 0);
        return new TerminalReply { State = "claimed", Grant = grant,
            Delivery = new TerminalDeliveryBinding { DeliveryId = wrongId ?? id, ActionId = grant.action_id, Fingerprint = grant.fingerprint } };
    }
    private static async Task<bool> Refused(Task<TerminalPeer.PreparedDelivery> task)
    {
        try { using (await task) { } return false; }
        catch (Exception error) when (error is OperationCanceledException || error is InvalidOperationException || error is TerminalDeliveryException || error is IOException) { return true; }
    }
    private static TaskCompletionSource<bool> Barrier() => new TaskCompletionSource<bool>(TaskCreationOptions.RunContinuationsAsynchronously);

    private static TerminalReply Bound(TerminalGrant grant, object data, string state = "claimed")
    {
        var id = (string)((IDictionary<string, object>)data)["delivery_id"];
        return new TerminalReply { State = state, Grant = state == "claimed" ? grant : null,
            Delivery = new TerminalDeliveryBinding { DeliveryId = id, ActionId = grant.action_id, Fingerprint = grant.fingerprint } };
    }

    internal static async Task RunContender(string executable, string store, string encoded)
    {
        var payload = Encoding.UTF8.GetString(Convert.FromBase64String(encoded)); string fingerprint;
        using (var sha = SHA256.Create()) fingerprint = BitConverter.ToString(sha.ComputeHash(Encoding.UTF8.GetBytes(TerminalExecution.Contract + "\n" + payload))).Replace("-", "").ToLowerInvariant();
        var grant = TerminalGrant.Parse(payload, fingerprint, DateTimeOffset.UtcNow.ToUnixTimeMilliseconds(), 0);
        var calls = 0;
        using (var peer = new TerminalPeer(executable, store, (operation, data, token) =>
        { calls++; throw new Exception("A receipt contender must never send Start, Stop or progress"); }, null,
            (operation, data, token) => Task.FromResult(operation == "terminal_delivery_capabilities" ? Ready() : Bound(grant, data))))
        {
            var result = await peer.RunOnce(null, null, CancellationToken.None);
            if (result != "cancelled" || calls != 0 || peer.ActiveCount != 0) throw new Exception("Cross-process receipt contender acquired authority");
        }
        Console.WriteLine("PASS separate-process receipt loser sent no Start/Stop/progress");
    }

    private static async Task Contender(string executable, string store, TerminalGrant grant)
    {
        var payload = new JavaScriptSerializer().Serialize(new { grant.action_id, grant.run_id, grant.session_id, grant.command,
            grant.working_directory, grant.execution_context, grant.runtime, grant.tty, grant.timeout_seconds, grant.expires_at });
        var encoded = Convert.ToBase64String(Encoding.UTF8.GetBytes(payload));
        using (var child = Process.Start(new ProcessStartInfo
        {
            FileName = System.Reflection.Assembly.GetExecutingAssembly().Location,
            Arguments = "--delivery-contender \"" + executable + "\" \"" + store + "\" " + encoded,
            UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true, RedirectStandardError = true
        }))
        {
            var output = child.StandardOutput.ReadToEndAsync(); var error = child.StandardError.ReadToEndAsync();
            if (!await Task.Run(() => child.WaitForExit(15000))) { child.Kill(); child.WaitForExit(); throw new Exception("Synthetic receipt child did not finish"); }
            var text = await output; var details = await error;
            if (child.ExitCode != 0 || !text.Contains("PASS separate-process receipt loser")) throw new Exception("Synthetic receipt child failed: " + text + details);
        }
    }

    // Runs only inside the existing disposable private-storage CI fixture. All
    // failure/race cases stop before executor initialization. The one success
    // case uses the real pinned runtime only in the actual SYSTEM CI lane.
    public static async Task RunStorage(Action<bool, string> check, string executable, string root, bool system)
    {
        {
            var store = Path.Combine(root, "delivery-process-contention");
            var grant = Grant(new Dictionary<string, object> { ["delivery_id"] = Guid.NewGuid().ToString("N") }).Grant;
            using (var lease = TerminalStorage.Open(store, grant.action_id))
            {
                lease.Claim(grant); await Contender(executable, store, grant);
                check(true, "separate Windows process cannot take a live directory/receipt owner or send Stop");
            }
            var receipt = Path.Combine(store, "Receipts", grant.action_id + ".receipt"); var before = File.ReadAllBytes(receipt);
            await Contender(executable, store, grant);
            check(File.ReadAllBytes(receipt).SequenceEqual(before), "separate Windows process cannot reuse or alter a released immutable receipt");
        }
        foreach (var scenario in new[] { "receipt", "partial_receipt", "stop_after_receipt", "lost_start", "wrong_start", "stop_before_ack" })
        {
            var store = Path.Combine(root, "delivery-" + scenario);
            var marker = Path.Combine(root, "delivery-effect-" + scenario);
            var grant = Grant(new Dictionary<string, object> { ["delivery_id"] = Guid.NewGuid().ToString("N") }, null,
                "[IO.File]::WriteAllText('" + marker.Replace("'", "''") + "','unexpected')", root).Grant;
            var receipt = Path.Combine(store, "Receipts", grant.action_id + ".receipt"); byte[] before = null;
            if (scenario == "receipt" || scenario == "partial_receipt")
            {
                using (var lease = TerminalStorage.Open(store, grant.action_id))
                {
                    if (scenario == "receipt") lease.Claim(grant);
                    else File.WriteAllBytes(receipt, new byte[] { 0x61, 0x62 });
                    before = File.ReadAllBytes(receipt);
                }
            }
            var starts = 0; var stops = 0; var events = new List<TerminalDiagnostic>(); TerminalPeer peer = null;
            using (peer = new TerminalPeer(executable, store, (operation, data, token) =>
            {
                if (operation == "terminal_start")
                {
                    starts++;
                    if (scenario == "lost_start") throw new IOException("synthetic lost acknowledgment");
                    var reply = Bound(grant, data, "running");
                    if (scenario == "wrong_start") reply.Delivery.DeliveryId = Guid.NewGuid().ToString("N");
                    if (scenario == "stop_before_ack") peer.Stop();
                    return Task.FromResult(reply);
                }
                if (operation == "terminal_stop") { stops++; return Task.FromResult(Bound(grant, data, "stopped")); }
                throw new Exception("Unexpected execution/progress in ownership fixture");
            }, item =>
            {
                events.Add(item);
                if (scenario == "stop_after_receipt" && item.Stage == TerminalStage.ClaimSaved) peer.Stop();
            }, (operation, data, token) => Task.FromResult(operation == "terminal_delivery_capabilities" ? Ready() : Bound(grant, data))))
            {
                var state = await peer.RunOnce(null, null, CancellationToken.None);
                var attempted = scenario == "lost_start" || scenario == "wrong_start" || scenario == "stop_before_ack";
                check(state == (attempted ? "unknown" : "cancelled") && starts == (attempted ? 1 : 0)
                    && stops == (scenario == "stop_before_ack" ? 1 : 0) && peer.ActiveCount == 0 && peer.PendingDeliveryCount == 0
                    && !events.Any(e => e.Stage == TerminalStage.ExecutorInit) && !File.Exists(marker),
                    scenario + " preserves receipt/Start ownership and never initializes an executor");
                if (before != null) check(File.ReadAllBytes(receipt).SequenceEqual(before), scenario + " remains byte-for-byte unchanged");
            }
        }
        foreach (var sameRoot in new[] { true, false })
        {
            var prefix = Path.Combine(root, sameRoot ? "delivery-shared-root" : "delivery-distinct-roots");
            var grant = Grant(new Dictionary<string, object> { ["delivery_id"] = Guid.NewGuid().ToString("N") }).Grant;
            var admitted = Barrier(); var acknowledgment = new TaskCompletionSource<TerminalReply>(TaskCreationOptions.RunContinuationsAsynchronously);
            object winnerData = null; var winnerStarts = 0; var loserStarts = 0; var winnerStops = 0; var loserStops = 0;
            Func<string, object, CancellationToken, Task<TerminalReply>> poll = (operation, data, token)
                => Task.FromResult(operation == "terminal_delivery_capabilities" ? Ready() : Bound(grant, data));
            using (var winner = new TerminalPeer(executable, prefix, (operation, data, token) =>
            {
                if (operation == "terminal_start") { winnerStarts++; winnerData = data; admitted.TrySetResult(true); return acknowledgment.Task; }
                if (operation == "terminal_stop") { winnerStops++; return Task.FromResult(Bound(grant, data, "stopped")); }
                throw new Exception("Unexpected winner execution");
            }, null, poll))
            using (var loser = new TerminalPeer(executable, sameRoot ? prefix : prefix + "-loser", (operation, data, token) =>
            {
                if (operation == "terminal_start") { loserStarts++; return Task.FromResult(Bound(grant, data, "refused")); }
                if (operation == "terminal_stop") loserStops++;
                throw new Exception("Unexpected loser command");
            }, null, poll))
            {
                var winning = winner.RunOnce(null, null, CancellationToken.None); await admitted.Task;
                var losing = await loser.RunOnce(null, null, CancellationToken.None);
                check(losing == (sameRoot ? "cancelled" : "unknown") && loserStarts == (sameRoot ? 0 : 1) && loserStops == 0
                    && winner.ActiveCount == 1 && loser.ActiveCount == 0,
                    (sameRoot ? "shared" : "separate") + " storage contender cannot Stop or remove the admitted owner's claim");
                winner.Stop(); acknowledgment.SetResult(Bound(grant, winnerData, "running"));
                check(await winning == "unknown" && winnerStarts == 1 && winnerStops == 1 && winner.ActiveCount == 0,
                    "only the matching acknowledged owner performs bounded Stop after local cancellation");
            }
        }
        if (system) foreach (var retry in new[] { false, true })
        {
            var grant = Grant(new Dictionary<string, object> { ["delivery_id"] = Guid.NewGuid().ToString("N") }, null,
                "Write-Output 'versioned-system-success'", root).Grant;
            var starts = 0; var stops = 0; var finals = 0; var events = new List<TerminalDiagnostic>(); var ids = new List<string>();
            var store = Path.Combine(root, retry ? "delivery-system-retried-success" : "delivery-system-success");
            using (var peer = new TerminalPeer(executable, store, (operation, data, token) =>
            {
                if (operation == "terminal_start") { starts++; return Task.FromResult(Bound(grant, data, "running")); }
                if (operation == "terminal_stop") { stops++; return Task.FromResult(Bound(grant, data, "stopped")); }
                var progress = (TerminalProgress)((IDictionary<string, object>)data)["progress"];
                if (progress.state == "completed") { finals++; check(progress.exit_code == 0 && progress.stdout.Contains("versioned-system-success"), "actual SYSTEM versioned execution returns its original result"); }
                return Task.FromResult(Bound(grant, data, progress.state));
            }, events.Add, (operation, data, token) =>
            {
                if (operation == "terminal_delivery_capabilities") return Task.FromResult(Ready());
                ids.Add((string)((IDictionary<string, object>)data)["delivery_id"]);
                if (retry && ids.Count == 1) throw new TerminalDeliveryException(TerminalDeliveryFailure.Timeout);
                return Task.FromResult(Bound(grant, data));
            }))
            {
                check(await peer.RunOnce(null, null, CancellationToken.None) == "completed" && starts == 1 && stops == 1 && finals == 1
                    && ids.Count == (retry ? 2 : 1) && ids.Distinct().Count() == 1
                    && events.Count(e => e.Stage == TerminalStage.ExecutorInit) == 1 && peer.ActiveCount == 0
                    && Directory.GetFiles(Path.Combine(store, "Receipts"), "*.receipt").Length == 1,
                    "actual SYSTEM " + (retry ? "retried" : "initial") + " claim creates one receipt/Start/executor after matching acknowledgment");
            }
        }
    }

    public static async Task RunPure(Action<bool, string> check)
    {
        TerminalDeliveryParserTests.Run(check);
        {
            TerminalGrant fixedGrant = null;
            using (var peer = new TerminalPeer("", "", NoLegacy, (operation, data, token) =>
            {
                if (operation == "terminal_delivery_capabilities") return Task.FromResult(Ready());
                if (fixedGrant == null) fixedGrant = Grant(data).Grant;
                return Task.FromResult(Bound(fixedGrant, data));
            }, (milliseconds, token) => Task.CompletedTask))
            using (var first = await peer.PollSystemDelivery(CancellationToken.None, 0))
            {
                using (var duplicate = await peer.PollSystemDelivery(CancellationToken.None, 0))
                    check(duplicate.Reply.State == "busy" && duplicate.Reply.Grant == null, "duplicate active action never acquires another execution owner");
                check(peer.ActiveCount == 1 && !first.Owner.IsCancellationRequested, "losing duplicate cleanup preserves the original owner's active entry");
            }
        }
        foreach (var failure in new[] { TerminalDeliveryFailure.HttpRejected, TerminalDeliveryFailure.InvalidResponse, TerminalDeliveryFailure.Cancelled })
        {
            var polls = 0; var delays = 0;
            using (var peer = new TerminalPeer("", "", NoLegacy, (operation, data, token) =>
            {
                if (operation == "terminal_delivery_capabilities") return Task.FromResult(Ready());
                polls++; throw new TerminalDeliveryException(failure);
            }, (milliseconds, token) => { delays++; return Task.CompletedTask; }))
                check(await Refused(peer.PollSystemDelivery(CancellationToken.None, 0)) && polls == 1 && delays == 0
                    && peer.PendingDeliveryCount == 0 && peer.ActiveCount == 0, failure + " never admits another poll or execution owner");
        }
        {
            var polls = 0;
            using (var peer = new TerminalPeer("", "", NoLegacy, (operation, data, token) =>
            {
                if (operation == "terminal_delivery_capabilities") return Task.FromResult(Ready());
                polls++; throw new IOException("unclassified fixture failure");
            }, (milliseconds, token) => throw new Exception("Unclassified failure entered delay")))
                check(await Refused(peer.PollSystemDelivery(CancellationToken.None, 0)) && polls == 1,"generic IOException is not a classified delivery retry");
        }
        foreach (var failure in new[] { TerminalDeliveryFailure.Timeout, TerminalDeliveryFailure.Transport })
        {
            var ids = new List<string>(); var phases = new List<int>(); var delays = new List<int>();
            using (var peer = new TerminalPeer("", "", NoLegacy, (operation, data, token) =>
            {
                if (operation == "terminal_delivery_capabilities") return Task.FromResult(Ready());
                var request = (IDictionary<string, object>)data; ids.Add((string)request["delivery_id"]); phases.Add((int)request["delivery_attempt"]);
                if (phases.Count == 1) throw new TerminalDeliveryException(failure);
                return Task.FromResult(new TerminalReply { State = "idle" });
            }, (milliseconds, token) => { delays.Add(milliseconds); return Task.CompletedTask; }))
            {
                using (var reply = await peer.PollSystemDelivery(CancellationToken.None, 0))
                    check(reply.Reply.Grant == null && reply.Reply.State == "idle" && ids.Count == 2 && ids[0] == ids[1]
                        && phases.SequenceEqual(new[] { 1, 2 }) && delays.SequenceEqual(new[] { 2000 }), failure + " permits exactly one same-ID phase-two poll after the fixed delay");
                using (await peer.PollSystemDelivery(CancellationToken.None, 0)) { }
                check(ids[2] != ids[0] && phases[2] == 1 && peer.PendingDeliveryCount == 0,"later work retires the old delivery ID and starts a fresh attempt");
            }
        }
        {
            var polls = 0;
            using (var peer = new TerminalPeer("", "", NoLegacy, (operation, data, token) =>
            {
                if (operation == "terminal_delivery_capabilities") return Task.FromResult(Ready());
                polls++; throw new TerminalDeliveryException(TerminalDeliveryFailure.Transport);
            }, (milliseconds, token) => Task.CompletedTask))
                check(await Refused(peer.PollSystemDelivery(CancellationToken.None, 0)) && polls == 2 && peer.PendingDeliveryCount == 0,
                    "second transport loss cannot create a third poll");
        }
        {
            var calls = 0;
            using (var peer = new TerminalPeer("", "", NoLegacy, (operation, data, token) =>
            { calls++; throw new TerminalDeliveryException(TerminalDeliveryFailure.Transport); }, (milliseconds, token) => Task.CompletedTask))
                check(await Refused(peer.PollSystemDelivery(CancellationToken.None, 0)) && calls == 1,"failed capability probe cannot select legacy or start a claim");
        }
        {
            var legacy = 0;
            using (var peer = new TerminalPeer("", "", (operation, data, token) =>
            {
                legacy++; var fields = new JavaScriptSerializer().Deserialize<Dictionary<string, object>>(new JavaScriptSerializer().Serialize(data));
                check(operation == "terminal_poll" && fields.Count == 3 && !fields.ContainsKey("delivery_id"),"explicit unsupported probe preserves the legacy poll shape");
                return Task.FromResult(new TerminalReply { State = "idle" });
            }, (operation, data, token) => Task.FromResult(new TerminalReply { State = "unsupported" }), (milliseconds, token) => Task.CompletedTask))
            { using (await peer.PollSystemDelivery(CancellationToken.None, 0)) { } check(legacy == 1,"unsupported capability selects only one legacy claim"); }
        }
        foreach (var boundary in new[] { "probe", "before_delay", "during_delay", "after_second_admission", "dispose" })
        {
            var firstReturned = Barrier(); var releaseDelay = Barrier(); var admitted = Barrier();
            var response = new TaskCompletionSource<TerminalReply>(TaskCreationOptions.RunContinuationsAsynchronously);
            var polls = 0; var delays = 0; object lastRequest = null; TerminalPeer peer = null;
            using (peer = new TerminalPeer("", "", NoLegacy, (operation, data, token) =>
            {
                if (operation == "terminal_delivery_capabilities")
                { if (boundary == "probe") peer.Stop(); return Task.FromResult(Ready()); }
                polls++; lastRequest = data;
                if (boundary == "dispose") { admitted.TrySetResult(true); return response.Task; }
                if (polls == 1)
                { if (boundary == "before_delay") peer.Stop(); firstReturned.TrySetResult(true); throw new TerminalDeliveryException(TerminalDeliveryFailure.Timeout); }
                admitted.TrySetResult(true); return response.Task;
            }, (milliseconds, token) => { delays++; return boundary == "during_delay" ? releaseDelay.Task : Task.CompletedTask; }))
            {
                var run = peer.PollSystemDelivery(CancellationToken.None, 0);
                if (boundary == "during_delay") { await firstReturned.Task; peer.Stop(); releaseDelay.TrySetResult(true); }
                if (boundary == "after_second_admission" || boundary == "dispose")
                { await admitted.Task; if (boundary == "dispose") peer.Dispose(); else peer.Stop(); response.SetResult(Grant(lastRequest)); }
                check(await Refused(run) && peer.PendingDeliveryCount == 0 && peer.ActiveCount == 0
                    && (boundary == "probe" ? polls == 0 : boundary == "after_second_admission" ? polls == 2 : polls == 1),
                    "Stop/Dispose at " + boundary + " cannot accept a late grant or resume a stopped attempt");
                if (boundary == "before_delay") check(delays == 0,"Stop before retry delay does not even admit the delay");
                if (boundary == "during_delay") check(polls == 1,"a nonconforming delay completion after Stop cannot admit phase two");
            }
        }
        {
            using (var peer = new TerminalPeer("", "", NoLegacy, (operation, data, token) => Task.FromResult(operation == "terminal_delivery_capabilities" ? Ready() : Grant(data, Guid.NewGuid().ToString("N"))),
                (milliseconds, token) => Task.CompletedTask))
                check(await Refused(peer.PollSystemDelivery(CancellationToken.None, 0)) && peer.ActiveCount == 0,"wrong delivery echo is rejected before ownership handoff");
        }
        {
            using (var peer = new TerminalPeer("", "", NoLegacy, (operation, data, token) => Task.FromResult(operation == "terminal_delivery_capabilities" ? Ready() : Grant(data)),
                (milliseconds, token) => Task.CompletedTask))
            {
                using (var prepared = await peer.PollSystemDelivery(CancellationToken.None, 0))
                {
                    check(peer.PendingDeliveryCount == 0 && peer.ActiveCount == 1,"accepted grant transfers pending owner atomically into the active map");
                    peer.Stop(); check(prepared.Owner.IsCancellationRequested,"Stop cancels the same owner after pending-to-active handoff");
                }
                check(peer.ActiveCount == 0,"abandoned prepared claim removes only its own active entry");
            }
        }
        {
            using (var peer = new TerminalPeer("", "", NoLegacy, async (operation, data, token) =>
            {
                if (operation == "terminal_delivery_capabilities") return Ready();
                await Task.Delay(8100); return Grant(data); // Deliberately ignores cancellation.
            }, (milliseconds, token) => Task.CompletedTask))
                check(await Refused(peer.PollSystemDelivery(CancellationToken.None, 0)) && peer.ActiveCount == 0,
                    "late transport completion cannot extend the eight-second monotonic acceptance window");
        }
    }
}

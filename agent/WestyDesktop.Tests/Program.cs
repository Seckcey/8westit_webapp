using System;
using System.Collections.Generic;
using System.Linq;
using System.Threading;
using System.Threading.Tasks;
using EightWest.Desktop;

internal static class Program
{
    private static int assertions;
    private const long Now = 1800000000;
    private static string Id(char c) => new string(c, 32);
    private static void Check(bool value, string name)
    { assertions++; if (!value) throw new Exception(name); }
    private static DesktopGrant Grant() => new DesktopGrant { contract = DesktopContract.Version,
        session_id = Id('a'), task_id = Id('b'), conversation_id = Id('c'), epoch = Id('d'),
        origin_channel = "portal", subject = "t2u3", display_name = "Test user", device_name = "Synthetic PC",
        intent = "Find the help page", expires_at = Now + 300, allowed_origins = new[] { "https://example.com" } };
    private static DesktopObservation Observation() => new DesktopObservation { observation_id = Id('e'),
        observed_at = Now, window = "123", process_id = 45, width = 100, height = 100, dpi = 96,
        available = true, browser_origin = "https://example.com" };
    private static DesktopAction Action() => new DesktopAction { contract = DesktopContract.Version,
        action_id = Id('f'), session_id = Id('a'), task_id = Id('b'), epoch = Id('d'), observation_id = Id('e'),
        expires_at = Now + 20, kind = "click", window = "123", process_id = 45, x = 20, y = 30,
        effect = "Open the help navigation" };
    private static SessionGate Started()
    { var gate = new SessionGate(); gate.StartFromHumanConsent(Grant(), "123", 45, Now); return gate; }
    private static void Refuses(Action<DesktopAction, DesktopObservation> change, string reason)
    { var gate = Started(); var action = Action(); var observed = Observation(); change(action, observed);
      Check(gate.Validate(action, observed, Now, false) == reason, reason); }

    private static async Task Main()
    {
        Check(CompanionLaunch.TryParse(Array.Empty<string>(), out var show) && show, "manual EXE launch opens chat");
        Check(CompanionLaunch.TryParse(new[] { "--show" }, out show) && show, "Start menu opens chat");
        Check(CompanionLaunch.TryParse(new[] { "--background" }, out show) && !show, "logon stays in tray");
        Check(!CompanionLaunch.TryParse(new[] { "--show", "https://evil.example" }, out show), "launch cannot carry an external target");
        Check(!CompanionLaunch.TryParse(new[] { "--approve" }, out show), "launch cannot carry approval");
        Check(!CompanionLaunch.TryParse(new[] { "--background", "--show" }, out show), "ambiguous launch refused");
        Check(!CompanionLaunch.TryParse(null, out show), "invalid launch refused");
        Check(CompanionLaunch.ConnectionMessage("revoked").Contains("no longer authorized"), "revocation stays explicit");
        Check(CompanionLaunch.ConnectionMessage("pairing_expired").Contains("expired"), "expired pairing is reconnectable");
        Check(CompanionLaunch.ConnectionMessage("peer_signature").Contains("could not verify"), "failed local trust never suggests proceeding");
        Check(!CompanionLaunch.ConnectionMessage("private bearer-value").Contains("bearer-value"), "untrusted transport exception is not displayed");
        Check(CompanionLaunch.ConnectionMessage("pairing_identity_unavailable").Contains("Windows sign-in"), "local identity failure is distinct from network advice");
        Check(CompanionLaunch.ConnectionMessage("pairing_agent_unavailable").Contains("service is unavailable"), "agent readiness failure is explicit");
        Check(CompanionLaunch.ConnectionMessage("pairing_unavailable").Contains("did not complete"), "silent broker close identifies incomplete local exchange");
        Check(CompanionLaunch.ConnectionMessage("pairing_backend_unavailable").Contains("server"), "backend failure identifies service-to-server connection");
        Check(CompanionLaunch.ConnectionMessage("pairing_timeout").Contains("will not repeat"), "timed out pairing does not imply replay");
        Check(DesktopContract.IsId(Id('a')), "canonical id");
        foreach (var bad in new[] { Id('a') + "\n", "\n" + Id('a'), Id('a').ToUpperInvariant(), Id('a') + "0", "", null })
            Check(!DesktopContract.IsId(bad), "strict id rejection");
        foreach (var origin in new[] { "https://example.com", "https://a.example.com" })
            Check(DesktopContract.IsHttpsOrigin(origin), "canonical origin");
        foreach (var origin in new[] { "https://example.com/", "https://example.com/a", "https://user@example.com",
            "http://example.com", "https://localhost", "https://127.0.0.1", "https://example.com:8443", "javascript:alert(1)" })
            Check(!DesktopContract.IsHttpsOrigin(origin), "origin rejection");
        var grant = Grant(); grant.subject += "\n"; Check(!grant.Valid(Now), "strict subject");
        foreach (var url in new[] { "https://safeharbor.8westit.com/portal/desktop_authorize.php?id=1",
            "https://safeharbor.8westit.com/portal/", "https://safeharbor.8westit.com/portal/device_help.php",
            "https://safeharbor.8westit.com/docs/../portal/desktop.php", "https://safeharbor.8westit.com/portal%2Fdesktop.php",
            "https://safeharbor.8westit.com//portal//desktop.php", "https://support.8westit.com/automation_approvals.php",
            "https://safeharbor.8westit.com/portal/ticket.php?id=5",
            "https://support.8westit.com/westy_diag.php/extra", "https://support.8westit.com/%77esty_queue.php" })
            Check(DesktopContract.IsControllerUrl(url), "controller route protected");
        foreach (var url in new[] { "https://example.com/portal/desktop.php", "https://safeharbor.8westit.com/docs/help",
            "https://support.8westit.com/download.php", "https://support.8westit.com/docs/westy_diag.php" })
            Check(!DesktopContract.IsControllerUrl(url), "other browser routes remain usable");
        var controllerAction = Action(); controllerAction.kind = "navigate"; controllerAction.x = controllerAction.y = 0;
        controllerAction.url = "https://safeharbor.8westit.com/portal/desktop_authorize.php";
        var controllerGate = Started();
        Check(controllerGate.Claim(controllerAction, Observation(), Now, false) == "controller_surface", "controller navigation cannot claim input");
        controllerGate.ApproveFromHuman(controllerAction);
        Check(controllerGate.Claim(controllerAction, Observation(), Now, true) == "controller_surface", "human review cannot delegate controller authority to model");
        Check(controllerGate.Claim(controllerAction, Observation(), Now, false) == "controller_surface", "replayed controller request remains refused");
        grant = Grant(); grant.expires_at = Now + 901; Check(!grant.Valid(Now), "bounded session");
        var dormant = new SessionGate(); Check(!dormant.CanObserve(Now), "no passive capture");
        Check(dormant.Validate(Action(), Observation(), Now, false) == "inactive", "remote action cannot activate");
        var gate = Started(); Check(gate.CanObserve(Now), "human consent activates");
        Check(gate.Validate(Action(), Observation(), Now, false) == null, "benign action admitted");
        Refuses((a, o) => a.task_id = Id('1'), "session_mismatch");
        Refuses((a, o) => a.session_id = Id('1'), "session_mismatch");
        Refuses((a, o) => a.epoch = Id('1'), "session_mismatch");
        Refuses((a, o) => a.action_id += "\n", "session_mismatch");
        Refuses((a, o) => a.expires_at = Now, "action_expired");
        Refuses((a, o) => a.expires_at = Now + 31, "action_expired");
        Refuses((a, o) => o.observed_at = Now - 16, "observation_stale");
        Refuses((a, o) => o.observed_at = Now + 1, "observation_stale");
        Refuses((a, o) => a.observation_id = Id('1'), "observation_stale");
        Refuses((a, o) => o.available = false, "observation_unavailable");
        Refuses((a, o) => o.sensitive = true, "observation_unavailable");
        Refuses((a, o) => a.window = "999", "target_changed");
        Refuses((a, o) => o.process_id = 99, "target_changed");
        Refuses((a, o) => a.kind = "shell", "unsupported_action");
        Refuses((a, o) => a.x = -1, "outside_target");
        Refuses((a, o) => a.x = 100, "outside_target");
        Refuses((a, o) => a.y = 100, "outside_target");
        Refuses((a, o) => { a.kind = "scroll"; a.amount = int.MinValue; }, "invalid_scroll");
        Refuses((a, o) => { a.kind = "type"; a.x = a.y = 0; a.text = new string('x', 2001); }, "invalid_text");
        Refuses((a, o) => { a.kind = "type"; a.x = a.y = 0; a.text = "x\0y"; }, "invalid_text");
        Refuses((a, o) => { a.kind = "key"; a.x = a.y = 0; a.key = "WIN+R"; }, "unsupported_key");
        Refuses((a, o) => { a.kind = "key"; a.x = a.y = 0; a.key = "CTRL+V"; }, "unsupported_key");
        Refuses((a, o) => o.browser_origin = "", "browser_origin_unavailable");
        Refuses((a, o) => o.browser_origin = "https://example.com.evil.test", "browser_origin_unavailable");
        Refuses((a, o) => { a.kind = "navigate"; a.x = a.y = 0; a.url = "javascript:alert(1)"; }, "navigation_not_allowed");
        Refuses((a, o) => { a.kind = "navigate"; a.x = a.y = 0; a.url = "https://other.example.com"; }, "navigation_not_allowed");
        var dangerous = Action();
        Check(gate.Validate(dangerous, Observation(), Now, true) == "human_approval_required", "dangerous gate");
        dangerous.approval_fingerprint = dangerous.Fingerprint();
        Check(gate.Validate(dangerous, Observation(), Now, true) == "human_approval_required", "remote fingerprint is not consent");
        gate.BeginHumanReview();
        Check(!gate.CanObserve(Now), "review pauses capture");
        Check(!gate.InjectIfActive(Id('d'), Now, () => throw new Exception("must not run")), "review pauses input");
        gate.ApproveFromHuman(dangerous); gate.EndHumanReview();
        Check(gate.Validate(dangerous, Observation(), Now + 16, true) == "observation_stale", "ordinary approval delay cannot authorize stale observation");
        Check(gate.Validate(dangerous, Observation(), Now + 21, true) == "action_expired", "delayed approval cannot extend action expiry");
        Check(gate.Validate(dangerous, Observation(), Now, true) == null, "exact native approval");
        dangerous.action_id = Id('2');
        Check(gate.Validate(dangerous, Observation(), Now, true) == "human_approval_required", "new action cannot reuse approval");
        dangerous.action_id = Id('f'); dangerous.expires_at++;
        Check(gate.Validate(dangerous, Observation(), Now, true) == "human_approval_required", "cannot extend approval");
        dangerous.expires_at--; dangerous.x++;
        Check(gate.Validate(dangerous, Observation(), Now, true) == "human_approval_required", "cannot change target under approval");
        dangerous.x--;
        Check(gate.Claim(dangerous, Observation(), Now, true) == null, "durable intent claim before OS input");
        Check(gate.Claim(dangerous, Observation(), Now, true) == "action_already_claimed", "unknown input cannot replay");
        gate.Stop("portal_stop"); Check(!gate.CanObserve(Now), "portal stop stops capture");
        Check(!gate.InjectIfActive(Id('d'), Now, () => throw new Exception("must not run")), "portal stop stops input");
        gate = Started(); gate.Stop("native_stop"); Check(!gate.CanObserve(Now), "native stop same gate");
        gate = Started();
        var injected = 0;
        Check(gate.InjectIfActive(Id('d'), Now, () => injected++), "current epoch input");
        gate.Stop("connection_lost");
        Check(!gate.InjectIfActive(Id('d'), Now, () => injected++), "disconnect revokes old epoch");
        var nextGrant = Grant(); nextGrant.epoch = Id('3');
        gate.StartFromHumanConsent(nextGrant, "123", 45, Now);
        Check(!gate.InjectIfActive(Id('d'), Now, () => injected++), "reconnect cannot revive queued input");
        Check(injected == 1, "no duplicated execution");
        var print = Action(); print.text = "é💻";
        var digest = print.Fingerprint();
        Check(digest == "ea3b7b1d2d4c7b1a94bfa3ab74419cb25a89471ab48b17f6b6e45685facc8268", "cross-language Unicode fixture");
        print.text = ""; var empty = print.Fingerprint(); print.text = null;
        Check(empty != print.Fingerprint(), "null differs from empty");
        print.text = "\ud800"; var rejected = false;
        try { print.Fingerprint(); } catch (System.Text.EncoderFallbackException) { rejected = true; }
        Check(rejected, "invalid Unicode refused");
        var supplied = Grant(); gate = new SessionGate(); gate.StartFromHumanConsent(supplied,"123",45,Now);
        supplied.epoch = Id('9'); supplied.allowed_origins[0] = "https://evil.example";
        Check(gate.Grant.epoch == Id('d') && gate.Grant.allowed_origins[0] == "https://example.com", "consent snapshots input");
        var exposed = gate.Grant; exposed.expires_at = Now; exposed.allowed_origins[0] = "https://evil.example";
        Check(gate.CanObserve(Now) && gate.Grant.allowed_origins[0] == "https://example.com", "consent snapshots output");
        Refuses((a,o)=>a.text="hidden payload", "invalid_action");
        Refuses((a,o)=>a.amount=1, "invalid_action");
        var wire = typeof(DesktopAction).GetProperties().ToDictionary(p => p.Name, p => p.GetValue(Action()));
        Check(WireValidation.Action(wire), "exact wire types accepted");
        wire["x"] = "20"; Check(!WireValidation.Action(wire), "numeric wire string refused");
        wire["x"] = 20.0; Check(!WireValidation.Action(wire), "wire float refused");
        wire["x"] = 20; wire["tenant_id"] = 7; Check(!WireValidation.Action(wire), "extra wire scope refused");
        var lease = new Dictionary<string, object> { ["ok"] = true, ["state"] = "active", ["task_id"] = Id('b'), ["epoch"] = Id('d') };
        Check(WireValidation.Reply(lease), "lease carries exact task and epoch");
        lease["epoch"] = 12; Check(!WireValidation.Reply(lease), "numeric lease epoch refused");
        // A Stop waits only for the current individual OS injection, then every
        // subsequent event must be refused even if the caller holds its old epoch.
        gate = Started(); var entered = new ManualResetEventSlim(); var release = new ManualResetEventSlim();
        var execution = Task.Run(() => gate.InjectIfActive(Id('d'), Now, () => { entered.Set(); release.Wait(); }));
        entered.Wait(); var stop = Task.Run(() => gate.Stop("native_stop")); release.Set();
        await Task.WhenAll(execution, stop);
        Check(!gate.InjectIfActive(Id('d'), Now, () => throw new Exception("late input")), "atomic stop fence");
        Console.WriteLine("PASS " + assertions + " desktop contract assertions");
        Console.WriteLine("Unicode fingerprint fixture: " + digest);
    }
}

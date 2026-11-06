using System;
using System.Collections.Generic;
using System.Linq;
using System.Security.Cryptography;
using System.Text;
using System.Web.Script.Serialization;
using EightWest.Endpoint;

internal static class TerminalDeliveryParserTests
{
    internal static void Run(Action<bool, string> check)
    {
        var json = new JavaScriptSerializer();
        var id = Guid.NewGuid().ToString("N"); var action = Guid.NewGuid().ToString("N");
        var now = DateTimeOffset.UtcNow.ToUnixTimeMilliseconds();
        var payload = json.Serialize(new { action_id = action, run_id = Guid.NewGuid().ToString("N"), session_id = Guid.NewGuid().ToString("N"),
            command = "Write-Output 'parser fixture'", working_directory = (string)null, execution_context = "system",
            runtime = TerminalExecution.Runtime, tty = false, timeout_seconds = 60, expires_at = now / 1000 + 60 });
        string hash; using (var sha = SHA256.Create()) hash = BitConverter.ToString(sha.ComputeHash(Encoding.UTF8.GetBytes(TerminalExecution.Contract + "\n" + payload))).Replace("-", "").ToLowerInvariant();
        Func<Dictionary<string, object>> response = () => new Dictionary<string, object>
        {
            ["ok"] = true, ["state"] = "claimed", ["server_unix_ms"] = now,
            ["terminal"] = new Dictionary<string, object> { ["contract"] = TerminalExecution.Contract, ["payload_json"] = payload,
                ["fingerprint"] = hash, ["approval_required"] = false, ["effect"] = "synthetic" },
            ["delivery"] = new Dictionary<string, object> { ["version"] = 1, ["delivery_id"] = id, ["action_id"] = action, ["fingerprint"] = hash }
        };
        Func<Dictionary<string, object>, string, string, string, bool> rejected = (value, operation, context, expectedId) =>
        { try { TerminalReply.Parse(value, operation, context, null, 0, expectedId); return false; } catch (InvalidOperationException) { return true; } };
        var valid = TerminalReply.Parse(response(), "terminal_poll", "system", null, 0, id);
        check(valid.Grant.action_id == action && valid.Delivery.Matches(id, action, hash), "versioned grant retains the original five-field frame and verifies its outer binding");
        foreach (var mutation in new[] { "missing", "id", "action", "fingerprint", "version", "extra", "inner_extra" })
        {
            var value = response(); var binding = (Dictionary<string, object>)value["delivery"];
            if (mutation == "missing") value.Remove("delivery");
            if (mutation == "id") binding["delivery_id"] = Guid.NewGuid().ToString("N");
            if (mutation == "action") binding["action_id"] = Guid.NewGuid().ToString("N");
            if (mutation == "fingerprint") binding["fingerprint"] = new string('0', 64);
            if (mutation == "version") binding["version"] = "1";
            if (mutation == "extra") binding["extra"] = true;
            if (mutation == "inner_extra") ((Dictionary<string, object>)value["terminal"])["delivery_id"] = id;
            check(rejected(value, "terminal_poll", "system", id), "parser rejects " + mutation + " before any claim acceptance");
        }
        check(rejected(response(), "terminal_poll", "system", null) && rejected(response(), "terminal_poll", "user", id),
            "legacy and user-context peers cannot receive a versioned SYSTEM binding");
        foreach (var operation in new[] { "terminal_start", "terminal_progress", "terminal_stop" })
        {
            var value = response(); value.Remove("terminal"); value.Remove("server_unix_ms"); value["state"] = "running";
            check(TerminalReply.Parse(value, operation, "system", null, 0, id).Delivery.Matches(id, action, hash), operation + " requires the same outer delivery echo");
            value.Remove("delivery"); check(rejected(value, operation, "system", id), operation + " cannot accept a missing echo");
        }
        var recovery = new Dictionary<string, object> { ["ok"] = true, ["state"] = "reconciling",
            ["recovery"] = new Dictionary<string, object> { ["action_id"] = action, ["session_id"] = Guid.NewGuid().ToString("N"), ["fingerprint"] = hash, ["execution_context"] = "system" } };
        check(TerminalReply.Parse(recovery, "terminal_poll", "system", null, 0, id).Recovery != null, "versioned idle poll may return unchanged evidence-only recovery");
        recovery["delivery"] = response()["delivery"];
        check(rejected(recovery, "terminal_poll", "system", id), "recovery cannot acquire execution delivery identity");
        foreach (var value in new[] {
            new Dictionary<string,object> { ["ok"] = true, ["state"] = "ready", ["delivery_version"] = "1" },
            new Dictionary<string,object> { ["ok"] = true, ["state"] = "ready", ["delivery_version"] = 2 },
            new Dictionary<string,object> { ["ok"] = true, ["state"] = "unsupported", ["extra"] = true },
            new Dictionary<string,object> { ["ok"] = false, ["state"] = "unsupported" } })
            check(rejected(value, "terminal_delivery_capabilities", "system", null), "capability selection requires the exact typed response");
        var legacy = response(); legacy.Remove("delivery");
        check(TerminalReply.Parse(legacy, "terminal_poll", "system", null, 0).Grant != null, "ordinary legacy SYSTEM grant shape remains accepted");
    }
}

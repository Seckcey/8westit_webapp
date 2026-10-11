using System;
using System.Collections.Generic;
using System.Linq;

namespace EightWest.Desktop
{
    public static class WireValidation
    {
        public static bool Connection(IDictionary<string, object> value)
        {
            if (value == null || !value.TryGetValue("ok", out var ok) || !(ok is bool) || !(bool)ok
                || !value.TryGetValue("state", out var state) || !(state is string)) return false;
            if ((string)state == "revoked") return value.Count == 2;
            if (!new[] { "pairing", "paired", "active", "consent_pending", "stopped" }.Contains((string)state)
                || value.Count != 3 || !value.TryGetValue("connection", out var raw)
                || !(raw is IDictionary<string, object> lease) || lease.Count != 4) return false;
            return lease.TryGetValue("version", out var version) && version is int && (int)version == 1
                && lease.TryGetValue("pairing_id", out var pair) && pair is string && DesktopContract.IsId((string)pair)
                && lease.TryGetValue("expires_at", out var expires) && (expires is int || expires is long)
                && lease.TryGetValue("server_unix_ms", out var now) && (now is int || now is long);
        }
        public static bool Action(IDictionary<string, object> value)
        {
            var strings = new[] { "contract", "action_id", "session_id", "task_id", "epoch", "observation_id", "kind", "window", "effect" };
            var nullable = new[] { "text", "key", "url", "approval_fingerprint" };
            var integers = new[] { "process_id", "x", "y", "amount" };
            var keys = strings.Concat(nullable).Concat(integers).Concat(new[] { "expires_at" }).ToArray();
            if (value != null && value.TryGetValue("contract", out var contract) && contract as string == DesktopContract.ControlVersion)
            { strings = strings.Concat(new[] { "review_decision", "review_reason" }).ToArray(); keys = keys.Concat(new[] { "review_decision", "review_reason" }).ToArray(); }
            return value != null && value.Count == keys.Length && keys.All(value.ContainsKey)
                && strings.All(k => value[k] is string) && nullable.All(k => value[k] == null || value[k] is string)
                && integers.All(k => value[k] is int) && (value["expires_at"] is long || value["expires_at"] is int);
        }
        public static bool Reply(IDictionary<string, object> value)
        {
            var keys = new[] { "ok", "reason", "state", "grant", "action", "cua", "observe", "windows", "observation_request_id", "task_id", "epoch", "shell", "shell_clock", "desktop_clock" };
            if (value == null || value.Keys.Except(keys).Any() || !value.TryGetValue("ok", out var ok) || !(ok is bool)) return false;
            if (value.TryGetValue("action", out var action) && action != null && !Action(action as IDictionary<string, object>)) return false;
            if (value.TryGetValue("cua", out var cua) && cua != null && !CuaCommand.Wire(cua as IDictionary<string, object>)) return false;
            if (value.TryGetValue("grant", out var grant) && grant != null && !Grant(grant as IDictionary<string, object>)) return false;
            if (value.TryGetValue("shell", out var shell) && shell != null && !Shell(shell as IDictionary<string, object>)) return false;
            foreach (var clockKey in new[] { "shell_clock", "desktop_clock" }) if (value.TryGetValue(clockKey, out var clock))
            {
                var sample=clock as IDictionary<string,object>;
                if(sample==null || sample.Count!=2 || !sample.TryGetValue("version",out var version) || !(version is int) || (int)version!=1
                    || !sample.TryGetValue("server_unix_ms",out var time) || !(time is long || time is int))return false;
            }
            if (value.TryGetValue("observe", out var observe) && !(observe is bool)) return false;
            if (value.TryGetValue("windows", out var windows) && !(windows is bool)) return false;
            foreach (var key in new[] { "state", "reason", "observation_request_id", "task_id", "epoch" })
                if (value.TryGetValue(key, out var text) && text != null && !(text is string)) return false;
            return true;
        }
        public static bool Shell(IDictionary<string, object> value)
        {
            var strings = new[] { "action_id", "run_id", "session_id", "mode", "script", "effect", "fingerprint" };
            var keys = strings.Concat(new[] { "policy_version", "plan", "timeout_seconds", "output_limit", "expires_at", "approval_required" }).ToArray();
            if (value == null || value.Count != keys.Length || !keys.All(value.ContainsKey) || !strings.All(k => value[k] is string)
                || !(value["policy_version"] is int) || !(value["timeout_seconds"] is int) || !(value["output_limit"] is int)
                || !(value["expires_at"] is int || value["expires_at"] is long) || !(value["approval_required"] is bool)) return false;
            if (value["plan"] == null) return true;
            if (!(value["plan"] is object[] stages)) return false;
            foreach (var item in stages)
            {
                var stage = item as IDictionary<string, object>;
                if (stage == null || stage.Count != 2 || !stage.TryGetValue("command", out var name) || !(name is string)
                    || !stage.TryGetValue("parameters", out var args) || !(args is object[] parameters)) return false;
                foreach (var parameter in parameters)
                {
                    var p = parameter as IDictionary<string, object>;
                    if (p == null || p.Count != 2 || !p.TryGetValue("name", out var n) || !(n is string)
                        || !p.TryGetValue("values", out var v) || !(v is object[] values) || !values.All(s => s is string)) return false;
                }
            }
            return true;
        }
        public static bool Grant(IDictionary<string, object> value)
        {
            var strings = new[] { "contract", "session_id", "task_id", "conversation_id", "origin_channel", "subject", "display_name", "device_name", "intent", "epoch" };
            var keys = strings.Concat(new[] { "expires_at", "allowed_origins" }).ToArray();
            return value != null && value.Count == keys.Length && keys.All(value.ContainsKey) && strings.All(k => value[k] is string)
                && (value["expires_at"] is int || value["expires_at"] is long)
                && value["allowed_origins"] is object[] origins && origins.All(o => o is string);
        }
    }
}

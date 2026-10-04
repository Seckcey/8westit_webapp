using System;
using System.Collections.Generic;
using System.Linq;

namespace EightWest.Desktop
{
    public static class WireValidation
    {
        public static bool Action(IDictionary<string, object> value)
        {
            var strings = new[] { "contract", "action_id", "session_id", "task_id", "epoch", "observation_id", "kind", "window", "effect" };
            var nullable = new[] { "text", "key", "url", "approval_fingerprint" };
            var integers = new[] { "process_id", "x", "y", "amount" };
            var keys = strings.Concat(nullable).Concat(integers).Concat(new[] { "expires_at" }).ToArray();
            return value != null && value.Count == keys.Length && keys.All(value.ContainsKey)
                && strings.All(k => value[k] is string) && nullable.All(k => value[k] == null || value[k] is string)
                && integers.All(k => value[k] is int) && (value["expires_at"] is long || value["expires_at"] is int);
        }
        public static bool Reply(IDictionary<string, object> value)
        {
            var keys = new[] { "ok", "reason", "state", "grant", "action", "observe", "observation_request_id", "task_id", "epoch" };
            if (value == null || value.Keys.Except(keys).Any() || !value.TryGetValue("ok", out var ok) || !(ok is bool)) return false;
            if (value.TryGetValue("action", out var action) && action != null && !Action(action as IDictionary<string, object>)) return false;
            if (value.TryGetValue("grant", out var grant) && grant != null && !Grant(grant as IDictionary<string, object>)) return false;
            if (value.TryGetValue("observe", out var observe) && !(observe is bool)) return false;
            foreach (var key in new[] { "state", "reason", "observation_request_id", "task_id", "epoch" })
                if (value.TryGetValue(key, out var text) && text != null && !(text is string)) return false;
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

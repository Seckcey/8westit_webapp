using System;
using System.Collections.Generic;
using System.Linq;

namespace EightWest.Desktop
{
    // The one read a v2 command may carry: run it right after the action, once the screen
    // has had settle_ms to change, and return both together.
    public sealed class CuaObserve
    {
        public string params_json { get; set; }
        public int settle_ms { get; set; }
        public static bool Wire(IDictionary<string, object> value)
            => value != null && value.Count == 2 && value.TryGetValue("params_json", out var parameters) && parameters is string
                && value.TryGetValue("settle_ms", out var settle) && settle is int;
        public bool Valid() => params_json != null && params_json.Length <= 60000 && settle_ms >= 0 && settle_ms <= 3000;
    }

    // Westy supplies authority and receipt identity. MCP parameters, observations,
    // tokens and action semantics belong to the pinned Cua Driver.
    public sealed class CuaCommand
    {
        public const string Version = "westy-cua-v1";
        // A server that accepts this version holds an idle poll until work arrives, and may
        // send one read with an action. An older server refuses it and gets Version.
        public const string VersionV2 = "westy-cua-v2";
        public string contract { get; set; }
        public string session_id { get; set; }
        public string task_id { get; set; }
        public string epoch { get; set; }
        public string action_id { get; set; }
        public long expires_at { get; set; }
        public string method { get; set; }
        public string params_json { get; set; }
        public CuaPermissions permissions { get; set; }
        // v2 only, and null when the action carries no read.
        public CuaObserve observe { get; set; }

        public static bool Wire(IDictionary<string, object> value)
        {
            var strings = new[] { "contract", "session_id", "task_id", "epoch", "action_id", "method", "params_json" };
            if (value == null || !strings.All(k => value.ContainsKey(k) && value[k] is string)) return false;
            // A v2 command always names its read, even when there is none. A v1 command never does.
            var v2 = (string)value["contract"] == VersionV2;
            if (v2 && (!value.TryGetValue("observe", out var observe)
                || observe != null && !CuaObserve.Wire(observe as IDictionary<string, object>))) return false;
            return value.Count == strings.Length + (v2 ? 3 : 2)
                && value.TryGetValue("permissions", out var permissions) && permissions is IDictionary<string, object> policy
                && policy.Count == 3 && new[] { "browser", "desktop", "launch" }.All(k => policy.ContainsKey(k) && policy[k] is bool)
                && value.TryGetValue("expires_at", out var expiry) && (expiry is int || expiry is long);
        }
        public bool Valid(DesktopGrant grant, long now)
            => grant != null && grant.contract == DesktopContract.ControlVersion
                && (contract == Version && observe == null
                    || contract == VersionV2 && (observe == null || method == "tools/call" && observe.Valid()))
                && session_id == grant.session_id && task_id == grant.task_id && epoch == grant.epoch
                && DesktopContract.IsId(action_id) && expires_at > now && expires_at <= now + 60
                && new[] { "tools/list", "tools/call", "resources/list", "resources/read" }.Contains(method)
                && params_json != null && params_json.Length <= 60000 && permissions != null;

        // Calls that only read the computer. A read that does not answer changed nothing, so it
        // can fail and be asked again without ending the task. Any other call may have acted.
        public static bool ReadOnly(string method, string tool)
            => method != "tools/call" || tool == "list_apps" || tool == "list_windows"
                || tool == "get_window_state" || tool == "get_browser_state";
        // Seconds a call may run. A read is cut short; an action keeps the time left on its command.
        public static int DeadlineSeconds(bool readOnly, long remaining)
            => (int)Math.Max(1, Math.Min(readOnly ? 15 : 55, remaining));
    }

    public sealed class CuaPermissions
    {
        public bool browser { get; set; }
        public bool desktop { get; set; }
        public bool launch { get; set; }
    }

    public sealed class CuaResult
    {
        public string contract { get; set; } = CuaCommand.Version;
        public string session_id { get; set; }
        public string task_id { get; set; }
        public string epoch { get; set; }
        public string action_id { get; set; }
        // returned means the driver answered, not that the requested postcondition
        // happened. Its unmodified MCP isError/content/structuredContent are evidence.
        public string state { get; set; }
        public string reason { get; set; }
        public long finished_at { get; set; }
        public object response { get; set; }
        // What the read after the action returned, or null. Sent only in a v2 result.
        internal object Observation;
        // A result answers in the contract its command was sent in.
        public static CuaResult For(CuaCommand command, string state, object response = null, string reason = null)
            => new CuaResult { contract = command.contract ?? CuaCommand.Version, session_id = command.session_id, task_id = command.task_id,
                epoch = command.epoch, action_id = command.action_id, state = state, response = response, reason = reason, finished_at = DesktopContract.Now };
        // The exact fields the server expects: a v1 result never has an observation field.
        public Dictionary<string, object> Wire()
        {
            var wire = new Dictionary<string, object> {
                ["contract"] = contract, ["session_id"] = session_id, ["task_id"] = task_id, ["epoch"] = epoch, ["action_id"] = action_id,
                ["state"] = state, ["reason"] = reason, ["finished_at"] = finished_at, ["response"] = response };
            if (contract == CuaCommand.VersionV2) wire["observation"] = state == "returned" ? Observation : null;
            return wire;
        }
    }
}

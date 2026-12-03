using System;
using Microsoft.Win32;

namespace EightWest.Agent
{
    /// <summary>
    /// Keeps the enrollment key from being lost to an installer placeholder.
    ///
    /// The template MSI carries a placeholder EnrollKey and relies on a registry search to keep the
    /// computer's real key across an upgrade. With HKLM\SOFTWARE\8WestIT\Agent locked to SYSTEM and
    /// Administrators (AgentRegistryAcl), an upgrade started by double-click without elevation
    /// cannot read the existing key, so the installer may write the placeholder over it. The agent
    /// would keep working on its token, but could never re-enroll (401 recovery, token rotation).
    ///
    /// So at every start, after the state file is loaded:
    ///  - a real key in the registry is remembered as last-good in state.json (machine-only, and it
    ///    already holds the bearer token, which is more sensitive);
    ///  - a placeholder or an empty value in the registry, while a last-good key exists, is replaced
    ///    by that last-good key.
    /// The key is never logged: only the action taken is reported.
    /// </summary>
    public static class EnrollKeyGuard
    {
        public const string ValueName = "EnrollKey";
        /// <summary>The build placeholder the template MSI ships (Product.wxs EnrollDefault).</summary>
        public const string Placeholder = "8WESTIT-ENROLLKEY-PLACEHOLDER-0000000000000000000000000000000000";

        public enum Action { None, SaveLastGood, RestoreRegistry }

        /// <summary>Accept the portal's 64-hex key or a direct-MSI enrollment token.</summary>
        public static bool IsRealKey(string value)
        {
            if (value == null || value.Length != 64) return EnrollToken.Parse(value) != null;
            foreach (var ch in value)
                if (!((ch >= '0' && ch <= '9') || (ch >= 'a' && ch <= 'f') || (ch >= 'A' && ch <= 'F'))) return false;
            return true;
        }

        /// <summary>PURE: true when the registry holds nothing usable that the installer may have left:
        /// no value, an empty value, or the template placeholder.</summary>
        public static bool IsMissingOrPlaceholder(string value)
            => string.IsNullOrEmpty(value) || string.Equals(value, Placeholder, StringComparison.Ordinal);

        /// <summary>
        /// PURE: what to do given the registry value and the remembered last-good key.
        ///  - registry holds a real key: remember it when it differs from last-good (a deliberate
        ///    reinstall with a new key wins); otherwise nothing.
        ///  - registry is empty or the placeholder: restore last-good when there is a real one.
        ///  - anything else (an unrecognized value): leave both alone.
        /// </summary>
        public static Action Decide(string registryValue, string lastGood)
        {
            if (IsRealKey(registryValue))
                return string.Equals(registryValue, lastGood, StringComparison.Ordinal) ? Action.None : Action.SaveLastGood;
            if (IsMissingOrPlaceholder(registryValue) && IsRealKey(lastGood)) return Action.RestoreRegistry;
            return Action.None;
        }

        /// <summary>
        /// Run the guard against the agent's key in the canonical 64-bit view. Never throws. Returns
        /// a short, key-free summary: none | saved | restored | missing | failed:&lt;type&gt;.
        /// </summary>
        public static string Apply(AgentState state)
        {
            try
            {
                using (var baseKey = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64))
                    return ApplyTo(baseKey, AgentRegistryAcl.KeyPath, state, save: true);
            }
            catch (Exception ex)
            {
                return "failed:" + RuntimeDiagnostics.SafeToken(ex.GetType().Name, 40);
            }
        }

        /// <summary>The guard against one key (production: HKLM; the harness: a throwaway key).</summary>
        public static string ApplyTo(RegistryKey baseKey, string path, AgentState state, bool save)
        {
            try
            {
                if (state == null) return "none";
                using (var key = baseKey.OpenSubKey(path, writable: true))
                {
                    if (key == null) return "missing";
                    return ApplyValue(state, key.GetValue(ValueName) as string, save,
                        value => key.SetValue(ValueName, value, RegistryValueKind.String));
                }
            }
            catch (Exception ex)
            {
                return "failed:" + RuntimeDiagnostics.SafeToken(ex.GetType().Name, 40);
            }
        }

        internal static string Apply(AgentState state, Func<IInstallIntakeKey> open)
        {
            try
            {
                using (var key = open())
                    return ApplyValue(state, key.Read(ValueName), true, value => key.Write(ValueName, value));
            }
            catch (Exception ex) { return "failed:" + RuntimeDiagnostics.SafeToken(ex.GetType().Name, 40); }
        }

        private static string ApplyValue(AgentState state, string current, bool save, System.Action<string> restore)
        {
            switch (Decide(current, state.LastGoodEnrollKey))
            {
                case Action.SaveLastGood:
                    state.LastGoodEnrollKey = current;
                    if (save) state.Save();
                    return "saved";
                case Action.RestoreRegistry:
                    restore(state.LastGoodEnrollKey);
                    return "restored";
                default:
                    return "none";
            }
        }
    }
}

using System;
using System.Collections.Generic;
using System.Security.AccessControl;
using System.Security.Principal;
using Microsoft.Win32;

namespace EightWest.Agent
{
    /// <summary>One access rule of a registry key, as a pure fact (production read and test harness).</summary>
    public sealed class RegistryAclRule
    {
        public string Sid { get; set; } = "";
        public RegistryRights Rights { get; set; }
        public AccessControlType AccessType { get; set; }
        public InheritanceFlags Inheritance { get; set; }
        public PropagationFlags Propagation { get; set; }
        public bool IsInherited { get; set; }
    }

    /// <summary>
    /// The agent's own registry key, HKLM\SOFTWARE\8WestIT\Agent, holds the installer-written
    /// PortalUrl and EnrollKey. Under the default HKLM\SOFTWARE ACL it inherits BUILTIN\Users read,
    /// so any signed-in user could read the client's enrollment key. Nothing that runs as the user
    /// reads this key (only this SYSTEM service and the elevated or SYSTEM installer), so at every
    /// service start the agent makes it SYSTEM + Administrators only, with inheritance off.
    ///
    /// The EnrollKey value itself stays: the agent re-reads it to recover from a rejected token
    /// (Worker's 401 path) and for the one-time token rotation, and the MSI reads it back on upgrade.
    /// Both views are handled; a missing key (or the 32-bit view on a clean x64 install) is fine.
    /// Values are never read or logged here, only the key's security descriptor.
    /// </summary>
    public static class AgentRegistryAcl
    {
        public const string KeyPath = @"SOFTWARE\8WestIT\Agent";
        public const string LocalSystemSid = "S-1-5-18";
        public const string AdministratorsSid = "S-1-5-32-544";

        /// <summary>
        /// PURE: true only for the exact machine-only policy: access rules protected (no inheritance from
        /// the parent), exactly one allow-FullControl rule each for SYSTEM and Administrators, explicit
        /// (not inherited), each inherited by subkeys (ContainerInherit, no propagation flags), and
        /// nothing else.
        /// </summary>
        public static bool IsMachineOnly(bool accessRulesProtected, IEnumerable<RegistryAclRule> rules)
        {
            if (!accessRulesProtected || rules == null) return false;
            bool system = false, admins = false;
            int count = 0;
            foreach (var r in rules)
            {
                if (r == null) return false;
                count++;
                if (r.IsInherited || r.AccessType != AccessControlType.Allow || r.Rights != RegistryRights.FullControl)
                    return false;
                // Both rules must flow to subkeys and apply to the key itself: ContainerInherit, no
                // inherit-only or no-propagate flag. Otherwise a subkey could fall back to defaults.
                if (r.Inheritance != InheritanceFlags.ContainerInherit || r.Propagation != PropagationFlags.None)
                    return false;
                if (string.Equals(r.Sid, LocalSystemSid, StringComparison.OrdinalIgnoreCase))
                { if (system) return false; system = true; }
                else if (string.Equals(r.Sid, AdministratorsSid, StringComparison.OrdinalIgnoreCase))
                { if (admins) return false; admins = true; }
                else return false;
            }
            return count == 2 && system && admins;
        }

        /// <summary>The security descriptor written to the key: protected, SYSTEM + Administrators full control.</summary>
        public static RegistrySecurity BuildMachineOnly()
        {
            var security = new RegistrySecurity();
            security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
            foreach (var sid in new[] { LocalSystemSid, AdministratorsSid })
                security.AddAccessRule(new RegistryAccessRule(new SecurityIdentifier(sid), RegistryRights.FullControl,
                    InheritanceFlags.ContainerInherit, PropagationFlags.None, AccessControlType.Allow));
            return security;
        }

        /// <summary>
        /// Restrict the key in both registry views. Never throws. Returns a short, value-free summary
        /// for the startup diagnostics line (e.g. "v64=restricted v32=missing").
        /// </summary>
        public static string Apply()
        {
            return "v64=" + ApplyView(RegistryView.Registry64) + " v32=" + ApplyView(RegistryView.Registry32);
        }

        /// <summary>True when a summary from <see cref="Apply"/> reports a key that could not be
        /// restricted or verified (those results also go to the agent log as a warning).</summary>
        public static bool NeedsAttention(string summary)
            => summary != null && (summary.Contains("=failed:") || summary.Contains("=unverified"));

        private static string ApplyView(RegistryView view)
        {
            try
            {
                using (var baseKey = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, view))
                    return ApplyTo(baseKey, KeyPath);
            }
            catch (Exception ex)
            {
                return "failed:" + RuntimeDiagnostics.SafeToken(ex.GetType().Name, 40);
            }
        }

        /// <summary>
        /// Restrict one key under <paramref name="baseKey"/> and verify it. Never throws. Production
        /// passes HKLM and <see cref="KeyPath"/>; the harness runs it against a real throwaway key.
        /// </summary>
        public static string ApplyTo(RegistryKey baseKey, string path)
        {
            try
            {
                using (var key = baseKey.OpenSubKey(path, RegistryKeyPermissionCheck.ReadWriteSubTree,
                           RegistryRights.ReadPermissions | RegistryRights.ChangePermissions))
                {
                    if (key == null) return "missing";
                    bool isProtected;
                    if (IsMachineOnly(ReadRules(key, out isProtected), isProtected)) return "already";
                    key.SetAccessControl(BuildMachineOnly());
                    if (!IsMachineOnly(ReadRules(key, out isProtected), isProtected)) return "unverified";
                    return "restricted";
                }
            }
            catch (Exception ex)
            {
                return "failed:" + RuntimeDiagnostics.SafeToken(ex.GetType().Name, 40);
            }
        }

        private static bool IsMachineOnly(List<RegistryAclRule> rules, bool isProtected) => IsMachineOnly(isProtected, rules);

        /// <summary>The key's access rules as pure facts (explicit and inherited), plus whether its
        /// DACL is protected. The key must be open with ReadPermissions.</summary>
        public static List<RegistryAclRule> ReadRules(RegistryKey key, out bool isProtected)
        {
            var security = key.GetAccessControl(AccessControlSections.Access);
            isProtected = security.AreAccessRulesProtected;
            var result = new List<RegistryAclRule>();
            foreach (RegistryAccessRule rule in security.GetAccessRules(true, true, typeof(SecurityIdentifier)))
            {
                result.Add(new RegistryAclRule
                {
                    Sid = ((SecurityIdentifier)rule.IdentityReference).Value,
                    Rights = rule.RegistryRights,
                    AccessType = rule.AccessControlType,
                    Inheritance = rule.InheritanceFlags,
                    Propagation = rule.PropagationFlags,
                    IsInherited = rule.IsInherited,
                });
            }
            return result;
        }
    }
}

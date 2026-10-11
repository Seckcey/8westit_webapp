using System;
using System.Diagnostics;
using System.Globalization;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Threading;

namespace EightWest.Desktop
{
    // Lifecycle only: this event carries no command, URL, credential or work item.
    internal static class CompanionUpdateSignal
    {
        internal static string Name(int pid, long creationFileTime) =>
            "Global\\8WestIT.Westy.UpdateClose." + pid.ToString(CultureInfo.InvariantCulture)
            + "." + creationFileTime.ToString("x16", CultureInfo.InvariantCulture);

        internal static EventWaitHandle TryCreate()
        {
            try
            {
                using (var process = Process.GetCurrentProcess())
                using (var identity = WindowsIdentity.GetCurrent())
                {
                    var security = new EventWaitHandleSecurity();
                    security.SetAccessRuleProtection(true, false);
                    security.AddAccessRule(new EventWaitHandleAccessRule(identity.User,
                        EventWaitHandleRights.FullControl, AccessControlType.Allow));
                    security.AddAccessRule(new EventWaitHandleAccessRule(
                        new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null),
                        EventWaitHandleRights.FullControl, AccessControlType.Allow));
                    var signal = new EventWaitHandle(false, EventResetMode.AutoReset,
                        Name(process.Id, process.StartTime.ToUniversalTime().ToFileTimeUtc()), out _, security);
                    if (HasExactAccess(signal, identity.User)) return signal;
                    signal.Dispose();
                }
            }
            catch (UnauthorizedAccessException) { }
            catch (System.IO.IOException) { }
            catch (WaitHandleCannotBeOpenedException) { }
            catch (System.Security.SecurityException) { }
            // A missing update channel does not prevent ordinary Companion startup.
            // The incoming installer can use the existing ordinary-user tray Exit.
            return null;
        }

        internal static bool HasExactAccess(EventWaitHandle signal, SecurityIdentifier user)
        {
            var security = signal.GetAccessControl();
            var rules = security.GetAccessRules(true, true, typeof(SecurityIdentifier));
            var system = new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null);
            var foundUser = false; var foundSystem = false;
            if (!security.AreAccessRulesProtected || rules.Count != 2) return false;
            foreach (EventWaitHandleAccessRule rule in rules)
            {
                if (rule.AccessControlType != AccessControlType.Allow
                    || (rule.EventWaitHandleRights & EventWaitHandleRights.FullControl) != EventWaitHandleRights.FullControl)
                    return false;
                if (rule.IdentityReference.Equals(user)) foundUser = true;
                else if (rule.IdentityReference.Equals(system)) foundSystem = true;
                else return false;
            }
            return foundUser && foundSystem;
        }
    }
}

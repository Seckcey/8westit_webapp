using System;
using System.Security.AccessControl;
using System.Security.Principal;
using System.Threading;

namespace EightWest.Desktop
{
    // One ordinary-user instance per Windows session. The event carries no data
    // and can only reveal the window: no credentials, URLs, commands or consent.
    internal sealed class CompanionInstance : IDisposable
    {
        private readonly Mutex mutex;
        private readonly EventWaitHandle show;
        private readonly EventWaitHandle updateClose;
        public bool IsPrimary { get; }

        internal CompanionInstance(string name)
        {
            var user = WindowsIdentity.GetCurrent().User;
            var mutexSecurity = new MutexSecurity();
            mutexSecurity.SetAccessRuleProtection(true, false);
            mutexSecurity.AddAccessRule(new MutexAccessRule(user, MutexRights.FullControl, AccessControlType.Allow));
            var eventSecurity = new EventWaitHandleSecurity();
            eventSecurity.SetAccessRuleProtection(true, false);
            eventSecurity.AddAccessRule(new EventWaitHandleAccessRule(user, EventWaitHandleRights.FullControl, AccessControlType.Allow));
            // Local is the OS session namespace; the SID also prevents another
            // interactive user from colliding with this user's launch signal.
            var prefix = "Local\\8WestIT.Westy." + user.Value + "." + name;
            mutex = new Mutex(false, prefix + ".instance", out _, mutexSecurity);
            try
            {
                show = new EventWaitHandle(false, EventResetMode.AutoReset, prefix + ".show", out _, eventSecurity);
                try { IsPrimary = mutex.WaitOne(0); }
                catch (AbandonedMutexException) { IsPrimary = true; }
                if (IsPrimary) updateClose = CompanionUpdateSignal.TryCreate();
            }
            catch { show?.Dispose(); mutex.Dispose(); throw; }
        }

        public void RequestShow() { show.Set(); }
        public bool TakeShowRequest() { return IsPrimary && show.WaitOne(0); }
        public bool TakeUpdateRequest() { return IsPrimary && updateClose != null && updateClose.WaitOne(0); }
        public void Dispose()
        {
            if (IsPrimary) mutex.ReleaseMutex();
            updateClose?.Dispose();
            show.Dispose(); mutex.Dispose();
        }
    }
}

using System;
using System.Diagnostics;
using System.IO;
using System.Runtime.InteropServices;
using System.Reflection;
using System.Security;
using System.Threading;

namespace EightWest.Agent
{
    internal enum SchedulerState { Unknown, Disabled, Queued, Ready, Running }

    internal sealed class TaskInfo
    {
        internal bool Exists;
        internal SchedulerState State;
        internal string Definition;
        internal int LastResult;
        internal DateTime LastRunUtc;
        internal bool Idle => State == SchedulerState.Disabled || State == SchedulerState.Ready;
        internal bool HasRunSince(DateTime when) => LastRunUtc >= when && LastResult != 0x41303;
    }

    internal static class SystemTask
    {
        internal const string Update = "EightWestAgentUpdate";
        internal const string Heal = "EightWestAgentSelfHeal";
        private const string SecurityDescriptor = "O:SYG:SYD:P(A;;GA;;;SY)(A;;GA;;;BA)";
        private static readonly object UpdateGate = new object(), HealGate = new object();

        internal static string Definition(string executable, params string[] arguments)
        {
            string command = SecurityElement.Escape(Path.Combine(Environment.SystemDirectory, executable));
            var xml = new System.Text.StringBuilder();
            xml.Append("<Task version=\"1.2\" xmlns=\"http://schemas.microsoft.com/windows/2004/02/mit/task\">")
                .Append("<Principals><Principal id=\"Service\"><UserId>S-1-5-18</UserId><RunLevel>HighestAvailable</RunLevel></Principal></Principals>")
                .Append("<Settings><MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy>")
                .Append("<DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries><StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>")
                .Append("<RunOnlyIfIdle>false</RunOnlyIfIdle><RunOnlyIfNetworkAvailable>false</RunOnlyIfNetworkAvailable>")
                .Append("<AllowStartOnDemand>true</AllowStartOnDemand><ExecutionTimeLimit>PT1H</ExecutionTimeLimit></Settings><Actions Context=\"Service\">");
            foreach (var argument in arguments)
                xml.Append("<Exec><Command>").Append(command).Append("</Command><Arguments>")
                    .Append(SecurityElement.Escape(argument)).Append("</Arguments></Exec>");
            return xml.Append("</Actions></Task>").ToString();
        }

        internal static bool KnownName(string name) => name == Update || name == Heal;

        private static T InFolder<T>(string name, Func<object, T> operation)
        {
            if (!KnownName(name)) throw new ArgumentException("Unknown service task.");
            lock (name == Update ? UpdateGate : HealGate)
            {
                object service = Activator.CreateInstance(Type.GetTypeFromProgID("Schedule.Service", true));
                object folder = null;
                try
                {
                    Call(service, "Connect", null, null, null, null);
                    folder = Call(service, "GetFolder", @"\");
                    return operation(folder);
                }
                finally { Release(folder); Release(service); }
            }
        }

        private static object Call(object target, string method, params object[] args) =>
            target.GetType().InvokeMember(method, BindingFlags.InvokeMethod, null, target, args);

        private static object Get(object target, string property) =>
            target.GetType().InvokeMember(property, BindingFlags.GetProperty, null, target, null);

        private static void Release(object value)
        {
            if (value != null && Marshal.IsComObject(value)) Marshal.ReleaseComObject(value);
        }

        private static object Find(object folder, string name)
        {
            try { return Call(folder, "GetTask", name); }
            catch (Exception ex) when (ex.GetBaseException().HResult == unchecked((int)0x80070002)) { return null; }
        }

        private static SchedulerState State(object task) => (SchedulerState)(int)Get(task, "State");

        private static bool Busy(object task)
        {
            var state = State(task);
            return state != SchedulerState.Disabled && state != SchedulerState.Ready;
        }

        private static TaskInfo Read(object task, bool includeHistory = false)
        {
            var info = new TaskInfo { Exists = true, State = State(task) };
            if (includeHistory || info.Idle)
            {
                info.LastRunUtc = ((DateTime)Get(task, "LastRunTime")).ToUniversalTime();
                info.LastResult = (int)Get(task, "LastTaskResult");
                if (info.Idle) info.State = State(task);
            }
            return info;
        }

        internal static TaskInfo Query(string name) => InFolder<TaskInfo>(name, folder =>
        {
            var task = Find(folder, name);
            try
            {
                if (task == null) return new TaskInfo();
                var info = Read(task, includeHistory: true);
                info.Definition = (string)Get(task, "Xml");
                return info;
            }
            finally { Release(task); }
        });

        internal static string ReadDefinition(string name) => InFolder<string>(name, folder =>
        {
            var task = Find(folder, name);
            try { return task == null ? null : (string)Get(task, "Xml"); }
            finally { Release(task); }
        });

        internal static bool TryDelete(string name)
        {
            try
            {
                return InFolder<bool>(name, folder =>
                {
                    var task = Find(folder, name);
                    try
                    {
                        if (task == null) return true;
                        if (Busy(task)) return false;
                        Call(folder, "DeleteTask", name, 0);
                        return true;
                    }
                    finally { Release(task); }
                });
            }
            catch { return false; }
        }

        internal static bool WaitForStart(DateTime submitted, Func<TaskInfo> read, Action stop, Action delete,
            Func<TimeSpan> elapsed, Action<TimeSpan> wait)
        {
            var limit = TimeSpan.FromMinutes(2);
            var floor = submitted.AddTicks(-(submitted.Ticks % TimeSpan.TicksPerSecond));
            TaskInfo Observe()
            {
                try { return read(); }
                catch (Exception ex) when (ex is COMException || ex is TargetInvocationException)
                { return null; }
            }
            bool Started(TaskInfo info) => info != null && (info.State == SchedulerState.Running || (info.Idle && info.HasRunSince(floor)));
            while (elapsed() < limit)
            {
                if (Started(Observe())) return true;
                var left = limit - elapsed();
                if (left > TimeSpan.Zero) wait(left < TimeSpan.FromMilliseconds(200) ? left : TimeSpan.FromMilliseconds(200));
            }
            var final = Observe();
            // A queued instance can start while the deadline expires.
            if (final?.State == SchedulerState.Queued) final = Observe();
            if (Started(final)) return true;
            if (final?.State == SchedulerState.Queued)
            {
                try { stop(); }
                catch (Exception ex) when (ex is COMException || ex is TargetInvocationException) { }
                final = Observe();
                // Scheduler can report its own cancellation after stopping a queued instance.
                // That status alone does not show that the installer ran.
                if (Started(final) && (final.State == SchedulerState.Running || final.LastResult != 0x41306)) return true;
            }
            if (final != null && (final.Idle || final.State == SchedulerState.Queued)) delete();
            return false;
        }

        internal static bool TryRegisterAndRun(string name, string xml, out string error)
        {
            string refusal = null;
            try
            {
                bool started = InFolder<bool>(name, folder =>
                {
                    var previous = Find(folder, name);
                    try
                    {
                        if (previous != null)
                        {
                            if (Busy(previous))
                            {
                                refusal = "The previous task is still active.";
                                return false;
                            }
                            // A fresh registration cannot report the previous installer's exit code.
                            Call(folder, "DeleteTask", name, 0);
                        }
                    }
                    finally { Release(previous); }
                    var task = Call(folder, "RegisterTask", name, xml, 2, "SYSTEM", null, 5, SecurityDescriptor);
                    object instance = null;
                    try
                    {
                        var submitted = DateTime.UtcNow;
                        var timer = Stopwatch.StartNew();
                        try { instance = Call(task, "Run", (object)null); }
                        catch (Exception ex) when (ex is COMException || ex is TargetInvocationException)
                        {
                            // A lost reply can still leave a live instance. Wait on the registered task.
                            refusal = "Task Scheduler returned error " + ex.GetBaseException().HResult + " when asked to start.";
                        }
                        return WaitForStart(submitted, () => Read(task), () => Call(task, "Stop", 0),
                            () => Call(folder, "DeleteTask", name, 0), () => timer.Elapsed, Thread.Sleep);
                    }
                    finally { Release(instance); Release(task); }
                });
                error = started ? null : refusal ?? "Task Scheduler did not confirm a start within two minutes.";
                return started;
            }
            catch (Exception ex) { error = "Task Scheduler returned error " + ex.GetBaseException().HResult + "."; return false; }
        }
    }
}

using System;
using System.Diagnostics;
using System.IO;
using System.Runtime.InteropServices;
using System.Reflection;
using System.Security;
using System.Security.Principal;
using System.Threading;
using System.Xml;

namespace EightWest.Agent
{
    internal enum SchedulerState { Unknown, Disabled, Queued, Ready, Running }
    internal enum TaskStart { NotStarted, Started, Unknown }

    internal sealed class TaskInfo
    {
        private static readonly Lazy<string> LocalSystemName = new Lazy<string>(() =>
        {
            try { return new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null).Translate(typeof(NTAccount)).Value; }
            catch (IdentityNotMappedException) { return ""; }
        });
        internal bool Exists;
        internal SchedulerState State;
        internal string Definition;
        internal int LastResult;
        internal DateTime LastRunUtc;
        internal bool Idle => State == SchedulerState.Disabled || State == SchedulerState.Ready;
        internal bool SystemPrincipal
        {
            get
            {
                var xml = new XmlDocument { XmlResolver = null };
                xml.LoadXml(Definition);
                var ns = new XmlNamespaceManager(xml.NameTable);
                ns.AddNamespace("t", "http://schemas.microsoft.com/windows/2004/02/mit/task");
                var principals = xml.SelectNodes("/t:Task/t:Principals/t:Principal", ns);
                if (principals.Count != 1) return false;
                var principal = principals[0];
                var context = xml.SelectSingleNode("/t:Task/t:Actions/@Context", ns)?.Value;
                if (context != null && context != principal.Attributes["id"]?.Value) return false;
                var id = principal.SelectSingleNode("t:UserId", ns)?.InnerText;
                if (string.IsNullOrEmpty(id)) return false;
                if (id.StartsWith("S-1-", StringComparison.OrdinalIgnoreCase)) return string.Equals(id, "S-1-5-18", StringComparison.OrdinalIgnoreCase);
                return string.Equals(id, "SYSTEM", StringComparison.OrdinalIgnoreCase)
                    || string.Equals(id, @"NT AUTHORITY\SYSTEM", StringComparison.OrdinalIgnoreCase)
                    || string.Equals(id, LocalSystemName.Value, StringComparison.OrdinalIgnoreCase);
            }
        }
        internal bool ActiveSystemTask => Exists && SystemPrincipal && (State == SchedulerState.Queued || State == SchedulerState.Running);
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
            var gate = name == Update ? UpdateGate : HealGate;
            if (!Monitor.TryEnter(gate)) throw new InvalidOperationException("Task Scheduler is still handling the previous request.");
            try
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
            finally { Monitor.Exit(gate); }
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

        private static TaskInfo Read(object task)
        {
            var info = new TaskInfo { Exists = true, State = State(task) };
            if (info.Idle)
            {
                info.LastRunUtc = ((DateTime)Get(task, "LastRunTime")).ToUniversalTime();
                info.LastResult = (int)Get(task, "LastTaskResult");
                info.State = State(task);
            }
            return info;
        }

        internal static TaskInfo Query(string name) => Query(name, _ => true);

        internal static TaskInfo Query(string name, Func<string, bool> readHistory) => InFolder<TaskInfo>(name, folder =>
        {
            var task = Find(folder, name);
            try
            {
                if (task == null) return new TaskInfo();
                var info = new TaskInfo { Exists = true, Definition = (string)Get(task, "Xml"), State = State(task) };
                if (info.SystemPrincipal && readHistory(info.Definition))
                {
                    var observed = Read(task);
                    observed.Definition = info.Definition;
                    return observed;
                }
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

        internal static TaskStart WaitForStart(DateTime submitted, Func<TaskInfo> read, Action stop, Action delete,
            Func<TimeSpan> elapsed, Action<TimeSpan> wait, Func<bool> expired = null)
        {
            var limit = TimeSpan.FromMinutes(2);
            var floor = submitted.AddTicks(-(submitted.Ticks % TimeSpan.TicksPerSecond));
            TaskInfo Observe()
            {
                try { return read(); }
                catch (Exception ex) when (ex.GetBaseException().HResult == unchecked((int)0x80070002)) { return new TaskInfo(); }
                catch (Exception ex) when (ex is COMException || ex is TargetInvocationException)
                { return null; }
            }
            bool Started(TaskInfo info) => info?.Exists == true && (info.State == SchedulerState.Running ||
                (info.Idle && info.LastResult != 0x41306 && info.HasRunSince(floor)));
            while (elapsed() < limit)
            {
                if (expired?.Invoke() == true) return TaskStart.Unknown;
                if (Started(Observe())) return TaskStart.Started;
                var left = limit - elapsed();
                if (left > TimeSpan.Zero) wait(left < TimeSpan.FromMilliseconds(200) ? left : TimeSpan.FromMilliseconds(200));
            }
            var final = Observe();
            // A queued instance can start while the deadline expires.
            if (final?.State == SchedulerState.Queued) final = Observe();
            if (Started(final)) return TaskStart.Started;
            if (expired?.Invoke() == true) return TaskStart.Unknown;
            if (final?.State == SchedulerState.Queued)
            {
                try { stop(); }
                catch (Exception ex) when (ex is COMException || ex is TargetInvocationException) { }
                final = Observe();
                // Scheduler can report its own cancellation after stopping a queued instance.
                // That status alone does not show that the installer ran.
                if (Started(final)) return TaskStart.Started;
            }
            if (final == null || expired?.Invoke() == true) return TaskStart.Unknown;
            if (!final.Exists) return TaskStart.NotStarted;
            if (!final.Idle) return TaskStart.Unknown;
            delete();
            return TaskStart.NotStarted;
        }

        internal static bool MakeRoom(string name, TaskInfo previous, Action stop, Action delete, out string refusal)
        {
            refusal = null;
            if (!previous.Exists) return true;
            if (!previous.SystemPrincipal)
            {
                try
                {
                    if (!previous.Idle) stop();
                    delete();
                    Log.Info("Removed " + name + " because it was registered for a different account.");
                    return true;
                }
                catch
                {
                    refusal = "The task " + name + " belongs to a different account and could not be removed.";
                    return false;
                }
            }
            if (!previous.Idle) { refusal = "The previous task is still active."; return false; }
            delete();
            return true;
        }

        internal static TaskStart TryRegisterAndRun(string name, string xml, out string error, Func<bool> expired = null)
        {
            string refusal = null;
            bool requested = false;
            try
            {
                var result = InFolder<TaskStart>(name, folder =>
                {
                    var previous = Find(folder, name);
                    try
                    {
                        if (previous != null)
                        {
                            var info = new TaskInfo { Exists = true, Definition = (string)Get(previous, "Xml"), State = State(previous) };
                            if (expired?.Invoke() == true) return TaskStart.Unknown;
                            void StopPrevious()
                            {
                                try { Call(previous, "Stop", 0); }
                                catch (Exception) when (!Busy(previous)) { } // The instance finished between the two reads.
                            }
                            if (!MakeRoom(name, info, StopPrevious,
                                () => Call(folder, "DeleteTask", name, 0), out refusal)) return TaskStart.NotStarted;
                        }
                    }
                    finally { Release(previous); }
                    if (expired?.Invoke() == true) return TaskStart.Unknown;
                    var task = Call(folder, "RegisterTask", name, xml, 2, "SYSTEM", null, 5, SecurityDescriptor);
                    object instance = null;
                    try
                    {
                        var submitted = DateTime.UtcNow;
                        var timer = Stopwatch.StartNew();
                        if (expired?.Invoke() == true) return TaskStart.Unknown;
                        requested = true;
                        try { instance = Call(task, "Run", (object)null); }
                        catch (Exception ex) when (ex is COMException || ex is TargetInvocationException)
                        {
                            // A lost reply can still leave a live instance. Wait on the registered task.
                            refusal = "Task Scheduler returned error " + ex.GetBaseException().HResult + " when asked to start.";
                        }
                        return WaitForStart(submitted, () => Read(task), () => Call(task, "Stop", 0),
                            () => Call(folder, "DeleteTask", name, 0), () => timer.Elapsed, Thread.Sleep, expired);
                    }
                    finally { Release(instance); Release(task); }
                });
                error = result == TaskStart.Started ? null : refusal ?? "Task Scheduler did not confirm a start within two minutes.";
                return result;
            }
            catch (Exception ex)
            {
                error = "Task Scheduler returned error " + ex.GetBaseException().HResult + ".";
                return requested ? TaskStart.Unknown : TaskStart.NotStarted;
            }
        }
    }
}

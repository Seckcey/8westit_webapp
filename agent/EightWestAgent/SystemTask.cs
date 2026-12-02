using System;
using System.Diagnostics;
using System.IO;
using System.Runtime.InteropServices;
using System.Reflection;
using System.Security;
using System.Threading;

namespace EightWest.Agent
{
    internal sealed class TaskInfo
    {
        internal bool Exists, Running;
        internal int LastResult;
        internal DateTime LastRunUtc;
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

        // Queued tasks can still consume their media. Treat an unknown state as busy too.
        private static bool Busy(object task)
        {
            int state = (int)Get(task, "State");
            return state != 1 && state != 3;
        }

        internal static TaskInfo Query(string name) => InFolder<TaskInfo>(name, folder =>
        {
            var task = Find(folder, name);
            try
            {
                if (task == null) return new TaskInfo();
                DateTime lastRun = (DateTime)Get(task, "LastRunTime");
                return new TaskInfo { Exists = true, Running = Busy(task), LastResult = (int)Get(task, "LastTaskResult"),
                    LastRunUtc = lastRun.ToUniversalTime() };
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

        private static void WaitForStart(object task, object instance, DateTime submitted)
        {
            var timer = Stopwatch.StartNew();
            bool warned = false;
            while (true)
            {
                int state;
                try
                {
                    state = instance == null ? (int)Get(task, "State") : (int)Get(instance, "State");
                    if (state == 4) return;
                    if (state == 1 || state == 3)
                    {
                        var last = ((DateTime)Get(task, "LastRunTime")).ToUniversalTime();
                        var floor = submitted.AddTicks(-(submitted.Ticks % TimeSpan.TicksPerSecond));
                        if (last >= floor && (int)Get(task, "LastTaskResult") != 0x41303) return;
                        throw new InvalidOperationException("The task did not start.");
                    }
                }
                catch (Exception ex) when (ex is COMException || ex is TargetInvocationException)
                {
                    // The instance can disappear as it finishes. Read the registered task next.
                    instance = null;
                }
                if (!warned && timer.Elapsed >= TimeSpan.FromSeconds(30))
                {
                    Log.Warn("Task Scheduler has not confirmed a start. The agent is keeping the verified files open.");
                    warned = true;
                }
                Thread.Sleep(warned ? 1000 : 50);
            }
        }

        internal static bool TryRegisterAndRun(string name, string xml, out string error)
        {
            try
            {
                InFolder<bool>(name, folder =>
                {
                    var previous = Find(folder, name);
                    try { if (previous != null && Busy(previous)) throw new InvalidOperationException("The task is already active."); }
                    finally { Release(previous); }
                    var task = Call(folder, "RegisterTask", name, xml, 6, "SYSTEM", null, 5, SecurityDescriptor);
                    object instance = null;
                    try
                    {
                        var submitted = DateTime.UtcNow;
                        try { instance = Call(task, "Run", (object)null); }
                        catch (Exception ex) when (ex is COMException || ex is TargetInvocationException)
                        {
                            // A lost reply can still leave a live instance. Wait on the registered task.
                        }
                        WaitForStart(task, instance, submitted);
                        return true;
                    }
                    finally { Release(instance); Release(task); }
                });
                error = null;
                return true;
            }
            catch (Exception ex) { error = ex.GetType().Name + " (" + ex.HResult + ")"; return false; }
        }
    }
}

using System;
using System.Reflection;
using System.Threading;
using System.Threading.Tasks;

internal static class NativeTextInsertionCases
{
    private static int checks;
    private static void Check(bool value, string name) { checks++; if (!value) throw new Exception(name); }
    private static void Set(object target, string property, object value) => target.GetType().GetProperty(property).SetValue(target, value);
    private static object Get(object target, string property) => target.GetType().GetProperty(property).GetValue(target);
    private static object Call(MethodInfo method, object target, params object[] args)
    {
        try { return method.Invoke(target, args); }
        catch (TargetInvocationException error) { throw error.InnerException; }
    }
    private static bool Cancelled(Action action)
    { try { action(); return false; } catch (OperationCanceledException) { return true; } }

    internal static int Run(string executable)
    {
        var assembly = Assembly.LoadFrom(executable);
        var gateType = assembly.GetType("EightWest.Desktop.SessionGate", true);
        var native = assembly.GetType("EightWest.Desktop.NativeTextInsertion", true);
        var contract = assembly.GetType("EightWest.Desktop.DesktopContract", true);
        Func<long> now = () => (long)contract.GetProperty("Now").GetValue(null);
        var gate = Activator.CreateInstance(gateType);
        var grant = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopGrant", true));
        foreach (var key in new[] { "session_id", "task_id", "conversation_id", "epoch" }) Set(grant, key, Guid.NewGuid().ToString("N"));
        Set(grant, "contract", contract.GetField("ControlVersion").GetRawConstantValue());
        Set(grant, "origin_channel", "companion"); Set(grant, "subject", "t1u2");
        Set(grant, "display_name", "Native insertion fixture"); Set(grant, "device_name", "No-input fixture");
        Set(grant, "intent", "Exercise production native delivery with a fake sender");
        Set(grant, "expires_at", now() + 300); Set(grant, "allowed_origins", new string[0]);
        var action = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopAction", true));
        Set(action, "epoch", Get(grant, "epoch")); Set(action, "expires_at", now() + 30);
        Action start = () => Call(gateType.GetMethod("StartFromHumanConsent"), gate, grant, "1", 1, now());
        Action stop = () => Call(gateType.GetMethod("Stop"), gate, "native_text_fixture_stop");
        var deliver = native.GetMethod("Deliver", BindingFlags.NonPublic | BindingFlags.Static);
        Action<Func<bool>, Func<bool>> send = (current, sink) => Call(deliver, null, gate, action, current, sink);
        var calls = 0; Func<bool> accepted = () => { calls++; return true; };
        try
        {
            start(); send(() => true, accepted);
            Check(calls == 1, "active target receives one insertion");
            Check(Cancelled(() => send(() => false, accepted)) && calls == 1, "changed target receives no insertion");
            Set(action, "expires_at", now());
            Check(Cancelled(() => send(() => true, accepted)) && calls == 1, "expired action receives no insertion");
            Set(action, "expires_at", now() + 30); stop();
            Check(Cancelled(() => send(() => true, accepted)) && calls == 1, "Stop before worker dispatch prevents insertion");

            start(); var failed = false;
            try { send(() => true, () => { calls++; return false; }); }
            catch (InvalidOperationException error) { failed = error.Message == "input_not_confirmed"; }
            Check(failed && calls == 2, "failed/timeout send is attempted once and never retried");
            var preparation = assembly.GetType("EightWest.Desktop.DesktopActionPreparation", true);
            var resultArguments = new object[] { "uncertain", "confirmed", null };
            var state = (string)Call(preparation.GetMethod("InputOutcome"), null, resultArguments);
            Check(state == "unknown" && (string)resultArguments[2] == "input_not_confirmed",
                "even later matching readback cannot upgrade uncertain delivery");

            using (var entered = new ManualResetEventSlim())
            using (var release = new ManualResetEventSlim())
            using (var stopped = new ManualResetEventSlim())
            {
                var pending = Task.Run(() => send(() => true, () => { calls++; entered.Set(); return release.Wait(1000); }));
                Check(entered.Wait(1000), "native insertion is dispatched off the caller thread");
                var stopping = Task.Run(() => { stop(); stopped.Set(); });
                Check(!stopped.Wait(20), "Stop and the accepted insertion use the same existing fence");
                release.Set();
                Check(Task.WaitAll(new[] { pending, stopping }, 1000), "Stop completes when the bounded sender returns");
                Check(Cancelled(() => send(() => true, accepted)) && calls == 3, "no insertion follows Stop");
            }
        }
        finally { stop(); }
        Console.WriteLine("PASS " + checks + " native insertion Stop/expiry/target/timeout assertions; no windows, hooks or OS input");
        return 0;
    }
}

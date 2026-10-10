using System;
using System.Collections.Generic;
using System.Drawing;
using System.Reflection;
using System.Linq.Expressions;

internal static class PositionedMouseCases
{
    private const BindingFlags Hidden = BindingFlags.NonPublic | BindingFlags.Instance;
    private static int assertions;
    private static void Check(bool value, string name) { assertions++; if (!value) throw new Exception(name); }
    private static object Field(object value, string name) => value.GetType().GetField(name).GetValue(value);
    private static object Mouse(object input) => Field(Field(input, "Data"), "Mouse");
    private static uint Flags(object input) => (uint)Field(Mouse(input), "Flags");
    private static void Set(object value, string name, object field) => value.GetType().GetProperty(name).SetValue(value, field);

    internal static int Run(Assembly assembly)
    {
        var executorType = assembly.GetType("EightWest.Desktop.DesktopInputExecutor", true);
        var batchMethod = executorType.GetMethod("PositionedMouseBatch", BindingFlags.Static | BindingFlags.NonPublic);
        var action = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopAction", true));
        var observation = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopObservation", true));
        Set(observation, "left", -800); Set(observation, "top", 100);
        Set(action, "x", 120); Set(action, "y", 30); Set(action, "amount", -2);
        var screen = new Rectangle(-1600, -900, 3520, 1940);
        Func<Array> batch = () => (Array)batchMethod.Invoke(null, new object[] { action, observation, screen });
        foreach (var kind in new[] { "click", "double_click", "right_click", "middle_click", "scroll" })
        {
            Set(action, "kind", kind); var events = batch();
            Check(events.Length == (kind == "double_click" ? 5 : kind == "scroll" ? 2 : 3), kind + " has one complete positioned batch");
            var first = events.GetValue(0); var move = Mouse(first);
            Check(Flags(first) == 0xC001 && (int)Field(move, "X") == (int)((long)920 * 65535 / 3519)
                && (int)Field(move, "Y") == (int)((long)1030 * 65535 / 1939), kind + " preserves absolute virtual-screen coordinates");
            foreach (var input in events)
                Check((uint)Field(input, "Type") == 0 && ((UIntPtr)Field(Mouse(input), "Extra")).ToUInt64() == 0x38574553,
                    kind + " tags every input in the mouse-only batch");
            if (kind == "scroll")
                Check(Flags(events.GetValue(1)) == 0x800 && (uint)Field(Mouse(events.GetValue(1)), "Data") == unchecked((uint)-240),
                    "positioned scroll preserves wheel direction/amount");
            else
            {
                var down = kind == "right_click" ? 8u : kind == "middle_click" ? 32u : 2u;
                for (var i = 1; i < events.Length; i += 2)
                    Check(Flags(events.GetValue(i)) == down && Flags(events.GetValue(i + 1)) == down << 1,
                        kind + " includes complete down/up pairs without another input call");
            }
        }
        Set(action, "kind", "click"); Set(action, "x", 5000);
        try { batch(); throw new Exception("outside-screen point accepted"); }
        catch (TargetInvocationException e) { Check(e.InnerException.Message == "outside_screen", "out-of-bounds point is refused before constructing input"); }
        Set(action, "x", 120);
        var completeBatch = batch();

        // Exercise the unchanged production Inject/Track/ReleaseKeys path with
        // a recording sender. No OS input is sent, even on the private desktop.
        var gateType = assembly.GetType("EightWest.Desktop.SessionGate", true);
        var gate = Activator.CreateInstance(gateType);
        var grant = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopGrant", true));
        var now = DateTimeOffset.UtcNow.ToUnixTimeSeconds();
        var contract = assembly.GetType("EightWest.Desktop.DesktopContract", true);
        Set(grant, "contract", contract.GetField("ControlVersion").GetRawConstantValue());
        foreach (var name in new[] { "session_id", "task_id", "conversation_id", "epoch" }) Set(grant, name, Guid.NewGuid().ToString("N"));
        Set(grant, "origin_channel", "companion"); Set(grant, "subject", "t1u2"); Set(grant, "display_name", "Fixture");
        Set(grant, "device_name", "Fixture"); Set(grant, "intent", "Positioned mouse batch recording");
        Set(grant, "expires_at", now + 60); Set(grant, "allowed_origins", new string[0]);
        gateType.GetMethod("StartAuthorizedTask").Invoke(gate, new[] { grant, (object)now });
        var epoch = (string)grant.GetType().GetProperty("epoch").GetValue(grant); Set(action, "epoch", epoch);
        var constructor = executorType.GetConstructors()[0];
        var senderType = constructor.GetParameters()[2].ParameterType;
        var recordings = new List<Array>(); var inserted = uint.MaxValue;
        Func<Array, uint> record = inputs => { recordings.Add(inputs); return Math.Min(inserted, (uint)inputs.Length); };
        var parameter = Expression.Parameter(senderType.GetGenericArguments()[0], "inputs");
        var sender = Expression.Lambda(senderType, Expression.Invoke(Expression.Constant(record), Expression.Convert(parameter, typeof(Array))), parameter).Compile();
        var observer = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopObserver", true), new object[] { 2500 });
        var executor = constructor.Invoke(new[] { gate, observer, sender });
        var inject = executorType.GetMethod("Inject", Hidden); var release = executorType.GetMethod("ReleaseKeys");
        inject.Invoke(executor, new object[] { action, completeBatch });
        Check(recordings.Count == 1 && recordings[0].Length == 3, "one positioned click reaches the production sender exactly once");
        release.Invoke(executor, new object[] { epoch });
        Check(recordings.Count == 1, "a complete positioned click leaves no held button to release");
        recordings.Clear(); inserted = 2;
        try { inject.Invoke(executor, new object[] { action, completeBatch }); throw new Exception("partial positioned click accepted"); }
        catch (TargetInvocationException e) { Check(e.InnerException.Message == "input_refused", "partial mouse delivery remains unconfirmed"); }
        inserted = uint.MaxValue; release.Invoke(executor, new object[] { epoch });
        Check(recordings.Count == 2 && recordings[1].Length == 1 && Flags(recordings[1].GetValue(0)) == 4,
            "partial move/down insertion retains the exact button-up cleanup");
        recordings.Clear(); gateType.GetMethod("Stop").Invoke(gate, new object[] { "native_stop" });
        try { inject.Invoke(executor, new object[] { action, completeBatch }); throw new Exception("stopped mouse action injected"); }
        catch (TargetInvocationException e) { Check(e.InnerException is OperationCanceledException && recordings.Count == 0, "Stop still fences the entire positioned mouse batch"); }
        Console.WriteLine("PASS " + assertions + " positioned mouse batching/partial-delivery assertions (recording sender, no OS input).");
        return assertions;
    }
}

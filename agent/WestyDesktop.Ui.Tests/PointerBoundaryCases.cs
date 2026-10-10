using System;
using System.Collections.Concurrent;
using System.Collections.Generic;
using System.Drawing;
using System.Linq.Expressions;
using System.Reflection;
using System.Runtime.InteropServices;
using System.Runtime.Serialization;
using System.Threading;
using System.Windows.Forms;

internal static class PointerBoundaryCases
{
    private const BindingFlags Hidden = BindingFlags.NonPublic | BindingFlags.Instance;
    private static int assertions;
    private static void Check(bool value, string name) { assertions++; if (!value) throw new Exception(name); }
    private static object Call(object value, string name, params object[] args)
        => value.GetType().GetMethod(name, Hidden | BindingFlags.Public).Invoke(value, args);
    private static void Set(object value, string name, object field) => value.GetType().GetProperty(name).SetValue(value, field);
    private static object Field(object value, string name) => value.GetType().GetField(name).GetValue(value);
    private static object Mouse(object value) => Field(Field(value, "Data"), "Mouse");
    private static void Pump() { for (var i = 0; i < 4; i++) Application.DoEvents(); }

    // A separate callback thread is essential: calling Mouse on the sender's
    // thread would recursively acquire the session lock and hide the deadlock.
    private sealed class CallbackThread : IDisposable
    {
        private readonly BlockingCollection<Action> queue = new BlockingCollection<Action>();
        private readonly Thread thread;
        internal CallbackThread()
        {
            thread = new Thread(() => { foreach (var work in queue.GetConsumingEnumerable()) work(); }) { IsBackground = true };
            thread.SetApartmentState(ApartmentState.STA); thread.Start();
        }
        internal int Run(Func<int> work)
        {
            var done = new ManualResetEventSlim();
            int result = 0; Exception failure = null;
            queue.Add(() => { try { result = work(); } catch (Exception e) { failure = e; } finally { done.Set(); } });
            // On failure the callback may finish after the UI releases its
            // session lock. Leave its event alive for that cleanup path.
            if (!done.Wait(1500)) throw new Exception("Mouse callback blocked behind the sender/session lock");
            done.Dispose(); if (failure != null) throw failure;
            return result;
        }
        public void Dispose() { queue.CompleteAdding(); if (!thread.Join(2000)) throw new Exception("Fixture callback thread did not exit"); queue.Dispose(); }
    }

    private sealed class Fixture : IDisposable
    {
        internal readonly Form Target, Bar;
        internal readonly object Gate, Input, Executor, Action, Observation;
        internal readonly List<Array> Calls = new List<Array>();
        internal readonly List<int> Decisions = new List<int>();
        internal readonly List<string> Diagnostics = new List<string>();
        internal Action BeforeInput, AfterInput, DuringDiagnostic;
        internal int Inserted = int.MaxValue, Reported = -1, Stops;
        internal bool OmitCallbacks, DwordTags;
        internal bool DiagnosticsOutsideLocks = true;
        private readonly PropertyInfo diagnosticSink;
        private readonly object previousDiagnosticSink;
        private readonly object hook;
        private readonly object filter;
        private readonly CallbackThread callbacks = new CallbackThread();
        private readonly string epoch;
        internal Control Button => Bar.Controls[0];
        internal Control Grip => Bar.Controls[1];
        internal bool Pending => (bool)Bar.GetType().GetProperty("PhysicalGesture", Hidden).GetValue(Bar);
        internal bool Active => (bool)Input.GetType().GetProperty("Active").GetValue(Input);

        internal Fixture(Assembly assembly)
        {
            Target = new Form { StartPosition = FormStartPosition.Manual, Bounds = new Rectangle(80, 100, 600, 300) };
            Target.Show(); Target.Activate();
            Gate = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.SessionGate", true));
            Input = Gate.GetType().GetProperty("Input").GetValue(Gate);
            diagnosticSink = assembly.GetType("EightWest.Desktop.CompanionDiagnostics", true).GetProperty("Sink", BindingFlags.Static | BindingFlags.NonPublic);
            previousDiagnosticSink = diagnosticSink.GetValue(null);
            diagnosticSink.SetValue(null, (Action<string>)(line =>
            {
                Diagnostics.Add(line);
                DuringDiagnostic?.Invoke();
                DiagnosticsOutsideLocks &= callbacks.Run(() =>
                {
                    var sessionLock = Gate.GetType().GetField("sync", Hidden).GetValue(Gate);
                    var inputLock = Executor.GetType().GetField("heldSync", Hidden).GetValue(Executor);
                    if (!Monitor.TryEnter(sessionLock)) return 0;
                    try { if (!Monitor.TryEnter(inputLock)) return 0; Monitor.Exit(inputLock); return 1; }
                    finally { Monitor.Exit(sessionLock); }
                }) == 1;
            }));
            var grant = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopGrant", true));
            Set(grant, "contract", assembly.GetType("EightWest.Desktop.DesktopContract").GetField("ControlVersion").GetRawConstantValue());
            foreach (var name in new[] { "session_id", "task_id", "conversation_id", "epoch" }) Set(grant, name, Guid.NewGuid().ToString("N"));
            Set(grant, "origin_channel", "companion"); Set(grant, "subject", "t1u2"); Set(grant, "display_name", "Fixture");
            Set(grant, "device_name", "Fixture"); Set(grant, "intent", "Private mouse boundary fixture");
            Set(grant, "expires_at", DateTimeOffset.UtcNow.ToUnixTimeSeconds() + 60); Set(grant, "allowed_origins", new string[0]);
            epoch = (string)grant.GetType().GetProperty("epoch").GetValue(grant);
            Call(Gate, "StartAuthorizedTask", grant, DateTimeOffset.UtcNow.ToUnixTimeSeconds());
            Bar = (Form)Activator.CreateInstance(assembly.GetType("EightWest.Desktop.ControlBar", true), Hidden | BindingFlags.Public, null,
                new object[] { (Action)(() => { Stops++; Call(Gate, "Stop", "native_stop"); }) }, null);
            Set(Bar, "Controlling", true); Bar.Show(); Pump();
            hook = FormatterServices.GetUninitializedObject(assembly.GetType("EightWest.Desktop.NativePhysicalInputControl", true));
            hook.GetType().GetField("gate", Hidden).SetValue(hook, Gate);
            filter = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.ControlBarMouse", true), Hidden | BindingFlags.Public, null, new object[] { Bar }, null);
            hook.GetType().GetField("barMouse", Hidden).SetValue(hook, filter);
            var constructor = assembly.GetType("EightWest.Desktop.DesktopInputExecutor", true).GetConstructors()[0];
            var senderType = constructor.GetParameters()[2].ParameterType;
            Func<Array, uint> send = values =>
            {
                Calls.Add(values); var before = BeforeInput; BeforeInput = null; before?.Invoke();
                var count = Math.Min(Inserted, values.Length);
                if (!OmitCallbacks)
                    for (var i = 0; i < count; i++)
                    {
                        var mouse = Mouse(values.GetValue(i)); var flags = (uint)Field(mouse, "Flags");
                        var message = (flags & 1) != 0 ? 0x0200 : (flags & 2) != 0 ? 0x0201 : (flags & 4) != 0 ? 0x0202
                            : (flags & 8) != 0 ? 0x0204 : (flags & 16) != 0 ? 0x0205 : (flags & 32) != 0 ? 0x0207 : (flags & 64) != 0 ? 0x0208 : 0x020A;
                        var tag = (UIntPtr)Field(mouse, "Extra");
                        if (DwordTags) tag = new UIntPtr((uint)(tag.ToUInt64() & uint.MaxValue));
                        Decisions.Add(Callback(message, new Point(120, 140), true, tag));
                    }
                var after = AfterInput; AfterInput = null; after?.Invoke();
                return (uint)(Reported < 0 ? count : Reported);
            };
            var parameter = Expression.Parameter(senderType.GetGenericArguments()[0], "events");
            var sender = Expression.Lambda(senderType, Expression.Invoke(Expression.Constant(send), Expression.Convert(parameter, typeof(Array))), parameter).Compile();
            var observer = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopObserver", true), new object[] { 2500 });
            Executor = constructor.Invoke(new[] { Gate, observer, sender });
            Action = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopAction", true));
            Observation = Activator.CreateInstance(assembly.GetType("EightWest.Desktop.DesktopObservation", true));
            Set(Action, "epoch", epoch); Set(Action, "kind", "click"); Set(Action, "x", 40); Set(Action, "y", 40);
            Set(Action, "task_id", grant.GetType().GetProperty("task_id").GetValue(grant)); Set(Action, "action_id", Guid.NewGuid().ToString("N"));
            Set(Observation, "left", Target.Left); Set(Observation, "top", Target.Top);
        }
        internal int Callback(int message, Point point, bool injected = false, UIntPtr tag = default(UIntPtr))
            => callbacks.Run(() =>
            {
                var memory = Marshal.AllocHGlobal(Marshal.SizeOf(typeof(MouseData)));
                try
                {
                    Marshal.StructureToPtr(new MouseData { X = point.X, Y = point.Y, Flags = injected ? 1u : 0, Extra = tag }, memory, false);
                    return ((IntPtr)Call(hook, "Mouse", 0, new IntPtr(message), memory)).ToInt32();
                }
                finally { Marshal.FreeHGlobal(memory); }
            });
        internal void Queue(Control control, bool up)
        {
            var point = control.PointToScreen(new Point(20, 20)); var message = up ? 0x0202 : 0x0201;
            Check(Callback(message, point) == 0, "owned physical " + (up ? "release" : "press") + " accepted on separate callback thread");
            Check(PostMessage(control.Handle, (uint)message, new IntPtr(up ? 0 : 1), new IntPtr(20 | (20 << 16))), "accepted gesture queued to owned HWND");
        }
        internal bool Try() => (bool)Call(Executor, "TryPositionedMouse", Action, Observation);
        internal void LegacyPreparedSend()
        {
            var point = new Point(Target.Left + 40, Target.Top + 40);
            Check((bool)Bar.GetType().GetMethod("PreparePointer", BindingFlags.Static | BindingFlags.NonPublic).Invoke(null, new object[] { point }),
                "frozen source completed pointer preparation before the test press");
            var events = Executor.GetType().GetMethod("PositionedMouseBatch", BindingFlags.Static | BindingFlags.NonPublic)
                .Invoke(null, new object[] { Action, Observation, SystemInformation.VirtualScreen });
            Call(Executor, "Inject", Action, events);
        }
        internal void LegacyQueuedPress()
        {
            // Isolate the placement gap from the separate Grant-lock defect.
            // This calls the frozen physical filter without its outer callback.
            var point = Grip.PointToScreen(new Point(20, 20));
            Check(callbacks.Run(() => (bool?)Call(filter, "Filter", 0x0201, point, false, true, epoch) == false ? 0 : 1) == 0,
                "frozen filter accepts a press after preparation");
            Check(PostMessage(Grip.Handle, 0x0201, new IntPtr(1), new IntPtr(20 | (20 << 16))), "frozen accepted press queued before recorded sender");
        }
        internal void Release() => Call(Executor, "ReleaseKeys", epoch);
        internal void Refused()
        {
            try { Try(); throw new Exception("unconfirmed pointer input reported as delivered"); }
            catch (TargetInvocationException e) { Check(e.InnerException.Message == "input_refused", "partial or unacknowledged pointer delivery stays uncertain"); }
        }
        public void Dispose()
        {
            BeforeInput = AfterInput = null; OmitCallbacks = false; Inserted = int.MaxValue; Reported = -1;
            Call(Gate, "Stop", "fixture_closed"); Bar.Dispose(); Target.Dispose(); callbacks.Dispose();
            diagnosticSink.SetValue(null, previousDiagnosticSink); Pump();
        }
    }

    internal static int Confirmation(Assembly assembly, bool baseline)
    {
        if (baseline)
        {
            using (var f = new Fixture(assembly))
            {
                var batchType = assembly.GetType("EightWest.Desktop.ControlBarPointerBatch", true);
                object pending = null;
                f.BeforeInput = () => pending = batchType.GetField("current", BindingFlags.Static | BindingFlags.NonPublic).GetValue(null);
                f.DwordTags = true; f.Refused();
                Check(f.Calls.Count == 1 && f.Calls[0].Length == 3 && f.Decisions.Count == 3 && f.Decisions.TrueForAll(value => value == 0),
                    "frozen private17 passes move/down/up but rejects confirmation when Windows drops the tag's high DWORD");
                var tag = (UIntPtr)Field(Mouse(f.Calls[0].GetValue(0)), "Extra");
                Check(tag.ToUInt64() > uint.MaxValue, "the frozen sender depends on a 64-bit tag");
                var receipt = batchType.GetField("receipt", Hidden).GetValue(pending);
                Check((int)receipt.GetType().GetField("Seen", Hidden).GetValue(receipt) == 0
                    && (uint)receipt.GetType().GetField("Passed", Hidden).GetValue(receipt) == 0
                    && !(bool)receipt.GetType().GetField("Vetoed", Hidden).GetValue(receipt), "frozen batch records zero confirmations despite three passed input events");
                Console.WriteLine("FROZEN COUNTERS inserted=3 seen=0 passed=0 vetoed=false; all three simulated input events passed.");
            }
            Console.WriteLine("REPRODUCED private17 input_refused after all three callback events passed with the observed DWORD tag truncation; no OS input.");
            return assertions;
        }
        foreach (var kind in new[] { "click", "double_click", "right_click", "middle_click", "scroll" })
        using (var f = new Fixture(assembly))
        {
            var batchType = assembly.GetType("EightWest.Desktop.ControlBarPointerBatch", true);
            object pending = null;
            f.BeforeInput = () => pending = batchType.GetField("current", BindingFlags.Static | BindingFlags.NonPublic).GetValue(null);
            f.DwordTags = true; Set(f.Action, "kind", kind); Set(f.Action, "amount", -2);
            Check(f.Try() && f.Calls.Count == 1 && f.Decisions.TrueForAll(value => value == 0), kind + " confirms one complete DWORD-tagged batch");
            if (kind == "click")
            {
                var receipt = batchType.GetField("receipt", Hidden).GetValue(pending);
                Check((int)receipt.GetType().GetField("Seen", Hidden).GetValue(receipt) == 3
                    && (uint)receipt.GetType().GetField("Passed", Hidden).GetValue(receipt) == 7,
                    "corrected click retains all three hook acknowledgements across the DWORD boundary");
                Console.WriteLine("CORRECTED COUNTERS inserted=3 seen=3 passed=7 vetoed=false; one confirmed simulated batch.");
            }
            foreach (var value in f.Calls[0])
                Check(((UIntPtr)Field(Mouse(value), "Extra")).ToUInt64() <= uint.MaxValue, kind + " identity survives the observed Windows tag boundary");
            Check(f.Diagnostics.Count == 0 && f.Active, "normal confirmation neither logs a failure nor releases the task");
        }
        using (var f = new Fixture(assembly))
        {
            f.DwordTags = true; Check(f.Try(), "first DWORD-tagged batch delivered");
            var old = (UIntPtr)Field(Mouse(f.Calls[0].GetValue(0)), "Extra");
            f.BeforeInput = () => Check(f.Callback(0x0202, new Point(120, 140), true, old) == 1,
                "a closed batch cannot borrow the next batch's receipt or later capture");
            Check(f.Try() && (UIntPtr)Field(Mouse(f.Calls[1].GetValue(0)), "Extra") != old, "next batch uses a distinct DWORD identity");
            Check(f.Callback(0x0200, new Point(120, 140), true, new UIntPtr(0x76543210)) == 0,
                "unrelated injected tags retain the existing policy instead of being claimed by a broad prefix");
        }
        using (var f = new Fixture(assembly))
        {
            f.DwordTags = true; f.Inserted = 2; f.Refused();
            Check(f.Diagnostics.Count == 1 && f.Diagnostics[0].Contains("expected=3 inserted=2 seen=2 passed=3 vetoed=false")
                && f.DiagnosticsOutsideLocks, "partial delivery logs exact numeric evidence after sender/session locks unwind");
            f.Inserted = int.MaxValue; f.Release();
            Check(f.Calls.Count == 2 && f.Calls[1].Length == 1 && (uint)Field(Mouse(f.Calls[1].GetValue(0)), "Flags") == 4,
                "partial DWORD-tagged input stays uncertain and keeps its required button-up cleanup");
        }
        using (var f = new Fixture(assembly))
        {
            f.DwordTags = true; f.OmitCallbacks = true; f.Refused();
            Check(f.Calls.Count == 1 && f.Diagnostics.Count == 1 && f.Diagnostics[0].Contains("expected=3 inserted=3 seen=0 passed=0 vetoed=false"),
                "missing acknowledgement remains uncertain, records its evidence and never repeats the click");
        }
        using (var f = new Fixture(assembly))
        {
            f.DwordTags = true; f.BeforeInput = () => Call(f.Input, "Release");
            try { f.Try(); throw new Exception("released DWORD-tagged batch was confirmed"); }
            catch (TargetInvocationException error) { Check(error.InnerException is OperationCanceledException, "Stop still cancels DWORD-tagged injection"); }
            Check(f.Decisions.Count == 3 && f.Decisions[0] == 1 && f.Decisions[1] == 1 && f.Decisions[2] == 0
                && f.Diagnostics.Count == 1 && f.Diagnostics[0].Contains("reason=stopped"), "DWORD tags retain the Stop policy and release event");
        }
        using (var f = new Fixture(assembly))
        {
            const string content = "DO_NOT_LOG_TYPED_TEXT_OR_URL";
            f.BeforeInput = () => { throw new InvalidOperationException(content); };
            f.DuringDiagnostic = () => Check(f.Callback(0x0201, new Point(120, 140), true,
                (UIntPtr)Field(Mouse(f.Calls[0].GetValue(0)), "Extra")) == 1,
                "failed batch closes before diagnostic I/O can delay or admit a late event");
            try { f.Try(); throw new Exception("sender exception was swallowed"); }
            catch (TargetInvocationException error) { Check(error.InnerException.Message == content, "diagnostics preserve the original sender exception"); }
            Check(f.Diagnostics.Count == 1 && !f.Diagnostics[0].Contains(content) && f.Diagnostics[0].Contains("inserted=-1")
                && f.DiagnosticsOutsideLocks, "failure evidence excludes exception messages and input contents");
        }
        Console.WriteLine("PASS " + assertions + " pointer confirmation/tag/diagnostic assertions; Windows DWORD transport simulated from the local raw probe, no OS input.");
        return assertions;
    }

    internal static int Reproduce(Assembly assembly)
    {
        if (assembly.GetType("EightWest.Desktop.ControlBarPointerBatch") != null) throw new Exception("Baseline mode requires frozen 6bc source");
        using (var f = new Fixture(assembly))
        {
            f.OmitCallbacks = true; f.BeforeInput = f.LegacyQueuedPress; f.LegacyPreparedSend();
            Check(f.Pending && !f.Grip.Capture && f.Calls.Count == 1 && f.Calls[0].Length == 3,
                "REPRO: frozen source sends the complete task click while an accepted owned press is pending");
        }
        using (var f = new Fixture(assembly))
        {
            f.BeforeInput = () => f.Queue(f.Grip, false);
            try { f.LegacyPreparedSend(); throw new Exception("frozen callback lock defect was not reproduced"); }
            catch (TargetInvocationException error)
            {
                Exception cause = error; while (cause.InnerException != null) cause = cause.InnerException;
                Check(cause.Message == "Mouse callback blocked behind the sender/session lock", "REPRO: frozen callback waits on the sender's session lock");
            }
        }
        Console.WriteLine("REPRODUCED frozen 6bc preparation/press gap and hook/session deadlock using private queued HWNDs and a recording sender; no OS input.");
        return assertions;
    }

    internal static int Run(Assembly assembly)
    {
        using (var f = new Fixture(assembly))
        {
            var focus = GetFocus();
            f.BeforeInput = () => { f.Queue(f.Button, false); Check(!f.Button.Capture, "accepted press is pending before UI capture"); };
            Check(!f.Try() && f.Decisions.Count == 3 && f.Decisions.TrueForAll(value => value == 1),
                "press after preparation vetoes move/down/up before any event reaches a window");
            Check(f.Pending && f.Active && f.Calls.Count == 1, "veto preserves the user's pending gesture and active task");
            f.Release(); Check(f.Calls.Count == 1, "vetoed full batch has no cleanup up to end the user's gesture");
            Pump(); Check(f.Button.Capture, "owned button processes its queued press after sender returns");
            var oldTag = (UIntPtr)Field(Mouse(f.Calls[0].GetValue(0)), "Extra");
            Check(f.Callback(0x0202, f.Button.PointToScreen(new Point(20, 20)), true, oldTag) == 1 && f.Button.Capture,
                "abandoned batch cannot send a later release through owned capture");
            f.Queue(f.Button, true);
            Check(f.Pending && !f.Try() && f.Calls.Count == 1, "queued up retains the gesture fence until the UI consumes it");
            Pump(); Check(!f.Pending && !f.Button.Capture, "UI release completes its pending gesture");
            Check(f.Stops == 1 && !f.Active, "the queued Take control click still stops the task");
            Check(GetFocus() == focus, "contended Take control does not focus the bar");
        }
        using (var f = new Fixture(assembly))
        {
            f.BeforeInput = () => f.Queue(f.Grip, false);
            Check(!f.Try(), "pending grip press vetoes positioned input"); Pump();
            Check(f.Grip.Capture && !f.Try() && f.Calls.Count == 1, "owned drag holds capture and prevents a second sender call");
            f.Queue(f.Grip, true); Check(f.Pending, "grip release is pending until UI processing"); Pump();
            Check(!f.Pending && !f.Grip.Capture && f.Try(), "released grip permits one new positioned batch");
            Check(f.Calls.Count == 2 && f.Decisions.GetRange(3, 3).TrueForAll(value => value == 0) && f.Active,
                "only the new full batch passes after drag release without cancelling the task");
        }
        using (var f = new Fixture(assembly))
        {
            f.BeforeInput = () => { f.Queue(f.Grip, false); f.Queue(f.Grip, true); };
            Check(!f.Try() && f.Pending && !f.Grip.Capture, "press and up queued before sender remain protected before any UI capture");
            Pump(); Check(!f.Pending && f.Try(), "processing the queued pair allows a fresh batch");
        }
        using (var f = new Fixture(assembly))
        {
            f.BeforeInput = () => f.Queue(f.Grip, false); f.Inserted = 2;
            f.Refused(); f.Release();
            Check(f.Calls.Count == 1 && f.Pending && f.Decisions.TrueForAll(value => value == 1),
                "a vetoed partial move/down never manufactures a cleanup up into the user's press");
            Pump(); f.Queue(f.Grip, true); Pump();
        }
        using (var f = new Fixture(assembly))
        {
            f.BeforeInput = () => f.Queue(f.Grip, false); f.Reported = 0;
            Check(!f.Try() && f.Decisions.Count == 3 && f.Decisions.TrueForAll(value => value == 1),
                "complete veto receipts establish zero delivery even when the sender reports zero insertions");
            f.Release(); Check(f.Calls.Count == 1, "a witnessed zero-delivery batch has no cleanup input");
            Pump(); f.Queue(f.Grip, true); Pump();
        }
        using (var f = new Fixture(assembly))
        {
            f.Inserted = 2; f.Refused(); f.Inserted = int.MaxValue; f.Release();
            Check(f.Calls.Count == 2 && f.Calls[1].Length == 1 && (uint)Field(Mouse(f.Calls[1].GetValue(0)), "Flags") == 4
                && f.Decisions.TrueForAll(value => value == 0), "a forwarded partial down retains the exact original button-up cleanup");
        }
        using (var f = new Fixture(assembly))
        {
            f.Inserted = 2; f.AfterInput = () => f.Queue(f.Grip, false); f.Refused(); Pump();
            f.Inserted = int.MaxValue; f.Release();
            Check(f.Calls.Count == 2 && f.Decisions[2] == 1 && f.Grip.Capture && f.Pending,
                "partial-send cleanup cannot release a later accepted physical bar drag");
            f.Queue(f.Grip, true); Pump(); Check(!f.Pending && !f.Grip.Capture, "the later drag still receives its own release");
        }
        using (var f = new Fixture(assembly))
        {
            f.AfterInput = () => f.Queue(f.Grip, false);
            Check(f.Try() && f.Decisions.TrueForAll(value => value == 0) && f.Pending,
                "press after the complete batch does not retroactively retry already forwarded input");
            Check(!f.Try() && f.Calls.Count == 1, "the next action waits for the later accepted gesture");
            Pump(); f.Queue(f.Grip, true); Pump();
        }
        using (var f = new Fixture(assembly))
        {
            Call(f.Gate, "Stop", "native_stop");
            try { f.Try(); throw new Exception("stopped pointer action entered sender"); }
            catch (TargetInvocationException error)
            { Check(error.InnerException is OperationCanceledException && f.Calls.Count == 0, "Stop still wins before the mouse-only sender"); }
        }
        using (var f = new Fixture(assembly))
        {
            f.BeforeInput = () => Call(f.Input, "Release");
            try { f.Try(); throw new Exception("released input lease reported delivered"); }
            catch (TargetInvocationException error)
            { Check(error.InnerException is OperationCanceledException, "lease release during the mouse send remains stopped"); }
            Check(f.Decisions.Count == 3 && f.Decisions[0] == 1 && f.Decisions[1] == 1 && f.Decisions[2] == 0,
                "new pointer tags still obey cancellation policy and allow the original release event");
        }
        using (var f = new Fixture(assembly))
        {
            f.Inserted = 2; f.Reported = 3; f.Refused();
            f.Inserted = int.MaxValue; f.Reported = -1; f.Release();
            Check(f.Calls.Count == 2 && f.Calls[1].Length == 1 && (uint)Field(Mouse(f.Calls[1].GetValue(0)), "Flags") == 4,
                "a missing up receipt cannot clear a witnessed down or lose its cleanup release");
        }
        using (var f = new Fixture(assembly))
        {
            f.OmitCallbacks = true; f.Refused();
            var tag = (UIntPtr)Field(Mouse(f.Calls[0].GetValue(0)), "Extra");
            Check(f.Callback(0x0201, new Point(120, 140), true, tag) == 1,
                "missing callback evidence is uncertain and its abandoned input cannot appear later");
            f.OmitCallbacks = false; f.Release();
            Check(f.Calls.Count == 2 && f.Calls[1].Length == 1 && (uint)Field(Mouse(f.Calls[1].GetValue(0)), "Flags") == 4,
                "missing callback evidence retains cleanup for a possibly inserted down");
        }
        Console.WriteLine("PASS " + assertions + " positioned-input boundary assertions (separate callback thread, queued private HWND gestures, no OS input).");
        return assertions;
    }
    [StructLayout(LayoutKind.Sequential)] private struct MouseData { public int X, Y; public uint Data, Flags, Time; public UIntPtr Extra; }
    [DllImport("user32.dll")] private static extern bool PostMessage(IntPtr window, uint message, IntPtr wParam, IntPtr lParam);
    [DllImport("user32.dll")] private static extern IntPtr GetFocus();
}

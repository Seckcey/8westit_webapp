using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.Linq;
using System.Threading;
using System.Threading.Tasks;

namespace EightWest.Agent.Tests
{
    internal static class EndpointTerminalCadenceTests
    {
        public static async Task Run(Action<bool, string> check)
        {
            var draws = 0;
            var idle = new EndpointTerminalCadence(() => 0, max => draws++ % 2 == 0 ? 0 : max - 1, () => 0);
            check(idle.BeginWait() == 10000 && idle.BeginWait() == 9000 && idle.BeginWait() == 10000,
                "each idle wait draws fresh jitter including both the 9 and 10 second limits");

            long now = 0;
            var active = 1;
            var cadence = new EndpointTerminalCadence(() => now, max => 0, () => active);
            check(cadence.BeginWait() == 2000, "a running session polls every two seconds");
            now = 120000;
            check(cadence.BeginWait() == 2000, "a long-running session keeps recording activity");
            active = 0;
            now += 59999;
            check(cadence.BeginWait() == 2000, "the two-second cadence lasts through the recent window");
            now++;
            check(cadence.BeginWait() == 10000, "idle cadence resumes at sixty seconds without activity");

            await PollResults(check);
            await MeasureHours(check);
            await MidWaitSession(check);
            await StopDuringIdle(check);
        }

        // Drive the same poll loop as the service. Only the clock, delay, and local peer are synthetic.
        private static async Task<List<long>> PollTimes(long until, Func<long, int> active,
            Func<long, CancellationToken, Task<string>> poll, Func<int, int> random, Func<long, Task> duringWait = null)
        {
            long now = 0;
            var times = new List<long>();
            var cadence = new EndpointTerminalCadence(() => now, random, () => active(now));
            using (var stop = new CancellationTokenSource())
            {
                await EndpointTerminalScheduler.Run(token =>
                {
                    times.Add(now);
                    return poll(now, token);
                }, cadence, stop.Token, async (milliseconds, token) =>
                {
                    if (milliseconds <= 0) throw new InvalidOperationException("Virtual delay must advance time");
                    now += milliseconds;
                    if (duringWait != null) await duringWait(now);
                    if (now >= until) stop.Cancel();
                    token.ThrowIfCancellationRequested();
                });
            }
            return times;
        }

        private static async Task PollResults(Action<bool, string> check)
        {
            var recent = Enumerable.Range(0, 31).Select(i => i * 2000L).Concat(new[] { 70000L });
            var idle = Enumerable.Range(0, 8).Select(i => i * 10000L);
            foreach (var state in new[] { "awaiting_approval", "reconciled", "busy", "completed", "cancelled", "unknown", "idle", "unsupported", "exception" })
            {
                var times = await PollTimes(70001, now => 0, (now, token) =>
                {
                    if (now == 0 && state == "exception") throw new InvalidOperationException("Synthetic poll failure");
                    if (now == 0) return Task.FromResult(state);
                    return Task.FromException<string>(new InvalidOperationException("Synthetic later failure"));
                }, max => 0);
                var expected = state == "idle" || state == "unsupported" || state == "exception" ? idle : recent;
                check(times.SequenceEqual(expected), state + " sets the expected cadence and later failed polls keep it");
            }

            // A short action can finish between observations of ActiveCount. Publish its reply on a
            // separate thread and hold virtual time there until the completing continuation returns.
            var reply = new TaskCompletionSource<string>();
            long completedAt = 0;
            var delayed = await PollTimes(15000, now => 0, (now, token) =>
            {
                if (now != 0) return Task.FromResult("idle");
                token.Register(() => reply.TrySetCanceled());
                return reply.Task;
            }, max => 0, now =>
            {
                if (now < 2500 || reply.Task.IsCompleted) return Task.CompletedTask;
                completedAt = now;
                return Task.Run(() => reply.SetResult("completed"));
            });
            check(completedAt > 0 && delayed.Count > 2 && delayed[1] >= completedAt && delayed[1] < 9000 && delayed[1] - completedAt <= 2000
                && delayed[2] - delayed[1] == 2000, "a concurrent poll result shortens the idle wait and starts the recent window");
        }

        private static async Task MeasureHours(Action<bool, string> check)
        {
            const int hour = 3600000;
            const int fiveMinutes = 300000;
            var idle = await PollTimes(hour, now => 0, (now, token) => Task.FromResult("idle"), new Random(42).Next);
            var intervals = idle.Skip(1).Zip(idle, (later, earlier) => later - earlier).ToArray();
            check(idle[0] == 0 && intervals.All(ms => ms >= 9000 && ms <= 10000) && intervals.Distinct().Count() > 1,
                "the first poll is immediate and all simulated idle intervals vary within 9 to 10 seconds");
            var fewer = PrintMeasurement("terminal idle polls per hour", idle.Count);
            check(fewer >= 78, "an idle hour uses at least 78 percent fewer polls");

            var mixed = await PollTimes(hour, now => now < fiveMinutes ? 1 : 0,
                (now, token) => Task.FromResult(now == fiveMinutes ? "completed" : "idle"), new Random(42).Next);
            PrintMeasurement("terminal polls per hour with one five-minute session", mixed.Count);
            check(mixed.Count > idle.Count && mixed.Count < 1800 &&
                mixed.Take(181).SequenceEqual(Enumerable.Range(0, 181).Select(i => i * 2000L)),
                "the five-minute session and its recent minute poll at two seconds before idle savings resume");
        }

        private static double PrintMeasurement(string label, int polls)
        {
            var fewer = 100.0 * (1800 - polls) / 1800;
            Console.WriteLine(string.Format(CultureInfo.InvariantCulture, "{0}: {1} (was 1800), {2:F1}% fewer", label, polls, fewer));
            return fewer;
        }

        private static async Task MidWaitSession(Action<bool, string> check)
        {
            const int sessionStarts = 2001;
            var times = await PollTimes(10001, now => now >= sessionStarts ? 1 : 0,
                (now, token) => now == 0 ? HoldUntilStop(token) : Task.FromResult("idle"), max => 0);
            check(times.Count > 1 && times[0] == 0 && times[1] >= sessionStarts && times[1] - sessionStarts <= 2000,
                "an in-flight poll gaining a local session during an idle wait triggers a poll within two seconds");
        }

        private static async Task<string> HoldUntilStop(CancellationToken token)
        {
            await Task.Delay(Timeout.Infinite, token);
            return "cancelled";
        }

        private static async Task StopDuringIdle(Action<bool, string> check)
        {
            var clock = Stopwatch.StartNew();
            var draws = 0;
            var polls = 0;
            var cadence = new EndpointTerminalCadence(() => clock.ElapsedMilliseconds, max => { draws++; return 0; }, () => 0);
            using (var stop = new CancellationTokenSource())
            {
                var work = EndpointTerminalScheduler.Run(token => { polls++; return Task.FromResult("idle"); }, cadence, stop.Token);
                check(polls == 1 && draws == 1 && !work.IsCompleted, "the scheduler starts its ten-second idle wait after the first poll");
                stop.Cancel();
                var settled = await Task.WhenAny(work, Task.Delay(1000));
                check(settled == work && polls == 1, "shutdown interrupts the idle wait promptly without another poll");
                if (settled == work) await work;
            }
        }
    }
}

using System;
using System.Diagnostics;
using System.Linq;
using System.Threading;
using System.Windows.Forms;

namespace EightWest.Desktop
{
    // One positioned batch has its own tag. A physical bar press accepted after
    // UI preparation vetoes the entire batch before its first event is queued.
    // The hook uses immutable snapshots and CAS only; it never waits on the UI,
    // session or held-input locks which the sender may own.
    internal sealed class ControlBarPointerBatch : IDisposable
    {
        internal sealed class Receipt
        {
            internal readonly int Seen;
            internal readonly uint Passed;
            internal readonly bool Vetoed, Closed;
            internal Receipt(int seen, uint passed, bool vetoed, bool closed)
            { Seen = seen; Passed = passed; Vetoed = vetoed; Closed = closed; }
        }
        private static ControlBarPointerBatch current;
        // Mouse input can arrive at WH_MOUSE_LL with only the low DWORD of
        // dwExtraInfo preserved, even in a 64-bit process. Keep identity there.
        // A process-specific start reduces collisions between companions;
        // the issued range also recognizes abandoned batches without claiming
        // unrelated tags sharing a short prefix. Never wrap/reuse an identity.
        private static readonly uint tagBase = 0x80000000u | (unchecked((uint)Guid.NewGuid().GetHashCode()) & 0x3fffffffu);
        private static int sequence;
        private readonly ControlBar[] bars;
        private readonly long[] revisions;
        private Receipt receipt = new Receipt(0, 0, false, false);
        internal readonly UIntPtr Tag;

        internal ControlBarPointerBatch()
        {
            bars = Application.OpenForms.OfType<ControlBar>().Where(bar => bar.Visible).ToArray();
            if (bars.Any(bar => bar.InvokeRequired)) throw new InvalidOperationException("control_bar_thread");
            revisions = bars.Select(bar => bar.PointerRevision).ToArray();
            Tag = new UIntPtr(checked(tagBase + (uint)Interlocked.Increment(ref sequence)));
            if (Interlocked.CompareExchange(ref current, this, null) != null) throw new InvalidOperationException("pointer_batch_busy");
        }
        internal static bool IsTag(UIntPtr tag)
        {
            var value = tag.ToUInt64();
            return value <= uint.MaxValue && value > tagBase && value <= (ulong)tagBase + (uint)Volatile.Read(ref sequence);
        }
        internal static bool Suppress(UIntPtr tag, bool policySuppresses)
        {
            var batch = Volatile.Read(ref current);
            // An expired/abandoned tagged batch must not enter later capture.
            if (batch == null || batch.Tag != tag) return true;
            while (true)
            {
                var before = Volatile.Read(ref batch.receipt);
                if (before.Closed) return true;
                var veto = before.Vetoed;
                if (before.Seen == 0)
                    for (var i = 0; i < batch.bars.Length; i++)
                        veto |= batch.bars[i].PhysicalGesture || batch.bars[i].PointerRevision != batch.revisions[i]
                            || ControlBarMouse.HasOwnedCapture(batch.bars[i].VisibleHandle);
                var suppress = veto || policySuppresses;
                var after = new Receipt(before.Seen + 1, before.Passed | (suppress ? 0u : 1u << before.Seen), veto, false);
                if (Interlocked.CompareExchange(ref batch.receipt, after, before) == before) return suppress;
            }
        }
        internal Receipt Finish(int inserted)
        {
            // Normally all callbacks ran inside SendInput. Also tolerate delayed
            // callback delivery, without requiring the UI to process a gesture.
            // Bound the acknowledgement wait to one second. Missing receipts
            // remain uncertain; they are never retried or confirmed.
            var wait = Stopwatch.StartNew();
            while (Volatile.Read(ref receipt).Seen < inserted && wait.ElapsedMilliseconds < 1000) Thread.Sleep(1);
            return Close();
        }
        private Receipt Close()
        {
            while (true)
            {
                var before = Volatile.Read(ref receipt);
                if (before.Closed) return before;
                var after = new Receipt(before.Seen, before.Passed, before.Vetoed, true);
                if (Interlocked.CompareExchange(ref receipt, after, before) == before) return after;
            }
        }
        public void Dispose()
        { Close(); Interlocked.CompareExchange(ref current, null, this); }
    }
}

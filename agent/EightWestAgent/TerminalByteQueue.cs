using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Threading;

namespace EightWest.Agent
{
    /// <summary>One writer per session, bounded including the in-flight item. Producers never
    /// do IO. A zero enqueue timeout is used on the realtime receive thread; output readers
    /// may wait briefly for capacity. Failure notification/cleanup always runs off the producer.</summary>
    public sealed class TerminalByteQueue : IDisposable
    {
        public const int CapacityBytes = 256 * 1024;
        public const int CapacityFrames = 256;
        public const int IoTimeoutMilliseconds = 2000;
        private readonly object _gate = new object();
        private readonly Queue<byte[]> _items = new Queue<byte[]>();
        private readonly CancellationTokenSource _stop = new CancellationTokenSource();
        private readonly Action<byte[], CancellationToken> _write;
        private readonly Action<string> _failed;
        private readonly string _overflowReason, _timeoutReason;
        private readonly int _timeout;
        private int _bytes, _frames;
        private bool _closed, _started, _complete;
        private Action _drained;

        public TerminalByteQueue(Action<byte[], CancellationToken> write, Action<string> failed,
            string overflowReason, string timeoutReason, int timeoutMilliseconds = IoTimeoutMilliseconds)
        {
            _write = write ?? throw new ArgumentNullException(nameof(write));
            _failed = failed ?? throw new ArgumentNullException(nameof(failed));
            _overflowReason = overflowReason;
            _timeoutReason = timeoutReason;
            if (timeoutMilliseconds <= 0) throw new ArgumentOutOfRangeException(nameof(timeoutMilliseconds));
            _timeout = timeoutMilliseconds;
        }

        public int PendingBytes { get { lock (_gate) return _bytes; } }

        public void Start()
        {
            lock (_gate)
            {
                if (_started || _closed) return;
                _started = true;
                new Thread(Run) { IsBackground = true, Name = "MilepostTerminalWriter" }.Start();
            }
        }

        public bool Enqueue(byte[] bytes, int waitMilliseconds = 0)
        {
            if (bytes == null || bytes.Length == 0) return true;
            var watch = Stopwatch.StartNew();
            lock (_gate)
            {
                while (!_closed && !_complete && bytes.Length <= CapacityBytes
                    && (_bytes > CapacityBytes - bytes.Length || _frames >= CapacityFrames))
                {
                    int remaining = waitMilliseconds - (int)watch.ElapsedMilliseconds;
                    if (remaining <= 0) break;
                    Monitor.Wait(_gate, remaining);
                }
                if (_closed || _complete) return false;
                if (bytes.Length <= CapacityBytes && _bytes <= CapacityBytes - bytes.Length
                    && _frames < CapacityFrames)
                {
                    // Ownership stays with the caller; cap checks precede the copy/allocation.
                    _items.Enqueue((byte[])bytes.Clone());
                    _bytes += bytes.Length;
                    _frames++;
                    Monitor.PulseAll(_gate);
                    return true;
                }
            }
            Fail(_overflowReason);
            return false;
        }

        public void Complete(Action drained)
        {
            lock (_gate)
            {
                if (_closed || _complete) return;
                _complete = true;
                _drained = drained;
                Monitor.PulseAll(_gate);
            }
        }

        private void Run()
        {
            while (true)
            {
                byte[] bytes = null;
                Action drained = null;
                lock (_gate)
                {
                    while (!_closed && !_complete && _items.Count == 0) Monitor.Wait(_gate);
                    if (_closed) return;
                    if (_items.Count != 0) bytes = _items.Dequeue();
                    else { drained = _drained; _closed = true; }
                }
                if (bytes == null)
                {
                    try { drained?.Invoke(); } catch { }
                    return;
                }
                try
                {
                    using (var deadline = CancellationTokenSource.CreateLinkedTokenSource(_stop.Token))
                    using (deadline.Token.Register(() => { if (!_stop.IsCancellationRequested) Fail(_timeoutReason); }))
                    {
                        try
                        {
                            deadline.CancelAfter(_timeout);
                            _write(bytes, deadline.Token);
                            deadline.Token.ThrowIfCancellationRequested();
                        }
                        catch
                        {
                            // IO cancellation callbacks can wake this writer before the timer's
                            // fault callback runs. Preserve the deadline reason in either ordering.
                            Fail(deadline.IsCancellationRequested ? _timeoutReason : "error");
                            return;
                        }
                    }
                }
                catch { Fail("error"); return; }
                lock (_gate)
                {
                    if (_closed) return;
                    _bytes -= bytes.Length;
                    _frames--;
                    Monitor.PulseAll(_gate);
                }
            }
        }

        private bool Stop()
        {
            lock (_gate)
            {
                if (_closed) return false;
                _closed = true;
                _items.Clear();
                _bytes = _frames = 0;
                Monitor.PulseAll(_gate);
                return true;
            }
        }

        private void Fail(string reason)
        {
            if (!Stop()) return;
            ThreadPool.QueueUserWorkItem(_ =>
            {
                try { _stop.Cancel(); } catch { }
                try { _failed(reason); } catch { }
            });
        }

        public void Dispose()
        {
            Stop();
            try { _stop.Cancel(); } catch { }
        }
    }
}

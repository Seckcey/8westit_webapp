using System;
using System.Collections.Generic;
using System.Diagnostics;

namespace EightWest.Agent
{
    /// <summary>
    /// The agent's memory of terminal grants it has already honoured, so that one grant can open at
    /// most one terminal.
    ///
    /// Two rules shape it:
    ///
    ///  1. It outlives the realtime connection. The supervisor rebuilds RealtimeClient (and with it
    ///     TerminalManager) after a dropped socket; a memory held there would be emptied inside the
    ///     same process and a grant seen on the old socket could be used again on the new one. The
    ///     service uses one instance for the whole process (ProcessWide).
    ///
    ///  2. Forgetting never depends on the wall clock. An entry is dropped only when a clock that
    ///     cannot go back (the "floor": the wall time of the last honoured grant, advanced by a
    ///     monotonic timer) has passed the grant's expiry plus the skew margin. A grant that old is
    ///     refused by that same floor from then on, whatever the wall clock says later. So setting
    ///     the computer's clock back cannot bring a forgotten grant back to life, and setting it
    ///     far forward cannot make this memory forget early.
    ///
    /// The floor is set only from a grant that passed the full check, whose own expiry bounds how
    /// wrong the wall clock could have been at that moment. A wrong clock therefore cannot push the
    /// floor far ahead and lock the terminal out.
    ///
    /// The memory is lost when the service restarts. That window is bounded by the grant lifetime
    /// (TerminalManager.MaxGrantFutureSecs).
    /// </summary>
    public sealed class TerminalGrantReplayGuard
    {
        private const long FullWarningEverySecs = 60;

        /// <summary>The one memory the running service uses, for the life of the process.</summary>
        public static readonly TerminalGrantReplayGuard ProcessWide = new TerminalGrantReplayGuard();

        private readonly object _gate = new object();
        private readonly Dictionary<string, long> _expiryByNonce = new Dictionary<string, long>(StringComparer.Ordinal);
        private readonly Func<long> _monotonicSeconds;
        private readonly Action<string> _warn;
        private readonly int _capacity;
        private long _lastMono;
        private bool _anchored;
        private long _anchorUnix;
        private long _anchorMono;
        private bool _warnedFull;
        private long _lastFullWarningMono;

        /// <param name="monotonicSeconds">Seconds on a clock that never goes back. Default: Stopwatch.</param>
        /// <param name="capacity">How many live grants are remembered. Default: TerminalManager.MaxUsedGrantNonces.</param>
        /// <param name="warn">Where the "memory is full" warning goes. Default: the agent log.</param>
        public TerminalGrantReplayGuard(Func<long> monotonicSeconds = null,
            int capacity = TerminalManager.MaxUsedGrantNonces, Action<string> warn = null)
        {
            _monotonicSeconds = monotonicSeconds ?? StopwatchSeconds;
            _capacity = capacity > 0 ? capacity : TerminalManager.MaxUsedGrantNonces;
            _warn = warn ?? (message => Log.Warn(message));
        }

        private static long StopwatchSeconds()
        {
            return Stopwatch.GetTimestamp() / Stopwatch.Frequency;
        }

        /// <summary>How many grants are remembered right now.</summary>
        public int Count
        {
            get { lock (_gate) return _expiryByNonce.Count; }
        }

        /// <summary>Drop every entry the floor clock has passed. The wall clock is never consulted.</summary>
        public void Prune()
        {
            lock (_gate) PruneLocked(FloorLocked(MonoLocked()));
        }

        /// <summary>
        /// Would this grant be refused? True when it was already used, when it is old enough that it
        /// could already have been forgotten, or when the memory is full. Changes nothing but
        /// expired entries; TryUse is the step that records the grant.
        /// </summary>
        public bool WouldRefuse(string snonce, long expiryUnix)
        {
            lock (_gate) return RefusedLocked(snonce, expiryUnix, MonoLocked());
        }

        /// <summary>
        /// Record a grant that passed the full check as used. False when it must be refused (see
        /// WouldRefuse). Check and record are one step, so two callers can never both use one grant.
        /// </summary>
        /// <param name="wallNowUnix">The wall time the grant was checked against.</param>
        public bool TryUse(string snonce, long expiryUnix, long wallNowUnix)
        {
            lock (_gate)
            {
                long mono = MonoLocked();
                if (RefusedLocked(snonce, expiryUnix, mono)) return false;
                _expiryByNonce.Add(snonce, expiryUnix);
                // A grant that passed the check was not yet expired, so the wall time it was
                // checked against is at most its expiry. The floor only ever moves forward.
                long seen = Math.Min(wallNowUnix, expiryUnix);
                _anchorUnix = _anchored ? Math.Max(FloorLocked(mono), seen) : seen;
                _anchorMono = mono;
                _anchored = true;
                return true;
            }
        }

        private long MonoLocked()
        {
            long mono;
            try { mono = _monotonicSeconds(); }
            catch { mono = _lastMono; }
            if (mono > _lastMono) _lastMono = mono;   // a timer that steps back is held at its highest value
            return _lastMono;
        }

        private long FloorLocked(long mono)
        {
            return _anchored ? _anchorUnix + (mono - _anchorMono) : long.MinValue;
        }

        private void PruneLocked(long floor)
        {
            if (!_anchored || _expiryByNonce.Count == 0) return;
            foreach (var nonce in new List<string>(_expiryByNonce.Keys))
                if (_expiryByNonce[nonce] + TerminalManager.GrantReplayClockSkewSecs <= floor)
                    _expiryByNonce.Remove(nonce);
        }

        private bool RefusedLocked(string snonce, long expiryUnix, long mono)
        {
            if (string.IsNullOrEmpty(snonce)) return true;
            long floor = FloorLocked(mono);
            PruneLocked(floor);
            // The same test that lets an entry be forgotten refuses the grant: anything that could
            // have been forgotten is never honoured again.
            if (_anchored && expiryUnix + TerminalManager.GrantReplayClockSkewSecs <= floor) return true;
            if (_expiryByNonce.ContainsKey(snonce)) return true;
            if (_expiryByNonce.Count >= _capacity)
            {
                if (!_warnedFull || mono - _lastFullWarningMono >= FullWarningEverySecs)
                {
                    _warnedFull = true;
                    _lastFullWarningMono = mono;
                    try
                    {
                        _warn("Terminal: the memory of used terminal grants is full (" + _capacity
                            + "). New terminal sessions are refused until older grants expire.");
                    }
                    catch { }
                }
                return true;
            }
            return false;
        }
    }
}

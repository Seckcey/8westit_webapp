using System.Collections.Generic;

namespace EightWest.Desktop
{
    // A window becoming visible can emit WM_MOUSEMOVE without cursor movement.
    // No timer or grace period suppresses input: the first actual change stops.
    public sealed class TakeoverInput
    {
        private bool ready;
        private int x, y;
        private readonly HashSet<int> inherited = new HashSet<int>();

        public void Begin(bool available, int cursorX, int cursorY, IEnumerable<int> heldKeys)
        {
            ready = available; x = cursorX; y = cursorY; inherited.Clear();
            if (heldKeys != null) foreach (var key in heldKeys) inherited.Add(key);
        }

        public bool Keyboard(int message, int key, bool ours)
        {
            if (ours) return false;
            if (!ready) return true;
            // A release belonging to input already held when observation began
            // is consumed once. New presses and repeats always stop immediately.
            if ((message == 0x101 || message == 0x105) && inherited.Remove(key)) return false;
            return true;
        }

        public bool Mouse(int message, int cursorX, int cursorY, uint data, bool ours)
        {
            if (ours) { x = cursorX; y = cursorY; return false; }
            if (!ready || cursorX != x || cursorY != y) return true;
            if (message == 0x200) return false; // Stationary WM_MOUSEMOVE only.
            var released = message == 0x202 ? 1 : message == 0x205 ? 2 : message == 0x208 ? 4
                : message == 0x20C && (data >> 16) == 1 ? 5
                : message == 0x20C && (data >> 16) == 2 ? 6 : 0;
            return released == 0 || !inherited.Remove(released);
        }
    }
}

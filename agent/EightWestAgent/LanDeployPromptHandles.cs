using System;
using System.ComponentModel;
using System.Linq;
using System.Runtime.InteropServices;

namespace EightWest.Agent
{
    /// <summary>Owns the native attribute list AND its value buffer through child creation.</summary>
    public sealed class LanDeployPromptHandles : IDisposable
    {
        public IntPtr AttributeList { get; private set; }
        private IntPtr _handles;
        private bool _initialized;

        public LanDeployPromptHandles(IntPtr input, IntPtr output)
        {
            if (input == IntPtr.Zero || output == IntPtr.Zero || input.ToInt64() < 0 || output.ToInt64() < 0)
                throw new ArgumentException("Prompt pipes must be real handles.");
            try
            {
                var size = IntPtr.Zero;
                // The sizing call must fail with ERROR_INSUFFICIENT_BUFFER and supply the required size.
                if (InitializeProcThreadAttributeList(IntPtr.Zero, 1, 0, ref size)
                    || Marshal.GetLastWin32Error() != 122 || size == IntPtr.Zero)
                    throw new Win32Exception(Marshal.GetLastWin32Error());
                AttributeList = Marshal.AllocHGlobal(size);
                if (!InitializeProcThreadAttributeList(AttributeList, 1, 0, ref size))
                    throw new Win32Exception(Marshal.GetLastWin32Error());
                _initialized = true;
                // stderr shares stdout; each inherited handle appears exactly once.
                var handles = new[] { input, output }.Distinct().ToArray();
                _handles = Marshal.AllocHGlobal(handles.Length * IntPtr.Size);
                Marshal.Copy(handles, 0, _handles, handles.Length);
                if (!UpdateProcThreadAttribute(AttributeList, 0, new IntPtr(0x00020002), // PROC_THREAD_ATTRIBUTE_HANDLE_LIST
                    _handles, new IntPtr(handles.Length * IntPtr.Size), IntPtr.Zero, IntPtr.Zero))
                    throw new Win32Exception(Marshal.GetLastWin32Error());
            }
            catch { Dispose(); throw; }
        }

        public void Dispose()
        {
            if (AttributeList != IntPtr.Zero)
            {
                if (_initialized) DeleteProcThreadAttributeList(AttributeList);
                Marshal.FreeHGlobal(AttributeList);
                AttributeList = IntPtr.Zero;
                _initialized = false;
            }
            if (_handles != IntPtr.Zero) { Marshal.FreeHGlobal(_handles); _handles = IntPtr.Zero; }
        }

        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool InitializeProcThreadAttributeList(IntPtr list, int count, uint flags, ref IntPtr size);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool UpdateProcThreadAttribute(IntPtr list, uint flags, IntPtr attribute,
            IntPtr value, IntPtr size, IntPtr previous, IntPtr returned);
        [DllImport("kernel32.dll")]
        private static extern void DeleteProcThreadAttributeList(IntPtr list);
    }
}

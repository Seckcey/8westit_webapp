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
        private readonly IntPtr[] _childHandles;

        /// <summary>No pipe end is ever inheritable at creation, especially the parent's reader.</summary>
        public static void CreatePipe(out IntPtr read, out IntPtr write)
        {
            if (!CreatePipeNative(out read, out write, IntPtr.Zero, 0))
                throw new Win32Exception(Marshal.GetLastWin32Error());
        }

        public LanDeployPromptHandles(IntPtr input, IntPtr output)
        {
            if (input == IntPtr.Zero || output == IntPtr.Zero || input.ToInt64() < 0 || output.ToInt64() < 0)
                throw new ArgumentException("Prompt pipes must be real handles.");
            _childHandles = new[] { input, output }.Distinct().ToArray();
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
                _handles = Marshal.AllocHGlobal(_childHandles.Length * IntPtr.Size);
                Marshal.Copy(_childHandles, 0, _handles, _childHandles.Length);
                if (!UpdateProcThreadAttribute(AttributeList, 0, new IntPtr(0x00020002), // PROC_THREAD_ATTRIBUTE_HANDLE_LIST
                    _handles, new IntPtr(_childHandles.Length * IntPtr.Size), IntPtr.Zero, IntPtr.Zero))
                    throw new Win32Exception(Marshal.GetLastWin32Error());
            }
            catch { Dispose(); throw; }
        }

        /// <summary>Call immediately before process creation; the caller closes both child ends immediately after it.</summary>
        public void EnableInheritance()
        {
            if (AttributeList == IntPtr.Zero) throw new ObjectDisposedException(nameof(LanDeployPromptHandles));
            foreach (var handle in _childHandles)
                if (!SetHandleInformation(handle, 1, 1)) // HANDLE_FLAG_INHERIT
                    throw new Win32Exception(Marshal.GetLastWin32Error());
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
        private static extern bool SetHandleInformation(IntPtr handle, uint mask, uint flags);
        [DllImport("kernel32.dll", EntryPoint = "CreatePipe", SetLastError = true)]
        private static extern bool CreatePipeNative(out IntPtr read, out IntPtr write, IntPtr security, uint size);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool InitializeProcThreadAttributeList(IntPtr list, int count, uint flags, ref IntPtr size);
        [DllImport("kernel32.dll", SetLastError = true)]
        private static extern bool UpdateProcThreadAttribute(IntPtr list, uint flags, IntPtr attribute,
            IntPtr value, IntPtr size, IntPtr previous, IntPtr returned);
        [DllImport("kernel32.dll")]
        private static extern void DeleteProcThreadAttributeList(IntPtr list);
    }
}

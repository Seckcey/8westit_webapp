using System;
using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Text;
using Microsoft.Win32;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Agent
{
    // Writes become visible together at Commit. Disposing an uncommitted key discards them.
    internal interface IInstallIntakeKey : IDisposable
    {
        string Read(string name);
        void Write(string name, object value);
        void Commit();
    }

    internal static class InstallIntake
    {
        internal enum Source { None, Property, FileName, ExpandShortPath }

        internal static (Source Origin, string Token) Decide(string property, string path, string slot, string lastGood)
        {
            var token = EnrollToken.Parse(property?.Trim());
            if (token != null) return (Source.Property, token);
            if (EnrollKeyGuard.IsRealKey(slot) && !string.Equals(slot, lastGood, StringComparison.OrdinalIgnoreCase))
                return (Source.None, null);
            token = EnrollToken.FromFileName(path);
            if (token != null) return (Source.FileName, token);
            return (path?.IndexOf('~') >= 0 ? Source.ExpandShortPath : Source.None, null);
        }

        internal static string Apply(string lastGood) => Apply(lastGood, RegistryIntakeKey.Open, ExpandPath);

        internal static string Apply(string lastGood, Func<IInstallIntakeKey> open, Func<string, string> expandPath)
        {
            try
            {
                using (var key = open())
                {
                    var property = key.Read("EnrollToken");
                    var path = key.Read("InstallSource");
                    var slot = key.Read(EnrollKeyGuard.ValueName);
                    var instruction = Decide(property, path, slot, lastGood);
                    if (instruction.Origin == Source.ExpandShortPath)
                    {
                        var token = EnrollToken.FromFileName(expandPath(path));
                        instruction = (token == null ? Source.None : Source.FileName, token);
                    }
                    if (instruction.Token != null && !string.Equals(slot, instruction.Token, StringComparison.Ordinal))
                        key.Write(EnrollKeyGuard.ValueName, instruction.Token);
                    key.Write("EnrollToken", "");
                    key.Write("InstallSource", "");
                    if (instruction.Token != null) key.Write("InstallReported", 0);
                    key.Commit();
                    return instruction.Origin == Source.Property ? "from the property"
                        : instruction.Origin == Source.FileName ? "from the file name" : "none";
                }
            }
            catch (Exception ex) { return "failed:" + RuntimeDiagnostics.SafeToken(ex.GetType().Name, 40); }
        }

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, ExactSpelling = true)]
        private static extern uint GetLongPathNameW(string path, StringBuilder result, uint capacity);

        private static string ExpandPath(string path)
        {
            if (path.IndexOf('\0') >= 0) return null;
            var result = new StringBuilder(32768);
            var length = GetLongPathNameW(path, result, (uint)result.Capacity);
            return length > 0 && length < result.Capacity ? result.ToString() : null;
        }

        private sealed class RegistryIntakeKey : IInstallIntakeKey
        {
            private readonly SafeFileHandle transaction;
            private readonly RegistryKey key;

            private RegistryIntakeKey(SafeFileHandle transaction, RegistryKey key)
            {
                this.transaction = transaction;
                this.key = key;
            }

            internal static IInstallIntakeKey Open()
            {
                var transaction = CreateTransaction(IntPtr.Zero, IntPtr.Zero, 0, 0, 0, 0, IntPtr.Zero);
                try
                {
                    if (transaction.IsInvalid) throw new Win32Exception(Marshal.GetLastWin32Error());
                    const int querySet64 = 0x0001 | 0x0002 | 0x0100;
                    int error = RegOpenKeyTransactedW(new IntPtr((int)RegistryHive.LocalMachine), AgentRegistryAcl.KeyPath,
                        0, querySet64, out var handle, transaction, IntPtr.Zero);
                    if (error != 0) throw new Win32Exception(error);
                    return new RegistryIntakeKey(transaction, RegistryKey.FromHandle(handle, RegistryView.Registry64));
                }
                catch { transaction.Dispose(); throw; }
            }

            public string Read(string name)
            {
                // RegistryKey.GetValue also returns its default on some read errors. Only a missing value means empty.
                uint size = 0;
                int error = RegQueryValueExW(key.Handle, name, IntPtr.Zero, out var kind, null, ref size);
                if (error == 2) return null; // ERROR_FILE_NOT_FOUND
                if (error != 0) throw new Win32Exception(error);
                if (kind != (uint)RegistryValueKind.String) return null;
                var bytes = new byte[size];
                error = RegQueryValueExW(key.Handle, name, IntPtr.Zero, out kind, bytes, ref size);
                if (error != 0) throw new Win32Exception(error);
                var value = Encoding.Unicode.GetString(bytes, 0, checked((int)size));
                return value.EndsWith("\0", StringComparison.Ordinal) ? value.Substring(0, value.Length - 1) : value;
            }

            public void Write(string name, object value) =>
                key.SetValue(name, value, value is int ? RegistryValueKind.DWord : RegistryValueKind.String);

            public void Commit()
            {
                if (!CommitTransaction(transaction)) throw new Win32Exception(Marshal.GetLastWin32Error());
            }

            public void Dispose() { key.Dispose(); transaction.Dispose(); }

            [DllImport("KtmW32.dll", SetLastError = true)]
            private static extern SafeFileHandle CreateTransaction(IntPtr attributes, IntPtr unitOfWork, uint options,
                uint isolationLevel, uint isolationFlags, uint timeout, IntPtr description);
            [DllImport("KtmW32.dll", SetLastError = true)]
            private static extern bool CommitTransaction(SafeFileHandle transaction);
            [DllImport("advapi32.dll", CharSet = CharSet.Unicode, ExactSpelling = true)]
            private static extern int RegOpenKeyTransactedW(IntPtr hive, string path, uint options, int access,
                out SafeRegistryHandle key, SafeFileHandle transaction, IntPtr extendedParameter);
            [DllImport("advapi32.dll", CharSet = CharSet.Unicode, ExactSpelling = true)]
            private static extern int RegQueryValueExW(SafeRegistryHandle key, string name, IntPtr reserved, out uint type,
                [Out] byte[] data, ref uint size);
        }
    }
}

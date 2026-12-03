using System;
using System.ComponentModel;
using System.IO;
using System.Runtime.InteropServices;
using System.Text;
using Microsoft.Win32;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Agent
{
    internal interface IInstallIntakeKey : IDisposable
    {
        string Read(string name);
        void Write(string name, object value);
    }

    internal static class InstallIntake
    {
        internal enum Source { None, Property, FileName, ExpandShortPath }

        internal static (Source Origin, string Token) Decide(string property, string path)
        {
            var token = EnrollToken.Parse(property?.Trim());
            if (token != null) return (Source.Property, token);
            token = EnrollToken.FromFileName(path);
            if (token != null) return (Source.FileName, token);
            return (path?.IndexOf('~') >= 0 ? Source.ExpandShortPath : Source.None, null);
        }

        internal static IInstallIntakeKey OpenRegistry() => RegistryIntakeKey.Open();
        internal static string Apply() => Apply(OpenRegistry, ExpandPath);

        internal static string Apply(Func<IInstallIntakeKey> open, Func<string, string> expandPath) =>
            Apply(null, open, expandPath, default, 0);

        internal static string Apply(AgentState state, Func<IInstallIntakeKey> open, Func<string, string> expandPath,
            DateTime nowUtc, double jitter01)
        {
            try
            {
                lock (InstallFunnel.RegistryGate)
                using (var key = open())
                {
                    var property = key.Read("EnrollToken");
                    var path = key.Read("InstallSource");
                    var slot = key.Read(EnrollKeyGuard.ValueName);
                    var instruction = Decide(property, path);
                    if (instruction.Origin == Source.ExpandShortPath)
                    {
                        var token = EnrollToken.FromFileName(expandPath(path));
                        instruction = (token == null ? Source.None : Source.FileName, token);
                    }
                    if (state != null && instruction.Token != null
                        && !string.Equals(slot, instruction.Token, StringComparison.OrdinalIgnoreCase)
                        && EnrollKeyGuard.IsRealKey(EnrollCredential.PreviousFor(state, slot)))
                    {
                        if (EnrollCredential.Begin(state, key, slot, instruction.Token, false, nowUtc, jitter01) == "deferred")
                            return "deferred";
                    }
                    else
                    {
                        if (instruction.Token != null && !string.Equals(slot, instruction.Token, StringComparison.Ordinal))
                            key.Write(EnrollKeyGuard.ValueName, instruction.Token);
                        FinishIntake(key, instruction.Token != null);
                    }
                    return instruction.Origin == Source.Property ? "from the property"
                        : instruction.Origin == Source.FileName ? "from the file name" : "none";
                }
            }
            catch (Exception ex) { return "failed:" + RuntimeDiagnostics.SafeToken(ex.GetType().Name, 40); }
        }

        internal static void FinishIntake(IInstallIntakeKey key, bool hasInstruction)
        {
            if (hasInstruction) key.Write("InstallReported", 0);
            // A retry must never mistake a lower-priority file name for a new instruction.
            key.Write("InstallSource", "");
            key.Write("EnrollToken", "");
        }

        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, ExactSpelling = true)]
        private static extern uint GetLongPathNameW(string path, StringBuilder result, uint capacity);

        internal static string ExpandPath(string path)
        {
            if (path.IndexOf('\0') >= 0) return null;
            var result = new StringBuilder(32768);
            var length = GetLongPathNameW(path, result, (uint)result.Capacity);
            return length > 0 && length < result.Capacity ? result.ToString() : null;
        }

        private sealed class RegistryIntakeKey : IInstallIntakeKey
        {
            private readonly RegistryKey key;

            private RegistryIntakeKey(RegistryKey key) { this.key = key; }

            internal static IInstallIntakeKey Open()
            {
                using (var machine = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64))
                    return new RegistryIntakeKey(machine.OpenSubKey(AgentRegistryAcl.KeyPath, writable: true)
                        ?? throw new IOException("Agent registry key unavailable."));
            }

            public string Read(string name)
            {
                // RegistryKey.GetValue also returns its default on some read errors. Only a missing value means empty.
                uint size = 0;
                int error = RegQueryValueExW(key.Handle, name, IntPtr.Zero, out var kind, null, ref size);
                if (error == 2) return null; // ERROR_FILE_NOT_FOUND
                if (error != 0) throw new Win32Exception(error);
                if (kind != (uint)RegistryValueKind.String) throw new InvalidDataException();
                var bytes = new byte[size];
                error = RegQueryValueExW(key.Handle, name, IntPtr.Zero, out kind, bytes, ref size);
                if (error == 2) return null;
                if (error != 0) throw new Win32Exception(error);
                if (kind != (uint)RegistryValueKind.String || size > bytes.Length || size % 2 != 0) throw new InvalidDataException();
                var value = Encoding.Unicode.GetString(bytes, 0, checked((int)size));
                return value.EndsWith("\0", StringComparison.Ordinal) ? value.Substring(0, value.Length - 1) : value;
            }

            public void Write(string name, object value) =>
                key.SetValue(name, value, value is int ? RegistryValueKind.DWord : RegistryValueKind.String);

            public void Dispose() => key.Dispose();

            [DllImport("advapi32.dll", CharSet = CharSet.Unicode, ExactSpelling = true)]
            private static extern int RegQueryValueExW(SafeRegistryHandle key, string name, IntPtr reserved, out uint type,
                [Out] byte[] data, ref uint size);
        }
    }
}

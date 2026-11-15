using System;
using System.ComponentModel;
using System.Globalization;
using System.IO;
using System.IO.Pipes;
using System.Runtime.InteropServices;
using System.Text;
using System.Threading;
using Microsoft.Win32.SafeHandles;

namespace EightWest.Agent
{
    public enum TerminalHostFrameType : byte { Data = 1, Resize = 2, Exit = 3 }

    public sealed class TerminalHostFrame
    {
        public TerminalHostFrameType Type { get; }
        public byte[] Payload { get; }
        internal TerminalHostFrame(TerminalHostFrameType type, byte[] payload)
        { Type = type; Payload = payload; }
    }

    /// <summary>Wire: type:u8, length:u32 LE, payload. Resize = two positive i16 LE dimensions;
    /// exit = i32 LE status. No text decoding, metadata, logging or network envelopes.</summary>
    public static class TerminalHostProtocol
    {
        public const int MaxPayload = 65536;
        public const short MaxDimension = 512;

        public static TerminalHostFrame Read(Stream input, bool fromHost)
        {
            var header = new byte[5];
            int first = input.ReadByte();
            if (first < 0) return null; // EOF between frames; callers decide whether expected
            header[0] = (byte)first;
            ReadExactly(input, header, 1, 4);
            uint length = (uint)ReadInt32(header, 1);
            var type = (TerminalHostFrameType)header[0];
            ValidateHeader(type, length, fromHost);
            // Validate the unsigned bound and fixed control lengths BEFORE allocating.
            var payload = new byte[(int)length];
            ReadExactly(input, payload, 0, payload.Length);
            ValidatePayload(type, payload);
            return new TerminalHostFrame(type, payload);
        }

        public static void Write(Stream output, TerminalHostFrameType type, byte[] payload)
        {
            if (payload == null) throw new ArgumentNullException(nameof(payload));
            ValidateHeader(type, (uint)payload.Length, false);
            ValidatePayload(type, payload);
            var header = new byte[5];
            header[0] = (byte)type;
            Buffer.BlockCopy(Int32Payload(payload.Length), 0, header, 1, 4);
            output.Write(header, 0, header.Length);
            output.Write(payload, 0, payload.Length);
            output.Flush();
        }

        private static void ValidateHeader(TerminalHostFrameType type, uint length, bool fromHost)
        {
            if (length > MaxPayload
                || (type != TerminalHostFrameType.Data && type != TerminalHostFrameType.Resize && type != TerminalHostFrameType.Exit)
                || (fromHost && type == TerminalHostFrameType.Resize)
                || (type != TerminalHostFrameType.Data && length != 4))
                throw new InvalidDataException("Invalid terminal frame header.");
        }

        private static void ValidatePayload(TerminalHostFrameType type, byte[] payload)
        {
            if (type == TerminalHostFrameType.Resize)
            {
                short cols = ReadDimension(payload, 0), rows = ReadDimension(payload, 2);
                if (cols <= 0 || rows <= 0 || cols > MaxDimension || rows > MaxDimension)
                    throw new InvalidDataException("Invalid terminal dimensions.");
            }
        }

        private static void ReadExactly(Stream input, byte[] buffer, int offset, int length)
        {
            while (length > 0)
            {
                int read = input.Read(buffer, offset, length);
                if (read == 0) throw new InvalidDataException("Truncated terminal frame.");
                offset += read;
                length -= read;
            }
        }

        public static int ReadInt32(byte[] bytes, int offset = 0) =>
            bytes[offset] | (bytes[offset + 1] << 8) | (bytes[offset + 2] << 16) | (bytes[offset + 3] << 24);

        public static byte[] Int32Payload(int value) => new[]
            { (byte)value, (byte)(value >> 8), (byte)(value >> 16), (byte)(value >> 24) };

        public static short ReadDimension(byte[] bytes, int offset) => (short)(bytes[offset] | bytes[offset + 1] << 8);

        public static byte[] ResizePayload(short cols, short rows) => new[]
            { (byte)cols, (byte)(cols >> 8), (byte)rows, (byte)(rows >> 8) };
    }

    /// <summary>Early, standalone user-session entry point. Never call service/config/log helpers
    /// here (including BackgroundWork, whose exception handler writes agent diagnostics).</summary>
    public static class TerminalHost
    {
        public const int InvalidArgumentsExitCode = 2;

        public static int Run(string[] args)
        {
            string pipeName;
            byte[] nonce;
            short cols, rows;
            if (!TryParseArguments(args, out pipeName, out nonce, out cols, out rows)) return InvalidArgumentsExitCode;
            NamedPipeClientStream pipe = null;
            try
            {
                pipe = TerminalUserPipe.Connect(pipeName);
                // The one-time binding is always the first frame, before any console output.
                TerminalHostProtocol.Write(pipe, TerminalHostFrameType.Data, nonce);
                using (var console = new TerminalHostConsole(cols, rows))
                using (var stopped = new ManualResetEvent(false))
                {
                    var outputGate = new object();
                    var pump = new Thread(() =>
                    {
                        try
                        {
                            var buffer = new byte[32768];
                            int length;
                            while ((length = console.Output.Read(buffer, 0, buffer.Length)) != 0)
                            {
                                var payload = new byte[length];
                                Buffer.BlockCopy(buffer, 0, payload, 0, length);
                                lock (outputGate) TerminalHostProtocol.Write(pipe, TerminalHostFrameType.Data, payload);
                            }
                            if (TerminalUserNative.WaitForSingleObject(console.Process, 0) != 0)
                                TryStop(stopped); // unexpected ConPTY EOF while PowerShell is still running
                        }
                        catch { TryStop(stopped); }
                    }) { IsBackground = true, Name = "TerminalHostOutput" };
                    var reader = new Thread(() =>
                    {
                        try
                        {
                            while (true)
                            {
                                var frame = TerminalHostProtocol.Read(pipe, fromHost: false);
                                if (frame == null || frame.Type == TerminalHostFrameType.Exit) break;
                                if (frame.Type == TerminalHostFrameType.Data)
                                    console.Input.Write(frame.Payload, 0, frame.Payload.Length);
                                else console.Resize(TerminalHostProtocol.ReadDimension(frame.Payload, 0),
                                    TerminalHostProtocol.ReadDimension(frame.Payload, 2));
                            }
                        }
                        catch { /* Invalid input/pipe loss terminates this host and its shell. */ }
                        finally { TryStop(stopped); }
                    }) { IsBackground = true, Name = "TerminalHostInput" };
                    pump.Start();
                    reader.Start();
                    while (!stopped.WaitOne(50))
                    {
                        uint wait = TerminalUserNative.WaitForSingleObject(console.Process, 0);
                        if (wait == 258) continue; // WAIT_TIMEOUT
                        if (wait != 0) return 1;
                        uint code;
                        if (!TerminalUserNative.GetExitCodeProcess(console.Process, out code)) return 1;
                        // Drain ConPTY while the output thread is alive; send exit only after output.
                        console.CloseConsole();
                        if (!pump.Join(2000)) return 1;
                        lock (outputGate) TerminalHostProtocol.Write(pipe, TerminalHostFrameType.Exit,
                            TerminalHostProtocol.Int32Payload(unchecked((int)code)));
                        return unchecked((int)code);
                    }
                    return 1;
                }
            }
            catch { return 1; } // Deliberately silent: no service logs, state, network or stdout.
            finally { TerminalUserPipe.Close(pipe); }
        }

        private static void TryStop(ManualResetEvent stopped)
        { try { stopped.Set(); } catch (ObjectDisposedException) { } }

        public static bool TryParseArguments(string[] args, out string pipeName, out byte[] nonce,
            out short cols, out short rows)
        {
            pipeName = null;
            nonce = null;
            cols = rows = 0;
            if (args == null || args.Length != 5 || args[0] != "--term-host"
                || !TerminalUserPipe.IsValidName(args[1])
                || !TerminalUserPipe.TryParseNonce(args[2], out nonce)
                || !short.TryParse(args[3], NumberStyles.None, CultureInfo.InvariantCulture, out cols)
                || !short.TryParse(args[4], NumberStyles.None, CultureInfo.InvariantCulture, out rows)
                || cols <= 0 || rows <= 0 || cols > TerminalHostProtocol.MaxDimension || rows > TerminalHostProtocol.MaxDimension)
                return false;
            pipeName = args[1];
            return true;
        }
    }

    internal sealed class TerminalHostConsole : IDisposable
    {
        private IntPtr _console;
        private TerminalUserNative.ProcessInformation _process;
        private TerminalKernelHandle _job;
        internal TerminalPipeStream Input { get; private set; }
        internal TerminalPipeStream Output { get; private set; }
        internal IntPtr Process => _process.Process;

        internal TerminalHostConsole(short cols, short rows)
        {
            SafeFileHandle ptyRead = null, ptyWrite = null, input = null, output = null;
            try
            {
                TerminalUserNative.CreateAnonymousPipe(out ptyRead, out input, false);
                TerminalUserNative.CreateAnonymousPipe(out output, out ptyWrite, false);
                int hr = TerminalUserNative.CreatePseudoConsole(new TerminalUserNative.Coord { X = cols, Y = rows },
                    ptyRead, ptyWrite, 0, out _console);
                if (hr != 0) Marshal.ThrowExceptionForHR(hr);
                ptyRead.Dispose(); ptyWrite.Dispose();
                Input = new TerminalPipeStream(input, false);
                Output = new TerminalPipeStream(output, true);
                input = output = null;
                _job = TerminalUserNative.CreateKillJob();
                using (var attributes = new TerminalProcessAttributes(1))
                {
                    attributes.AddPseudoConsole(_console);
                    var startup = attributes.StartupInfo;
                    // This is a dedicated host. No other code needs the inherited std handles.
                    // Invalidating them prevents redirected std handles from bypassing ConPTY.
                    TerminalUserNative.SetStdHandle(-10, new IntPtr(-1));
                    TerminalUserNative.SetStdHandle(-11, new IntPtr(-1));
                    TerminalUserNative.SetStdHandle(-12, new IntPtr(-1));
                    string exe = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.System),
                        @"WindowsPowerShell\v1.0\powershell.exe");
                    // Configure before the first interactive read; -NoExit keeps a real prompt.
                    // No profile is loaded and PSReadLine must not persist technician keystrokes.
                    var command = new StringBuilder("\"" + exe + "\" -NoLogo -NoProfile -NoExit -Command \""
                        + "Set-PSReadLineOption -HistorySaveStyle SaveNothing -ErrorAction SilentlyContinue\"");
                    TerminalUserNative.Check(TerminalUserNative.CreateProcess(exe, command, IntPtr.Zero,
                        IntPtr.Zero, false, 0x00080000 | 0x00000400 | 0x00000004, IntPtr.Zero,
                        null, ref startup, out _process));
                    TerminalUserNative.Check(TerminalUserNative.AssignProcessToJobObject(_job, _process.Process));
                    if (TerminalUserNative.ResumeThread(_process.Thread) == uint.MaxValue) throw new Win32Exception();
                }
            }
            catch
            {
                if (_process.Process != IntPtr.Zero) TerminalUserNative.TerminateProcess(_process.Process, 1);
                Dispose();
                throw;
            }
            finally { ptyRead?.Dispose(); ptyWrite?.Dispose(); input?.Dispose(); output?.Dispose(); }
        }

        internal void Resize(short cols, short rows)
        {
            int hr = TerminalUserNative.ResizePseudoConsole(_console, new TerminalUserNative.Coord { X = cols, Y = rows });
            if (hr != 0) Marshal.ThrowExceptionForHR(hr);
        }

        internal void CloseConsole()
        {
            var console = Interlocked.Exchange(ref _console, IntPtr.Zero);
            if (console != IntPtr.Zero) TerminalUserNative.ClosePseudoConsole(console);
        }

        public void Dispose()
        {
            _job?.Dispose();
            // Closing the read end releases a ConPTY flush even if the agent stopped consuming output.
            Output?.Dispose();
            Input?.Dispose();
            CloseConsole();
            TerminalUserNative.Close(ref _process.Thread);
            TerminalUserNative.Close(ref _process.Process);
        }
    }
}

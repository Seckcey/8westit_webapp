using System;
using System.IO;
using System.Text;

namespace EightWest.Desktop
{
    // CreateNew is the durable execution boundary. A crash/reconnect never reruns a claimed action.
    // Only IDs and fingerprints are saved; scripts, output and account capabilities stay in memory.
    public sealed class ShellJournal
    {
        private readonly string directory;
        public ShellJournal(string directory) { this.directory = directory; }
        public bool Claim(ShellCommand command)
        {
            if (!DesktopContract.IsId(command.action_id)) return false;
            Directory.CreateDirectory(directory);
            for (var item = new DirectoryInfo(directory); item != null; item = item.Parent)
                if ((item.Attributes & FileAttributes.ReparsePoint) != 0) throw new InvalidOperationException("journal_unavailable");
            var path = Path.Combine(directory, command.action_id + ".receipt");
            try
            {
                using (var stream = new FileStream(path, FileMode.CreateNew, FileAccess.Write, FileShare.None, 4096, FileOptions.WriteThrough))
                {
                    var bytes = Encoding.UTF8.GetBytes(command.fingerprint + "\n" + command.expires_at + "\n");
                    stream.Write(bytes, 0, bytes.Length); stream.Flush(true);
                }
                return true;
            }
            catch (IOException) when (File.Exists(path)) { return false; }
        }
    }
}

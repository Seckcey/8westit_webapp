using System;
using System.Collections.Generic;
using System.IO;
using System.Text.RegularExpressions;

namespace EightWest.Endpoint
{
    internal sealed class ModulePin
    {
        internal readonly string Name, Version, Filename, BundledDirectory, Sha256;
        internal readonly long Size;

        internal ModulePin(string name, string version, string filename, string bundledDirectory, long size, string sha256)
        {
            Name = name; Version = version; Filename = filename; BundledDirectory = bundledDirectory;
            Size = size; Sha256 = sha256;
        }

        internal string BundledPath(string install) => Path.Combine(install, BundledDirectory, Filename);
        internal string StorePath(string install) => Path.Combine(install, "modules", Name, Version, Filename);
        internal bool SameContent(ModulePin other) => Size == other.Size && Sha256 == other.Sha256;
    }

    internal static class ModulePins
    {
        internal const string ExecutionVersion = "0.160.1";
        internal const string ExecutionFilename = "codex.exe";
        internal const long ExecutionSize = 326875440;
        internal const string ExecutionSha256 = "9e7c59c05cc1ce5677b1f94e835b2ac038ca3be14504e78d558eacdb0ea3f55d";
        internal const string ExecutionBuildIdentity = "sha256:07de09877567c1c1e3a1dd490a32530d4d34e3366dad44a0223650aa439e9605";
        internal const string ComputerUseVersion = "0.34.0";
        internal const string ComputerUseFilename = "cua-driver.exe";
        internal const long ComputerUseSize = 35312976;
        internal const string ComputerUseSha256 = "77f5cac754b42b6a8bae126414fc8f7487432ace93466967965188e24e9e53fb";
        internal static readonly ModulePin Execution = new ModulePin("execution", ExecutionVersion,
            ExecutionFilename, "Runtime", ExecutionSize, ExecutionSha256);
        internal static readonly ModulePin ComputerUse = new ModulePin("computer_use", ComputerUseVersion,
            ComputerUseFilename, "Cua", ComputerUseSize, ComputerUseSha256);
        internal static readonly IReadOnlyList<ModulePin> Current = Array.AsReadOnly(new[] { Execution, ComputerUse });

        internal static ModulePin FromDirective(string name, string version, long size, string sha256)
        {
            var own = name == Execution.Name ? Execution : name == ComputerUse.Name ? ComputerUse : null;
            if (own == null || version == null || version.Length > 32 || !Regex.IsMatch(version, @"\A[0-9]+\.[0-9]+\.[0-9]+\z")
                || size < 1 || size > 536870912 || sha256 == null || !Regex.IsMatch(sha256, @"\A[a-f0-9]{64}\z"))
                throw new InvalidDataException("package_modules");
            if (version != own.Version) return new ModulePin(name, version, own.Filename, own.BundledDirectory, size, sha256);
            if (size != own.Size || sha256 != own.Sha256) throw new InvalidDataException("package_own_pin");
            return own;
        }
    }
}

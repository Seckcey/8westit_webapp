<# Inspect the real PE/MSI icon resources without running or installing either artifact. #>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$MsiPath,
    [Parameter(Mandatory)][string]$ExePath
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..\..\..')).Path
$iconPath = Join-Path $repoRoot 'agent\WestyDesktop\westy.ico'
$avatarPath = Join-Path $repoRoot 'agent\WestyDesktop\Branding\westy-1.png'
if ((Get-FileHash -LiteralPath $avatarPath -Algorithm SHA256).Hash -ine
    '86300229fb0792f20e67ca0bb3e9be7c4decb3a43c059f05ebd098256cb6df35') {
    throw 'Companion mascot differs from the approved SharePoint source.'
}
Add-Type -AssemblyName System.Drawing
if (-not ('WestyIconArtifact' -as [type])) {
    Add-Type -TypeDefinition @'
using System;
using System.Collections.Generic;
using System.IO;
using System.Runtime.InteropServices;
using System.Text;
public static class WestyIconArtifact {
    private delegate bool EnumName(IntPtr module, IntPtr type, IntPtr name, IntPtr parameter);
    [DllImport("kernel32.dll", CharSet=CharSet.Unicode, SetLastError=true)] private static extern IntPtr LoadLibraryEx(string path, IntPtr file, uint flags);
    [DllImport("kernel32.dll")] private static extern bool FreeLibrary(IntPtr module);
    [DllImport("kernel32.dll", CharSet=CharSet.Unicode)] private static extern bool EnumResourceNames(IntPtr module, IntPtr type, EnumName callback, IntPtr parameter);
    [DllImport("kernel32.dll", CharSet=CharSet.Unicode)] private static extern IntPtr FindResource(IntPtr module, IntPtr name, IntPtr type);
    [DllImport("kernel32.dll")] private static extern uint SizeofResource(IntPtr module, IntPtr resource);
    [DllImport("kernel32.dll")] private static extern IntPtr LoadResource(IntPtr module, IntPtr resource);
    [DllImport("kernel32.dll")] private static extern IntPtr LockResource(IntPtr resource);
    [DllImport("msi.dll", CharSet=CharSet.Unicode)] private static extern uint MsiOpenDatabase(string path, IntPtr persist, out uint database);
    [DllImport("msi.dll", CharSet=CharSet.Unicode)] private static extern uint MsiDatabaseOpenView(uint database, string query, out uint view);
    [DllImport("msi.dll")] private static extern uint MsiViewExecute(uint view, uint record);
    [DllImport("msi.dll")] private static extern uint MsiViewFetch(uint view, out uint record);
    [DllImport("msi.dll", CharSet=CharSet.Unicode)] private static extern uint MsiRecordGetString(uint record, uint field, StringBuilder value, ref uint size);
    [DllImport("msi.dll")] private static extern int MsiRecordGetInteger(uint record, uint field);
    [DllImport("msi.dll")] private static extern uint MsiRecordReadStream(uint record, uint field, byte[] data, ref uint size);
    [DllImport("msi.dll")] private static extern uint MsiCloseHandle(uint handle);
    private static void Ok(uint result) { if (result != 0) throw new Exception("MSI icon inspection failed: " + result); }
    private static byte[] Resource(IntPtr module, IntPtr name, int type) {
        var resource = FindResource(module, name, new IntPtr(type));
        uint size = SizeofResource(module, resource);
        var address = LockResource(LoadResource(module, resource));
        if (resource == IntPtr.Zero || address == IntPtr.Zero || size == 0 || size > 16*1024*1024)
            throw new Exception("Missing or invalid executable icon resource");
        var bytes = new byte[size]; Marshal.Copy(address, bytes, 0, bytes.Length); return bytes;
    }
    public static Dictionary<int,byte[]> Frames(string path) {
        // Map resources only: no executable entry point, DllMain or companion startup.
        var module = LoadLibraryEx(path, IntPtr.Zero, 0x22);
        if (module == IntPtr.Zero) throw new Exception("Cannot map executable resources");
        try {
            var groups = new List<byte[]>();
            EnumName callback = (h,t,n,p) => { groups.Add(Resource(h,n,14)); return true; };
            if (!EnumResourceNames(module,new IntPtr(14),callback,IntPtr.Zero) || groups.Count != 1)
                throw new Exception("Expected one Westy executable icon group");
            var group = groups[0]; int count = BitConverter.ToUInt16(group,4);
            if (group.Length != 6+14*count) throw new Exception("Invalid icon group size");
            var frames = new Dictionary<int,byte[]>();
            for (int i=0;i<count;i++) {
                int offset=6+14*i, width=group[offset]==0 ? 256 : group[offset];
                var bytes=Resource(module,new IntPtr(BitConverter.ToUInt16(group,offset+12)),3);
                if (bytes.Length != BitConverter.ToUInt32(group,offset+8)) throw new Exception("Icon frame size differs");
                frames.Add(width,bytes);
            }
            return frames;
        } finally { FreeLibrary(module); }
    }
    private static uint Row(uint database, string query) {
        uint view=0, record=0;
        try { Ok(MsiDatabaseOpenView(database,query,out view)); Ok(MsiViewExecute(view,0)); Ok(MsiViewFetch(view,out record)); return record; }
        finally { if(view!=0) MsiCloseHandle(view); }
    }
    public static byte[] ShortcutIcon(string path) {
        uint database=0, shortcut=0, icon=0;
        try {
            Ok(MsiOpenDatabase(path,IntPtr.Zero,out database));
            shortcut=Row(database,"SELECT `Icon_`,`IconIndex` FROM `Shortcut` WHERE `Shortcut`='WestyStartMenu'");
            var name=new StringBuilder(256); uint size=256; Ok(MsiRecordGetString(shortcut,1,name,ref size));
            if(name.ToString()!="WestyDesktop.exe" || MsiRecordGetInteger(shortcut,2)!=0)
                throw new Exception("Start-menu icon must use WestyDesktop.exe group zero");
            icon=Row(database,"SELECT `Data` FROM `Icon` WHERE `Name`='WestyDesktop.exe'");
            using(var output=new MemoryStream()) {
                var buffer=new byte[65536];
                do { size=(uint)buffer.Length; Ok(MsiRecordReadStream(icon,1,buffer,ref size)); output.Write(buffer,0,(int)size);
                    if(output.Length>16*1024*1024) throw new Exception("Oversized MSI icon payload");
                } while(size!=0);
                return output.ToArray();
            }
        } finally { foreach(var handle in new[]{icon,shortcut,database}) if(handle!=0) MsiCloseHandle(handle); }
    }
}
'@
}
function Get-BytesHash([byte[]]$Bytes) {
    $hasher = [Security.Cryptography.SHA256]::Create()
    try { return [Convert]::ToBase64String($hasher.ComputeHash($Bytes)) } finally { $hasher.Dispose() }
}
$ico = [IO.File]::ReadAllBytes($iconPath)
$sizes = @(16, 20, 24, 32, 40, 48, 64, 128, 256)
if ([BitConverter]::ToUInt16($ico, 0) -ne 0 -or [BitConverter]::ToUInt16($ico, 2) -ne 1 -or
    [BitConverter]::ToUInt16($ico, 4) -ne $sizes.Count) { throw 'Invalid multi-size Westy ICO directory.' }
$frames = [WestyIconArtifact]::Frames((Resolve-Path -LiteralPath $ExePath).Path)
if ($frames.Count -ne $sizes.Count) { throw 'Executable icon lost a required size.' }
$original = [Drawing.Bitmap]::new($avatarPath)
$avatar = [Drawing.Bitmap]::new(256, 256, [Drawing.Imaging.PixelFormat]::Format32bppArgb)
try {
    if ($original.Width -ne 512 -or $original.Height -ne 512) { throw 'Unexpected Companion mascot dimensions.' }
    $graphics = [Drawing.Graphics]::FromImage($avatar)
    try {
        $graphics.InterpolationMode = [Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
        $graphics.PixelOffsetMode = [Drawing.Drawing2D.PixelOffsetMode]::HighQuality
        $graphics.DrawImage($original, [Drawing.Rectangle]::new(0, 0, 256, 256))
    } finally { $graphics.Dispose() }
} finally { $original.Dispose() }
try {
    for ($i = 0; $i -lt $sizes.Count; $i++) {
        $entry = 6 + 16*$i
        $width = if ($ico[$entry] -eq 0) { 256 } else { [int]$ico[$entry] }
        $height = if ($ico[$entry+1] -eq 0) { 256 } else { [int]$ico[$entry+1] }
        $length = [BitConverter]::ToUInt32($ico, $entry+8)
        $offset = [BitConverter]::ToUInt32($ico, $entry+12)
        if ($width -ne $sizes[$i] -or $height -ne $width -or [BitConverter]::ToUInt16($ico,$entry+6) -ne 32 -or
            $offset -lt 6+16*$sizes.Count -or $length -eq 0 -or [long]$offset+$length -gt $ico.Length) {
            throw 'Invalid ICO dimensions, color depth or frame bounds.'
        }
        $bytes = [byte[]]::new($length); [Buffer]::BlockCopy($ico,$offset,$bytes,0,$length)
        if (-not $frames.ContainsKey($width) -or (Get-BytesHash $frames[$width]) -cne (Get-BytesHash $bytes)) {
            throw "Executable icon frame $width differs from the approved ICO."
        }
        $stream = [IO.MemoryStream]::new($bytes, $false)
        $bitmap = [Drawing.Bitmap]::new($stream)
        try {
            $transparent = $false; $opaque = $false; $partial = $false
            for ($y = 0; $y -lt $height; $y++) { for ($x = 0; $x -lt $width; $x++) {
                $pixel = $bitmap.GetPixel($x,$y)
                $transparent = $transparent -or $pixel.A -eq 0
                $opaque = $opaque -or $pixel.A -eq 255
                $partial = $partial -or ($pixel.A -gt 0 -and $pixel.A -lt 255)
                if ($width -eq 256 -and $pixel.ToArgb() -ne $avatar.GetPixel($x,$y).ToArgb()) {
                    throw 'Largest ICO frame changes the approved mascot pixels.'
                }
            } }
            if (-not ($transparent -and $opaque -and $partial)) { throw "Icon frame $width lost transparency or antialiasing." }
        } finally { $bitmap.Dispose(); $stream.Dispose() }
    }
} finally { $avatar.Dispose() }
$assembly = [Reflection.Assembly]::LoadFile((Resolve-Path -LiteralPath $ExePath).Path)
$resource = $assembly.GetManifestResourceStream('EightWest.Desktop.Westy.ico')
if ($null -eq $resource) { throw 'Window/tray icon resource is missing.' }
$copy = [IO.MemoryStream]::new()
try {
    $resource.CopyTo($copy)
    if ((Get-BytesHash $copy.ToArray()) -cne (Get-BytesHash $ico)) { throw 'Runtime window/tray icon differs from the executable icon source.' }
} finally { $resource.Dispose(); $copy.Dispose() }
$msiIcon = [WestyIconArtifact]::ShortcutIcon((Resolve-Path -LiteralPath $MsiPath).Path)
if ((Get-BytesHash $msiIcon) -cne (Get-BytesHash ([IO.File]::ReadAllBytes($ExePath)))) {
    throw 'Advertised shortcut icon does not contain the actual companion executable resources.'
}
Write-Host 'PASS: nine valid RGBA icon sizes, unchanged mascot, exact executable/runtime resources and compiled-MSI shortcut icon.'

using System;
using System.ComponentModel;
using System.Runtime.InteropServices;
using System.Security;
using System.Security.Principal;
using Microsoft.Win32;
using Microsoft.Win32.SafeHandles;

// Runs only in the disposable Windows product test. The registry calls and identity checks
// stay inside one impersonated callback, without a child process or a loaded user profile.
public static class DirectMsiRegistryProbe
{
    [DllImport("advapi32.dll", CharSet = CharSet.Unicode, SetLastError = true, ExactSpelling = true)]
    private static extern bool LogonUserW(string name, string domain, IntPtr password, int logonType,
        int provider, out SafeAccessTokenHandle token);

    public static void Verify(string name, SecureString password, string expectedSid)
    {
        SafeAccessTokenHandle token;
        IntPtr buffer = Marshal.SecureStringToGlobalAllocUnicode(password);
        try
        {
            const int interactiveLogon = 2, defaultProvider = 0;
            if (!LogonUserW(name, Environment.MachineName, buffer, interactiveLogon, defaultProvider, out token))
            {
                var error = new Win32Exception(Marshal.GetLastWin32Error());
                throw new InvalidOperationException("Row 15 LogonUser failed (Win32 " + error.NativeErrorCode
                    + "): " + error.Message + "; the registry probe did not run.");
            }
        }
        finally { Marshal.ZeroFreeGlobalAllocUnicode(buffer); }
        using (token)
            WindowsIdentity.RunImpersonated(token, () => Probe(expectedSid));
    }

    private static void Probe(string expectedSid)
    {
        using (var identity = WindowsIdentity.GetCurrent())
        {
            if (identity.User == null || identity.User.Value != expectedSid)
                throw new InvalidOperationException("Row 15 effective SID differs from the fixture user's SID.");
            if (new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator))
                throw new InvalidOperationException("Row 15 effective user belongs to Administrators.");
        }
        using (var hive = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64))
        {
            const string control = @"SOFTWARE\Microsoft\Windows NT\CurrentVersion";
            try
            {
                using (var key = hive.OpenSubKey(control))
                    if (key == null) throw new InvalidOperationException("key missing");
            }
            catch (Exception ex)
            {
                throw new InvalidOperationException("Row 15 positive control HKLM\\" + control + " did not open: " + ex.Message);
            }
            const string target = @"SOFTWARE\8WestIT\Agent";
            try
            {
                using (var key = hive.OpenSubKey(target))
                {
                    if (key == null) throw new InvalidOperationException("Row 15 protected HKLM agent key was missing.");
                    key.GetValue("EnrollKey");
                }
            }
            catch (UnauthorizedAccessException) { return; }
            catch (SecurityException) { return; }
            throw new InvalidOperationException("Row 15 standard user could read EnrollKey in the protected HKLM agent key.");
        }
    }
}

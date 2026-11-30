using System.Diagnostics;
using System.Runtime.InteropServices;
using System.Text.Json;
using Microsoft.Win32.SafeHandles;

namespace SoundMatic.Desktop;

internal static class NativeProcessSnapshot
{
    [DllImport("kernel32.dll", SetLastError = true)]
    private static extern SafeProcessHandle OpenProcess(uint access, bool inherit, int processId);

    [DllImport("ntdll.dll")]
    private static extern int NtQueryInformationProcess(SafeProcessHandle process, int informationClass,
        IntPtr buffer, int size, out int required);

    [StructLayout(LayoutKind.Sequential)]
    private struct UnicodeString { public ushort Length, MaximumLength; public IntPtr Buffer; }

    internal static string CommandLine(int processId)
    {
        using var handle = OpenProcess(0x1000, false, processId); // QUERY_LIMITED_INFORMATION
        if (handle.IsInvalid) throw new InvalidOperationException($"Cannot inspect process {processId}: {Marshal.GetLastWin32Error()}");
        // ProcessCommandLineInformation is available on supported Windows 10/11.
        // Unsupported/denied queries fail closed; PHP can try its WMI fallback.
        NtQueryInformationProcess(handle, 60, IntPtr.Zero, 0, out var size);
        if (size < Marshal.SizeOf<UnicodeString>() || size > 1_048_576)
            throw new InvalidOperationException($"Cannot read command line size for {processId}");
        var buffer = Marshal.AllocHGlobal(size);
        try
        {
            var result = NtQueryInformationProcess(handle, 60, buffer, size, out _);
            if (result < 0) throw new InvalidOperationException($"Process query failed for {processId}: 0x{result:X8}");
            var value = Marshal.PtrToStructure<UnicodeString>(buffer);
            var offset = value.Buffer.ToInt64() - buffer.ToInt64();
            if (value.Length == 0 || value.Length % 2 != 0 || offset < 0 || offset > size - value.Length)
                throw new InvalidOperationException($"Invalid command line for {processId}");
            return Marshal.PtrToStringUni(value.Buffer, value.Length / 2)!;
        }
        finally { Marshal.FreeHGlobal(buffer); }
    }

    internal static string Read()
    {
        var records = new List<object>();
        foreach (var name in new[] { "php", "node" })
        {
            foreach (var process in Process.GetProcessesByName(name))
            {
                using (process)
                {
                    try { records.Add(new { pid = process.Id, commandLine = CommandLine(process.Id) }); }
                    catch when (Exited(process)) { /* Processes may exit while being enumerated. */ }
                }
            }
        }
        return JsonSerializer.Serialize(new { complete = true, processes = records });
    }

    private static bool Exited(Process process)
    {
        try { return process.HasExited; } catch { return false; }
    }

    internal static int Write(string path)
    {
        try
        {
            var snapshot = Read();
            using var file = new FileStream(path, FileMode.CreateNew, FileAccess.Write, FileShare.None);
            using var writer = new StreamWriter(file);
            writer.Write(snapshot);
            return 0;
        }
        catch { return 2; }
    }
}

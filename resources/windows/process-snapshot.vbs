Option Explicit
Dim service, processes, process
On Error Resume Next
Set service = GetObject("winmgmts:{impersonationLevel=impersonate}!\\.\root\cimv2")
If Err.Number <> 0 Then WScript.Quit 2
Set processes = service.ExecQuery("SELECT CommandLine, ProcessId FROM Win32_Process WHERE Name='php.exe' OR Name='node.exe'")
If Err.Number <> 0 Then WScript.Quit 3
On Error GoTo 0
For Each process In processes
    If Not IsNull(process.CommandLine) Then
        WScript.Echo "CommandLine=" & process.CommandLine
        WScript.Echo "ProcessId=" & process.ProcessId
        WScript.Echo ""
    End If
Next

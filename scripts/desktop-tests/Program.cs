using System.Net;
using SoundMatic.Desktop;

var address = new Uri("http://127.0.0.1:8001/login");
var passed = 0;
async Task Check(string name, Func<Task> test)
{
    await test();
    Console.WriteLine("PASS " + name);
    passed++;
}
Task Wait(HttpMessageHandler handler, Func<bool>? exited = null, TimeSpan? budget = null, CancellationToken cancellation = default)
{
    var client = new HttpClient(handler) { Timeout = Timeout.InfiniteTimeSpan };
    return Run();
    async Task Run()
    {
        using (client)
            await StartupReadiness.WaitForApplicationAsync(client, address, exited ?? (() => false), _ => { },
                budget ?? TimeSpan.FromSeconds(1), cancellation, TimeSpan.FromMilliseconds(1));
    }
}
async Task ExpectFailure(Task operation, string message)
{
    try { await operation; }
    catch (InvalidOperationException error) when (error.Message.Contains(message)) { return; }
    throw new Exception("Expected startup failure: " + message);
}
await Check("healthy login opens without any browser or queue prerequisite", () =>
    Wait(new FakeHandler((_, _) => Task.FromResult(new HttpResponseMessage(HttpStatusCode.OK)))));
await Check("HTTP 500 retries until Laravel is healthy", async () =>
{
    var requests = 0;
    await Wait(new FakeHandler((_, _) => Task.FromResult(new HttpResponseMessage(++requests < 3 ? HttpStatusCode.InternalServerError : HttpStatusCode.OK))));
    if (requests != 3) throw new Exception("Laravel readiness was not verified.");
});
await Check("listening server with a 404 is not considered a healthy login", () =>
    ExpectFailure(Wait(new FakeHandler((_, _) => Task.FromResult(new HttpResponseMessage(HttpStatusCode.NotFound))), budget: TimeSpan.FromMilliseconds(50)), "HTTP 404"));
await Check("exited server fails immediately and points to its own log", async () =>
{
    var requests = 0;
    await ExpectFailure(Wait(new FakeHandler((_, _) => { requests++; return Task.FromResult(new HttpResponseMessage(HttpStatusCode.OK)); }), () => true), "launcher-app-error.log");
    if (requests != 0) throw new Exception("Unrelated listening server was contacted after the owned server exited.");
});
await Check("hung HTTP response respects the overall startup deadline", () =>
    ExpectFailure(Wait(new FakeHandler(async (_, cancellation) => { await Task.Delay(Timeout.InfiniteTimeSpan, cancellation); return new HttpResponseMessage(HttpStatusCode.OK); }), budget: TimeSpan.FromMilliseconds(50)), "Database dan sesi login tidak perlu dihapus"));
await Check("connection refused retries and reports the relevant failure", () =>
    ExpectFailure(Wait(new FakeHandler((_, _) => throw new HttpRequestException("Connection refused")), budget: TimeSpan.FromMilliseconds(50)), "belum dapat terhubung"));
await Check("closing the app cancels readiness without a startup error", async () =>
{
    using var cancellation = new CancellationTokenSource();
    cancellation.Cancel();
    try { await Wait(new FakeHandler((_, _) => Task.FromResult(new HttpResponseMessage(HttpStatusCode.OK))), cancellation: cancellation.Token); }
    catch (OperationCanceledException) { return; }
    throw new Exception("Cancellation was ignored.");
});
await Check("cold local HTTP response beyond two seconds completes without queued probes", async () =>
{
    var listener = new System.Net.Sockets.TcpListener(IPAddress.Loopback, 0);
    listener.Start();
    try
    {
        var port = ((IPEndPoint)listener.LocalEndpoint).Port;
        var response = Task.Run(async () =>
        {
            using var connection = await listener.AcceptTcpClientAsync();
            using var stream = connection.GetStream();
            await stream.ReadAsync(new byte[4096]);
            await Task.Delay(2200);
            await stream.WriteAsync(System.Text.Encoding.ASCII.GetBytes("HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nLogin"));
        });
        using var client = StartupReadiness.CreateLocalClient();
        await StartupReadiness.WaitForApplicationAsync(client, new Uri($"http://127.0.0.1:{port}/login"), () => false, _ => { }, TimeSpan.FromSeconds(3));
        await response;
    }
    finally { listener.Stop(); }
});
if (OperatingSystem.IsWindows())
{
    await Check("native command line inspection works without WMI or scripts", () =>
    {
        var command = NativeProcessSnapshot.CommandLine(Environment.ProcessId);
        if (!command.Contains(Path.GetFileNameWithoutExtension(Environment.ProcessPath!), StringComparison.OrdinalIgnoreCase))
            throw new Exception("Native query did not identify the test process.");
        return Task.CompletedTask;
    });
    await Check("native snapshot is complete and has valid process records", () =>
    {
        using var json = System.Text.Json.JsonDocument.Parse(NativeProcessSnapshot.Read());
        if (!json.RootElement.GetProperty("complete").GetBoolean()) throw new Exception("Incomplete snapshot");
        foreach (var process in json.RootElement.GetProperty("processes").EnumerateArray())
            if (process.GetProperty("pid").GetInt32() < 1 || string.IsNullOrWhiteSpace(process.GetProperty("commandLine").GetString()))
                throw new Exception("Invalid snapshot record");
        return Task.CompletedTask;
    });
    await Check("native output never overwrites an existing file", () =>
    {
        var path = Path.GetTempFileName();
        try
        {
            File.WriteAllText(path, "preserve");
            if (NativeProcessSnapshot.Write(path) == 0 || File.ReadAllText(path) != "preserve") throw new Exception("Existing file overwritten");
        }
        finally { File.Delete(path); }
        return Task.CompletedTask;
    });
}
Console.WriteLine($"{passed} desktop checks passed.");

sealed class FakeHandler(Func<HttpRequestMessage, CancellationToken, Task<HttpResponseMessage>> response) : HttpMessageHandler
{
    protected override Task<HttpResponseMessage> SendAsync(HttpRequestMessage request, CancellationToken cancellation) => response(request, cancellation);
}

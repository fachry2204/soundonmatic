using System.Diagnostics;
using System.Net.Http;

namespace SoundMatic.Desktop;

internal static class StartupReadiness
{
    // Local traffic must never go through a system proxy or VPN proxy.
    internal static HttpClient CreateLocalClient() => new(new HttpClientHandler { UseProxy = false })
    {
        Timeout = Timeout.InfiniteTimeSpan,
    };

    // Opening the application depends on HTTP health, not optional automation
    // workers. A listening TCP port alone does not prove Laravel is ready.
    internal static async Task WaitForApplicationAsync(HttpClient client, Uri address,
        Func<bool> serverExited, Action<string> report, TimeSpan timeout,
        CancellationToken cancellation = default, TimeSpan? retryInterval = null)
    {
        var timer = Stopwatch.StartNew();
        var lastFailure = "server belum memberikan respons";
        while (timer.Elapsed < timeout)
        {
            cancellation.ThrowIfCancellationRequested();
            if (serverExited())
                throw new InvalidOperationException("Server aplikasi berhenti saat mulai dijalankan. Periksa storage/logs/launcher-app-error.log dan storage/logs/laravel.log.");
            using var attempt = CancellationTokenSource.CreateLinkedTokenSource(cancellation);
            var remaining = timeout - timer.Elapsed;
            if (remaining <= TimeSpan.Zero) break;
            attempt.CancelAfter(remaining < TimeSpan.FromSeconds(10) ? remaining : TimeSpan.FromSeconds(10));
            try
            {
                using var response = await client.GetAsync(address, attempt.Token);
                if ((int)response.StatusCode is >= 200 and < 400) return;
                lastFailure = $"HTTP {(int)response.StatusCode}";
            }
            catch (OperationCanceledException) when (!cancellation.IsCancellationRequested)
            {
                lastFailure = "server belum merespons";
            }
            catch (HttpRequestException)
            {
                lastFailure = "belum dapat terhubung ke server aplikasi";
            }
            report($"Menyiapkan halaman aplikasi... ({timer.Elapsed.TotalSeconds:0} detik)");
            remaining = timeout - timer.Elapsed;
            if (remaining <= TimeSpan.Zero) break;
            var delay = retryInterval ?? TimeSpan.FromMilliseconds(500);
            await Task.Delay(delay < remaining ? delay : remaining, cancellation);
        }
        throw new InvalidOperationException($"Halaman aplikasi belum siap dalam {timeout.TotalSeconds:0} detik ({lastFailure}). Periksa storage/logs/launcher-app-error.log dan storage/logs/laravel.log. Database dan sesi login tidak perlu dihapus.");
    }
}

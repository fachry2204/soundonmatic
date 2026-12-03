using System.Diagnostics;
using System.Drawing.Drawing2D;
using System.Net;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Text;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;
using System.Management;

namespace SoundMatic.Desktop;

internal static class Program
{
    private const int AppPort = 8001, WorkerPort = 3100;
    [STAThread]
    private static void Main(string[] args)
    {
        // Headless process inspection must run before WinForms/WebView or the
        // singleton check, including while the desktop application is open.
        if (args.Length == 2 && args[0] == "--process-snapshot")
        {
            Environment.ExitCode = NativeProcessSnapshot.Write(args[1]);
            return;
        }
        ApplicationConfiguration.Initialize();
        var root = AppContext.BaseDirectory.TrimEnd(Path.DirectorySeparatorChar);
        AppDomain.CurrentDomain.UnhandledException += (_, eventArgs) =>
            SoundMatic.Diagnostics.ErrorData.Write(root, "system", eventArgs.ExceptionObject.ToString() ?? "Unhandled desktop error");
        if (args.Contains("--check")) { Environment.ExitCode = Required(root) ? 0 : 2; return; }
        using var instance = new Mutex(true, @"Local\SoundMatic.Desktop.Singleton", out var isFirstInstance);
        if (!isFirstInstance)
        {
            MessageBox.Show("Soundfresh sudah berjalan. Tutup jendela yang aktif sebelum membukanya kembali.", "Soundfresh", MessageBoxButtons.OK, MessageBoxIcon.Information);
            return;
        }
        Application.Run(new MainWindow(root));
    }

    private static string Php(string root) => Path.Combine(root, "runtime", "php", "php.exe");
    private static string Node(string root) => Path.Combine(root, "runtime", "node", "node.exe");
    private static bool Required(string root) => File.Exists(Path.Combine(root, ".env")) &&
        File.Exists(Path.Combine(root, "automation-worker", ".env")) && File.Exists(Path.Combine(root, "automation-worker", "dist", "server.js")) &&
        File.Exists(Php(root)) && File.Exists(Node(root));

    /// <summary>Title bar that lets Windows drag the window, so the caption can be drawn freely.</summary>
    private sealed class TitleBar : Panel
    {
        private const int WM_NCHITTEST = 0x0084, HTCAPTION = 2;

        protected override void WndProc(ref Message m)
        {
            if (m.Msg == WM_NCHITTEST) { m.Result = (IntPtr)HTCAPTION; return; }
            base.WndProc(ref m);
        }
    }

    private sealed class MainWindow : Form
    {
        // Soundfresh window: solid orange title bar, cream loading surface, soft rounded corners.
        private static readonly Color Orange = Color.FromArgb(249, 115, 22);
        private static readonly Color Cream = Color.FromArgb(255, 249, 244);
        private static readonly Color Ink = Color.FromArgb(21, 21, 21);
        private static readonly Color PeachSoft = Color.FromArgb(255, 241, 232);

        private readonly string root;
        private readonly Label status = new() { Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleCenter, Text = "Menjalankan Soundfresh...", BackColor = Cream, ForeColor = Ink, Font = new Font("Segoe UI Semibold", 12) };
        private readonly TitleBar titleBar = new() { Dock = DockStyle.Top, Height = 40, BackColor = Orange };
        private readonly Label titleText = new() { Location = new Point(14, 0), Size = new Size(300, 40), TextAlign = ContentAlignment.MiddleLeft, BackColor = Color.Transparent, ForeColor = Ink, Font = new Font("Segoe UI Semibold", 9.5f, FontStyle.Bold) };
        private readonly Button minimizeButton = CaptionButton("—");
        private readonly Button maximizeButton = CaptionButton("☐");
        private readonly Button closeButton = CaptionButton("✕");
        private readonly WebView2 view = new() { Dock = DockStyle.Fill, Visible = false };
        private readonly System.Windows.Forms.Timer serviceMonitor = new() { Interval = 5000 };
        // Keeps storage/app/process-snapshot.json current so the web app reads processes without starting a child process.
        private readonly System.Windows.Forms.Timer snapshotTimer = new() { Interval = 3000 };
        private readonly Dictionary<string, Process> ownedServices = new(StringComparer.OrdinalIgnoreCase);
        private string automationKey = "";
        private string browserExecutable = "";
        private bool recoveringServices;
        private bool shuttingDown;
        private bool closeApproved;
        private readonly CancellationTokenSource startupCancellation = new();

        public MainWindow(string root)
        {
            this.root = root; Text = $"Soundfresh v{typeof(Program).Assembly.GetName().Version?.ToString(3) ?? "unknown"}"; Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath); Width = 1440; Height = 900; MinimumSize = new Size(1000, 680); StartPosition = FormStartPosition.CenterScreen;
            FormBorderStyle = FormBorderStyle.None;
            BackColor = Cream;
            titleText.Text = Text;
            titleBar.Controls.Add(titleText); titleBar.Controls.Add(minimizeButton); titleBar.Controls.Add(maximizeButton); titleBar.Controls.Add(closeButton);
            // Keep the buttons at the right edge of the title bar as it resizes.
            titleBar.SizeChanged += (_, _) =>
            {
                closeButton.Location = new Point(titleBar.Width - 44, 0);
                maximizeButton.Location = new Point(titleBar.Width - 88, 0);
                minimizeButton.Location = new Point(titleBar.Width - 132, 0);
            };
            minimizeButton.Click += (_, _) => WindowState = FormWindowState.Minimized;
            maximizeButton.Click += (_, _) => WindowState = WindowState == FormWindowState.Maximized ? FormWindowState.Normal : FormWindowState.Maximized;
            closeButton.Click += (_, _) => Close();
            SizeChanged += (_, _) => ApplyShape();

            // The title bar is added last so it docks at the top above the web view.
            Controls.Add(view); Controls.Add(status); Controls.Add(titleBar);
            Shown += async (_, _) => await StartAsync();
            serviceMonitor.Tick += async (_, _) => await RecoverServicesAsync();
            snapshotTimer.Tick += (_, _) => WriteProcessSnapshot();
            snapshotTimer.Start();
            WriteProcessSnapshot();
            FormClosing += ConfirmCloseAndStopServices;
        }

        private void WriteProcessSnapshot()
        {
            try
            {
                var directory = Path.Combine(root, "storage", "app");
                Directory.CreateDirectory(directory);
                var path = Path.Combine(directory, "process-snapshot.json");
                var temporary = path + ".tmp";
                File.WriteAllText(temporary, NativeProcessSnapshot.Read());
                File.Move(temporary, path, true);
            }
            catch
            {
                // The web app falls back to its own readers and reports why none worked.
            }
        }

        // Thick-frame style keeps edge resizing, taskbar presence and Aero snap without the system caption.
        protected override CreateParams CreateParams
        {
            get
            {
                const int WS_THICKFRAME = 0x00040000, WS_MINIMIZEBOX = 0x00020000, WS_MAXIMIZEBOX = 0x00010000;
                var cp = base.CreateParams;
                cp.Style |= WS_THICKFRAME | WS_MINIMIZEBOX | WS_MAXIMIZEBOX;
                return cp;
            }
        }

        private void ApplyShape()
        {
            if (WindowState != FormWindowState.Normal) { Region = null; return; }
            using var path = RoundRect(new Rectangle(0, 0, Width, Height), 14);
            Region = new Region(path);
        }

        private static GraphicsPath RoundRect(Rectangle r, int radius)
        {
            var path = new GraphicsPath();
            var d = radius * 2;
            path.AddArc(r.X, r.Y, d, d, 180, 90);
            path.AddArc(r.Right - d, r.Y, d, d, 270, 90);
            path.AddArc(r.Right - d, r.Bottom - d, d, d, 0, 90);
            path.AddArc(r.X, r.Bottom - d, d, d, 90, 90);
            path.CloseFigure();
            return path;
        }

        private static Button CaptionButton(string text)
        {
            var button = new Button { Size = new Size(44, 40), Text = text, FlatStyle = FlatStyle.Flat, ForeColor = Ink, BackColor = Orange, Cursor = Cursors.Default, TabStop = false };
            button.FlatAppearance.BorderSize = 0;
            button.FlatAppearance.MouseOverBackColor = PeachSoft;
            return button;
        }

        private async Task StartAsync()
        {
            try
            {
                if (!Required(root)) throw new InvalidOperationException("Instalasi Soundfresh tidak lengkap. Jalankan ulang installer Soundfresh Setup.");
                Directory.CreateDirectory(Path.Combine(root, "storage", "logs"));
                automationKey = Env(Path.Combine(root, "automation-worker", ".env"), "AUTOMATION_HMAC_KEY");
                browserExecutable = FindBrowser();
                if (string.IsNullOrWhiteSpace(browserExecutable)) throw new InvalidOperationException("Google Chrome atau Microsoft Edge tidak ditemukan. Instal salah satunya lalu buka kembali Soundfresh.");
                if (string.IsNullOrWhiteSpace(automationKey)) automationKey = Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(Env(Path.Combine(root, ".env"), "APP_KEY") + "|soundonmatic-automation-hmac"))).ToLowerInvariant();
                status.Text = "Membersihkan service lama...";
                StopOwnedServices();
                await WaitPortsClosed();
                if (shuttingDown) return;
                RecoverInterruptedAutomation();
                if (shuttingDown) return;
                StartApplicationServer();
                status.Text = "Menyiapkan halaman aplikasi...";
                using (var client = StartupReadiness.CreateLocalClient())
                    await StartupReadiness.WaitForApplicationAsync(client, new Uri($"http://127.0.0.1:{AppPort}/login"),
                        () => ownedServices.TryGetValue("app", out var server) && server.HasExited,
                        message => { if (!shuttingDown) status.Text = message; }, TimeSpan.FromSeconds(30), startupCancellation.Token);
                if (shuttingDown) return;
                var environment = await CoreWebView2Environment.CreateAsync(userDataFolder: Path.Combine(root, "storage", "app", "webview2"));
                await view.EnsureCoreWebView2Async(environment);
                view.CoreWebView2.Settings.AreDevToolsEnabled = false;
                view.CoreWebView2.WebMessageReceived += (_, e) =>
                {
                    try
                    {
                        using var message = System.Text.Json.JsonDocument.Parse(e.WebMessageAsJson);
                        var rootMessage = message.RootElement.ValueKind == System.Text.Json.JsonValueKind.String
                            ? System.Text.Json.JsonDocument.Parse(message.RootElement.GetString() ?? "{}").RootElement.Clone()
                            : message.RootElement;
                        if (rootMessage.TryGetProperty("type", out var type)
                            && type.GetString() == "soundmatic-update-ready"
                            && rootMessage.TryGetProperty("path", out var installerPath))
                            TryLaunchUpdateInstaller(installerPath.GetString());
                    }
                    catch (Exception error)
                    {
                        MessageBox.Show("Installer update gagal dijalankan: " + error.Message, "Soundfresh", MessageBoxButtons.OK, MessageBoxIcon.Error);
                    }
                };
                view.CoreWebView2.NavigationStarting += (_, e) =>
                {
                    if (IsExternalUrl(e.Uri))
                    {
                        e.Cancel = true;
                        OpenExternalUrl(e.Uri);
                    }
                };
                view.CoreWebView2.NewWindowRequested += (_, e) =>
                {
                    e.Handled = true;
                    if (IsExternalUrl(e.Uri)) OpenExternalUrl(e.Uri);
                    else view.CoreWebView2.Navigate(e.Uri);
                };
                view.Source = new Uri($"http://127.0.0.1:{AppPort}/login"); status.Visible = false; view.Visible = true;
                StartAutomationServices();
                serviceMonitor.Start();
                _ = ObserveWorkerStartupAsync();
            }
            catch (Exception e)
            {
                if (shuttingDown) return;
                SoundMatic.Diagnostics.ErrorData.Write(root, "system", e.ToString());
                status.Text = "Soundfresh gagal dijalankan.\n\n" + e.Message;
                File.WriteAllText(Path.Combine(root, "storage", "logs", "launcher-error.log"), e.ToString());
                MessageBox.Show(e.Message, "Soundfresh", MessageBoxButtons.OK, MessageBoxIcon.Error);
            }
        }

        private void StartApplicationServer()
        {
            Start("app", Php(root), ["artisan", "serve", "--host=127.0.0.1", $"--port={AppPort}"], root, automationKey);
        }

        private void StartAutomationServices()
        {
            Start("scheduler", Php(root), ["artisan", "schedule:work", "--no-interaction"], root, automationKey);
            StartQueueWorker("release-automation,default", "release-queue-worker.pid", "release-worker.log", "release-worker-error.log");
            StartQueueWorker("release-automation,default", "release-queue-worker-2.pid", "release-worker.log", "release-worker-error.log");
            StartQueueWorker("release-automation,default", "release-queue-worker-3.pid", "release-worker.log", "release-worker-error.log");
            StartQueueWorker("status-checks", "status-queue-worker.pid", "status-worker.log", "status-worker-error.log");
            StartQueueWorker("soundfresh-rejects", "reject-queue-worker.pid", "reject-worker.log", "reject-worker-error.log");
            Start("worker", Node(root), ["--env-file=.env", "dist/server.js"], Path.Combine(root, "automation-worker"), automationKey);
        }

        private void RecoverInterruptedAutomation()
        {
            var info = new ProcessStartInfo(Php(root), "artisan soundonmatic:recover-interrupted --fresh-session")
            {
                WorkingDirectory = root,
                UseShellExecute = false,
                CreateNoWindow = true,
                RedirectStandardOutput = true,
                RedirectStandardError = true,
            };
            info.Environment["AUTOMATION_HMAC_KEY"] = automationKey;
            using var process = Process.Start(info) ?? throw new InvalidOperationException("Pemulihan antrean Soundfresh gagal dimulai.");
            process.WaitForExit(30_000);
            if (!process.HasExited)
            {
                process.Kill(true);
                throw new InvalidOperationException("Pemulihan antrean Soundfresh melewati batas waktu.");
            }
            if (process.ExitCode != 0)
            {
                var error = process.StandardError.ReadToEnd();
                throw new InvalidOperationException("Pemulihan antrean Soundfresh gagal. " + error);
            }
        }

        private async Task RecoverServicesAsync()
        {
            if (recoveringServices || shuttingDown) return;
            recoveringServices = true;
            try
            {
                if (!PortOpen(AppPort)) Start("app", Php(root), ["artisan", "serve", "--host=127.0.0.1", $"--port={AppPort}"], root, automationKey);
                // Worker lifecycle belongs to the dashboard after startup.
                // Restarting workers every five seconds races with Stop and
                // pending collection reset, creating duplicate consumers.
                await Task.CompletedTask;
            }
            finally { recoveringServices = false; }
        }

        private void TryLaunchUpdateInstaller(string? installerPath)
        {
            if (string.IsNullOrWhiteSpace(installerPath)) throw new InvalidOperationException("Path installer update kosong.");
            var fullPath = Path.GetFullPath(installerPath);
            var updatesDirectory = Path.GetFullPath(Path.Combine(root, "storage", "app", "updates")).TrimEnd(Path.DirectorySeparatorChar) + Path.DirectorySeparatorChar;
            var fileName = Path.GetFileName(fullPath);
            var isCodePackage = fileName.StartsWith("SoundMatic-App-v", StringComparison.OrdinalIgnoreCase)
                && string.Equals(Path.GetExtension(fullPath), ".zip", StringComparison.OrdinalIgnoreCase);
            var isInstaller = fileName.StartsWith("SoundMatic-Setup-v", StringComparison.OrdinalIgnoreCase)
                && string.Equals(Path.GetExtension(fullPath), ".exe", StringComparison.OrdinalIgnoreCase);
            if (!fullPath.StartsWith(updatesDirectory, StringComparison.OrdinalIgnoreCase)
                || (!isCodePackage && !isInstaller)
                || !File.Exists(fullPath))
                throw new InvalidOperationException("Installer update tidak valid atau tidak ditemukan.");
            if (isCodePackage)
            {
                ApplyCodePackage(fullPath);
                return;
            }

            var installerVersion = FileVersionInfo.GetVersionInfo(fullPath).FileVersion;
            var nameVersion = Path.GetFileNameWithoutExtension(fullPath)["SoundMatic-Setup-v".Length..];
            if (!Version.TryParse(installerVersion, out var fileVersion)
                || !Version.TryParse(nameVersion, out var expectedVersion)
                || fileVersion.Major != expectedVersion.Major || fileVersion.Minor != expectedVersion.Minor
                || fileVersion.Build != expectedVersion.Build)
                throw new InvalidOperationException("Versi isi installer tidak sesuai dengan versi pembaruan. Coba cek update kembali.");

            var installer = new ProcessStartInfo(fullPath)
            {
                WorkingDirectory = Path.GetDirectoryName(fullPath)!,
                UseShellExecute = true,
            };
            installer.ArgumentList.Add("--silent-update");
            installer.ArgumentList.Add("--detached");
            if (Process.Start(installer) is null)
                throw new InvalidOperationException("Windows gagal memulai installer update.");
            // An in-app update already represents explicit approval to close;
            // do not interrupt the update flow with the normal close prompt.
            closeApproved = true;
            BeginInvoke(Close);
        }

        /// <summary>
        /// Applies a code-only update package in place: stop owned services, run the
        /// PHP updater, then start SoundMatic again. No installer window is shown.
        /// </summary>
        private void ApplyCodePackage(string packagePath)
        {
            // Owned PHP and Node processes must stop before any application file is replaced.
            ShutdownServices();

            var apply = new ProcessStartInfo(Path.Combine(root, "runtime", "php", "php.exe"))
            {
                WorkingDirectory = root,
                UseShellExecute = false,
                CreateNoWindow = true,
                RedirectStandardOutput = true,
                RedirectStandardError = true,
            };
            apply.ArgumentList.Add(Path.Combine(root, "artisan"));
            apply.ArgumentList.Add("soundmatic:apply-app-update");
            apply.ArgumentList.Add(packagePath);

            using var process = Process.Start(apply)
                ?? throw new InvalidOperationException("PHP gagal dijalankan untuk memasang update.");
            var output = process.StandardOutput.ReadToEndAsync();
            var errors = process.StandardError.ReadToEndAsync();
            if (!process.WaitForExit(20 * 60 * 1000))
            {
                try { process.Kill(true); } catch (InvalidOperationException) { }
                throw new InvalidOperationException("Pemasangan update melewati batas waktu. Tutup Soundfresh lalu buka kembali.");
            }
            if (process.ExitCode != 0)
            {
                var detail = errors.Result.Trim();
                if (detail.Length == 0) detail = output.Result.Trim();
                throw new InvalidOperationException("Pemasangan update gagal, versi sebelumnya dikembalikan. Tutup Soundfresh lalu buka kembali. " + detail);
            }

            // Start the new version once this window has closed.
            Process.Start(new ProcessStartInfo("cmd.exe", $"/c timeout /t 3 /nobreak >nul & start \"\" \"{Application.ExecutablePath}\"")
            {
                CreateNoWindow = true,
                UseShellExecute = false,
            });
            closeApproved = true;
            BeginInvoke(Close);
        }

        private void ConfirmCloseAndStopServices(object? sender, FormClosingEventArgs e)
        {
            if (closeApproved)
            {
                ShutdownServices();
                return;
            }

            var choice = MessageBox.Show(
                this,
                "Tutup Soundfresh dan hentikan semua service Node.js/PHP milik Soundfresh? Aplikasi lain tidak akan terpengaruh. Service akan berjalan kembali otomatis saat Soundfresh dibuka lagi.",
                "Tutup Soundfresh?",
                MessageBoxButtons.YesNo,
                MessageBoxIcon.Question,
                MessageBoxDefaultButton.Button2);
            if (choice != DialogResult.Yes)
            {
                e.Cancel = true;
                return;
            }

            // Keep the form alive until owned child processes and ports have
            // been stopped; this makes installer relaunches safe immediately.
            e.Cancel = true;
            closeApproved = true;
            Enabled = false;
            status.Visible = true;
            status.Text = "Menghentikan service Soundfresh...";
            ShutdownServices();
            BeginInvoke(Close);
        }

        private void ShutdownServices()
        {
            if (shuttingDown) return;
            shuttingDown = true;
            startupCancellation.Cancel();
            serviceMonitor.Stop();
            StopChildProcesses();
            StopOwnedServices();
            for (var i = 0; i < 80 && (PortOpen(AppPort) || PortOpen(WorkerPort)); i++) Thread.Sleep(100);
        }

        private static void StopChildProcesses()
        {
            try
            {
                var currentId = Environment.ProcessId;
                using var query = new ManagementObjectSearcher($"SELECT ProcessId FROM Win32_Process WHERE ParentProcessId={currentId}");
                foreach (ManagementObject child in query.Get())
                {
                    try { Process.GetProcessById(Convert.ToInt32(child["ProcessId"])).Kill(true); } catch { }
                }
            }
            catch { }
        }

        private void StopOwnedServices()
        {
            // Stop the exact Process instances started by this desktop host.
            // Detached `cmd start /B` launches outlived the window and lost
            // ownership of Node and the Playwright browser child processes.
            foreach (var process in ownedServices.Values.ToArray())
                KillProcessTree(process);
            ownedServices.Clear();

            var appDirectory = Path.Combine(root, "storage", "app");
            Directory.CreateDirectory(appDirectory);
            foreach (var name in WorkerPidFiles)
            {
                var pidPath = Path.Combine(appDirectory, name);
                if (File.Exists(pidPath) && int.TryParse(File.ReadAllText(pidPath).Trim(), out var pid))
                    KillBundledProcessTree(pid);
            }

            // Also stop orphaned processes from older builds, but only when
            // they use this installation's private PHP or Node executable.
            try
            {
                using var query = new ManagementObjectSearcher("SELECT ProcessId, Name, ExecutablePath FROM Win32_Process WHERE Name='php.exe' OR Name='node.exe'");
                foreach (ManagementObject process in query.Get())
                {
                    if (!IsBundledRuntime((string?)process["ExecutablePath"])) continue;
                    try { KillProcessTree(Process.GetProcessById(Convert.ToInt32(process["ProcessId"]))); } catch { }
                }
            }
            catch { }

            for (var attempt = 0; attempt < 30 && HasBundledRuntimeProcesses(); attempt++) Thread.Sleep(100);
            CleanupWorkerMarkers(appDirectory);
        }

        private static readonly string[] WorkerPidFiles = [
            "desktop-app.pid", "desktop-scheduler.pid", "automation-worker-desktop.pid",
            "automation-worker.pid", "release-queue-worker.pid", "release-queue-worker-2.pid", "release-queue-worker-3.pid", "status-queue-worker.pid", "reject-queue-worker.pid", "laravel-server.pid",
        ];

        private void KillBundledProcessTree(int processId)
        {
            try
            {
                var process = Process.GetProcessById(processId);
                if (IsBundledRuntime(process.MainModule?.FileName)) KillProcessTree(process);
            }
            catch { }
        }

        private static void KillProcessTree(Process process)
        {
            try { if (!process.HasExited) process.Kill(entireProcessTree: true); } catch { }
            try { process.WaitForExit(5_000); } catch { }
        }

        private bool HasBundledRuntimeProcesses()
        {
            try
            {
                using var query = new ManagementObjectSearcher("SELECT ExecutablePath FROM Win32_Process WHERE Name='php.exe' OR Name='node.exe'");
                return query.Get().Cast<ManagementObject>().Any(process => IsBundledRuntime((string?)process["ExecutablePath"]));
            }
            catch { return false; }
        }

        private bool IsBundledRuntime(string? executable)
        {
            if (string.IsNullOrWhiteSpace(executable)) return false;
            return string.Equals(Path.GetFullPath(executable), Path.GetFullPath(Php(root)), StringComparison.OrdinalIgnoreCase)
                || string.Equals(Path.GetFullPath(executable), Path.GetFullPath(Node(root)), StringComparison.OrdinalIgnoreCase);
        }

        private static void CleanupWorkerMarkers(string appDirectory)
        {
            foreach (var name in WorkerPidFiles)
            {
                var path = Path.Combine(appDirectory, name);
                foreach (var file in new[] { path, path + ".logs.json", path + ".lock" })
                    try { if (File.Exists(file)) File.Delete(file); } catch { }
            }

            foreach (var pattern in new[] { "automation-worker-*.cmd", "browser-worker-*.cmd", "release-queue-worker-*.cmd", "status-queue-worker-*.cmd", "reject-queue-worker-*.cmd", "laravel-server-*.cmd" })
                foreach (var file in Directory.EnumerateFiles(appDirectory, pattern))
                    try { File.Delete(file); } catch { }
        }

        private static async Task WaitPortsClosed()
        {
            for (var i = 0; i < 40 && (PortOpen(AppPort) || PortOpen(WorkerPort)); i++) await Task.Delay(250);
        }

        private bool QueueRunning(string queue)
        {
            var pidFile = Path.Combine(root, "storage", "app", queue switch { "status-checks" => "status-queue-worker.pid", "soundfresh-rejects" => "reject-queue-worker.pid", _ => "release-queue-worker.pid" });
            if (File.Exists(pidFile) && int.TryParse(File.ReadAllText(pidFile).Trim(), out var pid))
            {
                try { return !Process.GetProcessById(pid).HasExited; } catch { try { File.Delete(pidFile); } catch { } }
            }
            // Do not block the UI thread on a synchronous WMI query. These
            // markers were created by this launch and are only a readiness hint.
            return false;
        }
        private void StartQueueWorker(string queue, string pidFileName, string outputLog, string errorLog)
        {
            var pidFile = Path.Combine(root, "storage", "app", pidFileName);
            var wrapper = Path.Combine(root, "bootstrap", "app.php");
            var logs = Path.Combine(root, "storage", "logs");
            var launchId = DateTime.UtcNow.ToString("yyyyMMdd-HHmmss") + "-" + Guid.NewGuid().ToString("N");
            var launcher = Path.Combine(root, "storage", "app", Path.GetFileNameWithoutExtension(pidFileName) + "-" + launchId + ".cmd");
            outputLog = Path.GetFileNameWithoutExtension(outputLog) + "-" + launchId + ".log";
            errorLog = Path.GetFileNameWithoutExtension(errorLog) + "-" + launchId + ".log";
            File.WriteAllText(pidFile + ".logs.json", System.Text.Json.JsonSerializer.Serialize(new { stdout = Path.Combine(logs, outputLog), stderr = Path.Combine(logs, errorLog) }));
            Directory.CreateDirectory(Path.GetDirectoryName(launcher)!);
            var command = "start \"\" /B " + QuoteForCmd(Php(root)) + " " + QuoteForCmd(wrapper)
                + " --queue-runner " + QuoteForCmd(pidFile)
                + " queue:work database --queue=" + queue + " --sleep=2 --tries=3 --timeout=2700"
                + " > " + QuoteForCmd(Path.Combine(logs, outputLog))
                + " 2> " + QuoteForCmd(Path.Combine(logs, errorLog));
            File.WriteAllText(launcher, "@echo off\r\n" + command + "\r\n");
            var info = new ProcessStartInfo(Environment.GetEnvironmentVariable("ComSpec")!) { WorkingDirectory = root, UseShellExecute = false, CreateNoWindow = true, WindowStyle = ProcessWindowStyle.Hidden };
            info.ArgumentList.Add("/D"); info.ArgumentList.Add("/S"); info.ArgumentList.Add("/C"); info.ArgumentList.Add("call"); info.ArgumentList.Add(launcher);
            info.Environment["AUTOMATION_HMAC_KEY"] = automationKey;
            info.Environment["PLAYWRIGHT_SERVICE_URL"] = $"http://127.0.0.1:{WorkerPort}";
            info.Environment["PLAYWRIGHT_CHROMIUM_EXECUTABLE"] = browserExecutable;
            info.Environment["PATH"] = Path.Combine(root, "runtime", "media") + Path.PathSeparator + (info.Environment["PATH"] ?? Environment.GetEnvironmentVariable("PATH") ?? "");
            Process.Start(info);
        }
        private static bool IsExternalUrl(string? value)
        {
            if (!Uri.TryCreate(value, UriKind.Absolute, out var uri)) return false;
            if (uri.Scheme is not ("http" or "https")) return false;

            return !IPAddress.IsLoopback(uri.HostNameType == UriHostNameType.IPv4 || uri.HostNameType == UriHostNameType.IPv6 ? IPAddress.Parse(uri.Host) : IPAddress.None)
                && !string.Equals(uri.Host, "localhost", StringComparison.OrdinalIgnoreCase);
        }

        private static void OpenExternalUrl(string url)
        {
            Process.Start(new ProcessStartInfo(url) { UseShellExecute = true });
        }

        private static string QuoteForCmd(string value) => "\"" + value.Replace("\"", "\"\"") + "\"";
        private void Start(string name, string exe, string[] args, string cwd, string key)
        {
            if (ownedServices.TryGetValue(name, out var existing))
            {
                if (!existing.HasExited) return;
                existing.Dispose();
                ownedServices.Remove(name);
            }

            var logs = Path.Combine(root, "storage", "logs");
            Directory.CreateDirectory(logs);
            var info = new ProcessStartInfo(exe) { WorkingDirectory = cwd, UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true, RedirectStandardError = true };
            foreach (var argument in args) info.ArgumentList.Add(argument);
            info.Environment["AUTOMATION_HMAC_KEY"] = key; info.Environment["PLAYWRIGHT_SERVICE_URL"] = $"http://127.0.0.1:{WorkerPort}";
            info.Environment["PLAYWRIGHT_CHROMIUM_EXECUTABLE"] = browserExecutable;
            info.Environment["PATH"] = Path.Combine(root, "runtime", "media") + Path.PathSeparator + (info.Environment["PATH"] ?? Environment.GetEnvironmentVariable("PATH") ?? "");
            var outputPath = Path.Combine(logs, $"launcher-{name}.log");
            var errorPath = Path.Combine(logs, $"launcher-{name}-error.log");
            var process = new Process { StartInfo = info, EnableRaisingEvents = true };
            process.OutputDataReceived += (_, eventArgs) => AppendLogLine(outputPath, eventArgs.Data);
            process.ErrorDataReceived += (_, eventArgs) => {
                AppendLogLine(errorPath, eventArgs.Data);
                if (!string.IsNullOrWhiteSpace(eventArgs.Data))
                    SoundMatic.Diagnostics.ErrorData.Write(root, name == "worker" ? "browser" : "system", $"[{name}] {eventArgs.Data}");
            };
            if (!process.Start()) throw new InvalidOperationException($"Layanan {name} gagal dimulai.");
            process.BeginOutputReadLine();
            process.BeginErrorReadLine();
            ownedServices[name] = process;

            var appDirectory = Path.Combine(root, "storage", "app");
            Directory.CreateDirectory(appDirectory);
            var pidFileName = name == "worker" ? "automation-worker-desktop.pid" : $"desktop-{name}.pid";
            File.WriteAllText(Path.Combine(appDirectory, pidFileName), process.Id.ToString());
        }

        private static void AppendLogLine(string path, string? line)
        {
            if (line is null) return;
            try { File.AppendAllText(path, line + Environment.NewLine); } catch { }
        }
        private async Task ObserveWorkerStartupAsync()
        {
            try
            {
                var timer = Stopwatch.StartNew();
                while (!shuttingDown && timer.Elapsed < TimeSpan.FromSeconds(30))
                {
                    if (PortOpen(WorkerPort) && QueueRunning("release-automation") && QueueRunning("status-checks") && QueueRunning("soundfresh-rejects")) return;
                    await Task.Delay(500, startupCancellation.Token);
                }
                if (shuttingDown) return;
                var unavailable = new List<string>();
                if (!PortOpen(WorkerPort)) unavailable.Add("browser (launcher-worker-error.log)");
                foreach (var queue in new[] { "release-automation", "status-checks", "soundfresh-rejects" })
                    if (!QueueRunning(queue)) unavailable.Add(queue);
                if (unavailable.Count > 0)
                    AppendLogLine(Path.Combine(root, "storage", "logs", "launcher-readiness.log"),
                        $"{DateTimeOffset.Now:O} Halaman aplikasi sudah dibuka; worker belum siap: {string.Join(", ", unavailable)}. Periksa log worker di storage/logs, lalu nyalakan ulang melalui Pengaturan Platform.");
            }
            catch (OperationCanceledException) when (startupCancellation.IsCancellationRequested) { }
            catch (Exception error) { SoundMatic.Diagnostics.ErrorData.Write(root, "system", "Pemeriksaan kesiapan worker: " + error.Message); }
        }
        private static bool PortOpen(int port) { try { using var c = new TcpClient(); return c.ConnectAsync("127.0.0.1", port).Wait(TimeSpan.FromMilliseconds(250)); } catch { return false; } }
        private static string Env(string path, string key) { var prefix = key + "="; var line = File.ReadLines(path).FirstOrDefault(x => x.StartsWith(prefix, StringComparison.Ordinal)); return line is null ? "" : line[prefix.Length..].Trim().Trim('"'); }
        private static string FindBrowser()
        {
            var candidates = new[] {
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles), "Google", "Chrome", "Application", "chrome.exe"),
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFilesX86), "Google", "Chrome", "Application", "chrome.exe"),
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFilesX86), "Microsoft", "Edge", "Application", "msedge.exe"),
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles), "Microsoft", "Edge", "Application", "msedge.exe"),
            };
            return candidates.FirstOrDefault(File.Exists) ?? "";
        }
    }
}

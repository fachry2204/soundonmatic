using System.Diagnostics;
using System.Drawing.Drawing2D;
using System.Reflection;
using System.Security.Cryptography;
using System.Text.RegularExpressions;
using System.Management;

namespace SoundOnMatic.Installer;

internal static class Program
{
    [STAThread]
    private static void Main(string[] args)
    {
        var silentUpdate = args.Contains("--silent-update", StringComparer.OrdinalIgnoreCase);
        var detached = args.Contains("--detached", StringComparer.OrdinalIgnoreCase);
        if (silentUpdate && !detached)
        {
            // Older SoundMatic versions launch the installer through Symfony
            // Process and dispose that process as soon as the HTTP request ends.
            // Relaunch immediately as an independent Windows shell process so
            // the updater cannot terminate the real installer with its parent.
            Process.Start(new ProcessStartInfo(Application.ExecutablePath)
            {
                Arguments = "--silent-update --detached",
                WorkingDirectory = AppContext.BaseDirectory,
                UseShellExecute = true,
            });
            return;
        }

        ApplicationConfiguration.Initialize();
        Application.Run(new InstallerWindow(silentUpdate));
    }

    /// <summary>Rounded-corner helper shared by the installer's soft controls.</summary>
    private static class Soft
    {
        public static GraphicsPath RoundRect(Rectangle r, int radius)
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
    }

    /// <summary>Thin rounded progress bar with an orange-to-coral sweep, shown while installing.</summary>
    private sealed class SoftProgress : Panel
    {
        private readonly System.Windows.Forms.Timer timer = new() { Interval = 30 };
        private float offset;

        public SoftProgress()
        {
            SetStyle(ControlStyles.OptimizedDoubleBuffer | ControlStyles.AllPaintingInWmPaint | ControlStyles.UserPaint, true);
            BackColor = Color.FromArgb(255, 241, 232);
            timer.Tick += (_, _) => { offset = (offset + 0.012f) % 1f; Invalidate(); };
        }

        // The bar animates only while it is visible, so the installer stays idle otherwise.
        protected override void OnVisibleChanged(EventArgs e)
        {
            base.OnVisibleChanged(e);
            timer.Enabled = Visible;
        }

        protected override void OnPaint(PaintEventArgs e)
        {
            e.Graphics.SmoothingMode = SmoothingMode.AntiAlias;
            var track = new Rectangle(0, 0, Width - 1, Height - 1);
            using var trackPath = Soft.RoundRect(track, Height / 2);
            using var trackBrush = new SolidBrush(BackColor);
            e.Graphics.FillPath(trackBrush, trackPath);

            var segment = Math.Max(60, Width / 3);
            var x = (int)((Width + segment) * offset) - segment;
            var sweep = new Rectangle(x, 0, segment, Height - 1);
            e.Graphics.SetClip(trackPath);
            using var sweepBrush = new LinearGradientBrush(sweep, Color.FromArgb(249, 115, 22), Color.FromArgb(251, 113, 133), LinearGradientMode.Horizontal);
            e.Graphics.FillRectangle(sweepBrush, sweep);
            e.Graphics.ResetClip();
        }

        protected override void Dispose(bool disposing)
        {
            if (disposing) timer.Dispose();
            base.Dispose(disposing);
        }
    }

    /// <summary>Install folder for every new installation. Writing here needs administrator rights.</summary>
    internal const string InstallDirectory = @"C:\soundmatic";

    private sealed class InstallerWindow : Form
    {
        // Soundfresh brand: warm off-white surfaces, peach borders, orange-to-coral header, orange primary action, black text.
        private static readonly Color Cream = Color.FromArgb(255, 249, 244);
        private static readonly Color Peach = Color.FromArgb(247, 211, 189);
        private static readonly Color Ink = Color.FromArgb(21, 21, 21);
        private static readonly Color Muted = Color.FromArgb(107, 91, 83);
        private static readonly Color Orange = Color.FromArgb(249, 115, 22);
        private static readonly Color Coral = Color.FromArgb(251, 113, 133);
        private static readonly Color PeachSoft = Color.FromArgb(255, 241, 232);

        private readonly Panel header = new() { Location = new Point(0, 0), Size = new Size(540, 104) };
        private readonly PictureBox logo = new() { Location = new Point(24, 28), Size = new Size(48, 48), SizeMode = PictureBoxSizeMode.Zoom, BackColor = Color.White };
        private readonly Label tagline = new() { Location = new Point(88, 30), Size = new Size(420, 18), BackColor = Color.Transparent, Text = "PENGATURAN APLIKASI", ForeColor = Color.FromArgb(230, 21, 21, 21), Font = new Font("Segoe UI", 8.5f, FontStyle.Bold) };
        private readonly Label brand = new() { Location = new Point(88, 48), Size = new Size(420, 34), BackColor = Color.Transparent, Text = "SoundMatic", ForeColor = Ink, Font = new Font("Segoe UI", 20, FontStyle.Bold) };
        private readonly Label status = new() { Location = new Point(28, 124), Size = new Size(484, 32), TextAlign = ContentAlignment.MiddleLeft, BackColor = Cream, ForeColor = Ink, Font = new Font("Segoe UI Semibold", 15, FontStyle.Bold), Text = $"Selamat datang, v{typeof(Program).Assembly.GetName().Version?.ToString(3) ?? "unknown"}" };
        private readonly Label note = new() { Location = new Point(28, 158), Size = new Size(484, 24), BackColor = Cream, ForeColor = Muted, Font = new Font("Segoe UI", 10), Text = "Kami pasang SoundMatic untuk akun Windows Anda. Prosesnya sekitar satu menit." };
        private readonly Label chipLocation = new() { Location = new Point(28, 192), Size = new Size(300, 26), BackColor = PeachSoft, ForeColor = Ink, Font = new Font("Segoe UI", 9), TextAlign = ContentAlignment.MiddleCenter, Text = "Lokasi: " + InstallDirectory };
        private readonly Label chipLogin = new() { Location = new Point(338, 192), Size = new Size(174, 26), BackColor = PeachSoft, ForeColor = Ink, Font = new Font("Segoe UI", 9), TextAlign = ContentAlignment.MiddleCenter, Text = "Login awal: admin / admin" };
        private readonly Panel card = new() { Location = new Point(28, 230), Size = new Size(484, 66), BackColor = Color.White };
        private readonly Label cardText = new() { Location = new Point(16, 10), Size = new Size(452, 46), BackColor = Color.White, ForeColor = Muted, Font = new Font("Segoe UI", 9.5f), Text = "Setelah masuk, segera ganti password di menu Profil. Data dan akun yang sudah ada tidak akan dihapus saat update." };
        private readonly SoftProgress progress = new() { Location = new Point(28, 316), Size = new Size(484, 10) };
        private readonly Panel footer = new() { Location = new Point(0, 368), Size = new Size(540, 62), BackColor = Color.White };
        private readonly Button cancel = new() { Location = new Point(218, 10), Size = new Size(120, 42), Text = "Batal", FlatStyle = FlatStyle.Flat, BackColor = Color.White, ForeColor = Ink, Font = new Font("Segoe UI", 10, FontStyle.Bold), Cursor = Cursors.Hand };
        private readonly Button install = new() { Location = new Point(352, 10), Size = new Size(160, 42), Text = "Pasang sekarang", FlatStyle = FlatStyle.Flat, BackColor = Orange, ForeColor = Ink, Font = new Font("Segoe UI", 10, FontStyle.Bold), Cursor = Cursors.Hand };
        private readonly bool silentUpdate;
        private static readonly string InstallerLogPath = Path.Combine(
            Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
            "SoundMatic",
            "installer.log");

        public InstallerWindow(bool silentUpdate = false)
        {
            this.silentUpdate = silentUpdate;
            Text = "SoundMatic Setup"; Icon = Icon.ExtractAssociatedIcon(Application.ExecutablePath); StartPosition = FormStartPosition.CenterScreen; FormBorderStyle = FormBorderStyle.FixedDialog; MaximizeBox = false;
            ClientSize = new Size(540, 430);
            BackColor = Cream;
            Font = new Font("Segoe UI", 10);

            // Orange-to-coral header and a peach rule above the footer, drawn so they stay
            // soft and gradient-like instead of relying on flat system colours.
            header.Paint += (_, e) =>
            {
                using var gradient = new LinearGradientBrush(header.ClientRectangle, Orange, Coral, LinearGradientMode.Horizontal);
                e.Graphics.FillRectangle(gradient, header.ClientRectangle);
            };
            footer.Paint += (_, e) => { using var pen = new Pen(Peach); e.Graphics.DrawLine(pen, 0, 0, footer.Width, 0); };
            card.Paint += (_, e) =>
            {
                e.Graphics.SmoothingMode = SmoothingMode.AntiAlias;
                using var pen = new Pen(Peach);
                using var path = Soft.RoundRect(new Rectangle(0, 0, card.Width - 1, card.Height - 1), 14);
                e.Graphics.DrawPath(pen, path);
            };
            var logoStream = typeof(Program).Assembly.GetManifestResourceStream("SoundOnMatic.soundfresh-logo.png");
            if (logoStream != null) logo.Image = Image.FromStream(logoStream);

            // Rounded chips, card, logo and buttons instead of sharp rectangles.
            logo.Region = new Region(Soft.RoundRect(new Rectangle(0, 0, logo.Width, logo.Height), 12));
            chipLocation.Region = new Region(Soft.RoundRect(new Rectangle(0, 0, chipLocation.Width, chipLocation.Height), 13));
            chipLogin.Region = new Region(Soft.RoundRect(new Rectangle(0, 0, chipLogin.Width, chipLogin.Height), 13));
            card.Region = new Region(Soft.RoundRect(new Rectangle(0, 0, card.Width, card.Height), 14));
            cancel.Region = new Region(Soft.RoundRect(new Rectangle(0, 0, cancel.Width, cancel.Height), 21));
            install.Region = new Region(Soft.RoundRect(new Rectangle(0, 0, install.Width, install.Height), 21));
            cancel.FlatAppearance.BorderSize = 1;
            cancel.FlatAppearance.BorderColor = Peach;
            cancel.FlatAppearance.MouseOverBackColor = PeachSoft;
            install.FlatAppearance.BorderSize = 0;
            install.FlatAppearance.MouseOverBackColor = Color.FromArgb(234, 88, 12);

            header.Controls.Add(logo); header.Controls.Add(tagline); header.Controls.Add(brand);
            card.Controls.Add(cardText);
            footer.Controls.Add(cancel); footer.Controls.Add(install);
            Controls.Add(header); Controls.Add(status); Controls.Add(note);
            Controls.Add(chipLocation); Controls.Add(chipLogin); Controls.Add(card);
            Controls.Add(progress); Controls.Add(footer);
            progress.Visible = false;
            cancel.Click += (_, _) => Close();
            install.Click += async (_, _) => { cancel.Enabled = false; await InstallAsync(); };
            if (silentUpdate)
            {
                install.Visible = false; cancel.Visible = false;
                chipLocation.Visible = false; chipLogin.Visible = false; card.Visible = false;
                note.Text = "Update SoundMatic sedang dipasang otomatis. Data aplikasi dan credential tetap dipertahankan.";
                Shown += async (_, _) => await InstallAsync();
            }
        }

        private async Task InstallAsync()
        {
            install.Enabled = false; progress.Visible = true;
            var target = InstallDirectory;
            var temp = Path.Combine(Path.GetTempPath(), "SoundMaticSetup-" + Guid.NewGuid().ToString("N"));
            var isNewInstallation = !File.Exists(Path.Combine(target, ".env"));
            var previousVersion = isNewInstallation ? "" : ReadEnvironmentValue(File.ReadAllText(Path.Combine(target, ".env")), "SOUNDMATIC_APP_VERSION");
            var previousExecutable = Path.Combine(target, "SoundMatic.exe");
            if (File.Exists(previousExecutable))
            {
                var previousFileVersion = FileVersionInfo.GetVersionInfo(previousExecutable).FileVersion;
                if (Version.TryParse(previousFileVersion, out var actualPreviousVersion))
                    previousVersion = actualPreviousVersion.ToString(3);
            }
            try
            {
                Log("Instalasi dimulai. Mode otomatis: " + silentUpdate);
                Directory.CreateDirectory(temp); Directory.CreateDirectory(target);
                status.Text = "Menghentikan SoundMatic yang sedang berjalan...";
                Log(status.Text);
                await StopRunningApplication(target);
                DeleteOldWorkerFiles(target);
                status.Text = "Mengekstrak aplikasi...";
                Log(status.Text);
                var payload = Path.Combine(temp, "payload.7z"); var sevenZip = Path.Combine(temp, "7z.exe"); var sevenZipLibrary = Path.Combine(temp, "7z.dll");
                ExtractResource("SoundOnMatic.payload.7z", payload); ExtractResource("SoundOnMatic.7z.exe", sevenZip); ExtractResource("SoundOnMatic.7z.dll", sevenZipLibrary);
                await Run(sevenZip, $"x -y -o\"{target}\" \"{payload}\"", temp);
                // Compiled Laravel config from the previous install can name providers
                // that the new vendor no longer ships (for example laravel/pail).
                // The payload carries no bootstrap/cache files, so remove the stale ones.
                var bootstrapCache = Path.Combine(target, "bootstrap", "cache");
                if (Directory.Exists(bootstrapCache))
                    foreach (var cacheFile in Directory.GetFiles(bootstrapCache, "*.php"))
                        File.Delete(cacheFile);
                status.Text = "Menyiapkan database dan akun awal...";
                Log(status.Text);
                PrepareConfiguration(target, isNewInstallation);
                await EnsureHealthyDatabase(target);
                await Run(Path.Combine(target, "runtime", "php", "php.exe"), "artisan migrate --force --seed", target);
                await Run(Path.Combine(target, "runtime", "php", "php.exe"), "artisan soundonmatic:bootstrap", target);
                CreateShortcut(Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.DesktopDirectory), "SoundMatic.lnk"), Path.Combine(target, "SoundMatic.exe"), target);
                CreateShortcut(Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.StartMenu), "Programs", "SoundMatic.lnk"), Path.Combine(target, "SoundMatic.exe"), target);
                // Uninstaller: the script elevates itself when started from this shortcut.
                ExtractResource("SoundOnMatic.uninstall-soundmatic.ps1", Path.Combine(target, "uninstall-soundmatic.ps1"));
                File.WriteAllText(Path.Combine(target, "uninstall.cmd"), "@echo off\r\npowershell -NoProfile -ExecutionPolicy Bypass -File \"%~dp0uninstall-soundmatic.ps1\"\r\n");
                CreateShortcut(Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.StartMenu), "Programs", "Uninstall SoundMatic.lnk"), Path.Combine(target, "uninstall.cmd"), target);
                await InstallVisualCppRuntimeAsync(temp);
                // Only a successful extraction, migration and bootstrap may produce
                // this receipt. Downloading an installer is not a completed update.
                var installedVersion = typeof(Program).Assembly.GetName().Version?.ToString(3) ?? "";
                if (Version.TryParse(previousVersion, out var oldVersion)
                    && Version.TryParse(installedVersion, out var newVersion) && newVersion > oldVersion)
                {
                    var receiptDirectory = Path.Combine(target, "storage", "app", "updates");
                    Directory.CreateDirectory(receiptDirectory);
                    var receipt = Path.Combine(receiptDirectory, "update-completed.json");
                    File.WriteAllText(receipt + ".tmp", System.Text.Json.JsonSerializer.Serialize(new {
                        status = "installed", from = previousVersion, to = installedVersion,
                        completed_at = DateTimeOffset.UtcNow.ToString("O")
                    }));
                    File.Move(receipt + ".tmp", receipt, overwrite: true);
                }
                status.Text = silentUpdate ? "Update selesai." : "Instalasi selesai."; progress.Visible = false;
                Log(status.Text);
                if (silentUpdate || MessageBox.Show("SoundMatic berhasil diinstal. Buka sekarang?", "Selesai", MessageBoxButtons.YesNo, MessageBoxIcon.Information) == DialogResult.Yes)
                    Process.Start(new ProcessStartInfo(Path.Combine(target, "SoundMatic.exe")) { WorkingDirectory = target, UseShellExecute = true });
                ScheduleSelfDelete();
                Close();
            }
            catch (Exception error)
            {
                Log("Instalasi gagal: " + error);
                progress.Visible = false;
                install.Enabled = true; cancel.Enabled = true;
                status.Text = "Instalasi gagal";
                MessageBox.Show(error.Message + "\n\nLog: " + InstallerLogPath, "SoundMatic Setup", MessageBoxButtons.OK, MessageBoxIcon.Error);
            }
            finally { try { Directory.Delete(temp, true); } catch { } }
        }

        private static void Log(string message)
        {
            SoundMatic.Diagnostics.ErrorData.Write(InstallDirectory, "instalasi", message);
            try
            {
                Directory.CreateDirectory(Path.GetDirectoryName(InstallerLogPath)!);
                File.AppendAllText(InstallerLogPath, $"[{DateTime.Now:yyyy-MM-dd HH:mm:ss}] {message}{Environment.NewLine}");
            }
            catch { }
        }

        private static void ScheduleSelfDelete()
        {
            try
            {
                var executable = Application.ExecutablePath;
                var script = Path.Combine(Path.GetTempPath(), "SoundMatic-cleanup-" + Guid.NewGuid().ToString("N") + ".cmd");
                File.WriteAllLines(script, new[]
                {
                    "@echo off",
                    "timeout /T 3 /NOBREAK >NUL",
                    $"del /F /Q \"{executable}\"",
                    @"del /F /Q ""%~f0""",
                });
                Process.Start(new ProcessStartInfo("cmd.exe")
                {
                    Arguments = $"/D /C \"\"{script}\"\"",
                    WorkingDirectory = Path.GetTempPath(),
                    UseShellExecute = false,
                    CreateNoWindow = true,
                });
            }
            catch { }
        }

        /// <summary>
        /// The launcher, PHP and Node need the Microsoft Visual C++ runtime. The bundled
        /// redistributable is installed after every installation or update; Windows asks for
        /// administrator approval. A declined prompt or a failed install is logged, not fatal.
        /// </summary>
        private async Task InstallVisualCppRuntimeAsync(string temp)
        {
            try
            {
                var redist = Path.Combine(temp, "vc_redist.x64.exe");
                ExtractResource("SoundOnMatic.vc_redist.x64.exe", redist);
                status.Text = "Memasang Microsoft Visual C++ Runtime...";
                Log(status.Text);
                using var process = Process.Start(new ProcessStartInfo(redist, "/install /quiet /norestart")
                {
                    UseShellExecute = true,
                    Verb = "runas",
                    WindowStyle = ProcessWindowStyle.Hidden,
                }) ?? throw new InvalidOperationException("Visual C++ Runtime gagal dimulai.");
                await process.WaitForExitAsync();
                // 0 = installed, 3010 = installed and a restart is needed, 1638 = a same-or-newer runtime is already present.
                if (process.ExitCode is 0 or 3010 or 1638)
                    Log($"Visual C++ Runtime siap (kode {process.ExitCode}).");
                else
                    Log($"Visual C++ Runtime belum terpasang (kode {process.ExitCode}). Jalankan ulang installer sebagai administrator.");
            }
            catch (Exception error)
            {
                Log("Visual C++ Runtime tidak dipasang: " + error.Message);
            }
        }

        private static void ExtractResource(string name, string destination) { using var source = Assembly.GetExecutingAssembly().GetManifestResourceStream(name) ?? throw new InvalidOperationException($"Resource {name} tidak ditemukan."); using var output = File.Create(destination); source.CopyTo(output); }

        private static async Task StopRunningApplication(string target)
        {
            var normalizedTarget = Path.GetFullPath(target).TrimEnd(Path.DirectorySeparatorChar) + Path.DirectorySeparatorChar;
            // Close the desktop host first. Its FormClosing handler normally stops
            // the PHP/Node children cleanly, preserving database and configuration.
            foreach (var process in Process.GetProcessesByName("SoundMatic"))
            {
                try
                {
                    if (!BelongsToInstallation(process, normalizedTarget)) continue;
                    // Never kill the host's process tree: the launcher started this
                    // installer, so a tree kill would terminate the installer too.
                    if (!process.CloseMainWindow()) process.Kill();
                    await WaitOrKill(process);
                }
                catch { TryKill(process); }
                finally { process.Dispose(); }
            }

            await StopOwnedRuntimeProcesses(target);

            var locked = new[] {
                Path.Combine(target, "runtime", "node", "node.exe"),
                Path.Combine(target, "runtime", "php", "php.exe"),
            }.Where(IsFileLocked).ToArray();
            if (locked.Length > 0)
                throw new InvalidOperationException("SoundMatic masih menggunakan file runtime. Tutup aplikasi melalui Task Manager lalu jalankan installer kembali. File terkunci: " + string.Join(", ", locked.Select(Path.GetFileName)));
        }

        private static async Task StopOwnedRuntimeProcesses(string target)
        {
            var normalizedTarget = Path.GetFullPath(target).TrimEnd(Path.DirectorySeparatorChar) + Path.DirectorySeparatorChar;
            var lastFound = new List<string>();
            for (var attempt = 0; attempt < 20; attempt++)
            {
                var owned = new List<(int Id, string Name, string Executable, string CommandLine)>();
                try
                {
                    using var query = new ManagementObjectSearcher("SELECT ProcessId, Name, ExecutablePath, CommandLine FROM Win32_Process WHERE Name='php.exe' OR Name='node.exe'");
                    foreach (ManagementObject item in query.Get())
                    {
                        var executable = (string?)item["ExecutablePath"] ?? string.Empty;
                        var command = ((string?)item["CommandLine"] ?? string.Empty).Replace('/', '\\');
                        var imageIsOwned = executable.StartsWith(normalizedTarget, StringComparison.OrdinalIgnoreCase);
                        var commandUsesInstall = command.Contains(normalizedTarget, StringComparison.OrdinalIgnoreCase);
                        if (!imageIsOwned && !commandUsesInstall) continue;
                        owned.Add((Convert.ToInt32(item["ProcessId"]), (string?)item["Name"] ?? "runtime.exe", executable, command));
                    }
                }
                catch (Exception error)
                {
                    Log($"Gagal membaca daftar proses runtime milik SoundMatic (percobaan {attempt + 1}/20): {error.Message}");
                }

                if (owned.Count == 0)
                {
                    await Task.Delay(500); // let Windows release mapped executable files
                    var stillLocked = new[] {
                        Path.Combine(target, "runtime", "node", "node.exe"),
                        Path.Combine(target, "runtime", "php", "php.exe"),
                    }.Where(IsFileLocked).ToArray();
                    if (stillLocked.Length == 0) return;

                    lastFound = stillLocked.Select(path => Path.GetFileName(path) + " (file masih terkunci)").ToList();
                    Log("Menunggu Windows melepas file runtime: " + string.Join(", ", lastFound));
                    await Task.Delay(500);
                    continue;
                }

                lastFound = owned.Select(process => $"{process.Name} PID {process.Id}").ToList();
                foreach (var item in owned)
                {
                    try
                    {
                        using var process = Process.GetProcessById(item.Id);
                        if (!process.HasExited) process.Kill(entireProcessTree: true);
                        await process.WaitForExitAsync().WaitAsync(TimeSpan.FromSeconds(5));
                        Log($"Runtime SoundMatic dihentikan: {item.Name} PID {item.Id}");
                    }
                    catch (Exception error)
                    {
                        Log($"Gagal menghentikan {item.Name} PID {item.Id}: {error.Message}");
                    }
                }

                await Task.Delay(500);
            }

            throw new InvalidOperationException("Tidak dapat menghentikan runtime milik SoundMatic secara otomatis. Proses yang masih terdeteksi: " + string.Join(", ", lastFound) + ". Tutup proses tersebut lalu jalankan installer kembali.");
        }

        private static void DeleteOldWorkerFiles(string target)
        {
            var worker = Path.Combine(target, "automation-worker");
            foreach (var relativePath in new[] { "config", "dist", "node_modules" })
            {
                var path = Path.Combine(worker, relativePath);
                if (Directory.Exists(path)) Directory.Delete(path, true);
            }
            foreach (var relativePath in new[] { "package.json", "package-lock.json", ".env.install" })
            {
                var path = Path.Combine(worker, relativePath);
                if (File.Exists(path)) File.Delete(path);
            }
            foreach (var pidFile in new[] {
                "storage\\app\\automation-worker.pid",
                "storage\\app\\release-queue-worker.pid",
                "storage\\app\\status-queue-worker.pid",
            })
            {
                var path = Path.Combine(target, pidFile);
                if (File.Exists(path)) File.Delete(path);
                if (File.Exists(path + ".logs.json")) File.Delete(path + ".logs.json");
            }
            Log("Worker lama dihentikan dan file kode worker lama dihapus sebelum ekstraksi update.");
        }

        private static bool BelongsToInstallation(Process process, string normalizedTarget)
        {
            try
            {
                var executable = process.MainModule?.FileName;
                return !string.IsNullOrWhiteSpace(executable) && Path.GetFullPath(executable).StartsWith(normalizedTarget, StringComparison.OrdinalIgnoreCase);
            }
            catch { return false; }
        }

        private static async Task WaitOrKill(Process process)
        {
            try { await process.WaitForExitAsync().WaitAsync(TimeSpan.FromSeconds(8)); }
            catch { process.Kill(); await process.WaitForExitAsync().WaitAsync(TimeSpan.FromSeconds(8)); }
        }

        private static void TryKill(Process process)
        {
            try { if (!process.HasExited) process.Kill(); } catch { }
        }

        private static bool IsFileLocked(string path)
        {
            if (!File.Exists(path)) return false;
            try { using var stream = File.Open(path, FileMode.Open, FileAccess.ReadWrite, FileShare.None); return false; }
            catch (IOException) { return true; }
            catch (UnauthorizedAccessException) { return true; }
        }
        private static void PrepareConfiguration(string target, bool isNewInstallation)
        {
            var appEnvPath = Path.Combine(target, ".env");
            var workerEnvPath = Path.Combine(target, "automation-worker", ".env");
            string hmac;

            // APP_KEY encrypts credentials, browser sessions, and protected asset
            // URLs in the persistent SQLite database. Never rotate it during an
            // upgrade/reinstall, otherwise Laravel can no longer decrypt them.
            if (File.Exists(appEnvPath))
            {
                var existingApp = File.ReadAllText(appEnvPath);
                hmac = ReadEnvironmentValue(existingApp, "AUTOMATION_HMAC_KEY");
                if (string.IsNullOrWhiteSpace(hmac))
                {
                    hmac = Convert.ToHexString(RandomNumberGenerator.GetBytes(32)).ToLowerInvariant();
                    existingApp = UpsertEnvironmentValue(existingApp, "AUTOMATION_HMAC_KEY", hmac);
                }

                var installTemplatePath = Path.Combine(target, ".env.install");
                if (File.Exists(installTemplatePath))
                {
                    var newVersion = ReadEnvironmentValue(File.ReadAllText(installTemplatePath), "SOUNDMATIC_APP_VERSION");
                    if (!string.IsNullOrWhiteSpace(newVersion))
                    {
                        existingApp = UpsertEnvironmentValue(existingApp, "SOUNDMATIC_APP_VERSION", newVersion);
                    }
                }

                File.WriteAllText(appEnvPath, existingApp);
            }
            else
            {
                hmac = Convert.ToHexString(RandomNumberGenerator.GetBytes(32)).ToLowerInvariant();
                var appKey = "base64:" + Convert.ToBase64String(RandomNumberGenerator.GetBytes(32));
                var app = File.ReadAllText(Path.Combine(target, ".env.install")).Replace("__APP_KEY__", appKey).Replace("__HMAC_KEY__", hmac);
                File.WriteAllText(appEnvPath, app);
            }

            if (File.Exists(workerEnvPath))
            {
                var existingWorker = File.ReadAllText(workerEnvPath);
                File.WriteAllText(workerEnvPath, UpsertEnvironmentValue(existingWorker, "AUTOMATION_HMAC_KEY", hmac));
            }
            else
            {
                var worker = File.ReadAllText(Path.Combine(target, "automation-worker", ".env.install")).Replace("__HMAC_KEY__", hmac);
                File.WriteAllText(workerEnvPath, worker);
            }
            // Browser requests and queue workers run concurrently in the
            // desktop package. Keeping sessions in SQLite can invalidate the
            // CSRF session during login when SQLite is busy, producing a 419
            // Page Expired screen. Migrate legacy desktop installs to Laravel
            // file sessions without touching credentials or the app key.
            ConfigureDesktopSessionStorage(appEnvPath);
            ConfigurePortablePhp(target);
            var database = Path.Combine(target, "database", "database.sqlite");
            if (isNewInstallation)
            {
                // A new installation must never inherit SQLite/WAL files that
                // may have been left in the bundled build workspace. A WAL
                // without its matching database makes integrity_check fail.
                foreach (var file in Directory.GetFiles(Path.GetDirectoryName(database)!, "database.sqlite*"))
                    File.Delete(file);
            }
            if (!File.Exists(database)) File.WriteAllBytes(database, Array.Empty<byte>());
            foreach (var directory in new[] { "storage\\logs", "storage\\framework\\cache", "storage\\framework\\sessions", "storage\\framework\\views", "storage\\app\\private", "bootstrap\\cache", "automation-worker\\storage\\profiles", "automation-worker\\storage\\screenshots" }) Directory.CreateDirectory(Path.Combine(target, directory));
        }

        private static string ReadEnvironmentValue(string contents, string key)
        {
            var match = Regex.Match(contents, $@"(?m)^\s*{Regex.Escape(key)}\s*=\s*(.*)\s*$");
            return match.Success ? match.Groups[1].Value.Trim().Trim('"') : string.Empty;
        }

        private static string UpsertEnvironmentValue(string contents, string key, string value)
        {
            var pattern = $@"(?m)^\s*{Regex.Escape(key)}\s*=.*$";
            if (Regex.IsMatch(contents, pattern)) return Regex.Replace(contents, pattern, $"{key}={value}");
            return contents.TrimEnd() + Environment.NewLine + $"{key}={value}" + Environment.NewLine;
        }

        private static void ConfigureDesktopSessionStorage(string appEnvPath)
        {
            var contents = File.ReadAllText(appEnvPath);
            var driver = ReadEnvironmentValue(contents, "SESSION_DRIVER");
            var changed = false;

            if (string.IsNullOrWhiteSpace(driver) || string.Equals(driver, "database", StringComparison.OrdinalIgnoreCase))
            {
                contents = UpsertEnvironmentValue(contents, "SESSION_DRIVER", "file");
                changed = true;
            }

            if (string.IsNullOrWhiteSpace(ReadEnvironmentValue(contents, "SESSION_COOKIE")))
            {
                contents = UpsertEnvironmentValue(contents, "SESSION_COOKIE", "soundmatic_session");
                changed = true;
            }

            if (changed) File.WriteAllText(appEnvPath, contents);

            // A cached Laravel config would retain the old database session
            // driver even after .env is corrected. It is safe to remove only
            // this generated cache; all source configuration remains intact.
            var configCache = Path.Combine(Path.GetDirectoryName(appEnvPath)!, "bootstrap", "cache", "config.php");
            if (File.Exists(configCache)) File.Delete(configCache);
        }

        private static void ConfigurePortablePhp(string target)
        {
            var iniPath = Path.Combine(target, "runtime", "php", "php.ini");
            var certificatePath = Path.Combine(target, "runtime", "php", "extras", "ssl", "cacert.pem");
            if (!File.Exists(certificatePath)) throw new InvalidOperationException("Sertifikat CA untuk koneksi HTTPS tidak ditemukan dalam paket instalasi.");
            var escapedCertificatePath = certificatePath.Replace("\\", "/");
            var ini = File.ReadAllText(iniPath);
            ini = System.Text.RegularExpressions.Regex.Replace(ini, @"(?m)^\s*curl\.cainfo\s*=.*$", "curl.cainfo=\"" + escapedCertificatePath + "\"");
            ini = System.Text.RegularExpressions.Regex.Replace(ini, @"(?m)^\s*openssl\.cafile\s*=.*$", "openssl.cafile=\"" + escapedCertificatePath + "\"");
            File.WriteAllText(iniPath, ini);
        }
        private static async Task EnsureHealthyDatabase(string target)
        {
            var directory = Path.Combine(target, "database");
            var database = Path.Combine(directory, "database.sqlite");
            if (!File.Exists(database) || new FileInfo(database).Length == 0) return;
            var php = Path.Combine(target, "runtime", "php", "php.exe");
            if (await DatabaseIsHealthy(php, database)) return;

            string? backup = null;
            foreach (var candidate in Directory.GetFiles(directory, "database.sqlite.backup*")
                .Concat(Directory.GetFiles(directory, "database.sqlite.bak*"))
                .OrderByDescending(File.GetLastWriteTimeUtc))
            {
                if (!await DatabaseIsHealthy(php, candidate)) continue;
                backup = candidate;
                break;
            }
            if (backup is null)
                throw new InvalidOperationException(
                    "Database SoundMatic lama rusak (SQLite integrity_check gagal). Installer tidak akan menghapus atau menimpanya. " +
                    "Simpan folder database dan hubungi operator untuk pemulihan; tidak ditemukan cadangan sehat.");

            var confirmation = MessageBox.Show(
                "Database SoundMatic saat ini rusak, tetapi ditemukan cadangan sehat:\n" + backup +
                "\n\nTanggal cadangan: " + File.GetLastWriteTime(backup).ToString("yyyy-MM-dd HH:mm") +
                "\n\nMemulihkan cadangan akan menghilangkan perubahan setelah tanggal tersebut. " +
                "File rusak akan disimpan dengan akhiran .corrupt-... untuk kemungkinan pemulihan lanjutan.\n\n" +
                "Pulihkan dari cadangan dan lanjutkan instalasi? Pilih No untuk membatalkan tanpa mengubah database.",
                "Konfirmasi pemulihan database", MessageBoxButtons.YesNo, MessageBoxIcon.Warning, MessageBoxDefaultButton.Button2);
            if (confirmation != DialogResult.Yes)
                throw new InvalidOperationException("Instalasi dibatalkan. Database lama tetap tersimpan tanpa perubahan.");

            var suffix = ".corrupt-" + DateTime.Now.ToString("yyyyMMdd-HHmmss") + "-" + Guid.NewGuid().ToString("N")[..8];
            var replacement = database + ".restoring-" + Guid.NewGuid().ToString("N");
            File.Copy(backup, replacement);
            if (!await DatabaseIsHealthy(php, replacement))
            {
                File.Delete(replacement);
                throw new InvalidOperationException("Salinan cadangan gagal pemeriksaan integritas; database lama tidak diubah.");
            }
            var original = database + suffix;
            var movedSidecars = new List<(string Original, string Saved)>();
            File.Move(database, original);
            try
            {
                foreach (var sidecar in new[] { database + "-wal", database + "-shm" })
                    if (File.Exists(sidecar))
                    {
                        File.Move(sidecar, sidecar + suffix);
                        movedSidecars.Add((sidecar, sidecar + suffix));
                    }
                File.Move(replacement, database);
                if (!await DatabaseIsHealthy(php, database))
                    throw new InvalidOperationException("Database hasil pemulihan tidak lolos pemeriksaan integritas.");
            }
            catch
            {
                if (File.Exists(database)) File.Move(database, database + ".failed-restore-" + Guid.NewGuid().ToString("N"));
                File.Copy(original, database);
                foreach (var sidecar in movedSidecars)
                    if (File.Exists(sidecar.Saved)) File.Copy(sidecar.Saved, sidecar.Original);
                if (File.Exists(replacement)) File.Delete(replacement);
                throw;
            }
        }

        private static async Task<bool> DatabaseIsHealthy(string php, string database)
        {
            const string code = "try { $db = new PDO('sqlite:file:' . str_replace('\\\\', '/', $argv[1]) . '?mode=ro'); " +
                "$result = $db->query('PRAGMA integrity_check')->fetchColumn(); " +
                "exit($result === 'ok' ? 0 : 2); } catch (Throwable $error) { exit(2); }";
            var info = new ProcessStartInfo(php) { UseShellExecute = false, CreateNoWindow = true };
            info.ArgumentList.Add("-r");
            info.ArgumentList.Add(code);
            info.ArgumentList.Add(database);
            using var process = Process.Start(info) ?? throw new InvalidOperationException("Pemeriksaan SQLite gagal dimulai.");
            try { await process.WaitForExitAsync().WaitAsync(TimeSpan.FromSeconds(30)); }
            catch (TimeoutException) { process.Kill(true); return false; }
            return process.ExitCode == 0;
        }
        private static async Task Run(string exe, string args, string cwd) { var p = Process.Start(new ProcessStartInfo(exe, args) { WorkingDirectory = cwd, UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true, RedirectStandardError = true }) ?? throw new InvalidOperationException("Proses instalasi gagal dimulai."); var stdout = p.StandardOutput.ReadToEndAsync(); var stderr = p.StandardError.ReadToEndAsync(); await p.WaitForExitAsync(); if (p.ExitCode != 0) throw new InvalidOperationException((await stderr) + Environment.NewLine + (await stdout)); }
        private static void CreateShortcut(string path, string target, string cwd) { Directory.CreateDirectory(Path.GetDirectoryName(path)!); var shellType = Type.GetTypeFromProgID("WScript.Shell")!; dynamic shell = Activator.CreateInstance(shellType)!; dynamic shortcut = shell.CreateShortcut(path); shortcut.TargetPath = target; shortcut.WorkingDirectory = cwd; shortcut.IconLocation = target + ",0"; shortcut.Description = "SoundMatic Release Automation"; shortcut.Save(); System.Runtime.InteropServices.Marshal.FinalReleaseComObject(shortcut); System.Runtime.InteropServices.Marshal.FinalReleaseComObject(shell); }
    }
}

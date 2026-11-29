<div wire:poll.3s.keep-alive="pollStatusUpdates" class="status-workspace" data-live-progress="{{ route('automation.progress') }}">
    <x-automation-nav />

    <main class="page-shell">
        <x-automation-completion :summary="$completionSummary" />
        <section class="page-heading status-hero">
            <div>

                <h1 class="page-title">Cek Status Rilis</h1>
                <p class="page-subtitle">Pantau pemeriksaan setiap rilisan Soundfresh terhadap status terbaru di Aggregator.</p>
            </div>
            <div class="status-primary-actions">


                <button type="button" wire:click="downloadUnderReviewReport" wire:loading.attr="disabled" wire:target="downloadUnderReviewReport" class="secondary-button">
                    <span wire:loading.remove wire:target="downloadUnderReviewReport">Download Rilis Under Review</span>
                    <span wire:loading wire:target="downloadUnderReviewReport">Membuat Excel...</span>
                </button>
                <button type="button" wire:click="refreshSoundOnStatuses" wire:loading.attr="disabled" wire:target="refreshSoundOnStatuses" @disabled($bulkCheckRequested) class="primary-button">
                    <span wire:loading.remove wire:target="refreshSoundOnStatuses">{{ $bulkCheckRequested ? 'Pemeriksaan Aggregator berjalan...' : 'Cek Status Aggregator' }}</span>
                    <span wire:loading wire:target="refreshSoundOnStatuses">Sedang memeriksa Aggregator...</span>
                </button>
            </div>
        </section>

        <section class="metric-grid status-metric-strip">
            <button type="button" wire:click="filterBySoundOnStatus('all')" class="metric-card metric-card--filter {{ $soundOnStatus === 'all' ? 'metric-card--active' : '' }}" style="--metric-soft:#eef2ff" aria-pressed="{{ $soundOnStatus === 'all' ? 'true' : 'false' }}"><svg class="status-metric-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7l8-4 8 4-8 4-8-4zm0 5l8 4 8-4M4 17l8 4 8-4"/></svg><span class="metric-label">Seluruh rilis diambil</span><span class="metric-value">{{ $totalJobs }}</span><span class="metric-meta">Klik untuk menampilkan seluruh status rilisan</span></button>
            <button type="button" wire:click="filterBySoundOnStatus('under_review')" class="metric-card metric-card--filter {{ $soundOnStatus === 'under_review' ? 'metric-card--active' : '' }}" style="--metric-soft:#eeeeff" aria-pressed="{{ $soundOnStatus === 'under_review' ? 'true' : 'false' }}"><svg class="status-metric-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 8v4l3 2M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0"/></svg><span class="metric-label">Under Review</span><span class="metric-value">{{ $underReviewJobs }}</span><span class="metric-meta">Klik untuk menampilkan rilisan Under Review</span></button>
            <button type="button" wire:click="filterByReleaseDate('overdue')" class="metric-card metric-card--filter {{ $releaseDateFilter === 'overdue' ? 'metric-card--active' : '' }}" style="--metric-soft:#fff0f2" aria-pressed="{{ $releaseDateFilter === 'overdue' ? 'true' : 'false' }}"><svg class="status-metric-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3h10M7 21h10M8 3v4l8 10v4M16 3v4L8 17v4"/></svg><span class="metric-label">Rilis Terlewat</span><span class="metric-value" style="color:#d6334c">{{ $overdueReviewJobs }}</span><span class="metric-meta">Rilisan Under Review dengan tanggal rilis hari ini atau sebelumnya</span></button>
            <button type="button" wire:click="filterBySoundOnStatus('delivery')" class="metric-card metric-card--filter {{ $soundOnStatus === 'delivery' ? 'metric-card--active' : '' }}" style="--metric-soft:#e8f8f2" aria-pressed="{{ $soundOnStatus === 'delivery' ? 'true' : 'false' }}"><svg class="status-metric-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-4-4 4 4 4-4M4 15v6h16v-6"/></svg><span class="metric-label">Delivered</span><span class="metric-value" style="color:#087f5b">{{ $deliveredJobs }}</span><span class="metric-meta">Klik untuk menampilkan rilisan Delivered</span></button>
            <button type="button" wire:click="filterBySoundOnStatus('approved')" class="metric-card metric-card--filter {{ $soundOnStatus === 'approved' ? 'metric-card--active' : '' }}" style="--metric-soft:#edf4ff" aria-pressed="{{ $soundOnStatus === 'approved' ? 'true' : 'false' }}"><svg class="status-metric-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12l4 4L19 6"/></svg><span class="metric-label">Approved</span><span class="metric-value" style="color:#3159bd">{{ $approvedJobs }}</span><span class="metric-meta">Klik untuk menampilkan rilisan Approved</span></button>
            <button type="button" wire:click="filterBySoundOnStatus('live')" class="metric-card metric-card--filter {{ $soundOnStatus === 'live' ? 'metric-card--active' : '' }}" style="--metric-soft:#e8f8f2" aria-pressed="{{ $soundOnStatus === 'live' ? 'true' : 'false' }}"><svg class="status-metric-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 10v10m-4 0h8M8 7a6 6 0 0 0 0 10m8-10a6 6 0 0 1 0 10M5 4a10 10 0 0 0 0 16m14-16a10 10 0 0 1 0 16"/></svg><span class="metric-label">Live</span><span class="metric-value" style="color:#087f5b">{{ $liveJobs }}</span><span class="metric-meta">Klik untuk menampilkan rilisan Live</span></button>
            <button type="button" wire:click="filterBySoundOnStatus('not_approved')" class="metric-card metric-card--filter {{ $soundOnStatus === 'not_approved' ? 'metric-card--active' : '' }}" style="--metric-soft:#fff0f2" aria-pressed="{{ $soundOnStatus === 'not_approved' ? 'true' : 'false' }}"><svg class="status-metric-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M8 8l8 8m0-8-8 8M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0"/></svg><span class="metric-label">Not Approved</span><span class="metric-value" style="color:#d6334c">{{ $notApprovedJobs }}</span><span class="metric-meta">Klik untuk menampilkan rilisan Not Approved</span></button>
            <button type="button" wire:click="filterBySoundOnStatus('not_found')" class="metric-card metric-card--filter metric-card--not-found {{ $soundOnStatus === 'not_found' ? 'metric-card--active' : '' }}" aria-pressed="{{ $soundOnStatus === 'not_found' ? 'true' : 'false' }}"><svg class="status-metric-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="6"/><path d="m15 15 6 6M7 10h6"/></svg><span class="metric-label">Tidak Terdeteksi</span><span class="metric-value">{{ $notFoundJobs }}</span><span class="metric-meta">Rilisan yang tidak ditemukan di Aggregator</span></button>
        </section>

        <section class="panel monitor-panel">
            <header class="panel-header release-status-toolbar">
                <div class="flex-1">
                    <h2 class="panel-title">Daftar status rilisan</h2>
                    <p class="panel-copy">Uploading Soundfresh · UPC dan ISRC lengkap otomatis dikirim ke Soundfresh.</p>
                </div>
            </header>

            <div class="status-filter-toolbar">
                <div class="release-status-filters">
                    <label class="release-filter release-filter--search"><span>Cari rilisan</span><input wire:model.live.debounce.400ms="search" type="search" placeholder="Judul, artis, ID Soundfresh atau draft"></label>
                    <label class="release-filter"><span>Status pemeriksaan</span><select wire:model.live="status"><option value="all">Semua status</option><option value="queued">Menunggu</option><option value="checking">Sedang diperiksa</option><option value="detected">Terdeteksi</option><option value="not_found">Tidak ditemukan</option><option value="failed">Gagal</option></select></label>
                    <label class="release-filter"><span>Status Aggregator</span><select wire:model.live="soundOnStatus"><option value="new">Status Baru Diambil</option><option value="all">Semua</option><option value="under_review">Under Review</option><option value="delivery">Delivered</option><option value="approved">Approved</option><option value="not_approved">Not Approved</option><option value="live">Live</option><option value="pending">Belum terdeteksi</option><option value="not_found">Tidak Terdeteksi</option></select></label>
                    <button type="button" wire:click="resetFilters" class="secondary-button" style="height: 40px; margin-bottom: 2px;">Reset</button>
                </div>
            </div>

            @if ($syncMessage)<div class="mx-5 mt-4 rounded-lg bg-slate-50 px-4 py-3 text-xs text-slate-600">{{ $syncMessage }} @if (str_contains($syncMessage, 'Pengaturan Platform'))<a href="{{ route('automation.sessions') }}" class="font-semibold underline">Buka Pengaturan Platform</a>@endif</div>@endif

            @if ($verificationTotal > 0 && ($verificationSending > 0 || $verificationProgress < 100))
                <div class="mx-5 mt-4 rounded-lg border border-indigo-100 bg-indigo-50 px-4 py-3" role="status" aria-live="polite">
                    <div class="flex items-center justify-between gap-3 text-xs font-semibold text-indigo-700">
                        <span>Mengubah UPC dan ISRC di Soundfresh{{ $verificationCurrentTitle ? ': '.$verificationCurrentTitle : '' }}</span>
                        <span>{{ $verificationSucceeded + $verificationFailed }} / {{ $verificationTotal }} selesai</span>
                    </div>
                    <div class="mt-2 h-2 overflow-hidden rounded-full bg-indigo-100" role="progressbar" aria-label="Progress pengiriman UPC dan ISRC ke Soundfresh" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $verificationProgress }}">
                        <div class="h-full rounded-full bg-indigo-600 transition-all duration-500 {{ $verificationSending > 0 ? 'animate-pulse' : '' }}" style="width: {{ max(5, $verificationProgress) }}%"></div>
                    </div>
                    <div class="mt-2 flex flex-wrap items-center justify-between gap-3">
                        <p class="text-[11px] text-indigo-600">Jangan tutup halaman saat proses berjalan. Halaman diperbarui otomatis setiap 3 detik.</p>
                        <button type="button" wire:click="stopVerificationUpdates" wire:loading.attr="disabled" wire:target="stopVerificationUpdates" class="secondary-button release-status-action release-status-action--failed">
                            <span wire:loading.remove wire:target="stopVerificationUpdates">Stop</span>
                            <span wire:loading wire:target="stopVerificationUpdates">Menghentikan...</span>
                        </button>
                    </div>
                </div>
            @endif

            <div class="status-selection-toolbar">
                <div>
                    <span class="text-xs font-semibold text-slate-500">{{ count($selectedJobIds) }} rilisan dipilih</span>
                    @if(count($selectedJobIds) === 0)
                        <p class="mt-1 text-[11px] text-slate-400">Centang rilisan Uploading yang UPC dan seluruh ISRC-nya sudah tersedia.</p>
                    @endif
                </div>
                <button type="button" wire:click="verifySelected" wire:loading.attr="disabled" wire:target="verifySelected" class="primary-button" @disabled(count($selectedJobIds) === 0)>
                    <span wire:loading.remove wire:target="verifySelected">Ubah UPC dan ISRC ke Soundfresh</span>
                    <span wire:loading wire:target="verifySelected">Mengantrekan Verify Release...</span>
                </button>
            </div>

            <div class="table-scroll">
                <table class="data-table release-status-table">
                    <thead><tr><th><input type="checkbox" wire:click="toggleAllVisible({{ Js::from($selectableJobIds) }})" @checked(count($selectableJobIds) > 0 && count(array_intersect($selectableJobIds, $selectedJobIds)) === count($selectableJobIds)) aria-label="Pilih semua rilisan yang siap diverifikasi"></th><th>Rilisan</th><th>Soundfresh</th><th>Aggregator</th><th>UPC</th><th>ISRC</th><th>Status pemeriksaan</th><th>Aksi</th></tr></thead>
                    <tbody>
                    @forelse ($jobs as $job)
                        @php
                            $title = filled($job->release_title) && strtolower($job->release_title) !== 'view' ? $job->release_title : 'Rilisan #'.$job->soundfresh_release_id;
                            $soundOnLabels = ['under_review' => 'Under Review', 'delivery' => 'Delivered', 'approved' => 'Approved', 'not_approved' => 'Not Approved', 'live' => 'Live'];
                            $soundOnStatus = $job->soundon_release_status;
                            $identifierVisible = in_array($soundOnStatus, ['delivery', 'approved', 'live'], true);
                            $identifiersComplete = filled($job->soundon_upc) && count(array_filter($job->soundon_isrcs_json ?? [])) >= max(1, (int) $job->track_count);
                            $soundOnClasses = ['under_review' => 'badge--soundon-review', 'delivery' => 'badge--soundon-delivered', 'approved' => 'badge--soundon-approved', 'not_approved' => 'badge--soundon-rejected', 'live' => 'badge--soundon-live'];
                            $checkStatus = $job->soundon_check_status;
                            $checkLabels = ['queued' => 'Menunggu', 'checking' => 'Sedang diperiksa', 'detected' => 'Terdeteksi', 'not_found' => 'Tidak ditemukan', 'failed' => 'Gagal', 'stopped' => 'Dihentikan'];
                            $checkClass = $checkStatus === 'detected' ? 'badge--success' : (in_array($checkStatus, ['failed', 'stopped'], true) ? 'badge--danger' : 'badge--warning');
                            $verifyStatus = $job->soundfresh_verify_status;
                            $canVerify = $job->soundfresh_workflow_status === 'uploading'
                                && $identifiersComplete
                                && !in_array($verifyStatus, ['success', 'sending', 'rejecting'], true);
                            $releaseDateRaw = data_get($job->metadata_snapshot_json, 'release_date');
                            $releaseDate = null;
                            $releaseTimezone = (string) config('automation.release_timezone', 'Asia/Bangkok');
                            if (filled($releaseDateRaw)) {
                                try {
                                    $releaseDate = \Carbon\CarbonImmutable::parse($releaseDateRaw, $releaseTimezone)->startOfDay();
                                } catch (\Throwable) {
                                    $releaseDate = null;
                                }
                            }
                            $releaseDayDistance = $releaseDate?->diffInDays(
                                \Carbon\CarbonImmutable::now($releaseTimezone)->startOfDay(),
                                false,
                            );
                        @endphp
                        <tr wire:key="release-status-{{ $job->id }}" data-live-job="{{ $job->id }}" data-live-status="{{ $job->status }}">
                            <td data-label="Pilih"><input type="checkbox" wire:model.live="selectedJobIds" value="{{ $job->id }}" @disabled(!$canVerify) aria-label="Pilih {{ $title }}"></td>
                            <td data-label="Rilisan"><div class="min-w-52"><strong class="text-slate-800">{{ $title }}</strong><p class="mt-1 text-[11px] text-slate-400">{{ $job->artist_name ?: 'Artis tidak tersedia' }}</p></div></td>
                            @php
                                $soundfreshStatusLabels = ['pending' => 'Pending', 'revision' => 'Revision', 'under_review' => 'Under Review', 'uploading' => 'Uploading', 'rejected' => 'Rejected', 'published' => 'Published', 'draft' => 'Draft', 'verified' => 'Published (Verified)'];
                            @endphp
                            <td data-label="Soundfresh">
                                <a href="{{ $job->soundfresh_release_url }}" target="_blank" rel="noopener noreferrer" class="badge badge--success">ID {{ $job->soundfresh_release_id }}</a>
                                <p class="mt-1 text-[11px] text-slate-400">Tab: {{ $soundfreshStatusLabels[$job->soundfresh_workflow_status] ?? ucfirst(str_replace('_', ' ', $job->soundfresh_workflow_status ?? 'belum diketahui')) }}</p>
                                <p class="mt-1 text-[11px] font-medium text-slate-600">Tanggal rilis: {{ $releaseDate?->translatedFormat('d M Y') ?? 'Belum tersedia' }}</p>
                            </td>
                            <td data-label="Aggregator">
                                @if ($soundOnStatus)
                                    <a @if($job->soundon_draft_url) href="{{ $job->soundon_draft_url }}" target="_blank" rel="noopener noreferrer" @endif class="badge {{ $soundOnClasses[$soundOnStatus] ?? 'badge--brand' }}">{{ $soundOnLabels[$soundOnStatus] ?? ucfirst(str_replace('_', ' ', $soundOnStatus)) }}</a>
                                    <p class="mt-1 text-[11px] text-slate-400">Dicek {{ $job->soundon_status_checked_at?->diffForHumans() ?? '—' }}</p>
                                    @if($releaseDate && $releaseDayDistance > 0)
                                        <p class="mt-1 text-[11px] font-semibold text-red-600">Rilis Terlewat · {{ $releaseDayDistance }} hari</p>
                                    @elseif($releaseDate && $releaseDayDistance < 0)
                                        <p class="mt-1 text-[11px] font-semibold text-indigo-600">{{ abs($releaseDayDistance) }} hari lagi menuju tanggal rilis</p>
                                    @elseif($releaseDate)
                                        <p class="mt-1 text-[11px] font-semibold text-emerald-600">Rilis hari ini</p>
                                    @endif

                                @else
                                    <span class="badge badge--warning">Belum terdeteksi</span><p class="mt-1 text-[11px] text-slate-400">{{ $job->error_code ?: 'Menunggu pemeriksaan Aggregator' }}</p>
                                    @if($job->soundon_draft_id)<p class="mt-1 text-[11px] text-slate-400">ID {{ $job->soundon_draft_id }}</p>@endif
                                @endif
                            </td>
                            <td data-label="UPC"><span class="font-mono text-xs text-slate-700">{{ $identifierVisible ? ($job->soundon_upc ?: '—') : '—' }}</span></td>
                            <td data-label="ISRC">@if($identifierVisible && count($job->soundon_isrcs_json ?? []))<div class="grid gap-1">@foreach($job->soundon_isrcs_json as $isrc)<span class="font-mono text-xs text-slate-700">{{ $isrc }}</span>@endforeach</div>@else — @endif</td>
                            <td data-label="Pemeriksaan">
                                <span class="badge {{ $checkClass }}">{{ $checkLabels[$checkStatus] ?? 'Belum diperiksa' }}</span>
                                @if($verifyStatus === 'rejecting' || $verifyStatus === 'rejected' || str_starts_with((string) $job->progress_label, 'Reject'))
                                    <div class="release-progress {{ $verifyStatus === 'rejected' ? 'release-progress--success' : '' }}" style="width:100%;margin-top:8px">
                                        <div class="release-progress__copy"><span>{{ $job->progress_label ?: 'Memproses Reject di Soundfresh' }}</span><strong>{{ $job->progress_percent }}%</strong></div>
                                        <div class="release-progress__track" role="progressbar" aria-label="Progress Reject {{ $title }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $job->progress_percent }}"><div class="release-progress__bar" style="width:{{ $job->progress_percent }}%"></div></div>
                                    </div>
                                @elseif(in_array($checkStatus, ['queued', 'checking'], true))
                                    <div class="mt-2 h-2 w-40 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-label="Progress pemeriksaan {{ $title }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $job->soundon_check_progress }}">
                                        <div class="h-full rounded-full bg-indigo-500 transition-all duration-500 {{ $checkStatus === 'checking' ? 'animate-pulse' : '' }}" style="width: {{ max(5, (int) $job->soundon_check_progress) }}%"></div>
                                    </div>
                                    <p class="mt-1 text-[11px] text-slate-400">{{ $checkStatus === 'checking' ? 'Mencari '.$title.' di Aggregator' : 'Menunggu giliran pemeriksaan' }}</p>
                                @endif
                                <p class="mt-2 text-[11px] text-slate-400">Diperbarui {{ $job->updated_at?->diffForHumans() ?? '—' }}</p>
                            </td>
                            <td data-label="Aksi">
                                <div class="release-status-actions">
                                    @if(in_array($job->soundfresh_workflow_status, ['under_review', 'uploading'], true))
                                        <button type="button" wire:click="checkSoundOnStatus('{{ $job->id }}')" wire:loading.attr="disabled" wire:target="checkSoundOnStatus('{{ $job->id }}')" class="secondary-button release-status-action release-status-action--check">
                                            <span wire:loading.remove wire:target="checkSoundOnStatus('{{ $job->id }}')">Cek Status Aggregator</span>
                                            <span wire:loading wire:target="checkSoundOnStatus('{{ $job->id }}')">Mengantrekan...</span>
                                        </button>
                                    @endif
                                    @if($soundOnStatus === 'not_approved' && $verifyStatus === 'rejected')
                                        <button type="button" class="secondary-button release-status-action release-status-action--success" disabled aria-disabled="true">Rejected di Soundfresh</button>
                                    @elseif($soundOnStatus === 'not_approved' && $verifyStatus === 'rejecting')
                                        <button type="button" class="secondary-button release-status-action release-status-action--disabled" disabled aria-disabled="true">Mengirim Reject...</button>
                                    @elseif($soundOnStatus === 'not_approved' && $verifyStatus === 'failed')
                                        <button type="button" wire:click="openRejectInSoundfresh('{{ $job->id }}')" class="secondary-button release-status-action release-status-action--failed" title="{{ \App\Services\Automation\ReadableReleaseError::displayText($job->soundfresh_verify_error) }}">
                                            Gagal
                                        </button>
                                    @elseif($soundOnStatus === 'not_approved' && filled($job->soundon_rejection_reason))
                                        <button type="button" wire:click="openRejectInSoundfresh('{{ $job->id }}')" class="secondary-button release-status-action release-status-action--failed" title="Masukkan pesan penolakan sebelum dikirim ke Soundfresh">
                                            Reject di Soundfresh
                                        </button>
                                    @elseif($soundOnStatus === 'not_approved')
                                        <button type="button" class="secondary-button release-status-action release-status-action--disabled" disabled aria-disabled="true" title="Cek status kembali untuk mengambil alasan penolakan">Alasan belum tersedia</button>
                                    @elseif($verifyStatus === 'sending')
                                        <button type="button" class="secondary-button release-status-action release-status-action--disabled" disabled aria-disabled="true" title="Pengiriman UPC dan ISRC ke Soundfresh sedang berjalan">Mengubah UPC &amp; ISRC...</button>
                                        <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-indigo-100" role="progressbar" aria-label="Mengubah UPC dan ISRC {{ $title }} di Soundfresh">
                                            <div class="h-full w-2/3 animate-pulse rounded-full bg-indigo-500"></div>
                                        </div>
                                    @elseif($verifyStatus === 'success')
                                        <button type="button" class="secondary-button release-status-action release-status-action--success" disabled aria-disabled="true" title="UPC dan ISRC berhasil dikirim dan diverifikasi di Soundfresh">Berhasil Dikirim</button>
                                    @elseif($verifyStatus === 'failed')
                                        <button type="button" wire:click="sendToSoundfresh('{{ $job->id }}')" wire:loading.attr="disabled" wire:target="sendToSoundfresh('{{ $job->id }}')" class="secondary-button release-status-action release-status-action--failed" title="{{ \App\Services\Automation\ReadableReleaseError::displayText($job->soundfresh_verify_error) }}">
                                            <span wire:loading.remove wire:target="sendToSoundfresh('{{ $job->id }}')">Gagal</span>
                                            <span wire:loading wire:target="sendToSoundfresh('{{ $job->id }}')">Mengirim...</span>
                                        </button>
                                    @elseif($canVerify)
                                        <button type="button" wire:click="sendToSoundfresh('{{ $job->id }}')" wire:loading.attr="disabled" wire:target="sendToSoundfresh('{{ $job->id }}')" class="secondary-button release-status-action">
                                            <span wire:loading.remove wire:target="sendToSoundfresh('{{ $job->id }}')">Ubah UPC &amp; ISRC</span>
                                            <span wire:loading wire:target="sendToSoundfresh('{{ $job->id }}')">Mengirim...</span>
                                        </button>
                                    @else
                                        <button type="button" class="secondary-button release-status-action release-status-action--disabled" disabled aria-disabled="true" title="Tombol aktif untuk rilisan Uploading setelah UPC dan seluruh ISRC ditemukan">Ubah UPC &amp; ISRC</button>
                                    @endif
                                    @if($verifyStatus === 'failed' && $job->soundfresh_verify_error)<p class="mt-1 max-w-52 text-[10px] text-red-500" title="{{ \App\Services\Automation\ReadableReleaseError::displayText($job->soundfresh_verify_error) }}">Klik Gagal untuk mencoba kembali</p>@endif
                                </div>
                            </td>
                        </tr>
                        @php
                            $rowMessages = [];
                            if ($soundOnStatus === 'not_approved') {
                                $rowMessages['Alasan ditolak'] = $job->soundon_rejection_reason ?: 'Belum terbaca; cek status kembali.';
                            }
                            if (filled($job->soundon_check_error)) {
                                $rowMessages['Error pemeriksaan'] = str_ireplace(
                                    ['Data lagu tidak ada di All Releases SoundOn:', 'SoundOn'],
                                    ['Lagu tidak ditemukan di Aggregator:', 'Aggregator'],
                                    $job->soundon_check_error,
                                );
                            }
                            if (filled($job->soundfresh_verify_error)) {
                                $rowMessages['Error Soundfresh'] = \App\Services\Automation\ReadableReleaseError::soundfreshMessage($job->soundfresh_verify_error);
                            }
                        @endphp
                        @if(count($rowMessages))
                            <tr class="release-message-row" wire:key="release-status-message-{{ $job->id }}">
                                <td colspan="8"><div class="release-message-box" role="note" aria-label="Alasan penolakan atau error {{ $title }}">
                                    @foreach($rowMessages as $messageLabel => $message)
                                        <p><strong>{{ $messageLabel }}:</strong> {{ \App\Services\Automation\ReadableReleaseError::displayText($message) }}</p>
                                    @endforeach
                                </div></td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="8" class="empty-state">Tidak ada rilisan yang cocok dengan pencarian atau filter.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        @if($rejectingJobId)
            <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4" role="dialog" aria-modal="true" aria-labelledby="reject-title">
                <div wire:ignore.self class="w-full max-w-xl rounded-2xl bg-white p-6 shadow-2xl">
                    <h2 id="reject-title" class="text-lg font-bold text-slate-900">Pesan penolakan untuk Soundfresh</h2>
                    <p class="mt-2 text-sm text-slate-600">Pesan ini akan diisi pada dialog Reject Release setelah sistem membuka panah di samping tombol Verify Release di Soundfresh.</p>
                    <label class="mt-4 block text-sm font-semibold text-slate-700" for="reject-reason">Alasan penolakan</label>
                    <textarea id="reject-reason" wire:model="rejectReason" rows="6" class="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none" placeholder="Tulis alasan penolakan untuk dikirim ke Soundfresh"></textarea>
                    @error('rejectReason') <p class="mt-1 text-xs text-red-600">{{ \App\Services\Automation\ReadableReleaseError::displayText($message) }}</p> @enderror
                    <div class="mt-5 flex justify-end gap-3">
                        <button type="button" wire:click="cancelRejectInSoundfresh" class="secondary-button">Batal</button>
                        <button type="button" wire:click="rejectInSoundfresh" wire:loading.attr="disabled" wire:target="rejectInSoundfresh" class="secondary-button release-status-action--failed">
                            <span wire:loading.remove wire:target="rejectInSoundfresh">Kirim Reject ke Soundfresh</span>
                            <span wire:loading wire:target="rejectInSoundfresh">Mengirim Reject...</span>
                        </button>
                    </div>
                </div>
            </div>
        @endif
    </main>
</div>

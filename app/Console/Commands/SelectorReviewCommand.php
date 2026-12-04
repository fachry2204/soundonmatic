<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\UiChangeProposal;
use Illuminate\Console\Command;

final class SelectorReviewCommand extends Command
{
    protected $signature = 'selectors:review {action=list : list, approve, or reject} {id? : Proposal id from the list}';

    protected $description = 'Tinjau usulan selector setelah tampilan SoundOn atau Soundfresh berubah';

    public function handle(): int
    {
        return match ($this->argument('action')) {
            'list' => $this->listPending(),
            'approve' => $this->decide('approved'),
            'reject' => $this->decide('rejected'),
            default => $this->fail('Aksi harus list, approve, atau reject.'),
        };
    }

    private function listPending(): int
    {
        $rows = UiChangeProposal::query()->where('status', 'pending')->orderBy('id')->get();
        if ($rows->isEmpty()) {
            $this->info('Tidak ada usulan selector yang menunggu.');

            return self::SUCCESS;
        }
        foreach ($rows as $proposal) {
            $best = collect($proposal->candidates ?? [])->first();
            $this->line(sprintf(
                '#%d  %s  %s  (x%d)  kandidat: %s',
                $proposal->id,
                $proposal->platform,
                $proposal->step,
                $proposal->occurrences,
                $best ? $best['role'].' "'.$best['name'].'" skor '.$best['score'] : 'tidak ada, periksa halaman secara manual',
            ));
        }

        return self::SUCCESS;
    }

    private function decide(string $status): int
    {
        $proposal = UiChangeProposal::query()->find($this->argument('id'));
        if ($proposal === null || $proposal->status !== 'pending') {
            return $this->fail('Usulan tidak ditemukan atau sudah diputuskan.');
        }

        if ($status === 'approved') {
            $best = collect($proposal->candidates ?? [])->sortByDesc('score')->first();
            if ($best === null) {
                return $this->fail('Usulan ini tidak punya kandidat selector. Perbaiki langkah secara manual.');
            }
            $this->writeOverride($proposal->step, [
                'platform' => $proposal->platform,
                'role' => $best['role'],
                'name' => $best['name'],
                'proposal_id' => $proposal->id,
                'approved_at' => now()->toIso8601String(),
            ]);
        }

        $proposal->update(['status' => $status, 'decided_at' => now()]);
        $this->info('Usulan #'.$proposal->id.' '.($status === 'approved' ? 'disetujui.' : 'ditolak.'));

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $entry */
    private function writeOverride(string $step, array $entry): void
    {
        $path = storage_path('app/selector-overrides.json');
        $overrides = is_file($path) ? (array) json_decode((string) file_get_contents($path), true) : [];
        $overrides[$step] = $entry;
        $temporary = $path.'.tmp';
        file_put_contents($temporary, json_encode($overrides, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX);
        rename($temporary, $path);
    }
}

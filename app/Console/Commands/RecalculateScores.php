<?php

namespace App\Console\Commands;

use App\Services\ExamScoringService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecalculateScores extends Command
{
    protected $signature = 'cbt:recalculate-scores
        {--dry-run : Tampilkan preview perubahan tanpa menulis ke database}
        {--only-submitted=1 : Hanya proses attempt yang sudah submit (1=ya, 0=semua)}
        {--tes-id= : Opsional, batasi hanya untuk id_tes tertentu}';

    protected $description = 'Hitung ulang jml_benar, nilai (0-100), nilai_bobot, dan status_lulus pada tr_ikut_ujian dari list_soal & list_jawaban.';

    public function handle(ExamScoringService $scoringService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $onlySubmitted = (string) $this->option('only-submitted') !== '0';
        $tesId = $this->option('tes-id') ? (int) $this->option('tes-id') : null;

        $this->info(($dryRun ? '[DRY-RUN] ' : '') . 'Memulai perhitungan ulang nilai pada tr_ikut_ujian...');

        $tesMeta = DB::table('tr_guru_tes')
            ->select('id', 'nama_ujian', 'jumlah_soal', 'nilai_minimal')
            ->get()
            ->keyBy('id');

        $soalsById = DB::table('m_soal')
            ->select('id', 'jawaban', 'id_mapel', 'bobot')
            ->get()
            ->keyBy('id');

        $query = DB::table('tr_ikut_ujian')->orderBy('id');

        if ($onlySubmitted) {
            $query->where(function ($q) {
                $q->where('is_submitted', 1)
                    ->orWhereNotNull('tgl_selesai');
            });
        }

        if ($tesId) {
            $query->where('id_tes', $tesId);
        }

        $totalProcessed = 0;
        $totalChanged = 0;
        $sampleRows = [];

        $query->chunkById(100, function ($attempts) use (
            $scoringService,
            $tesMeta,
            $soalsById,
            $dryRun,
            &$totalProcessed,
            &$totalChanged,
            &$sampleRows
        ) {
            foreach ($attempts as $a) {
                $totalProcessed++;
                $tes = $tesMeta[$a->id_tes] ?? null;
                $expectedTotal = ($tes && isset($tes->jumlah_soal) && (int) $tes->jumlah_soal > 0)
                    ? (int) $tes->jumlah_soal
                    : null;

                if (empty($a->list_soal) && empty($a->list_jawaban)) {
                    continue;
                }

                $scored = $scoringService->scoreAttempt($a->list_soal, $a->list_jawaban, $soalsById, $expectedTotal);
                $newBenar = $scored['jml_benar'];
                $newNilai = $scored['nilai'];
                $newBobot = $scored['nilai_bobot'];
                $newStatus = $scoringService->determineStatus($newNilai, $tes->nilai_minimal ?? null);

                $oldBenar = (int) ($a->jml_benar ?? 0);
                $oldNilai = round((float) ($a->nilai ?? 0), 2);
                $oldBobot = round((float) ($a->nilai_bobot ?? 0), 2);
                $oldStatus = (string) ($a->status_lulus ?? '');

                $changed = ($oldBenar !== $newBenar)
                    || ($oldNilai !== $newNilai)
                    || ($oldBobot !== $newBobot)
                    || ($oldStatus !== $newStatus);

                if ($changed) {
                    $totalChanged++;
                    if (count($sampleRows) < 10) {
                        $sampleRows[] = [
                            $a->id,
                            $a->id_tes,
                            $a->id_user,
                            "{$oldBenar} -> {$newBenar}/{$scored['total_soal']}",
                            number_format($oldNilai, 2) . ' -> ' . number_format($newNilai, 2),
                            "{$oldStatus} -> {$newStatus}",
                        ];
                    }

                    if (!$dryRun) {
                        DB::table('tr_ikut_ujian')->where('id', $a->id)->update([
                            'jml_benar' => $newBenar,
                            'nilai' => $newNilai,
                            'nilai_bobot' => $newBobot,
                            'status_lulus' => $newStatus,
                        ]);
                    }
                }
            }
        });

        if (!empty($sampleRows)) {
            $this->table(
                ['Attempt ID', 'Tes ID', 'User ID', 'Benar / Soal', 'Nilai', 'Status'],
                $sampleRows
            );
        }

        $this->info("Selesai. Diproses: {$totalProcessed} baris | Berubah: {$totalChanged} baris" . ($dryRun ? ' (belum disimpan karena --dry-run)' : ' (sudah disimpan)'));

        return self::SUCCESS;
    }
}

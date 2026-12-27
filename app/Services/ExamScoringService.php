<?php

namespace App\Services;

use Illuminate\Support\Collection;

class ExamScoringService
{
    /**
     * Parse CSV list of soal IDs into unique positive integers (preserving order).
     *
     * @return array<int, int>
     */
    public function parseSoalIds(?string $listSoal): array
    {
        if ($listSoal === null || trim($listSoal) === '') {
            return [];
        }

        $seen = [];
        $ids = [];
        foreach (explode(',', $listSoal) as $raw) {
            $val = (int) trim($raw);
            if ($val > 0 && !isset($seen[$val])) {
                $seen[$val] = true;
                $ids[] = $val;
            }
        }

        return $ids;
    }

    /**
     * Parse list_jawaban ("id:ANS,id:ANS") into [soal_id => normalized_answer].
     *
     * @return array<int, string>
     */
    public function parseAnswers(?string $listJawaban): array
    {
        if ($listJawaban === null || trim($listJawaban) === '') {
            return [];
        }

        $answers = [];
        foreach (explode(',', $listJawaban) as $part) {
            $part = trim($part);
            if ($part === '' || strpos($part, ':') === false) {
                continue;
            }
            [$rawId, $rawAns] = explode(':', $part, 2);
            $soalId = (int) trim($rawId);
            $ans = strtoupper(trim($rawAns));
            if ($soalId > 0 && $ans !== '') {
                $answers[$soalId] = $ans;
            }
        }

        return $answers;
    }

    /**
     * Score a single attempt against m_soal keyed by id.
     *
     * @param  string|null  $listSoal
     * @param  string|null  $listJawaban
     * @param  Collection<int, object>  $soalsById  Collection/array keyed by soal id with fields: jawaban, id_mapel, (optional) bobot
     * @param  int|null  $expectedTotalSoal  Optional tr_guru_tes.jumlah_soal so unanswered questions aren't dropped from denominator
     * @return array{
     *   total_soal: int,
     *   jml_benar: int,
     *   jml_salah: int,
     *   tidak_dijawab: int,
     *   nilai: float,
     *   nilai_bobot: float,
     *   per_mapel: array<int, array{benar: int, salah: int, total_soal: int, nilai: float}>
     * }
     */
    public function scoreAttempt(?string $listSoal, ?string $listJawaban, $soalsById, ?int $expectedTotalSoal = null): array
    {
        $soalIds = $this->parseSoalIds($listSoal);
        $answers = $this->parseAnswers($listJawaban);

        // Include any answered soal IDs that weren't in list_soal
        foreach (array_keys($answers) as $ansSoalId) {
            if (!in_array($ansSoalId, $soalIds, true)) {
                $soalIds[] = $ansSoalId;
            }
        }

        $jmlBenar = 0;
        $jmlSalah = 0;
        $tidakDijawab = 0;
        $totalBobot = 0.0;
        $bobotBenar = 0.0;
        $perMapel = [];
        $validCount = 0;

        foreach ($soalIds as $soalId) {
            $soal = $soalsById[$soalId] ?? null;
            if (!$soal) {
                continue;
            }

            $validCount++;
            $bobot = (isset($soal->bobot) && is_numeric($soal->bobot) && (float) $soal->bobot > 0)
                ? (float) $soal->bobot
                : 1.0;
            $totalBobot += $bobot;

            $mapelId = isset($soal->id_mapel) ? (int) $soal->id_mapel : 0;
            if ($mapelId > 0 && !isset($perMapel[$mapelId])) {
                $perMapel[$mapelId] = [
                    'benar' => 0,
                    'salah' => 0,
                    'total_soal' => 0,
                    'nilai' => 0.0,
                ];
            }
            if ($mapelId > 0) {
                $perMapel[$mapelId]['total_soal']++;
            }

            $given = $answers[$soalId] ?? null;
            $correct = isset($soal->jawaban) ? strtoupper(trim((string) $soal->jawaban)) : '';

            if ($given === null || $given === '') {
                $tidakDijawab++;
            } elseif ($correct !== '' && $given === $correct) {
                $jmlBenar++;
                $bobotBenar += $bobot;
                if ($mapelId > 0) {
                    $perMapel[$mapelId]['benar']++;
                }
            } else {
                $jmlSalah++;
                if ($mapelId > 0) {
                    $perMapel[$mapelId]['salah']++;
                }
            }
        }

        $expected = ($expectedTotalSoal !== null && $expectedTotalSoal > 0) ? $expectedTotalSoal : 0;
        $totalSoal = max($validCount, $expected);

        if ($totalSoal > $validCount) {
            $missing = $totalSoal - $validCount;
            $tidakDijawab += $missing;
            $totalBobot += (float) $missing;
        }

        $nilai = $totalSoal > 0 ? round(($jmlBenar / $totalSoal) * 100, 2) : 0.0;
        $nilaiBobot = $totalBobot > 0 ? round(($bobotBenar / $totalBobot) * 100, 2) : $nilai;

        foreach ($perMapel as $mid => $stats) {
            $perMapel[$mid]['nilai'] = $stats['total_soal'] > 0
                ? round(($stats['benar'] / $stats['total_soal']) * 100, 2)
                : 0.0;
        }

        return [
            'total_soal' => $totalSoal,
            'jml_benar' => $jmlBenar,
            'jml_salah' => $jmlSalah,
            'tidak_dijawab' => $tidakDijawab,
            'nilai' => $nilai,
            'nilai_bobot' => $nilaiBobot,
            'per_mapel' => $perMapel,
        ];
    }

    /**
     * Apply configurable score curve (katrol nilai) without mutating raw scores.
     *
     * @param  float  $rawScore  Original 0-100 score
     * @param  object|null  $curve  Object/Model with enabled, method, target_min, target_max, bonus_poin
     */
    public function applyCurve(float $rawScore, ?object $curve): float
    {
        $raw = max(0.0, min(100.0, $rawScore));

        if ($curve === null || empty($curve->enabled)) {
            return round($raw, 2);
        }

        $method = strtolower(trim((string) ($curve->method ?? 'linear')));
        $targetMin = max(0.0, min(100.0, (float) ($curve->target_min ?? 70.0)));
        $targetMax = max($targetMin, min(100.0, (float) ($curve->target_max ?? 95.0)));
        $bonus = max(0.0, (float) ($curve->bonus_poin ?? 0.0));

        switch ($method) {
            case 'additive':
                $curved = min($targetMax, max($targetMin, $raw + $bonus));
                break;

            case 'floor':
                $curved = max($targetMin, $raw);
                break;

            case 'linear':
            default:
                $curved = $targetMin + ($raw / 100.0) * ($targetMax - $targetMin);
                break;
        }

        return round(max(0.0, min(100.0, $curved)), 2);
    }

    /**
     * Determine pass/fail status based on score and test passing grade.
     */
    public function determineStatus(float $nilai, $nilaiMinimal = null): string
    {
        $threshold = (is_numeric($nilaiMinimal) && (float) $nilaiMinimal > 0)
            ? (float) $nilaiMinimal
            : 0.0;

        if ($threshold > 0) {
            return $nilai >= $threshold ? 'lulus' : 'tidak lulus';
        }

        return $nilai > 0 ? 'lulus' : 'tidak lulus';
    }
}

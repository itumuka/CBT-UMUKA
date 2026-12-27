<?php

namespace Tests\Unit;

use App\Services\ExamScoringService;
use PHPUnit\Framework\TestCase;

class ExamScoringServiceTest extends TestCase
{
    private ExamScoringService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ExamScoringService();
    }

    public function test_scores_normal_attempt_accurately(): void
    {
        $soals = collect([
            1 => (object) ['id' => 1, 'jawaban' => 'A', 'id_mapel' => 10, 'bobot' => 1],
            2 => (object) ['id' => 2, 'jawaban' => 'B', 'id_mapel' => 10, 'bobot' => 1],
            3 => (object) ['id' => 3, 'jawaban' => 'C', 'id_mapel' => 20, 'bobot' => 1],
            4 => (object) ['id' => 4, 'jawaban' => 'D', 'id_mapel' => 20, 'bobot' => 1],
            5 => (object) ['id' => 5, 'jawaban' => 'E', 'id_mapel' => 20, 'bobot' => 1],
        ]);

        $result = $this->service->scoreAttempt(
            '1,2,3,4,5',
            '1:a, 2:B, 3:X, 4:d, 5:e',
            $soals,
            5
        );

        $this->assertSame(5, $result['total_soal']);
        $this->assertSame(4, $result['jml_benar']);
        $this->assertSame(1, $result['jml_salah']);
        $this->assertSame(0, $result['tidak_dijawab']);
        $this->assertSame(80.0, $result['nilai']);
        $this->assertSame(80.0, $result['nilai_bobot']);
        $this->assertSame(100.0, $result['per_mapel'][10]['nilai']);
        $this->assertSame(66.67, $result['per_mapel'][20]['nilai']);
    }

    public function test_expected_total_soal_prevents_inflated_score_when_unanswered(): void
    {
        $soals = collect([
            1 => (object) ['id' => 1, 'jawaban' => 'A', 'id_mapel' => 10, 'bobot' => 1],
            2 => (object) ['id' => 2, 'jawaban' => 'B', 'id_mapel' => 10, 'bobot' => 1],
        ]);

        // Siswa hanya menjawab 2 soal (keduanya benar) dari ujian berisi 10 soal
        $result = $this->service->scoreAttempt('1,2', '1:A,2:B', $soals, 10);

        $this->assertSame(10, $result['total_soal']);
        $this->assertSame(2, $result['jml_benar']);
        $this->assertSame(8, $result['tidak_dijawab']);
        $this->assertSame(20.0, $result['nilai']);
    }

    public function test_weighted_scoring_computes_nilai_bobot(): void
    {
        $soals = collect([
            1 => (object) ['id' => 1, 'jawaban' => 'A', 'id_mapel' => 10, 'bobot' => 3],
            2 => (object) ['id' => 2, 'jawaban' => 'B', 'id_mapel' => 10, 'bobot' => 1],
        ]);

        // Benar soal bobot 3, salah soal bobot 1 -> nilai 50.0, nilai_bobot 75.0
        $result = $this->service->scoreAttempt('1,2', '1:A,2:C', $soals, 2);

        $this->assertSame(50.0, $result['nilai']);
        $this->assertSame(75.0, $result['nilai_bobot']);
    }

    public function test_determine_status_respects_nilai_minimal(): void
    {
        $this->assertSame('lulus', $this->service->determineStatus(75.0, 75));
        $this->assertSame('tidak lulus', $this->service->determineStatus(74.99, 75));
        $this->assertSame('lulus', $this->service->determineStatus(60.0, 0));
        $this->assertSame('tidak lulus', $this->service->determineStatus(0.0, 0));
    }

    public function test_apply_curve_returns_raw_when_disabled(): void
    {
        $curve = (object) ['enabled' => false, 'method' => 'linear', 'target_min' => 70, 'target_max' => 95];
        $this->assertSame(60.0, $this->service->applyCurve(60.0, $curve));
        $this->assertSame(60.0, $this->service->applyCurve(60.0, null));
    }

    public function test_apply_curve_linear_scaling(): void
    {
        $curve = (object) ['enabled' => true, 'method' => 'linear', 'target_min' => 70, 'target_max' => 95];
        $this->assertSame(70.0, $this->service->applyCurve(0.0, $curve));
        $this->assertSame(85.0, $this->service->applyCurve(60.0, $curve));
        $this->assertSame(88.33, $this->service->applyCurve(73.33, $curve));
        $this->assertSame(95.0, $this->service->applyCurve(100.0, $curve));
    }

    public function test_apply_curve_additive_and_floor(): void
    {
        $additive = (object) ['enabled' => true, 'method' => 'additive', 'target_min' => 70, 'target_max' => 95, 'bonus_poin' => 20];
        $this->assertSame(70.0, $this->service->applyCurve(30.0, $additive));
        $this->assertSame(80.0, $this->service->applyCurve(60.0, $additive));
        $this->assertSame(95.0, $this->service->applyCurve(85.0, $additive));

        $floor = (object) ['enabled' => true, 'method' => 'floor', 'target_min' => 70, 'target_max' => 100];
        $this->assertSame(70.0, $this->service->applyCurve(40.0, $floor));
        $this->assertSame(73.33, $this->service->applyCurve(73.33, $floor));
    }
}

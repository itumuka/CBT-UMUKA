<?php

namespace App\Http\Controllers;
 
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Models\HasilUjian;
use App\Models\Guru;
use App\Models\Mapel;
use App\Models\ScoreCurveSetting;
use App\Services\ExamScoringService;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Concerns\ResolvesMode;

class HasilUjianController extends Controller
{
    use ResolvesMode;

    /**
     * Build ranked per-student results using real 0-100 scores and optional configurable curve.
     * Shared by index() and export() so UI and CSV are always 100% consistent.
     *
     * @return array<int, object>
     */
    private function buildRankingRows(Request $request, ?string $scoped, ?ScoreCurveSetting $curve = null): array
    {
        $tesId = $request->filled('tes_id') ? (int) $request->get('tes_id') : null;

        $query = DB::table('tr_ikut_ujian')
            ->join('m_siswa', 'tr_ikut_ujian.id_user', '=', 'm_siswa.id')
            ->leftJoin('tr_guru_tes', 'tr_ikut_ujian.id_tes', '=', 'tr_guru_tes.id')
            ->where(function ($q) {
                $q->where('tr_ikut_ujian.is_submitted', 1)
                    ->orWhereNotNull('tr_ikut_ujian.tgl_selesai');
            });

        if ($scoped) {
            $query->where('tr_guru_tes.mode', $scoped);
        }

        if ($tesId) {
            $query->where('tr_ikut_ujian.id_tes', $tesId);
        }

        if ($request->filled('search')) {
            $query->where('m_siswa.nama', 'like', '%' . trim($request->get('search')) . '%');
        }

        $attempts = $query->select(
            'tr_ikut_ujian.id as attempt_id',
            'tr_ikut_ujian.id_user as siswa_id',
            'tr_ikut_ujian.id_tes',
            'tr_ikut_ujian.list_soal',
            'tr_ikut_ujian.list_jawaban',
            'tr_ikut_ujian.jml_benar',
            'tr_ikut_ujian.nilai',
            'tr_ikut_ujian.tgl_selesai',
            'm_siswa.nama',
            'm_siswa.sekolah',
            'tr_guru_tes.nama_ujian',
            'tr_guru_tes.jumlah_soal as tes_jumlah_soal'
        )->get();

        if ($attempts->isEmpty()) {
            return [];
        }

        $scoringService = app(ExamScoringService::class);
        $curveActive = $curve && $curve->enabled;
        $passingGrade = $curveActive ? (float) ($curve->passing_grade ?? 70.0) : 0.0;

        // Collect all soal IDs in one pass to avoid N+1 queries
        $allSoalIds = [];
        foreach ($attempts as $a) {
            foreach ($scoringService->parseSoalIds($a->list_soal) as $sid) {
                $allSoalIds[$sid] = $sid;
            }
            foreach (array_keys($scoringService->parseAnswers($a->list_jawaban)) as $sid) {
                $allSoalIds[$sid] = $sid;
            }
        }

        $soalsById = !empty($allSoalIds)
            ? DB::table('m_soal')
                ->whereIn('id', array_values($allSoalIds))
                ->select('id', 'jawaban', 'id_mapel', 'bobot')
                ->get()
                ->keyBy('id')
            : collect();

        // Pick best submitted attempt per student (prevents score inflation across multiple attempts/tests)
        $byStudent = [];
        foreach ($attempts as $a) {
            $expectedTotal = (isset($a->tes_jumlah_soal) && (int) $a->tes_jumlah_soal > 0)
                ? (int) $a->tes_jumlah_soal
                : null;

            if (!empty($a->list_soal) || !empty($a->list_jawaban)) {
                $scored = $scoringService->scoreAttempt($a->list_soal, $a->list_jawaban, $soalsById, $expectedTotal);
                $benar = $scored['jml_benar'];
                $totalSoal = $scored['total_soal'];
                $nilaiRiil = $scored['nilai'];
            } else {
                $benar = (int) ($a->jml_benar ?? 0);
                $totalSoal = $expectedTotal ?? 0;
                $nilaiRiil = $totalSoal > 0
                    ? round(($benar / $totalSoal) * 100, 2)
                    : (float) ($a->nilai ?? 0);
            }

            $nilaiAkhir = $scoringService->applyCurve($nilaiRiil, $curve);
            $statusLulus = $curveActive
                ? ($nilaiAkhir >= $passingGrade ? 'LULUS' : 'TIDAK LULUS')
                : null;

            $sid = (int) $a->siswa_id;
            if (!isset($byStudent[$sid])) {
                $byStudent[$sid] = (object) [
                    'siswa_id' => $sid,
                    'nama' => $a->nama,
                    'sekolah' => $a->sekolah,
                    'best_attempt_id' => (int) $a->attempt_id,
                    'best_tes_id' => (int) $a->id_tes,
                    'best_ujian_nama' => $a->nama_ujian,
                    'total_benar' => $benar,
                    'total_soal' => $totalSoal,
                    'nilai_riil' => $nilaiRiil,
                    'nilai' => $nilaiAkhir,
                    'status_lulus' => $statusLulus,
                    'tgl_selesai' => $a->tgl_selesai,
                    'attempts' => 1,
                ];
            } else {
                $byStudent[$sid]->attempts++;
                $curr = $byStudent[$sid];
                $isBetter = ($nilaiAkhir > $curr->nilai)
                    || ($nilaiAkhir === $curr->nilai && $nilaiRiil > $curr->nilai_riil)
                    || ($nilaiAkhir === $curr->nilai && $nilaiRiil === $curr->nilai_riil && $benar > $curr->total_benar)
                    || ($nilaiAkhir === $curr->nilai && $nilaiRiil === $curr->nilai_riil && $benar === $curr->total_benar && $a->tgl_selesai && (!$curr->tgl_selesai || $a->tgl_selesai < $curr->tgl_selesai));

                if ($isBetter) {
                    $curr->best_attempt_id = (int) $a->attempt_id;
                    $curr->best_tes_id = (int) $a->id_tes;
                    $curr->best_ujian_nama = $a->nama_ujian;
                    $curr->total_benar = $benar;
                    $curr->total_soal = $totalSoal;
                    $curr->nilai_riil = $nilaiRiil;
                    $curr->nilai = $nilaiAkhir;
                    $curr->status_lulus = $statusLulus;
                    $curr->tgl_selesai = $a->tgl_selesai;
                }
            }
        }

        $rows = array_values($byStudent);
        usort($rows, function ($a, $b) {
            if ($b->nilai !== $a->nilai) {
                return $b->nilai <=> $a->nilai;
            }
            if ($b->nilai_riil !== $a->nilai_riil) {
                return $b->nilai_riil <=> $a->nilai_riil;
            }
            if ($b->total_benar !== $a->total_benar) {
                return $b->total_benar <=> $a->total_benar;
            }
            $tA = $a->tgl_selesai ?? '9999-12-31 23:59:59';
            $tB = $b->tgl_selesai ?? '9999-12-31 23:59:59';
            if ($tA !== $tB) {
                return strcmp($tA, $tB);
            }
            return strcasecmp((string) $a->nama, (string) $b->nama);
        });

        return $rows;
    }

    /**
     * Menampilkan daftar hasil ujian.
     */
    public function index(Request $request)
    {
        $scoped = $this->scopedMode($request);
        $selectedTesId = $request->filled('tes_id') ? (int) $request->get('tes_id') : null;
        $curveSetting = ScoreCurveSetting::resolveFor($scoped ?? 'cbt', $selectedTesId);
        $curveActive = (bool) ($curveSetting && $curveSetting->enabled);

        $perPage = 20;
        $page = max(1, (int) $request->get('page', 1));

        $allRows = $this->buildRankingRows($request, $scoped, $curveSetting);
        $total = count($allRows);
        $items = array_slice($allRows, ($page - 1) * $perPage, $perPage);

        $rankings = new LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );

        // Daftar ujian untuk dropdown filter (di-scope sesuai mode aktif)
        $ujianQuery = DB::table('tr_guru_tes')
            ->select('id', 'nama_ujian', 'mode', 'jumlah_soal')
            ->orderByDesc('id');
        if ($scoped) {
            $ujianQuery->where('mode', $scoped);
        }
        $ujianList = $ujianQuery->get();

        return view('hasil_ujian.index', array_merge(
            compact('rankings', 'ujianList', 'selectedTesId', 'curveSetting', 'curveActive'),
            $this->modeMeta($scoped)
        ));
    }

    /**
     * Simpan pengaturan katrol nilai (score curving) secara configurable per mode atau per ujian.
     */
    public function saveCurveSettings(Request $request)
    {
        $mode = $this->currentMode($request);

        $validated = $request->validate([
            'enabled' => 'nullable|boolean',
            'scope' => 'nullable|in:mode,tes',
            'id_tes' => 'nullable|integer|exists:tr_guru_tes,id',
            'method' => 'required|in:linear,additive,floor',
            'target_min' => 'required|numeric|min:0|max:100',
            'target_max' => 'required|numeric|min:0|max:100|gte:target_min',
            'bonus_poin' => 'nullable|numeric|min:0|max:100',
            'passing_grade' => 'required|numeric|min:0|max:100',
        ]);

        $enabled = $request->boolean('enabled');
        $useTesScope = ($validated['scope'] ?? 'mode') === 'tes' && !empty($validated['id_tes']);
        $targetTesId = $useTesScope ? (int) $validated['id_tes'] : null;

        ScoreCurveSetting::updateOrCreate(
            [
                'mode' => $mode,
                'id_tes' => $targetTesId,
            ],
            [
                'enabled' => $enabled,
                'method' => $validated['method'],
                'target_min' => round((float) $validated['target_min'], 2),
                'target_max' => round((float) $validated['target_max'], 2),
                'bonus_poin' => round((float) ($validated['bonus_poin'] ?? 0), 2),
                'passing_grade' => round((float) $validated['passing_grade'], 2),
                'updated_by' => auth()->id(),
            ]
        );

        $statusMsg = $enabled
            ? "Pengaturan katrol nilai aktif ({$validated['method']}, rentang {$validated['target_min']}–{$validated['target_max']})."
            : 'Katrol nilai dinonaktifkan (menampilkan nilai riil).';

        return redirect()->back()->with('success', $statusMsg);
    }

    /**
     * Menampilkan form tambah hasil ujian.
     */
    // public function create()
    // {
    //     $gurus = Guru::all();
    //     $mapels = Mapel::all();
    //     return view('hasil_ujian.create', compact('gurus', 'mapels'));
    // }

    /**
     * Menyimpan data hasil ujian baru.
     */
    // public function store(Request $request)
    // {
    //     $request->validate([
    //         'id_guru' => 'required',
    //         'id_mapel' => 'required',
    //         'list_soal' => 'required',
    //         'list_jawaban' => 'required',
    //         'jml_benar' => 'required|integer',
    //         'nilai' => 'required|numeric',
    //         'nilai_bobot' => 'required|numeric',
    //         'tgl_mulai' => 'required|date',
    //         'tgl_selesai' => 'required|date',
    //         'status' => 'required|string'
    //     ]);

    //     HasilUjian::create($request->all());
    //     return redirect()->route('hasil_ujian.index')->with('success', 'Hasil ujian berhasil ditambahkan.');
    // }

    /**
     * Menampilkan detail hasil ujian.
     */
    public function show($id, Request $request)
    {
        // Show participants for a specific test (id = tr_guru_tes.id)
        // Order by nilai (score) desc to represent ranking
        $perPage = 15;
        $query = DB::table('tr_ikut_ujian')
                    ->join('m_siswa', 'tr_ikut_ujian.id_user', '=', 'm_siswa.id')
                    ->where('tr_ikut_ujian.id_tes', $id)
                    ->select('tr_ikut_ujian.*', 'm_siswa.nama')
                    ->orderBy('tr_ikut_ujian.nilai', 'desc')
                    ->orderBy('tr_ikut_ujian.jml_benar', 'desc');

        // optional search by name
        if ($request->has('search') && trim($request->get('search')) !== '') {
            $s = $request->get('search');
            $query->where('m_siswa.nama', 'like', "%$s%");
        }

        $hasilUjian = $query->paginate($perPage)->appends($request->query());

        // Also provide test meta (mapel name, guru) to the view
        $testMeta = DB::table('tr_guru_tes')->where('id', $id)->first();
        $mapelName = null;
        if ($testMeta) {
            $mapel = DB::table('m_mapel')->where('id', $testMeta->id_mapel)->first();
            $mapelName = $mapel->nama ?? null;
        }

        $testMode = $testMeta->mode ?? 'cbt';

        return view('hasil_ujian.detail', array_merge(
            compact('hasilUjian', 'mapelName', 'testMeta'),
            ['mode' => $testMode, 'rp' => '', 'modeLabel' => $testMode === 'cbt' ? 'CBT' : 'Tryout', 'modeBadge' => $testMode === 'cbt' ? 'primary' : 'success']
        ));
    }

    /**
     * Reset attempt peserta (hapus hasil + buka kunci) agar bisa mengulang.
     * Dipakai untuk akun demo/tester dan koreksi admin.
     */
    public function batalkan($id, $tesId)
    {
        $deleted = DB::table('tr_ikut_ujian')
            ->where('id_user', $id)
            ->where('id_tes', $tesId)
            ->delete();

        // Buka kunci partisipasi jika tidak tersisa attempt lain
        $remaining = DB::table('tr_ikut_ujian')->where('id_user', $id)->count();
        if ($remaining === 0) {
            DB::table('m_siswa')->where('id', $id)->update(['has_participated' => 0]);
        }

        return redirect()->back()->with('success', "Reset berhasil: {$deleted} attempt dihapus, akun dapat mengulang ujian.");
    }

    /**
     * Ranking aggregated per selected mapel (across tests of that mapel).
     * Shows average score per student for the given mapel.
     */
    public function mapelRanking($mapelId, Request $request)
    {
        $perPage = 20;

        // Find all test IDs for this mapel
        $testIds = DB::table('tr_guru_tes')->where('id_mapel', $mapelId)->pluck('id')->toArray();

        // Aggregate average score per student across those tests
        $aggQuery = DB::table('tr_ikut_ujian')
            ->join('m_siswa', 'tr_ikut_ujian.id_user', '=', 'm_siswa.id')
            ->whereIn('tr_ikut_ujian.id_tes', $testIds)
            ->select('m_siswa.id as siswa_id', 'm_siswa.nama', DB::raw('COUNT(tr_ikut_ujian.id) as tests_count'), DB::raw('AVG(tr_ikut_ujian.nilai) as avg_nilai'), DB::raw('SUM(tr_ikut_ujian.jml_benar) as total_benar'))
            ->groupBy('m_siswa.id','m_siswa.nama')
            ->orderByDesc('avg_nilai');

        // optional search
        if ($request->filled('search')) {
            $aggQuery->where('m_siswa.nama', 'like', '%' . $request->get('search') . '%');
        }

        $rankings = $aggQuery->paginate($perPage)->appends($request->query());

        $mapel = DB::table('m_mapel')->where('id', $mapelId)->first();

        return view('hasil_ujian.detail_mapel', compact('rankings','mapel'));
    }

    /**
     * Export overall rankings as CSV
     */
    public function export(Request $request)
    {
        $scoped = $this->scopedMode($request);
        $selectedTesId = $request->filled('tes_id') ? (int) $request->get('tes_id') : null;
        $curveSetting = ScoreCurveSetting::resolveFor($scoped ?? 'cbt', $selectedTesId);
        $curveActive = (bool) ($curveSetting && $curveSetting->enabled);
        $rows = $this->buildRankingRows($request, $scoped, $curveSetting);

        $prefix = $scoped ? $scoped . '_' : '';
        $fileName = 'ranking_' . $prefix . date('Ymd_His') . '.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
        ];

        $callback = function () use ($rows, $curveActive) {
            $out = fopen('php://output', 'w');
            if ($curveActive) {
                fputcsv($out, ['Rank', 'Nama', 'Sekolah', 'Benar', 'Total Soal', 'Nilai Riil', 'Nilai Akhir (Katrol)', 'Status', 'Jumlah Ujian']);
            } else {
                fputcsv($out, ['Rank', 'Nama', 'Sekolah', 'Benar', 'Total Soal', 'Nilai (0-100)', 'Jumlah Ujian']);
            }
            $rank = 1;
            foreach ($rows as $r) {
                if ($curveActive) {
                    fputcsv($out, [
                        $rank,
                        $r->nama,
                        $r->sekolah,
                        $r->total_benar,
                        $r->total_soal,
                        number_format((float) $r->nilai_riil, 2, '.', ''),
                        number_format((float) $r->nilai, 2, '.', ''),
                        $r->status_lulus ?? '-',
                        $r->attempts,
                    ]);
                } else {
                    fputcsv($out, [
                        $rank,
                        $r->nama,
                        $r->sekolah,
                        $r->total_benar,
                        $r->total_soal,
                        number_format((float) $r->nilai, 2, '.', ''),
                        $r->attempts,
                    ]);
                }
                $rank++;
            }
            fclose($out);
        };

        return response()->streamDownload($callback, $fileName, $headers);
    }

    /**
     * Export per-mapel rankings as CSV
     */
    public function exportMapel($mapelId, Request $request)
    {
        $testIds = DB::table('tr_guru_tes')->where('id_mapel', $mapelId)->pluck('id')->toArray();

        $aggQuery = DB::table('tr_ikut_ujian')
            ->join('m_siswa', 'tr_ikut_ujian.id_user', '=', 'm_siswa.id')
            ->whereIn('tr_ikut_ujian.id_tes', $testIds)
            ->select('m_siswa.id as siswa_id', 'm_siswa.nama', DB::raw('COUNT(tr_ikut_ujian.id) as tests_count'), DB::raw('AVG(tr_ikut_ujian.nilai) as avg_nilai'), DB::raw('SUM(tr_ikut_ujian.jml_benar) as total_benar'))
            ->groupBy('m_siswa.id','m_siswa.nama')
            ->orderByDesc('avg_nilai');

        if ($request->filled('search')) {
            $aggQuery->where('m_siswa.nama', 'like', '%' . $request->get('search') . '%');
        }

        $rows = $aggQuery->get();
        $mapel = DB::table('m_mapel')->where('id', $mapelId)->first();

        $fileName = 'ranking_mapel_' . ($mapel->nama ?? $mapelId) . '_' . date('Ymd_His') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
        ];

        $callback = function() use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Rank','Nama','Tests Count','Avg Nilai','Total Benar']);
            $rank = 1;
            foreach ($rows as $r) {
                fputcsv($out, [$rank, $r->nama, $r->tests_count, round($r->avg_nilai,2), $r->total_benar]);
                $rank++;
            }
            fclose($out);
        };

        return response()->streamDownload($callback, $fileName, $headers);
    }

    /**
     * Return per-student per-mapel breakdown scoped by mode and optional tes_id / attempt_id.
     */
    public function studentMapelBreakdown(Request $request, $siswaId)
    {
        $mode = strtolower(trim((string) $request->query('mode', '')));
        if (!in_array($mode, ['cbt', 'tryout'], true)) {
            $mode = null;
        }
        $tesId = $request->filled('tes_id') ? (int) $request->query('tes_id') : null;
        $attemptId = $request->filled('attempt_id') ? (int) $request->query('attempt_id') : null;

        $query = DB::table('tr_ikut_ujian')
            ->leftJoin('tr_guru_tes', 'tr_ikut_ujian.id_tes', '=', 'tr_guru_tes.id')
            ->where('tr_ikut_ujian.id_user', $siswaId)
            ->where(function ($q) {
                $q->where('tr_ikut_ujian.is_submitted', 1)
                    ->orWhereNotNull('tr_ikut_ujian.tgl_selesai');
            })
            ->whereNotNull('tr_ikut_ujian.list_soal');

        if ($attemptId) {
            $query->where('tr_ikut_ujian.id', $attemptId);
        } else {
            if ($mode) {
                $query->where('tr_guru_tes.mode', $mode);
            }
            if ($tesId) {
                $query->where('tr_ikut_ujian.id_tes', $tesId);
            }
        }

        $attempts = $query->select(
            'tr_ikut_ujian.id as attempt_id',
            'tr_ikut_ujian.id_tes',
            'tr_ikut_ujian.list_soal',
            'tr_ikut_ujian.list_jawaban',
            'tr_guru_tes.nama_ujian',
            'tr_guru_tes.jumlah_soal as tes_jumlah_soal'
        )->get();

        if ($attempts->isEmpty()) {
            return response()->json(['data' => []]);
        }

        $scoringService = app(ExamScoringService::class);

        $allSoalIds = [];
        foreach ($attempts as $a) {
            foreach ($scoringService->parseSoalIds($a->list_soal) as $sid) {
                $allSoalIds[$sid] = $sid;
            }
            foreach (array_keys($scoringService->parseAnswers($a->list_jawaban)) as $sid) {
                $allSoalIds[$sid] = $sid;
            }
        }

        $soalsById = !empty($allSoalIds)
            ? DB::table('m_soal')
                ->whereIn('id', array_values($allSoalIds))
                ->select('id', 'jawaban', 'id_mapel', 'bobot')
                ->get()
                ->keyBy('id')
            : collect();

        // Pick the best attempt (consistent with main ranking table) if multiple attempts exist
        $bestAttempt = null;
        $bestScored = null;
        foreach ($attempts as $a) {
            $expectedTotal = (isset($a->tes_jumlah_soal) && (int) $a->tes_jumlah_soal > 0)
                ? (int) $a->tes_jumlah_soal
                : null;
            $scored = $scoringService->scoreAttempt($a->list_soal, $a->list_jawaban, $soalsById, $expectedTotal);

            if ($bestScored === null
                || $scored['nilai'] > $bestScored['nilai']
                || ($scored['nilai'] === $bestScored['nilai'] && $scored['jml_benar'] > $bestScored['jml_benar'])) {
                $bestAttempt = $a;
                $bestScored = $scored;
            }
        }

        $perMapel = $bestScored['per_mapel'] ?? [];
        $mapelNames = !empty($perMapel)
            ? DB::table('m_mapel')->whereIn('id', array_keys($perMapel))->pluck('nama', 'id')->toArray()
            : [];

        $out = [];
        foreach ($perMapel as $mid => $s) {
            $out[] = [
                'mapel_id' => $mid,
                'mapel_nama' => $mapelNames[$mid] ?? (string) $mid,
                'total_benar' => (int) $s['benar'],
                'total_salah' => (int) $s['salah'],
                'total_soal' => (int) $s['total_soal'],
                'nilai' => (float) $s['nilai'],
            ];
        }

        return response()->json([
            'ujian_nama' => $bestAttempt->nama_ujian ?? null,
            'ujian_id' => $bestAttempt->id_tes ?? null,
            'nilai_total' => $bestScored['nilai'] ?? 0,
            'total_benar' => $bestScored['jml_benar'] ?? 0,
            'total_soal' => $bestScored['total_soal'] ?? 0,
            'attempts_count' => $attempts->count(),
            'data' => $out,
        ]);
    }

    /**
     * Menampilkan form edit hasil ujian.
     */
    // public function edit(HasilUjian $hasilUjian)
    // {
    //     $gurus = Guru::all();
    //     $mapels = Mapel::all();
    //     return view('hasil_ujian.edit', compact('hasilUjian', 'gurus', 'mapels'));
    // }

    /**
     * Mengupdate hasil ujian.
     */
    // public function update(Request $request, HasilUjian $hasilUjian)
    // {
    //     $request->validate([
    //         'id_guru' => 'required',
    //         'id_mapel' => 'required',
    //         'list_soal' => 'required',
    //         'list_jawaban' => 'required',
    //         'jml_benar' => 'required|integer',
    //         'nilai' => 'required|numeric',
    //         'nilai_bobot' => 'required|numeric',
    //         'tgl_mulai' => 'required|date',
    //         'tgl_selesai' => 'required|date',
    //         'status' => 'required|string'
    //     ]);

    //     $hasilUjian->update($request->all());
    //     return redirect()->route('hasil_ujian.index')->with('success', 'Hasil ujian berhasil diperbarui.');
    // }

    // /**
    //  * Menghapus hasil ujian.
    //  */
    // public function destroy(HasilUjian $hasilUjian)
    // {
    //     $hasilUjian->delete();
    //     return redirect()->route('hasil_ujian.index')->with('success', 'Hasil ujian berhasil dihapus.');
    // }
}


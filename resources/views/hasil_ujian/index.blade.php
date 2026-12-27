@extends('layouts.admin')

@section('title', 'Perankingan Peserta')

@section('content_header')
@stop

@section('content')
@php
    $rp = $rp ?? '';
    $curveActive = $curveActive ?? false;
    $curveMethodLabels = [
        'linear' => 'Linear Scaling',
        'additive' => 'Tambah Poin + Batas',
        'floor' => 'Floor Minimum',
    ];
    $curveMethod = $curveSetting->method ?? 'linear';
    $curveMin = $curveSetting->target_min ?? 70;
    $curveMax = $curveSetting->target_max ?? 95;
    $curveBonus = $curveSetting->bonus_poin ?? 0;
    $curvePass = $curveSetting->passing_grade ?? 70;
@endphp
<div class="container">
    @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            {{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
        <div>
            <h2 class="mb-0">Perankingan Peserta @isset($modeLabel)<span class="badge bg-{{ $modeBadge ?? 'secondary' }}">{{ $modeLabel }}</span>@endisset <small class="text-muted fs-6">(Gabungan Semua Mapel)</small></h2>
            @if($curveActive)
                <div class="mt-1 col-nilai-riil d-none">
                    <span class="badge bg-warning text-dark">
                        <i class="fas fa-sliders-h"></i>
                        Katrol Aktif: {{ $curveMethodLabels[$curveMethod] ?? ucfirst($curveMethod) }}
                        ({{ rtrim(rtrim(number_format($curveMin, 2), '0'), '.') }}–{{ rtrim(rtrim(number_format($curveMax, 2), '0'), '.') }},
                        Lulus &ge; {{ rtrim(rtrim(number_format($curvePass, 2), '0'), '.') }})
                    </span>
                </div>
            @endif
        </div>
        <div class="d-flex align-items-center gap-2">
            @if($curveActive)
                <button type="button" id="toggleNilaiRiil" class="btn btn-link btn-sm text-muted text-decoration-none opacity-50 p-1" title="Tampilkan / sembunyikan nilai riil">
                    <i class="far fa-eye-slash"></i>
                </button>
            @endif
            <button type="button" class="btn btn-link btn-sm text-muted text-decoration-none opacity-50 p-1" data-bs-toggle="modal" data-bs-target="#curveSettingsModal" title="Pengaturan Katrol Nilai">
                <i class="fas fa-sliders-h"></i>
            </button>
            <a href="{{ route($rp.'hasil_ujian.export', request()->query()) }}" class="btn btn-outline-success btn-sm">
                <i class="fas fa-file-csv"></i> Export CSV
            </a>
        </div>
    </div>

    <form method="GET" class="mb-3 d-flex justify-content-end gap-2 flex-wrap">
        @if(!empty($ujianList) && $ujianList->count() > 0)
        <select name="tes_id" class="form-select" style="width:260px;" onchange="this.form.submit()">
            <option value="">-- Semua Ujian {{ $modeLabel ?? '' }} (Nilai Terbaik) --</option>
            @foreach($ujianList as $u)
                <option value="{{ $u->id }}" {{ (int) ($selectedTesId ?? 0) === (int) $u->id ? 'selected' : '' }}>
                    #{{ $u->id }} - {{ $u->nama_ujian }} ({{ $u->jumlah_soal }} soal)
                </option>
            @endforeach
        </select>
        @endif
        <div class="input-group" style="width:320px;">
            <input type="text" name="search" value="{{ request('search') }}" placeholder="Cari nama peserta" class="form-control">
            <button class="btn btn-primary">Cari</button>
        </div>
    </form>

    <div class="table-responsive">
        <table class="table table-bordered table-hover table-striped align-middle">
            <thead>
                <tr>
                    <th style="width:60px;">No</th>
                    <th>Nama Peserta</th>
                    <th>Sekolah</th>
                    <th>Mapel (klik untuk detail)</th>
                    <th style="width:120px;" class="text-center">Benar / Soal</th>
                    @if($curveActive)
                        <th style="width:110px;" class="text-center col-nilai-riil d-none">Nilai Riil</th>
                        <th style="width:125px;" class="text-center">Nilai</th>
                        <th style="width:115px;" class="text-center">Status</th>
                    @else
                        <th style="width:130px;" class="text-center">Nilai (0–100)</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($rankings as $row)
                <tr>
                    @php $rankNo = $loop->iteration + ($rankings->firstItem() - 1); @endphp
                    <td style="width:70px">{{ $rankNo }}</td>
                    <td>
                        {{ $row->nama }}
                        @if($rankNo === 1)
                            <span class="badge bg-warning text-dark ms-2"><i class="fas fa-trophy"></i> 1</span>
                        @elseif($rankNo === 2)
                            <span class="badge bg-secondary ms-2"><i class="fas fa-medal"></i> 2</span>
                        @elseif($rankNo === 3)
                            <span class="badge bg-info text-dark ms-2"><i class="fas fa-award"></i> 3</span>
                        @endif
                        @if(($row->attempts ?? 1) > 1)
                            <span class="badge bg-light text-muted border ms-1" title="Diambil nilai terbaik dari {{ $row->attempts }} ujian">{{ $row->attempts }}x tes</span>
                        @endif
                    </td>
                    <td>{{ $row->sekolah }}</td>
                    <td>
                        <button class="btn btn-sm btn-outline-primary btn-mapel-detail"
                                data-siswa-id="{{ $row->siswa_id }}"
                                data-attempt-id="{{ $row->best_attempt_id ?? '' }}">
                            Lihat Mapel
                        </button>
                    </td>
                    <td class="text-center">{{ $row->total_benar }} / {{ $row->total_soal }}</td>
                    @if($curveActive)
                        <td class="text-center text-muted col-nilai-riil d-none">{{ number_format((float) ($row->nilai_riil ?? $row->nilai), 2) }}</td>
                        <td class="text-center"><strong>{{ number_format((float) $row->nilai, 2) }}</strong></td>
                        <td class="text-center">
                            @if(($row->status_lulus ?? '') === 'LULUS')
                                <span class="badge bg-success">LULUS</span>
                            @else
                                <span class="badge bg-danger">TIDAK LULUS</span>
                            @endif
                        </td>
                    @else
                        <td class="text-center"><strong>{{ number_format((float) $row->nilai, 2) }}</strong></td>
                    @endif
                </tr>
                @empty
                <tr><td colspan="{{ $curveActive ? 8 : 6 }}" class="text-center">Belum ada data</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="d-flex justify-content-center mt-3">
        {{ $rankings->appends(request()->query())->links() }}
    </div>

    <!-- Modal for per-student mapel breakdown -->
    <div class="modal fade" id="mapelDetailModal" tabindex="-1" aria-labelledby="mapelDetailLabel" aria-hidden="true">
      <div class="modal-dialog modal-lg">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" id="mapelDetailLabel">Rincian Mapel</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <div id="mapelDetailContent">Memuat...</div>
          </div>
        </div>
      </div>
    </div>

    <!-- Modal Pengaturan Katrol Nilai -->
    <div class="modal fade" id="curveSettingsModal" tabindex="-1" aria-labelledby="curveSettingsLabel" aria-hidden="true">
      <div class="modal-dialog modal-lg">
        <div class="modal-content">
          <form method="POST" action="{{ route($rp.'hasil_ujian.saveCurveSettings') }}">
            @csrf
            <div class="modal-header">
              <h5 class="modal-title" id="curveSettingsLabel">
                <i class="fas fa-sliders-h"></i> Pengaturan Katrol Nilai {{ $modeLabel ?? 'CBT' }}
              </h5>
              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
              <div class="alert alert-light border small mb-3">
                <strong>Catatan:</strong> Nilai riil (asli) di database <strong>tidak pernah diubah</strong>. Katrol dihitung secara dinamis saat menampilkan tabel dan Export CSV, serta dapat dimatikan kapan saja.
              </div>

              <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" id="curveEnabled" name="enabled" value="1" {{ $curveActive ? 'checked' : '' }}>
                <label class="form-check-label fw-bold" for="curveEnabled">Aktifkan Katrol Nilai</label>
              </div>

              @if(!empty($selectedTesId))
              <div class="mb-3">
                <label class="form-label">Berlaku Untuk</label>
                <select name="scope" class="form-select">
                  <option value="mode" {{ empty($curveSetting->id_tes) ? 'selected' : '' }}>Semua Ujian {{ $modeLabel ?? 'CBT' }}</option>
                  <option value="tes" {{ !empty($curveSetting->id_tes) ? 'selected' : '' }}>Khusus Ujian Terpilih (#{{ $selectedTesId }})</option>
                </select>
                <input type="hidden" name="id_tes" value="{{ $selectedTesId }}">
              </div>
              @else
                <input type="hidden" name="scope" value="mode">
              @endif

              <div class="row g-3">
                <div class="col-md-6">
                  <label for="curveMethod" class="form-label">Metode Katrol</label>
                  <select name="method" id="curveMethod" class="form-select">
                    <option value="linear" {{ $curveMethod === 'linear' ? 'selected' : '' }}>Linear Scaling (Direkomendasikan)</option>
                    <option value="additive" {{ $curveMethod === 'additive' ? 'selected' : '' }}>Tambah Poin + Batas Min/Max</option>
                    <option value="floor" {{ $curveMethod === 'floor' ? 'selected' : '' }}>Floor Minimum Saja</option>
                  </select>
                </div>
                <div class="col-md-6">
                  <label for="curvePass" class="form-label">Passing Grade (Batas Lulus)</label>
                  <input type="number" step="0.01" min="0" max="100" name="passing_grade" id="curvePass" class="form-control" value="{{ $curvePass }}" required>
                </div>
                <div class="col-md-4">
                  <label for="curveMin" class="form-label">Nilai Minimal (Target Min)</label>
                  <input type="number" step="0.01" min="0" max="100" name="target_min" id="curveMin" class="form-control" value="{{ $curveMin }}" required>
                </div>
                <div class="col-md-4" id="curveMaxGroup">
                  <label for="curveMax" class="form-label">Nilai Maksimal (Target Max)</label>
                  <input type="number" step="0.01" min="0" max="100" name="target_max" id="curveMax" class="form-control" value="{{ $curveMax }}" required>
                </div>
                <div class="col-md-4" id="curveBonusGroup" style="display:none;">
                  <label for="curveBonus" class="form-label">Bonus Poin (+)</label>
                  <input type="number" step="0.01" min="0" max="100" name="bonus_poin" id="curveBonus" class="form-control" value="{{ $curveBonus }}">
                </div>
              </div>

              <hr class="my-3">
              <h6 class="mb-2">Live Preview Simulasi Nilai</h6>
              <div class="table-responsive">
                <table class="table table-sm table-bordered mb-0 text-center">
                  <thead class="table-light">
                    <tr>
                      <th>Nilai Riil</th>
                      <th>0.00</th>
                      <th>30.00</th>
                      <th>50.00</th>
                      <th>60.00</th>
                      <th>73.33</th>
                      <th>100.00</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr id="curvePreviewRow">
                      <th class="table-light">Nilai Akhir</th>
                      <td data-sample="0">-</td>
                      <td data-sample="30">-</td>
                      <td data-sample="50">-</td>
                      <td data-sample="60">-</td>
                      <td data-sample="73.33">-</td>
                      <td data-sample="100">-</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
              <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Simpan Pengaturan</button>
            </div>
          </form>
        </div>
      </div>
    </div>

@section('js')
<script>
    (function(){
        var mapelModalEl = document.getElementById('mapelDetailModal');
        var mapelModal = mapelModalEl ? new bootstrap.Modal(mapelModalEl) : null;
        var activeMode = @json($mode ?? '');
        var activeTesId = @json($selectedTesId ?? '');

        document.addEventListener('click', function(e){
            var btn = e.target.closest('.btn-mapel-detail');
            if (!btn) return;
            try {
                var siswaId = btn.getAttribute('data-siswa-id');
                var attemptId = btn.getAttribute('data-attempt-id');
                var content = document.getElementById('mapelDetailContent');
                if (content) content.innerHTML = 'Memuat...';

                var params = new URLSearchParams();
                if (activeMode) params.set('mode', activeMode);
                if (activeTesId) params.set('tes_id', activeTesId);
                if (attemptId) params.set('attempt_id', attemptId);

                var url = '/hasil-ujian/student/' + siswaId + '/breakdown' + (params.toString() ? '?' + params.toString() : '');

                fetch(url, { credentials: 'same-origin' })
                    .then(function(r){
                        if (!r.ok) throw new Error('Network response not ok: ' + r.status);
                        return r.json();
                    })
                    .then(function(json){
                        var rows = json.data || [];
                        if (!rows.length) {
                            if (content) content.innerHTML = '<div class="alert alert-info">Belum ada rincian mapel untuk peserta ini</div>';
                            if (mapelModal) mapelModal.show();
                            return;
                        }
                        var header = '';
                        if (json.ujian_nama) {
                            header = '<div class="mb-2 small text-muted">Ujian: <strong>#' + (json.ujian_id || '') + ' ' + json.ujian_nama + '</strong> — Total: <strong>' + (json.total_benar || 0) + ' / ' + (json.total_soal || 0) + '</strong> (Nilai: <strong>' + Number(json.nilai_total || 0).toFixed(2) + '</strong>)</div>';
                        }
                        var html = header + '<table class="table table-sm table-bordered table-hover"><thead><tr><th>Mapel</th><th class="text-center">Benar</th><th class="text-center">Salah</th><th class="text-center">Jumlah Soal</th><th class="text-center">Nilai</th></tr></thead><tbody>';
                        rows.forEach(function(r){
                            html += '<tr><td>' + (r.mapel_nama||r.mapel_id) + '</td><td class="text-center">' + (r.total_benar||0) + '</td><td class="text-center">' + (r.total_salah!=null?r.total_salah:'-') + '</td><td class="text-center">' + (r.total_soal||0) + '</td><td class="text-center"><strong>' + Number(r.nilai||0).toFixed(2) + '</strong></td></tr>';
                        });
                        html += '</tbody></table>';
                        if (content) content.innerHTML = html;
                        if (mapelModal) mapelModal.show();
                    }).catch(function(err){
                        console.error('[hasil_ujian] breakdown fetch error', err);
                        if (content) content.innerHTML = '<div class="alert alert-danger">Gagal memuat data</div>';
                        if (mapelModal) mapelModal.show();
                    });
            } catch (err) {
                console.error('[hasil_ujian] click handler error', err);
            }
        }, false);

        // Live Preview Kalkulator Katrol Nilai
        var enabledEl = document.getElementById('curveEnabled');
        var methodEl = document.getElementById('curveMethod');
        var minEl = document.getElementById('curveMin');
        var maxEl = document.getElementById('curveMax');
        var bonusEl = document.getElementById('curveBonus');
        var passEl = document.getElementById('curvePass');
        var bonusGroup = document.getElementById('curveBonusGroup');
        var maxGroup = document.getElementById('curveMaxGroup');

        function updateCurvePreview() {
            if (!methodEl) return;
            var enabled = enabledEl ? enabledEl.checked : false;
            var method = methodEl.value || 'linear';
            var tMin = Math.max(0, Math.min(100, parseFloat(minEl.value) || 0));
            var tMax = Math.max(tMin, Math.min(100, parseFloat(maxEl.value) || 100));
            var bonus = Math.max(0, parseFloat(bonusEl ? bonusEl.value : 0) || 0);
            var pass = Math.max(0, Math.min(100, parseFloat(passEl.value) || 0));

            if (bonusGroup) bonusGroup.style.display = (method === 'additive') ? '' : 'none';
            if (maxGroup) maxGroup.style.display = (method === 'floor') ? 'none' : '';

            document.querySelectorAll('#curvePreviewRow td[data-sample]').forEach(function(td) {
                var raw = parseFloat(td.getAttribute('data-sample'));
                var res = raw;
                if (enabled) {
                    if (method === 'additive') {
                        res = Math.min(tMax, Math.max(tMin, raw + bonus));
                    } else if (method === 'floor') {
                        res = Math.max(tMin, raw);
                    } else {
                        res = tMin + (raw / 100) * (tMax - tMin);
                    }
                    res = Math.max(0, Math.min(100, res));
                }
                var badge = enabled
                    ? (res >= pass ? ' <span class="badge bg-success">L</span>' : ' <span class="badge bg-danger">TL</span>')
                    : '';
                td.innerHTML = '<strong>' + res.toFixed(2) + '</strong>' + badge;
            });
        }

        [enabledEl, methodEl, minEl, maxEl, bonusEl, passEl].forEach(function(el) {
            if (el) {
                el.addEventListener('input', updateCurvePreview);
                el.addEventListener('change', updateCurvePreview);
            }
        });
        updateCurvePreview();

        // Subtle toggle show/hide kolom Nilai Riil & badge info katrol (default hidden)
        var toggleRiilBtn = document.getElementById('toggleNilaiRiil');
        if (toggleRiilBtn) {
            var riilVisible = false;
            toggleRiilBtn.addEventListener('click', function() {
                riilVisible = !riilVisible;
                document.querySelectorAll('.col-nilai-riil').forEach(function(el) {
                    el.classList.toggle('d-none', !riilVisible);
                });
                var icon = toggleRiilBtn.querySelector('i');
                if (icon) {
                    icon.className = riilVisible ? 'far fa-eye' : 'far fa-eye-slash';
                }
            });
        }
    })();
</script>
@endsection

@endsection

<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="theme-color" content="#111827">
<meta name="mobile-web-app-capable" content="yes">
<title>Kamera Packing</title>
<link rel="manifest" href="{{ asset('packing.webmanifest') }}">
<link rel="icon" type="image/png" sizes="192x192" href="{{ asset('icons/packing-icon-192.png') }}">
<link rel="apple-touch-icon" sizes="180x180" href="{{ asset('icons/packing-icon-180.png') }}">
<style>
    *{box-sizing:border-box}
    html,body{margin:0;height:100%;background:#111827;color:#f9fafb;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
    body{display:flex;flex-direction:column}
    .bar{display:flex;gap:6px;align-items:center;flex-wrap:wrap;padding:6px 8px;background:#1f2937}
    select,button,input{font:inherit;border-radius:8px;border:1px solid #4b5563;background:#374151;color:#f9fafb;padding:6px 10px}
    button{cursor:pointer;font-weight:700}
    .hijau{background:#059669;border-color:#059669}
    .merah{background:#dc2626;border-color:#dc2626}
    .biru{background:#4f46e5;border-color:#4f46e5}
    .kecil{font-size:12px;padding:4px 8px}
    /* Kamera memenuhi layar; info pesanan = lapisan transparan yang bisa disembunyikan. */
    .utama{flex:1;position:relative;min-height:0;background:#000}
    .kiri{position:absolute;inset:0}
    .kanan{position:absolute;right:0;top:0;bottom:0;width:min(42%,420px);overflow:auto;padding:8px 10px;background:rgba(17,24,39,.72)}
    @media (orientation:portrait){.kanan{top:auto;left:0;width:auto;max-height:45%}#status{max-width:none!important}}
    .kanan.tutup{display:none}
    video{width:100%;height:100%;object-fit:contain;background:#000}
    #btn-info{position:absolute;left:8px;bottom:8px;z-index:2;background:rgba(0,0,0,.6)}
    #status{position:absolute;left:8px;right:8px;top:8px;max-width:56%;padding:10px 12px;border-radius:10px;font-weight:800;font-size:20px;background:rgba(17,24,39,.8)}
    #status.rekam{background:rgba(220,38,38,.9)}
    #status.siap{background:rgba(5,150,105,.85)}
    #status small{display:block;font-size:13px;font-weight:600;opacity:.9}
    #antrean{position:absolute;right:8px;bottom:8px;font-size:12px;background:rgba(0,0,0,.6);padding:3px 8px;border-radius:6px}
    #pesan{display:none;margin-bottom:8px;padding:10px;border-radius:10px;font-weight:700}
    #pesan.blokir{background:#dc2626}#pesan.konfirmasi{background:#b45309}#pesan.info{background:#374151}#pesan.gagal{background:#7f1d1d}#pesan.ok{background:#065f46}
    #pesan button{margin:6px 6px 0 0}
    .so{font-size:20px;font-weight:900}
    .abu{color:#9ca3af;font-size:13px}
    .brg{display:flex;align-items:center;gap:8px;padding:6px 0;border-bottom:1px solid #374151}
    .brg img{width:52px;height:52px;object-fit:cover;border-radius:6px;background:#374151}
    .brg .q{font-size:24px;font-weight:900;margin-left:auto}
    .warn{background:#78350f;padding:6px 8px;border-radius:6px;margin:4px 0;font-weight:700;font-size:14px}
    .tombol{display:flex;gap:6px;margin-top:10px;flex-wrap:wrap}
    #manual{display:none;gap:6px;margin-top:8px}
    #manual input{flex:1;min-width:0}
</style>
</head>
<body>
<div class="bar">
    <select id="meja">
        <option value="">Meja…</option>
        @for($m = 1; $m <= $jumlahMeja; $m++)<option value="{{ $m }}">Meja {{ $m }}</option>@endfor
    </select>
    <select id="petugas" style="max-width:40vw">
        <option value="">Petugas…</option>
        @foreach($petugas as $p)<option value="{{ $p['id'] }}">{{ $p['nama'] }}</option>@endforeach
    </select>
    <button type="button" id="btn-kamera" class="biru">▶ Nyalakan kamera</button>
    <select id="pilih-kamera" style="display:none;max-width:42vw" title="HP dengan beberapa kamera belakang: pilih lensa utama"></select>
    <span id="fokus-wrap" style="display:none" class="abu">Fokus
        <button type="button" id="fokus-auto" class="kecil">Auto</button>
        <input type="range" id="fokus" style="width:110px;vertical-align:middle">
    </span>
    <span class="abu" id="info-kamera"></span>
    <span class="abu" id="nas">{{ $nas ? '' : '⚠ NAS belum tersambung — video ditahan di HP' }}</span>
    <a href="{{ route('pos.fulfillment.meja-packing') }}" class="abu" style="margin-left:auto">Layar laptop</a>
</div>

<div class="utama">
    <div class="kiri">
        <video id="pratinjau" autoplay muted playsinline></video>
        <div id="status">Tekan “Nyalakan kamera”<small>Lalu pilih meja &amp; petugas</small></div>
        <div id="antrean"></div>
    </div>
    <button type="button" id="btn-info" class="kecil">📋 Info pesanan</button>
    <div class="kanan">
        <div id="pesan"></div>
        <div id="kartu" style="display:none">
            <div class="so" id="k-so"></div>
            <div class="abu" id="k-kirim"></div>
            <div id="k-peringatan"></div>
            <div id="k-barang"></div>
            <div style="margin-top:6px"><span class="abu">💬 </span><span id="k-catatan"></span></div>
            <div><span class="abu">📝 </span><span id="k-instruksi"></span></div>
        </div>
        <div id="kosong" class="abu" style="padding:12px 0">Dekatkan resi ke kamera (atau scan) untuk mulai merekam. Jauhkan, lalu setelah resi ditempel dekatkan lagi = selesai.</div>
        <div class="tombol">
            <button type="button" id="btn-selesai" class="hijau" style="display:none">✓ Selesai</button>
            <button type="button" id="btn-salah" class="kecil" style="display:none">✕ Salah scan</button>
            <button type="button" id="btn-ketik" class="kecil">⌨ Ketik manual</button>
            <button type="button" id="btn-baca" class="kecil">📷 Baca resi</button>
            <button type="button" id="btn-muat" class="kecil">⟳ Muat ulang</button>
        </div>
        <form id="manual"><input id="kode-manual" placeholder="Resi / nomor pesanan" autocomplete="off"><button class="biru">Kirim</button></form>
    </div>
</div>

<script>
(function () {
    const URL_KEADAAN = @json(route('pos.fulfillment.meja-packing.keadaan'));
    const URL_SCAN    = @json(route('pos.fulfillment.meja-packing.scan'));
    const URL_SELESAI = @json(route('pos.fulfillment.meja-packing.selesai'));
    const URL_DASAR   = @json(url('/erp/pos/fulfillment/meja-packing')) + '/';
    const CSRF = document.querySelector('meta[name="csrf-token"]').content;
    // Video direkam 720p/15 fps: HP lama tak kuat 1080p lewat kanvas (uji 2 Des: 4–7 fps). Kamera tetap
    // dibuka 1080p supaya barcode resi kecil masih terbaca.
    const FPS = 15, BITRATE = 2000000, POTONG_MS = 4000, SISI_REKAM = 1280;
    const $ = id => document.getElementById(id);
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const simpan = (k, v) => { try { localStorage.setItem(k, v); } catch (e) {} };
    const ambil = k => { try { return localStorage.getItem(k); } catch (e) { return null; } };
    const tidur = ms => new Promise(r => setTimeout(r, ms));

    // ---- Jam server (stempel waktu di video memakai jam server, bukan jam HP) ----
    let selisihJam = @json(now()->getTimestampMs()) - Date.now();
    let tzMenit = @json(now()->utcOffset());
    function jamServer(d) {
        if (d && d.jam) selisihJam = d.jam - Date.now();
        if (d && d.tz_menit !== undefined) tzMenit = d.tz_menit;
    }
    function teksJam() {
        const t = new Date(Date.now() + selisihJam + tzMenit * 60000);
        const p = n => String(n).padStart(2, '0');
        return t.getUTCFullYear() + '-' + p(t.getUTCMonth() + 1) + '-' + p(t.getUTCDate()) + ' ' + p(t.getUTCHours()) + ':' + p(t.getUTCMinutes()) + ':' + p(t.getUTCSeconds());
    }

    // ---- Suara: petugas bekerja di lantai, layar HP menghadap ke atas ----
    let audioCtx = null;
    function bunyi(jenis) {
        try {
            audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)();
            const nada = {ok: [1200, .12], selesai: [900, .25], gagal: [300, .6]}[jenis] || [600, .2];
            const o = audioCtx.createOscillator(), g = audioCtx.createGain();
            o.type = jenis === 'gagal' ? 'square' : 'sine'; o.frequency.value = nada[0];
            o.connect(g); g.connect(audioCtx.destination); g.gain.value = .2;
            o.start(); o.stop(audioCtx.currentTime + nada[1]);
        } catch (e) {}
    }
    function bicara(teks) {
        try {
            speechSynthesis.cancel();
            const u = new SpeechSynthesisUtterance(teks); u.lang = 'id-ID'; u.rate = 1.05;
            speechSynthesis.speak(u);
        } catch (e) {}
    }

    // ---- Panel info: tampil/sembunyi, diingat di HP ----
    const panel = document.querySelector('.kanan');
    if (ambil('packing.kamera.info') === '0') panel.classList.add('tutup');
    $('btn-info').addEventListener('click', () => {
        panel.classList.toggle('tutup');
        simpan('packing.kamera.info', panel.classList.contains('tutup') ? '0' : '1');
    });

    // ---- Pilihan meja & petugas tersimpan di HP ----
    $('meja').value = ambil('packing.meja') || '';
    $('petugas').value = ambil('packing.karyawan') || '';
    $('meja').addEventListener('change', e => { simpan('packing.meja', e.target.value); muat(); });
    $('petugas').addEventListener('change', e => simpan('packing.karyawan', e.target.value));
    const meja = () => parseInt($('meja').value, 10) || null;

    // ---- Kamera ----
    // HP dengan beberapa kamera belakang (mis. Xperia: utama, ultra-wide, tele) — browser bisa memilih
    // lensa tanpa autofokus. Lensa dipilih sendiri & diingat; fokus bisa auto atau digeser manual.
    let streamKamera = null, kunciLayar = null, trackKamera = null;
    // Track kamera bisa mati diam-diam saat aplikasi ke latar belakang / layar terkunci (7 Des:
    // pratinjau beku, status tetap "SIAP", resi tak pernah terbaca). Jadi selalu cek readyState.
    const kameraHidup = () => !!(streamKamera && trackKamera && trackKamera.readyState === 'live');
    function kameraPutus() {
        $('btn-kamera').style.display = '';
        perbaruiStatus();
        if (document.visibilityState === 'visible') setTimeout(() => { if (!kameraHidup()) nyalakanKamera(true); }, 500);
    }
    // Lepas kamera (aplikasi ditinggal / ditutup) supaya pembukaan berikutnya tidak berebut kamera
    // dengan sisa halaman lama — penyebab "kamera macet saat aplikasi dibuka lagi" (7 Des, A07).
    function lepasKamera() {
        if (streamKamera) streamKamera.getTracks().forEach(t => t.stop());
    }
    let menyalakan = false;
    // paksa = dinyalakan ulang otomatis (macet/putus), boleh walau sedang merekam: perekam menggambar
    // dari elemen <video>, jadi cukup sumbernya yang diganti.
    async function nyalakanKamera(paksa) {
        if (paksa !== true && rekam) { tampilPesan('Kamera tidak bisa diganti saat merekam. Selesaikan paket dulu.', 'gagal'); return; }
        if (menyalakan) return;
        menyalakan = true;
        try {
            audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)();
            // SENGAJA tanpa requestFullscreen (7 Des): layar penuh menyembunyikan tombol Back/Home
            // Samsung A07 sehingga aplikasi sulit ditutup. Orientasi landscape cukup dari manifest.
            if (screen.orientation && screen.orientation.lock) screen.orientation.lock('landscape').catch(() => {});
            if (streamKamera) streamKamera.getTracks().forEach(t => t.stop());
            const id = ambil('packing.kamera.id');
            const dasar = {width: {ideal: 1920}, height: {ideal: 1080}, frameRate: {ideal: FPS}};
            const minta = async (c) => {
                // Kamera masih dipegang sisa halaman lama → NotReadableError; tunggu sebentar & coba lagi.
                for (let i = 0; ; i++) {
                    try { return await navigator.mediaDevices.getUserMedia(c); }
                    catch (e) { if (e.name !== 'NotReadableError' || i >= 3) throw e; await tidur(1500); }
                }
            };
            try {
                streamKamera = await minta({audio: false,
                    video: Object.assign(id ? {deviceId: {exact: id}} : {facingMode: {ideal: 'environment'}}, dasar)});
            } catch (e) {
                if (!id || e.name === 'NotReadableError' || e.name === 'NotAllowedError') throw e;
                simpan('packing.kamera.id', '');   // kamera tersimpan tak ada lagi → pakai bawaan
                streamKamera = await navigator.mediaDevices.getUserMedia({audio: false, video: Object.assign({facingMode: {ideal: 'environment'}}, dasar)});
            }
            trackKamera = streamKamera.getVideoTracks()[0];
            trackKamera.addEventListener('ended', kameraPutus);
            $('pratinjau').srcObject = streamKamera;
            await $('pratinjau').play().catch(() => {});
            $('btn-kamera').style.display = 'none';
            await daftarKamera();
            await aturFokus();
            infoKamera();
            await pegangLayar();
            if (paksa !== true) bicara('Kamera siap.');
            beku.waktu = -1; beku.n = 0;
            perbaruiStatus();
        } catch (e) {
            tampilPesan('Kamera gagal dinyalakan: ' + e.message + (e.name === 'NotReadableError'
                ? '. Kamera sedang dipakai aplikasi lain — tutup aplikasi kamera lain lalu tekan “Nyalakan kamera”.'
                : '. Pastikan izin kamera diberikan.'), 'gagal');
            $('btn-kamera').style.display = '';
            bunyi('gagal');
        } finally {
            menyalakan = false;
        }
    }
    // Penjaga kamera beku: track bisa tetap "live" tapi gambarnya berhenti (Chrome membisukan kamera
    // saat di latar belakang dan kadang tak pulih). Bila waktu video tak bergerak ±6 dtk → nyalakan ulang.
    const beku = {waktu: -1, n: 0};
    setInterval(() => {
        if (document.visibilityState !== 'visible' || !kameraHidup() || menyalakan) { beku.n = 0; return; }
        const t = $('pratinjau').currentTime;
        beku.n = (t === beku.waktu || trackKamera.muted) ? beku.n + 1 : 0;
        beku.waktu = t;
        if (beku.n >= 3) { beku.n = 0; tampilPesan('Kamera macet — dinyalakan ulang otomatis.', 'info'); nyalakanKamera(true); }
    }, 2000);
    async function daftarKamera() {
        const sel = $('pilih-kamera');
        const semua = (await navigator.mediaDevices.enumerateDevices()).filter(d => d.kind === 'videoinput');
        if (semua.length < 2) { sel.style.display = 'none'; return; }
        const aktif = trackKamera.getSettings().deviceId;
        const belakang = d => /back|rear|belakang|environment/i.test(d.label);
        semua.sort((a, b) => belakang(b) - belakang(a));
        sel.innerHTML = semua.map((d, i) => '<option value="' + esc(d.deviceId) + '"' + (d.deviceId === aktif ? ' selected' : '') + '>'
            + esc('Kamera ' + (i + 1) + (d.label ? ' — ' + d.label : '')) + '</option>').join('');
        sel.style.display = '';
    }
    // Ganti lensa = fokus kembali Auto: jarak fokus manual tiap lensa berbeda (3 Des: nilai lama bikin semua lensa blur).
    $('pilih-kamera').addEventListener('change', e => { simpan('packing.kamera.id', e.target.value); simpan('packing.kamera.fokus', ''); nyalakanKamera(); });
    function modeAuto() {
        const mode = (trackKamera && trackKamera.getCapabilities && trackKamera.getCapabilities().focusMode) || [];
        return mode.includes('continuous') ? 'continuous' : (mode.includes('single-shot') ? 'single-shot' : null);
    }

    async function aturFokus() {
        const caps = trackKamera.getCapabilities ? trackKamera.getCapabilities() : {};
        const mode = caps.focusMode || [];
        const geser = $('fokus');
        const manualTersimpan = ambil('packing.kamera.fokus');
        if (caps.focusDistance && mode.includes('manual')) {
            geser.min = caps.focusDistance.min; geser.max = caps.focusDistance.max; geser.step = caps.focusDistance.step || 0.01;
            $('fokus-wrap').style.display = '';
        } else {
            $('fokus-wrap').style.display = 'none';
        }
        if (manualTersimpan !== null && manualTersimpan !== '' && $('fokus-wrap').style.display === '') {
            geser.value = manualTersimpan;
            await trackKamera.applyConstraints({advanced: [{focusMode: 'manual', focusDistance: parseFloat(manualTersimpan)}]}).catch(() => {});
        } else if (modeAuto()) {
            await trackKamera.applyConstraints({advanced: [{focusMode: modeAuto()}]}).catch(() => {});
        }
    }
    $('fokus').addEventListener('input', async e => {
        simpan('packing.kamera.fokus', e.target.value);
        if (trackKamera) await trackKamera.applyConstraints({advanced: [{focusMode: 'manual', focusDistance: parseFloat(e.target.value)}]}).catch(() => {});
        infoKamera();
    });
    $('fokus-auto').addEventListener('click', async () => {
        simpan('packing.kamera.fokus', '');
        if (trackKamera && modeAuto()) await trackKamera.applyConstraints({advanced: [{focusMode: modeAuto()}]}).catch(() => {});
        infoKamera();
    });
    function infoKamera() {
        if (!trackKamera) return;
        const st = trackKamera.getSettings();
        const lensa = String(trackKamera.label || '').replace(/^camera2\s*/i, 'kamera ').replace(/,?\s*facing\s*/i, ' ').trim();
        $('info-kamera').textContent = (lensa ? lensa + ' · ' : '') + (st.width || '?') + '×' + (st.height || '?') + (st.focusMode ? ' · fokus ' + st.focusMode : '');
    }

    async function pegangLayar() {
        try { if ('wakeLock' in navigator) kunciLayar = await navigator.wakeLock.request('screen'); } catch (e) {}
    }
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState !== 'visible') {
            // Ditinggal ke latar belakang: lepas kamera (kecuali sedang merekam) supaya tak beku/berebut.
            if (!rekam) lepasKamera();
            return;
        }
        pegangLayar(); muat();
        // Kamera pernah dinyalakan tapi kini mati (dilepas / diputus HP) → nyalakan lagi sendiri.
        if (streamKamera && !kameraHidup()) nyalakanKamera(true);
    });
    window.addEventListener('pagehide', lepasKamera);
    window.addEventListener('pageshow', e => { if (e.persisted && streamKamera && !kameraHidup()) nyalakanKamera(true); });
    $('btn-kamera').addEventListener('click', nyalakanKamera);

    // ---- Perekam: gambar kamera + stempel waktu digambar ke kanvas, kanvas yang direkam ----
    let rekam = null;              // {id, recorder, seq, timer, mulai}
    const sudahDirekam = new Set();
    function pilihMime() {
        // H.264 dulu (dikodekan chip HP, ringan); VP9 dikodekan prosesor → HP lama tersendat (uji 2 Des: hanya ±7 fps).
        const calon = ['video/mp4;codecs=avc1', 'video/mp4', 'video/webm;codecs=h264', 'video/webm;codecs=vp8', 'video/webm;codecs=vp9', 'video/webm'];
        return calon.find(m => window.MediaRecorder && MediaRecorder.isTypeSupported(m)) || '';
    }
    function mulaiRekam(id) {
        if (rekam && rekam.id === id) return;
        if (rekam) hentikanRekam();
        if (!streamKamera) { bicara('Kamera belum nyala. Video tidak direkam.'); return; }
        const v = $('pratinjau');
        const sw = v.videoWidth || 1280, sh = v.videoHeight || 720;
        const skala = Math.min(1, SISI_REKAM / Math.max(sw, sh));
        const w = Math.round(sw * skala / 2) * 2, h = Math.round(sh * skala / 2) * 2;
        const kanvas = document.createElement('canvas'); kanvas.width = w; kanvas.height = h;
        const ctx = kanvas.getContext('2d');
        const ukuran = Math.round(Math.min(w, h) * 0.05);
        let bingkai = 0;
        const gambar = () => {
            bingkai++;
            ctx.drawImage(v, 0, 0, w, h);
            const t = teksJam();
            ctx.font = 'bold ' + ukuran + 'px monospace';
            const lebar = ctx.measureText(t).width;
            ctx.fillStyle = 'rgba(0,0,0,.55)'; ctx.fillRect(0, 0, lebar + ukuran, ukuran * 1.6);
            ctx.fillStyle = '#fff'; ctx.fillText(t, ukuran / 2, ukuran * 1.15);
        };
        gambar();
        const mime = pilihMime();
        let recorder;
        try {
            recorder = new MediaRecorder(kanvas.captureStream(FPS), mime ? {mimeType: mime, videoBitsPerSecond: BITRATE} : {videoBitsPerSecond: BITRATE});
        } catch (e) { tampilPesan('Perekam video tidak didukung HP ini: ' + e.message, 'gagal'); return; }
        const r = {id, recorder, seq: 0, mime: recorder.mimeType || mime || 'video/webm', mulai: Date.now(), timer: setInterval(gambar, 1000 / FPS), bingkai: () => bingkai};
        recorder.ondataavailable = ev => { if (ev.data && ev.data.size) { antre.push({id: r.id, seq: r.seq++, blob: ev.data, mime: r.mime}); kirimAntrean(); } };
        recorder.onstop = () => { clearInterval(r.timer); antre.push({id: r.id, tutup: true, total: () => r.seq}); kirimAntrean(); };
        recorder.start(POTONG_MS);
        sudahDirekam.add(id);
        rekam = r;
        perbaruiStatus();
    }
    // Aba-aba ditunda (4 Des, uji A07): saat scan, kamera langsung merekam tapi suara "Mulai" baru
    // berbunyi setelah JEDA_MULAI_MS → petugas masih menahan resi di depan kamera, awal video jelas.
    // Saat selesai, kamera tetap merekam EKOR_MS lagi (paket + resi tertempel) baru "Selesai".
    const JEDA_MULAI_MS = 2500, EKOR_MS = 3000;
    function tutupNanti(lalu) {
        if (!rekam) { lalu(); return; }
        const r = rekam;
        if (r.ekor) return;
        r.ekor = true;
        r.timerEkor = setTimeout(() => { if (rekam === r) hentikanRekam(); lalu(); }, EKOR_MS);
        perbaruiStatus();
    }
    function hentikanRekam() {
        if (!rekam) return;
        clearTimeout(rekam.timerEkor);
        try { rekam.recorder.state !== 'inactive' && rekam.recorder.stop(); } catch (e) { clearInterval(rekam.timer); }
        rekam = null;
        perbaruiStatus();
    }

    // ---- Antrean unggah: berurutan, ditahan & dicoba ulang bila WiFi/NAS putus ----
    const antre = [];
    let mengirim = false, gagalBeruntun = 0;
    function buangId(id) { for (let i = antre.length - 1; i >= 0; i--) if (antre[i].id === id) antre.splice(i, 1); }
    async function kirimAntrean() {
        if (mengirim) return;
        mengirim = true;
        while (antre.length) {
            const it = antre[0];
            tampilAntrean();
            try {
                let r;
                if (it.tutup) {
                    r = await fetch(URL_DASAR + it.id + '/video/tutup', {method: 'POST',
                        headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF},
                        body: JSON.stringify({total: it.total()})});
                } else {
                    r = await fetch(URL_DASAR + it.id + '/video?seq=' + it.seq + '&mime=' + encodeURIComponent(it.mime), {method: 'POST',
                        headers: {'Content-Type': 'application/octet-stream', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF}, body: it.blob});
                }
                if (r.status === 401 || r.status === 419) tandaiSesiHabis();   // potongan tetap ditahan & dicoba ulang
                if (r.status === 410 || r.status === 404) { buangId(it.id); gagalBeruntun = 0; continue; }
                if (r.status === 409) {
                    const j = await r.json().catch(() => ({}));
                    if (!(j.diterima > it.seq)) { buangId(it.id); continue; }   // potongan awal hilang — video terputus
                } else if (!r.ok) {
                    throw new Error('HTTP ' + r.status);
                }
                antre.shift();
                gagalBeruntun = 0;
            } catch (e) {
                gagalBeruntun++;
                tampilAntrean();
                await tidur(Math.min(30000, 2000 * gagalBeruntun));
            }
        }
        mengirim = false;
        tampilAntrean();
    }
    function tampilAntrean() {
        const n = antre.filter(x => !x.tutup).length;
        $('antrean').textContent = n ? ('⬆ ' + n + ' potongan menunggu' + (gagalBeruntun ? ' (koneksi/NAS bermasalah, dicoba ulang)' : '')) : '';
    }
    window.addEventListener('beforeunload', e => { if (antre.length || rekam) { e.preventDefault(); e.returnValue = ''; } });

    // ---- Tampilan ----
    let berjalan = null;
    function tampilPesan(teks, jenis, tombol) {
        const el = $('pesan');
        if (!teks) { el.style.display = 'none'; return; }
        el.className = jenis || 'info'; el.style.display = 'block';
        el.innerHTML = '<div>' + esc(teks) + '</div>' + (tombol || '');
    }
    function perbaruiStatus() {
        const s = $('status');
        if (sesiHabis) { s.className = 'rekam'; s.innerHTML = 'SESI LOGIN HABIS<small>Scan tidak terkirim — ketuk “Login ulang”</small>'; return; }
        if (!kameraHidup()) {
            s.className = '';
            s.innerHTML = streamKamera ? 'Kamera mati<small>Tekan “Nyalakan kamera” lagi</small>' : 'Tekan “Nyalakan kamera”<small>Lalu pilih meja &amp; petugas</small>';
            return;
        }
        if (rekam && rekam.ekor) {
            s.className = 'rekam';
            s.innerHTML = '■ MENUTUP VIDEO…<small>Tahan paket di depan kamera sampai terdengar “Selesai”</small>';
        } else if (rekam) {
            const d = Math.floor((Date.now() - rekam.mulai) / 1000);
            s.className = 'rekam';
            const fps = d > 0 ? Math.round(rekam.bingkai() / d) : 0;
            const kodek = (rekam.mime.match(/codecs=([\w.]+)/) || [, rekam.mime.split('/')[1]])[1];
            s.innerHTML = '● MEREKAM ' + Math.floor(d / 60) + ':' + String(d % 60).padStart(2, '0')
                + ' <span style="font-size:12px;font-weight:400">' + esc(kodek) + ' · ' + fps + ' fps</span>'
                + '<small>' + (Date.now() - rekam.mulai < JEDA_MULAI_MS ? 'Tahan resi di depan kamera…'
                    : esc(berjalan ? (berjalan.so + (berjalan.resi ? ' · ' + berjalan.resi : '')) : '') + ' — scan resi yang sama lagi bila selesai') + '</small>';
        } else {
            s.className = 'siap';
            s.innerHTML = 'SIAP — scan resi<small>' + esc(!meja() ? 'Pilih meja dulu' : (!$('petugas').value ? 'Pilih petugas dulu' : 'Meja ' + meja())) + '</small>';
        }
    }
    function tampil(d) {
        jamServer(d);
        const b = d.berjalan;
        berjalan = b;
        $('kartu').style.display = b ? 'block' : 'none';
        $('kosong').style.display = b ? 'none' : 'block';
        $('btn-selesai').style.display = b ? '' : 'none';
        $('btn-salah').style.display = b ? '' : 'none';
        if (b) {
            $('k-so').textContent = b.so || '-';
            $('k-kirim').textContent = [b.pelanggan, b.kurir, b.resi ? 'Resi ' + b.resi : ''].filter(Boolean).join(' · ');
            $('k-peringatan').innerHTML = (b.peringatan || []).map(p => '<div class="warn">⚠ ' + esc(p) + '</div>').join('');
            $('k-barang').innerHTML = (b.barang || []).map(x => '<div class="brg">' + (x.gambar ? '<img src="' + esc(x.gambar) + '" alt="">' : '<img alt="">')
                + '<div><div style="font-weight:700">' + esc(x.nama) + '</div><div class="abu">' + esc(x.sku || '') + '</div></div><div class="q">×' + esc(x.qty) + '</div></div>').join('')
                || '<div class="abu">Tidak ada barang fisik.</div>';
            $('k-catatan').textContent = b.catatan || '—';
            $('k-instruksi').textContent = b.instruksi || '—';
        }
        // Sinkron dengan server (mis. paket dimulai/ditutup dari laptop di meja yang sama).
        if (rekam && !rekam.ekor && (!b || b.id !== rekam.id)) hentikanRekam();
        if (b && !rekam && streamKamera && !sudahDirekam.has(b.id) && !b.video_potong) mulaiRekam(b.id);
        perbaruiStatus();
    }

    // Sesi login habis (HP lama di latar belakang > SESSION_LIFETIME): dulu 401 diabaikan diam-diam,
    // layar tetap "SIAP" padahal tak ada yang tercatat. Sekarang diumumkan + muat ulang ke login.
    var sesiHabis = false;   // var: perbaruiStatus() bisa terpanggil sebelum baris ini
    function tandaiSesiHabis() {
        if (sesiHabis) return;
        sesiHabis = true;
        tampilPesan('Sesi login habis — scan tidak tercatat. Login ulang dulu (centang “Ingat saya”).', 'blokir',
            '<button type="button" data-login="1" class="hijau">Login ulang</button>');
        bunyi('gagal'); bicara('Sesi login habis. Login ulang dulu.');
        perbaruiStatus();
        // Tak ada video yang menunggu → langsung ke halaman login (kembali ke sini setelah login).
        setTimeout(() => { if (!rekam && !antre.length) location.reload(); }, 4000);
    }
    async function kirim(url, data) {
        const r = await fetch(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF},
            body: JSON.stringify(Object.assign({meja: meja()}, data))});
        const j = await r.json().catch(() => ({}));
        if (r.status === 401 || r.status === 419) { tandaiSesiHabis(); throw new Error('Sesi login habis — login ulang dulu.'); }
        if (!r.ok) throw new Error(j.message || ('Gagal (' + r.status + ')'));
        return j;
    }
    async function muat() {
        if (!meja()) return;
        try {
            const r = await fetch(URL_KEADAAN + '?meja=' + meja(), {headers: {'Accept': 'application/json'}});
            if (r.status === 401 || r.status === 419) { tandaiSesiHabis(); return; }
            if (r.ok) tampil(await r.json());
        } catch (e) {}
    }

    // ---- Scan ----
    let sibuk = false, tunda = null;   // tunda = konfirmasi "sudah pernah dipacking": scan ulang = tetap packing
    async function scan(data, dariKamera) {
        if (sibuk) return;
        if (!meja()) { tampilPesan('Pilih meja dulu.', 'gagal'); bunyi('gagal'); bicara('Pilih meja dulu.'); return; }
        const petugas = $('petugas').value;
        if (!petugas) { tampilPesan('Pilih nama petugas dulu.', 'gagal'); bunyi('gagal'); bicara('Pilih nama petugas dulu.'); return; }
        if (data.kode && tunda && tunda.kode === data.kode && Date.now() < tunda.sampai) data = {so_id: tunda.so_id, ulang: true};
        tunda = null;
        sibuk = true;
        try {
            const j = await kirim(URL_SCAN, Object.assign({karyawan_id: parseInt(petugas, 10)}, data));
            let tombol = '';
            if (j.tingkat === 'ok') {
                if (j.berjalan) mulaiRekam(j.berjalan.id);
                tampilPesan(j.pesan, 'ok');
                const n = j.berjalan ? (j.berjalan.barang || []).length : 0;
                setTimeout(() => { bunyi('ok'); bicara('Mulai. ' + (n ? n + ' jenis barang.' : '')); }, rekam ? JEDA_MULAI_MS : 0);
            } else if (j.tingkat === 'selesai') {
                tampilPesan(j.pesan, 'ok');
                tutupNanti(() => { bunyi('selesai'); bicara('Selesai.'); });
            } else if (j.tingkat === 'konfirmasi') {
                tunda = {kode: data.kode, so_id: j.so_id, sampai: Date.now() + 30000};
                tombol = '<button type="button" data-ulang="' + j.so_id + '" class="hijau">Tetap packing</button><button type="button" data-tutup="1">Batal</button>';
                tampilPesan(j.pesan, 'konfirmasi', tombol); bunyi('gagal');
                bicara('Perhatian. ' + j.pesan + ' Scan sekali lagi untuk tetap packing.');
            } else if (j.tingkat === 'blokir') {
                tampilPesan(j.pesan, 'blokir'); bunyi('gagal'); setTimeout(() => bunyi('gagal'), 700);
                bicara('Stop. Pesanan dibatalkan. Jangan dikirim.');
            } else if (j.tingkat === 'kandidat') {
                tombol = j.kandidat.map(k => '<button type="button" data-so="' + k.id + '">' + esc(k.order_number) + '</button>').join('');
                tampilPesan(j.pesan, 'info', tombol); bunyi('gagal'); bicara('Pilih pesanannya di layar.');
            } else if (dariKamera) {
                // Label kurir punya beberapa barcode lain (QR, kode sortir) — dari kamera cukup dicatat & diabaikan.
                kodeAsing.add(data.kode);
                tampilPesan(j.pesan, 'info');
            } else {
                tampilPesan(j.pesan, 'gagal'); bunyi('gagal'); bicara('Resi tidak dikenal.');
            }
            if (j.riwayat) tampil(j);
        } catch (e) { tampilPesan(e.message, 'gagal'); bunyi('gagal'); bicara('Gagal. Periksa koneksi.'); }
        sibuk = false;
    }

    // Scanner Bluetooth = keyboard: kumpulkan ketikan cepat sampai Enter (tanpa kolom teks
    // supaya keyboard layar HP tidak muncul).
    let buf = '', terakhir = 0;
    document.addEventListener('keydown', e => {
        if (e.target.closest && e.target.closest('input, select, textarea')) return;
        const kini = Date.now();
        if (kini - terakhir > 1000) buf = '';
        terakhir = kini;
        if (e.key === 'Enter') {
            const kode = buf.trim(); buf = '';
            if (kode.length >= 3) { e.preventDefault(); scan({kode}); }
        } else if (e.key && e.key.length === 1) {
            buf += e.key;
        }
    });

    // ---- Baca resi lewat kamera HP (BarcodeDetector bawaan Chrome Android) ----
    // Resi didekatkan ke kamera = sama dengan scan. Supaya tidak terbaca berulang selama resi masih
    // di depan kamera: semua barcode yang terlihat bersama (resi, no. pesanan, QR di label yang sama)
    // jadi satu kelompok; kelompok itu baru bisa memicu lagi setelah hilang dari kamera ≥ 3 detik.
    // Jadi: dekatkan resi → mulai; jauhkan; selesai packing → dekatkan lagi → selesai.
    const kodeAsing = new Set();
    let pembaca = null, kelompok = null, kandidatKode = null, membaca = false;
    const HILANG_MS = 3000, JEDA_MIN_MS = 5000;
    function bacaKameraNyala() { return ambil('packing.kamera.baca') !== '0'; }
    function tampilTombolBaca() {
        const b = $('btn-baca');
        if (!pembaca) { b.textContent = '📷 Baca resi: tidak didukung'; b.disabled = true; return; }
        b.textContent = bacaKameraNyala() ? '📷 Baca resi: NYALA' : '📷 Baca resi: mati';
        b.className = 'kecil' + (bacaKameraNyala() ? ' hijau' : '');
    }
    async function siapkanPembaca() {
        if (!('BarcodeDetector' in window)) { tampilTombolBaca(); return; }
        try {
            const ada = await BarcodeDetector.getSupportedFormats();
            const mau = ['code_128', 'code_39', 'code_93', 'codabar', 'ean_13', 'qr_code', 'data_matrix', 'pdf417'].filter(f => ada.includes(f));
            if (mau.length) pembaca = new BarcodeDetector({formats: mau});
        } catch (e) {}
        tampilTombolBaca();
    }
    function pilihKode(daftar) {
        // Utamakan barcode garis (resi) yang paling panjang; QR hanya bila tak ada yang lain.
        const garis = daftar.filter(d => d.format !== 'qr_code');
        const urut = (garis.length ? garis : daftar).slice().sort((a, b) => b.rawValue.length - a.rawValue.length);
        return urut.length ? urut[0].rawValue : null;
    }
    async function bacaSekali() {
        const v = $('pratinjau');
        if (!pembaca || !kameraHidup() || sesiHabis || !bacaKameraNyala() || sibuk || v.readyState < 2) return;
        let hasil;
        try { hasil = await pembaca.detect(v); } catch (e) { return; }
        const kini = Date.now();
        const kode = hasil.map(h => ({format: h.format, rawValue: String(h.rawValue || '').trim()})).filter(h => h.rawValue.length >= 6);
        if (!kode.length) { kandidatKode = null; return; }
        const nilai = kode.map(k => k.rawValue);
        // Kelompok yang terakhir memicu masih terlihat (atau baru saja) → perbarui, jangan memicu.
        if (kelompok && kini - kelompok.terlihat < HILANG_MS && nilai.some(n => kelompok.kode.has(n))) {
            nilai.forEach(n => kelompok.kode.add(n));
            kelompok.terlihat = kini;
            return;
        }
        const segar = kode.filter(k => !kodeAsing.has(k.rawValue));
        const pilih = pilihKode(segar);
        if (!pilih) return;
        // Kelompok lama muncul lagi setelah hilang: boleh memicu (scan kedua) asal jeda minimal lewat.
        if (kelompok && kelompok.kode.has(pilih) && kini - kelompok.dipicu < JEDA_MIN_MS) return;
        // Harus terbaca sama di 2 bingkai berturut-turut supaya tidak salah baca.
        if (kandidatKode !== pilih) { kandidatKode = pilih; return; }
        kandidatKode = null;
        kelompok = {kode: new Set(nilai), terlihat: kini, dipicu: kini};
        await scan({kode: pilih}, true);
    }
    async function putaranBaca() {
        if (!membaca) {
            membaca = true;
            try { await bacaSekali(); } catch (e) {}
            membaca = false;
        }
        setTimeout(putaranBaca, rekam ? 800 : 250);   // saat merekam cukup jarang (hanya menunggu scan selesai)
    }
    $('btn-baca').addEventListener('click', () => {
        if (!pembaca) return;
        simpan('packing.kamera.baca', bacaKameraNyala() ? '0' : '1');
        tampilTombolBaca();
    });
    siapkanPembaca().then(putaranBaca);

    $('pesan').addEventListener('click', e => {
        const t = e.target.closest('button'); if (!t) return;
        if (t.dataset.ulang) scan({so_id: parseInt(t.dataset.ulang, 10), ulang: true});
        else if (t.dataset.so) scan({so_id: parseInt(t.dataset.so, 10)});
        else if (t.dataset.login) location.reload();
        else { tunda = null; tampilPesan(null); }
    });
    $('btn-selesai').addEventListener('click', async () => {
        try { const j = await kirim(URL_SELESAI, {}); tampilPesan(j.pesan, 'ok'); tutupNanti(() => { bunyi('selesai'); bicara('Selesai.'); }); tampil(j); }
        catch (e) { tampilPesan(e.message, 'gagal'); }
    });
    $('btn-salah').addEventListener('click', async () => {
        if (!berjalan || !confirm('Batalkan catatan ' + berjalan.so + '? Videonya ikut dibuang.')) return;
        try {
            const id = berjalan.id;
            if (rekam && rekam.id === id) hentikanRekam();
            const j = await kirim(URL_DASAR + id + '/batal', {});
            buangId(id);
            tampilPesan(j.pesan, 'info'); tampil(j);
        } catch (e) { tampilPesan(e.message, 'gagal'); }
    });
    // Muat ulang halaman tanpa perlu keluar aplikasi (mis. setelah login habis / kamera macet).
    $('btn-muat').addEventListener('click', () => {
        if (rekam || antre.length) { tampilPesan('Tunggu paket selesai & video terkirim dulu, baru muat ulang.', 'gagal'); return; }
        location.reload();
    });
    $('btn-ketik').addEventListener('click', () => { const f = $('manual'); f.style.display = f.style.display === 'flex' ? 'none' : 'flex'; if (f.style.display === 'flex') $('kode-manual').focus(); });
    $('manual').addEventListener('submit', e => {
        e.preventDefault();
        const kode = $('kode-manual').value.trim(); $('kode-manual').value = '';
        $('kode-manual').blur(); $('manual').style.display = 'none';
        if (kode) scan({kode});
    });

    setInterval(() => { if (rekam) perbaruiStatus(); }, 1000);
    setInterval(muat, 5000);
    muat();

    // PWA "Kamera Packing": SW sendiri ber-handler fetch (syarat Chrome Android menawarkan "Instal aplikasi").
    if ('serviceWorker' in navigator) navigator.serviceWorker.register('/packing-sw.js', {scope: '/erp/pos/fulfillment/meja-packing/'}).catch(() => {});
})();
</script>
</body>
</html>

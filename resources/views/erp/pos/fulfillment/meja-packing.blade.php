@extends('layouts.erp')

@section('content')
<div class="max-w-5xl mx-auto" id="mp-app">
    <div class="flex items-start justify-between gap-3 flex-wrap mb-3">
        <div>
            <h1 class="text-lg font-semibold">📦 Meja Packing</h1>
            <p class="text-xs text-gray-500">Scan barcode resi (atau nomor pesanan) <b>sebelum</b> mulai packing, lalu scan <b>resi yang sama sekali lagi</b> setelah resi ditempel = selesai. Scan paket lain juga menutup paket sebelumnya.
                <a href="{{ route('pos.fulfillment.meja-packing.kamera') }}" class="text-indigo-600 font-semibold hover:underline">📱 Buka layar HP kamera (rekam video)</a></p>
        </div>
        <div class="flex items-center gap-2 flex-wrap">
            <div class="flex rounded-lg border border-gray-300 overflow-hidden" id="mp-meja">
                @for($m = 1; $m <= $jumlahMeja; $m++)
                    <button type="button" data-meja="{{ $m }}" class="px-3 py-1.5 text-sm font-bold bg-white text-gray-600">Meja {{ $m }}</button>
                @endfor
            </div>
            <select id="mp-petugas" class="border border-gray-300 rounded-lg text-sm px-2 py-1.5">
                <option value="">— Pilih petugas —</option>
                @foreach($petugas as $p)
                    <option value="{{ $p['id'] }}">{{ $p['nama'] }}{{ $p['packing'] ? '' : ' (lain)' }}</option>
                @endforeach
            </select>
        </div>
    </div>

    <form id="mp-form" class="mb-3" autocomplete="off">
        <input id="mp-kode" type="text" inputmode="text" placeholder="Scan resi / nomor pesanan di sini…"
               class="w-full text-xl font-mono px-4 py-3 rounded-xl border-2 border-indigo-400 focus:border-indigo-600 focus:outline-none">
    </form>

    <div id="mp-pesan" class="hidden mb-3 rounded-xl px-4 py-3 text-sm font-semibold"></div>

    <div id="mp-kartu" class="hidden bg-white rounded-xl border border-emerald-300 shadow-sm mb-4 overflow-hidden">
        <div class="bg-emerald-600 text-white px-4 py-2.5 flex items-center gap-3 flex-wrap">
            <span class="text-lg font-black" id="mp-so"></span>
            <span class="text-sm opacity-90" id="mp-kurir"></span>
            <span class="text-sm font-mono opacity-90" id="mp-resi"></span>
            <span class="ml-auto text-2xl font-black tabular-nums" id="mp-timer">0:00</span>
        </div>
        <div class="p-4">
            <div class="text-base font-bold text-gray-800 mb-2" id="mp-pelanggan"></div>
            <div id="mp-peringatan" class="space-y-1 mb-2"></div>
            <div id="mp-barang" class="divide-y divide-gray-100 border border-gray-200 rounded-lg mb-3"></div>
            <div class="grid sm:grid-cols-2 gap-3 text-[13px]">
                <div><div class="text-gray-400 font-semibold">💬 Catatan Pembeli</div><div class="whitespace-pre-line break-words text-gray-700" id="mp-catatan"></div></div>
                <div><div class="text-gray-400 font-semibold">📝 Instruksi Packing</div><div class="whitespace-pre-line break-words text-gray-700" id="mp-instruksi"></div></div>
            </div>
            <div class="flex items-center gap-2 mt-4">
                <button type="button" id="mp-selesai" class="px-5 py-2.5 rounded-lg bg-emerald-600 text-white font-bold text-base hover:bg-emerald-700">✓ Selesai</button>
                <button type="button" id="mp-salah" class="ml-auto text-xs px-3 py-1.5 rounded border border-gray-300 text-gray-500 hover:bg-gray-50">✕ Salah scan</button>
            </div>
        </div>
    </div>

    <div id="mp-kosong" class="bg-white rounded-xl border border-dashed border-gray-300 p-8 text-center text-gray-400 text-sm mb-4">Belum ada paket yang sedang dipacking di meja ini.</div>

    <div class="grid md:grid-cols-3 gap-4">
        <div class="md:col-span-2 bg-white rounded-xl border border-gray-100 overflow-hidden">
            <div class="px-4 py-2 bg-gray-50 text-xs font-semibold text-gray-500 uppercase">Paket hari ini — meja ini</div>
            <table class="w-full text-sm">
                <thead class="text-[11px] text-gray-400 uppercase"><tr><th class="text-left px-4 py-1.5">Pesanan</th><th class="text-left">Petugas</th><th class="text-left">Jam</th><th class="text-right px-4">Lama</th></tr></thead>
                <tbody id="mp-riwayat"></tbody>
            </table>
        </div>
        <div class="bg-white rounded-xl border border-gray-100 overflow-hidden">
            <div class="px-4 py-2 bg-gray-50 text-xs font-semibold text-gray-500 uppercase">Ringkasan hari ini</div>
            <div id="mp-ringkasan" class="p-4 text-sm space-y-1"></div>
        </div>
    </div>
</div>

<script>
(function () {
    const URL_KEADAAN = @json(route('pos.fulfillment.meja-packing.keadaan'));
    const URL_SCAN    = @json(route('pos.fulfillment.meja-packing.scan'));
    const URL_SELESAI = @json(route('pos.fulfillment.meja-packing.selesai'));
    const URL_BATAL   = @json(url('/erp/pos/fulfillment/meja-packing')) + '/';
    const CSRF = document.querySelector('meta[name="csrf-token"]').content;
    const $ = id => document.getElementById(id);
    const simpan = (k, v) => { try { localStorage.setItem(k, v); } catch (e) {} };
    const ambil  = k => { try { return localStorage.getItem(k); } catch (e) { return null; } };
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));

    let meja = parseInt(ambil('packing.meja') || '0', 10) || null;
    let mulai = null;
    let sibuk = false;
    $('mp-petugas').value = ambil('packing.karyawan') || '';

    function bunyi(baik) {
        try {
            const ctx = new (window.AudioContext || window.webkitAudioContext)();
            const o = ctx.createOscillator(); const g = ctx.createGain();
            o.frequency.value = baik ? 1200 : 300; o.type = baik ? 'sine' : 'square';
            o.connect(g); g.connect(ctx.destination); g.gain.value = 0.15;
            o.start(); o.stop(ctx.currentTime + (baik ? 0.12 : 0.6));
        } catch (e) {}
    }

    function tandaiMeja() {
        document.querySelectorAll('#mp-meja button').forEach(b => {
            const aktif = parseInt(b.dataset.meja, 10) === meja;
            b.className = 'px-3 py-1.5 text-sm font-bold ' + (aktif ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600');
        });
    }

    function pesan(teks, tingkat, tombol) {
        const el = $('mp-pesan');
        if (!teks) { el.classList.add('hidden'); return; }
        const warna = {selesai: 'bg-indigo-50 text-indigo-800 border border-indigo-200', ok: 'bg-emerald-50 text-emerald-800 border border-emerald-200', blokir: 'bg-red-600 text-white text-lg',
            konfirmasi: 'bg-amber-50 text-amber-900 border border-amber-300', tidak_dikenal: 'bg-red-50 text-red-800 border border-red-200',
            kandidat: 'bg-sky-50 text-sky-900 border border-sky-200', info: 'bg-gray-50 text-gray-700 border border-gray-200'}[tingkat] || '';
        el.className = 'mb-3 rounded-xl px-4 py-3 text-sm font-semibold ' + warna;
        el.innerHTML = '<div>' + esc(teks) + '</div>' + (tombol || '');
    }

    function tampil(d) {
        const b = d.berjalan;
        $('mp-kartu').classList.toggle('hidden', !b);
        $('mp-kosong').classList.toggle('hidden', !!b);
        mulai = b ? new Date(b.mulai) : null;
        if (b) {
            $('mp-so').textContent = b.so || '-';
            $('mp-kurir').textContent = b.kurir || '';
            $('mp-resi').textContent = b.resi ? 'Resi ' + b.resi : '';
            $('mp-pelanggan').textContent = b.pelanggan + (b.petugas ? ' · dipacking ' + b.petugas : '');
            $('mp-peringatan').innerHTML = (b.peringatan || []).map(p => '<div class="text-sm font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded px-3 py-1.5">⚠ ' + esc(p) + '</div>').join('');
            $('mp-barang').innerHTML = (b.barang || []).map(x =>
                '<div class="flex items-center gap-3 px-3 py-2">'
                + (x.gambar ? '<a href="' + esc(x.gambar) + '" target="_blank" rel="noopener"><img src="' + esc(x.gambar) + '" class="w-16 h-16 object-cover rounded border"></a>' : '<div class="w-16 h-16 rounded border bg-gray-50"></div>')
                + '<div class="flex-1 min-w-0"><div class="font-semibold text-gray-800">' + esc(x.nama) + '</div><div class="text-xs text-gray-400 font-mono">' + esc(x.sku || '') + '</div></div>'
                + '<div class="text-2xl font-black text-gray-800">× ' + esc(x.qty) + '</div></div>').join('')
                || '<div class="px-3 py-2 text-gray-400 text-sm">Tidak ada barang fisik.</div>';
            $('mp-catatan').textContent = b.catatan || '—';
            $('mp-instruksi').textContent = b.instruksi || '—';
        }
        $('mp-riwayat').innerHTML = (d.riwayat || []).map(r =>
            '<tr class="border-t border-gray-50' + (r.status === 'berjalan' ? ' bg-emerald-50' : '') + '">'
            + '<td class="px-4 py-1.5"><div class="font-semibold">' + esc(r.so) + (r.ulang ? ' <span class="text-[10px] text-amber-700">ulang</span>' : '') + '</div>'
            + (r.resi ? '<div class="text-[11px] text-gray-400 font-mono">' + esc(r.resi) + '</div>' : '')
            + (r.video ? '<a href="' + esc(r.video) + '" target="_blank" rel="noopener" class="text-[11px] font-semibold text-indigo-600 hover:underline">▶ Video' + (r.video_status === 'terputus' ? ' (terputus)' : '') + '</a>' : '') + '</td>'
            + '<td>' + esc(r.petugas || '—') + '</td><td class="tabular-nums">' + esc(r.mulai) + (r.selesai ? '–' + esc(r.selesai) : '') + '</td>'
            + '<td class="text-right px-4 tabular-nums">' + (r.status === 'berjalan' ? '<span class="text-emerald-700 font-semibold">berjalan</span>' : esc(r.durasi)) + '</td></tr>').join('')
            || '<tr><td colspan="4" class="px-4 py-4 text-center text-gray-400">Belum ada.</td></tr>';
        $('mp-ringkasan').innerHTML = (d.ringkasan || []).map(r =>
            '<div class="flex justify-between"><span>' + esc(r.nama) + '</span><span><b>' + r.paket + '</b> paket · tengah ' + esc(r.median_teks) + '</span></div>').join('')
            || '<div class="text-gray-400">Belum ada paket selesai.</div>';
    }

    async function kirim(url, data) {
        const r = await fetch(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF},
            body: JSON.stringify(Object.assign({meja: meja}, data))});
        const j = await r.json().catch(() => ({}));
        if (!r.ok) throw new Error(j.message || ('Gagal (' + r.status + ')'));
        return j;
    }

    async function muat() {
        if (!meja) return;
        try {
            const r = await fetch(URL_KEADAAN + '?meja=' + meja, {headers: {'Accept': 'application/json'}});
            if (r.ok) tampil(await r.json());
        } catch (e) {}
    }

    async function scan(data) {
        if (sibuk) return;
        if (!meja) { pesan('Pilih meja dulu.', 'tidak_dikenal'); bunyi(false); return; }
        const petugas = $('mp-petugas').value;
        if (!petugas) { pesan('Pilih nama petugas dulu.', 'tidak_dikenal'); bunyi(false); return; }
        sibuk = true;
        try {
            const j = await kirim(URL_SCAN, Object.assign({karyawan_id: parseInt(petugas, 10)}, data));
            let tombol = '';
            if (j.tingkat === 'konfirmasi') {
                tombol = '<div class="mt-2 flex gap-2"><button type="button" data-ulang="' + j.so_id + '" class="px-3 py-1.5 rounded bg-amber-600 text-white">Tetap packing</button>'
                    + '<button type="button" data-tutup="1" class="px-3 py-1.5 rounded border border-amber-400">Batal</button></div>';
            } else if (j.tingkat === 'kandidat') {
                tombol = '<div class="mt-2 flex gap-2 flex-wrap">' + j.kandidat.map(k => '<button type="button" data-so="' + k.id + '" class="px-3 py-1.5 rounded bg-white border border-sky-400 font-mono">' + esc(k.order_number) + '</button>').join('') + '</div>';
            }
            pesan(j.pesan, j.tingkat, tombol);
            bunyi(j.tingkat === 'ok' || j.tingkat === 'selesai');
            if (j.riwayat) tampil(j);
        } catch (e) { pesan(e.message, 'tidak_dikenal'); bunyi(false); }
        sibuk = false;
        $('mp-kode').focus();
    }

    $('mp-form').addEventListener('submit', e => {
        e.preventDefault();
        const kode = $('mp-kode').value.trim();
        $('mp-kode').value = '';
        if (kode) scan({kode: kode});
    });
    $('mp-pesan').addEventListener('click', e => {
        const t = e.target.closest('button'); if (!t) return;
        if (t.dataset.ulang) scan({so_id: parseInt(t.dataset.ulang, 10), ulang: true});
        else if (t.dataset.so) scan({so_id: parseInt(t.dataset.so, 10)});
        else pesan(null);
    });
    $('mp-selesai').addEventListener('click', async () => {
        try { const j = await kirim(URL_SELESAI, {}); pesan(j.pesan, 'ok'); bunyi(true); tampil(j); } catch (e) { pesan(e.message, 'tidak_dikenal'); }
        $('mp-kode').focus();
    });
    $('mp-salah').addEventListener('click', async () => {
        try {
            const r = await fetch(URL_KEADAAN + '?meja=' + meja, {headers: {'Accept': 'application/json'}});
            const d = await r.json();
            if (!d.berjalan || !confirm('Batalkan catatan ' + d.berjalan.so + '? (tidak dihitung)')) return;
            const j = await kirim(URL_BATAL + d.berjalan.id + '/batal', {});
            pesan(j.pesan, 'info'); tampil(j);
        } catch (e) { pesan(e.message, 'tidak_dikenal'); }
        $('mp-kode').focus();
    });
    document.querySelectorAll('#mp-meja button').forEach(b => b.addEventListener('click', () => {
        meja = parseInt(b.dataset.meja, 10); simpan('packing.meja', meja); tandaiMeja(); pesan(null); muat(); $('mp-kode').focus();
    }));
    $('mp-petugas').addEventListener('change', e => { simpan('packing.karyawan', e.target.value); $('mp-kode').focus(); });

    // Scanner = keyboard: kolom scan selalu dikembalikan fokusnya, kecuali sedang memilih petugas.
    document.addEventListener('click', e => {
        if (!e.target.closest('select, input, a, button')) $('mp-kode').focus();
    });

    setInterval(() => {
        if (!mulai) return;
        const s = Math.max(0, Math.floor((Date.now() - mulai.getTime()) / 1000));
        $('mp-timer').textContent = Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
    }, 1000);
    setInterval(muat, 30000);

    tandaiMeja();
    if (!meja) pesan('Pilih meja perangkat ini (sekali saja, tersimpan di perangkat).', 'info');
    muat();
    $('mp-kode').focus();
})();
</script>
@endsection

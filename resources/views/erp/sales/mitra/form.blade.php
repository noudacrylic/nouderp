@extends('layouts.erp')

@section('content')
<div class="flex items-center justify-between mb-4">
    <h1 class="text-lg font-semibold">{{ $mitra->exists ? 'Edit Mitra — ' . $mitra->nama_toko : 'Mitra Dropship Baru' }}</h1>
    <a href="{{ $mitra->exists ? route('sales.mitra.show', $mitra->id) : route('sales.mitra.index') }}" class="text-sm text-gray-500 hover:underline">← Kembali</a>
</div>

<form method="POST" action="{{ $mitra->exists ? route('sales.mitra.update', $mitra->id) : route('sales.mitra.store') }}"
      class="bg-white rounded shadow p-4 max-w-2xl space-y-4 text-sm">
    @csrf
    @if($mitra->exists) @method('PUT') @endif

    <div class="grid grid-cols-2 gap-4">
        <div class="col-span-2">
            <label class="block text-xs font-semibold text-gray-600 mb-1">Pelanggan *</label>
            <select name="customer_id" required class="w-full border rounded px-2 py-1.5">
                <option value="">— pilih pelanggan —</option>
                @foreach($customers as $cust)
                    <option value="{{ $cust->id }}" @selected(old('customer_id', $mitra->customer_id) == $cust->id)>{{ $cust->name }}{{ $cust->code ? ' (' . $cust->code . ')' : '' }}</option>
                @endforeach
            </select>
            <p class="text-xs text-gray-400 mt-1">
                Buat dulu pelanggan khusus partner di Master Customer (tipe <b>Reseller</b>). Pelanggan marketplace milik toko Noud sendiri tidak bisa dipilih.
                Setelah disimpan, petakan toko partner ke pelanggan ini di <b>Settings → Jubelio</b> (pemetaan toko).
            </p>
            @error('customer_id')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
        </div>

        <div class="col-span-2">
            <label class="block text-xs font-semibold text-gray-600 mb-1">Nama toko *</label>
            <input type="text" name="nama_toko" required maxlength="100" value="{{ old('nama_toko', $mitra->nama_toko) }}"
                   class="w-full border rounded px-2 py-1.5" placeholder="Nama toko partner di Shopee/TikTok">
            @error('nama_toko')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
        </div>

        <div>
            <label class="block text-xs font-semibold text-gray-600 mb-1">Batas kredit</label>
            <input type="text" name="batas_kredit" value="{{ old('batas_kredit', (float) $mitra->batas_kredit ? number_format($mitra->batas_kredit, 0, ',', '.') : '') }}"
                   class="rupiah-input w-full border rounded px-2 py-1.5 text-right" placeholder="0 = tanpa batas">
            <p class="text-xs text-gray-400 mt-1">Pesanan berjalan + tagihan belum disetor maksimal sebesar ini.</p>
        </div>

        <div>
            <label class="block text-xs font-semibold text-gray-600 mb-1">Batas pinjaman iklan</label>
            <input type="text" name="batas_pinjaman" value="{{ old('batas_pinjaman', number_format((float) ($mitra->batas_pinjaman ?? 2000000), 0, ',', '.')) }}"
                   class="rupiah-input w-full border rounded px-2 py-1.5 text-right" placeholder="0 = tanpa batas">
            <p class="text-xs text-gray-400 mt-1">Total pinjaman iklan yang boleh dicairkan (perjanjian Pasal 2A).</p>
        </div>

        <div>
            <label class="block text-xs font-semibold text-gray-600 mb-1">Hari setor *</label>
            <select name="hari_setor" class="w-full border rounded px-2 py-1.5">
                @foreach(\App\Modules\Sales\Models\MitraDropship::HARI as $n => $hari)
                    <option value="{{ $n }}" @selected(old('hari_setor', $mitra->hari_setor) == $n)>{{ $hari }}</option>
                @endforeach
            </select>
            <p class="text-xs text-gray-400 mt-1">Setoran untuk pesanan yang selesai pekan sebelumnya.</p>
        </div>

        <div>
            <label class="block text-xs font-semibold text-gray-600 mb-1">Estimasi potongan marketplace (%)</label>
            <input type="number" step="0.1" min="0" max="60" name="estimasi_fee_persen" value="{{ old('estimasi_fee_persen', $mitra->estimasi_fee_persen ?? 14.8) }}"
                   class="w-full border rounded px-2 py-1.5 text-right">
            <p class="text-xs text-gray-400 mt-1">Hanya untuk estimasi untung di aplikasi partner.</p>
        </div>

        <div>
            <label class="block text-xs font-semibold text-gray-600 mb-1">Biaya tetap marketplace per pesanan (Rp)</label>
            <input type="text" inputmode="numeric" name="estimasi_fee_tetap" value="{{ old('estimasi_fee_tetap', number_format((float) ($mitra->estimasi_fee_tetap ?? 1600), 0, ',', '.')) }}"
                   class="rupiah-input w-full border rounded px-2 py-1.5 text-right">
            <p class="text-xs text-gray-400 mt-1">Biaya proses pesanan &amp; premi. Isi 0 bila partner tidak dikenai.</p>
        </div>

        <div class="col-span-2">
            <label class="block text-xs font-semibold text-gray-600 mb-1">Info setor (tampil di aplikasi partner)</label>
            <textarea name="info_setor" rows="2" class="w-full border rounded px-2 py-1.5" placeholder="Mis. Transfer ke BCA 123xxx a.n. ... — kirim bukti ke WA admin">{{ old('info_setor', $mitra->info_setor) }}</textarea>
        </div>

        <div class="col-span-2">
            <label class="block text-xs font-semibold text-gray-600 mb-1">Catatan internal</label>
            <textarea name="catatan" rows="3" class="w-full border rounded px-2 py-1.5">{{ old('catatan', $mitra->catatan) }}</textarea>
        </div>

        <div class="col-span-2">
            <label class="inline-flex items-center gap-2">
                <input type="hidden" name="is_active" value="0">
                <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $mitra->is_active))>
                <span>Aktif</span>
            </label>
            <p class="text-xs text-gray-400 mt-1">Nonaktif = pesanan toko ini kembali diperlakukan seperti pesanan pelanggan biasa.</p>
        </div>
    </div>

    <div class="flex justify-end">
        <button class="bg-blue-600 text-white px-4 py-2 rounded">Simpan</button>
    </div>
</form>
@endsection

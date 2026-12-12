{{-- Isi modal "Isi ukuran" (dimuat lewat fetch; muat()/simpan() milik ukuranCustom di _ukuran-custom). --}}
@php
    $kecil = 'block text-[11px] font-bold text-slate-500 mb-1';
    $kotak = 'border border-slate-200 rounded-xl px-3 py-2 text-sm w-full';
    $multi = isset($raw['baris']);
@endphp
<form method="POST" action="{{ route('production.orders.ukuran-custom.store', $order->id) }}" @submit.prevent="simpan($event.target)" class="space-y-4">
    @csrf
    @if($pesanan)
        <div class="text-xs bg-slate-50 border border-slate-200 rounded-lg px-3 py-2 text-slate-700"><b>Di pesanan:</b> {{ $pesanan }}</div>
    @endif

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
            <label class="{{ $kecil }}">Jenis produk</label>
            <select name="kategori" required @change="muat($event.target.value)" class="{{ $kotak }}">
                <option value="">— pilih jenis —</option>
                @foreach($categories as $c)
                    <option value="{{ $c->code }}" @selected($category && $c->id === $category->id)>{{ $c->name }}</option>
                @endforeach
                <option value="lainnya" @selected($lainnya)>Lainnya (belum ada rumus)</option>
            </select>
        </div>
        @if($category || $lainnya)
            <div>
                <label class="{{ $kecil }}">Untuk produk</label>
                <select name="output_product_id" class="{{ $kotak }}">
                    @foreach($outputs as $o)
                        <option value="{{ $o['id'] }}">{{ $o['sku'] }} — sisa {{ \App\Modules\Production\Services\WaktuCustomService::angka($o['sisa']) }} pcs belum berukuran</option>
                    @endforeach
                </select>
            </div>
        @endif
    </div>

    @if($lainnya)
        <div>
            <label class="{{ $kecil }}">Nama produk</label>
            <input type="text" name="label" required maxlength="100" placeholder="mis. Dudukan Tab Rendah" class="{{ $kotak }}">
            <p class="text-[11px] text-slate-400 mt-1">Pakai nama yang sama untuk pesanan berulang, supaya waktunya bisa dibandingkan.</p>
        </div>
    @elseif($category)
        @include($recipe->formView())
    @endif

    @if($category || $lainnya)
        @unless($multi)
            <div class="w-40">
                <label class="{{ $kecil }}">Jumlah (pcs)</label>
                <input type="text" inputmode="decimal" name="jumlah" required value="{{ \App\Modules\Production\Services\WaktuCustomService::angka($outputs->first()['sisa'] ?? 1) }}" class="{{ $kotak }} text-right">
            </div>
        @endunless
        <div class="flex justify-end gap-2">
            <button type="button" @click="open = false" class="border border-gray-200 text-gray-600 px-4 py-2 rounded-xl text-sm font-semibold">Batal</button>
            <button type="submit" :disabled="sibuk" class="bg-blue-600 disabled:opacity-50 text-white px-4 py-2 rounded-xl text-sm font-semibold">Simpan</button>
        </div>
    @endif
</form>

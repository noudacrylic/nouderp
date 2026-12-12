{{--
    Kartu Hitungan Custom: ukuran & harga yang disepakati untuk produk CS di pesanan ini, disimpan dari
    Harga Custom / tab Custom CRM. OP mengambil ukurannya dari sini. HPP hanya untuk super_admin,
    sama dengan kartu Laba Pesanan. Param: $so (items.product termuat).
--}}
@php
    $barisCs = $so->items->filter(fn ($i) => \App\Modules\Production\Services\WaktuStandarService::skuCustomBebas($i->product?->sku));
    $hitungan = $barisCs->isNotEmpty()
        ? \App\Modules\Sales\Models\SalesOrderCustomCalc::with(['product:id,sku', 'category:id,name', 'pembuat:id,name'])->where('sales_order_id', $so->id)->orderBy('product_id')->orderBy('id')->get()
        : collect();
    $rpC   = fn ($n) => 'Rp ' . number_format((float) $n, 0, ',', '.');
    $angkaC = fn ($n) => \App\Modules\Production\Services\WaktuCustomService::angka((float) $n);
@endphp
@if($barisCs->isNotEmpty())
<div class="mt-4" id="hitungan-custom">
    <div class="bg-white border border-gray-100 rounded-lg shadow-sm p-4 text-sm">
        <div class="text-[11px] font-bold text-gray-400 uppercase tracking-widest">Hitungan Custom</div>
        <div class="text-xs text-gray-500 mt-0.5">Ukuran yang disepakati. Order produksi mengambil ukurannya dari sini.</div>

        @forelse($hitungan as $h)
            @php $qtySo = (float) $barisCs->where('product_id', $h->product_id)->sum('qty'); $qtyHit = (float) $hitungan->where('product_id', $h->product_id)->sum('qty'); @endphp
            <div class="mt-3 pt-3 border-t border-gray-100 flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <div class="font-semibold text-gray-800">{{ $h->product?->sku }} · {{ $h->category?->name }}</div>
                    <div class="text-gray-700">{{ $h->deskripsi }}</div>
                    <div class="text-xs text-gray-500">{{ $h->bahan ? 'Bahan ' . $h->bahan . ' · ' : '' }}disimpan {{ $h->created_at->format('d/m/Y H:i') }}{{ $h->pembuat ? ' oleh ' . $h->pembuat->name : '' }}</div>
                    @if(abs($qtySo - $qtyHit) > 0.0001)
                        <div class="text-xs text-amber-700">Jumlah di hitungan {{ $angkaC($qtyHit) }} pcs, di pesanan {{ $angkaC($qtySo) }} pcs.</div>
                    @endif
                </div>
                <div class="text-right whitespace-nowrap">
                    <div class="font-bold text-gray-800">{{ $angkaC($h->qty) }} pcs{{ ($h->harga['price'] ?? null) !== null ? ' × ' . $rpC($h->harga['price']) : '' }} = {{ $rpC($h->harga['total'] ?? 0) }}</div>
                    <div class="text-xs text-gray-500">harga Non-MP{{ collect($h->harga['kanal'] ?? [])->map(fn ($k) => ' · ' . $k['label'] . ' ' . $rpC($k['total']))->implode('') }}</div>
                    @if(auth()->user()?->role === 'super_admin')
                        <div class="text-xs text-gray-500">HPP {{ $rpC($h->harga['hpp_total'] ?? 0) }}</div>
                    @endif
                    <div class="text-xs mt-1 flex justify-end gap-3">
                        @if(in_array(auth()->user()?->role, ['super_admin', 'admin'], true))
                            <a href="{{ route('analisa.harga-custom.index', $h->isi) }}" class="text-blue-600 hover:underline">Buka hitungan</a>
                        @endif
                        <form method="POST" action="{{ route('sales.orders.custom-calc.destroy', [$so->id, $h->id]) }}" onsubmit="return confirm('Hapus hitungan ini dari pesanan? Ukuran yang sudah masuk order produksi tidak ikut terhapus.')">
                            @csrf @method('DELETE')
                            <button class="text-red-600 hover:underline">Hapus</button>
                        </form>
                    </div>
                </div>
            </div>
        @empty
            <div class="text-sm text-gray-400 mt-3">Belum ada. Hitung di Harga Custom atau tab Custom di chat, lalu tekan <b>Simpan ke pesanan</b>.</div>
        @endforelse
    </div>
</div>
@endif

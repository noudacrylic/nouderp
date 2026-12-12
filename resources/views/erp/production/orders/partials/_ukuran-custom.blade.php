{{--
    Ukuran produk custom bebas (CS1–CS6) di OP: dasar target waktu Assembling (rumus Harga Custom).
    Butuh: $order, $ukuranCustom (hasil WaktuCustomService::hitung).
--}}
@php
    $angka = fn ($v) => \App\Modules\Production\Services\WaktuCustomService::angka((float) $v);
    $teks  = fn ($m) => \App\Modules\Production\Services\PenilaianKinerjaService::teksMenit((float) $m);
@endphp
<div id="ukuran-custom" class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5" x-data="ukuranCustom()">
    <div class="flex items-center justify-between mb-3">
        <h3 class="font-bold text-gray-700">Ukuran Produk Custom</h3>
        <button type="button" @click="buka()" class="border border-blue-200 text-blue-700 hover:bg-blue-50 px-3 py-1.5 rounded-lg text-xs font-semibold">+ Isi ukuran</button>
    </div>

    @if($ukuranBeda)
        <form method="POST" action="{{ route('production.orders.ukuran-custom.ambil', $order->id) }}" onsubmit="return confirm('Ganti ukuran {{ implode(', ', $ukuranBeda) }} di OP ini dengan hitungan di pesanan?')"
              class="mb-2 px-3 py-2 rounded-lg bg-blue-50 border border-blue-200 text-xs text-blue-800 flex items-center justify-between gap-2">
            @csrf
            <span><b>{{ implode(', ', $ukuranBeda) }}</b>: hitungan di pesanan berbeda dari ukuran di OP ini.</span>
            <button class="border border-blue-300 bg-white hover:bg-blue-50 rounded-lg px-2 py-1 font-semibold whitespace-nowrap">Ambil dari pesanan</button>
        </form>
    @endif
    @foreach($ukuranCustom['kurang'] as $k)
        <div class="mb-2 px-3 py-2 rounded-lg bg-amber-50 border border-amber-200 text-xs text-amber-800">
            <b>{{ $k['sku'] }}</b>: {{ $k['isi'] > 0 ? 'ukuran terisi ' . $angka($k['isi']) . ' pcs, di OP ' . $angka($k['butuh']) . ' pcs' : 'ukuran belum diisi (' . $angka($k['butuh']) . ' pcs)' }}.
        </div>
    @endforeach

    @if($ukuranCustom['baris']->isNotEmpty())
        <table class="w-full text-sm">
            <tbody class="divide-y divide-gray-50">
                @foreach($ukuranCustom['baris'] as $b)
                    <tr>
                        <td class="py-2 text-gray-700">
                            <span class="text-xs text-gray-400">{{ $b['model']->product?->sku }}</span> {{ $b['ukuran'] }}
                            @if($b['galat'])<div class="text-[11px] text-red-600">{{ $b['galat'] }}</div>@endif
                        </td>
                        <td class="py-2 text-right whitespace-nowrap">{{ $angka($b['model']->qty) }} pcs</td>
                        <td class="py-2 text-right whitespace-nowrap text-gray-600">{{ $b['target'] > 0 ? $teks($b['target']) : 'tanpa rumus' }}</td>
                        <td class="py-2 text-right w-8">
                            <form method="POST" action="{{ route('production.orders.ukuran-custom.destroy', [$order->id, $b['model']->id]) }}" onsubmit="return confirm('Hapus ukuran ini?')">
                                @csrf @method('DELETE')
                                <button class="text-gray-300 hover:text-red-600" title="Hapus">&times;</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if($ukuranCustom['lengkap'])
            <p class="mt-2 text-xs text-gray-500">
                Target rakit <b>{{ $teks($ukuranCustom['target']) }}</b> dari rumus Harga Custom.
                {{ $ukuranCustom['aktif'] ? 'Tampil di kartu Assembling sebagai pantauan, belum masuk penilaian.' : 'Belum tampil di kartu Assembling karena rumus jenis ini masih dipelajari.' }}
            </p>
        @endif
    @else
        <p class="text-xs text-gray-400">Isi jenis dan ukurannya supaya target waktu Assembling bisa dihitung.</p>
    @endif

    <div x-show="open" x-cloak class="fixed inset-0 z-50 flex items-start justify-center bg-black/40 p-4 overflow-y-auto" @keydown.escape.window="open = false">
        <div class="bg-white rounded-2xl shadow-xl w-full max-w-2xl p-5 my-6">
            <div class="flex items-center justify-between mb-3">
                <h3 class="font-bold text-gray-800">Isi ukuran produk custom</h3>
                <button type="button" @click="open = false" class="text-gray-400 hover:text-gray-700 text-xl leading-none">&times;</button>
            </div>
            <div x-show="memuat" class="text-sm text-gray-400 py-4">Memuat…</div>
            <div x-show="!memuat" x-html="html"></div>
            <template x-for="g in galat" :key="g">
                <div class="mt-2 text-xs text-red-600 bg-red-50 border border-red-200 rounded-lg px-3 py-2" x-text="g"></div>
            </template>
        </div>
    </div>
</div>

{{-- Form dimuat lewat fetch (skrip di dalamnya tidak jalan), jadi pemilih bahan dipasang di sini. --}}
@include('erp.analisa.harga-custom._pilih-bahan-js')
<script>
    function ukuranCustom() {
        const url = @js(route('production.orders.ukuran-custom.form', $order->id));
        return {
            open: false, memuat: false, sibuk: false, html: '', galat: [],
            buka() {
                this.open = true;
                if (!this.html) this.muat('');
            },
            async muat(kategori) {
                this.memuat = true;
                this.galat = [];
                try {
                    const r = await fetch(url + '?kategori=' + encodeURIComponent(kategori), { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
                    if (!r.ok) throw new Error();
                    this.html = await r.text();
                } catch (e) {
                    this.galat = ['Gagal memuat form. Coba lagi.'];
                } finally {
                    this.memuat = false;
                }
            },
            async simpan(form) {
                if (this.sibuk) return;
                this.sibuk = true;
                this.galat = [];
                try {
                    const r = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                    const j = await r.json().catch(() => ({}));
                    if (r.ok && j.ok) {
                        location.hash = 'ukuran-custom';
                        location.reload();
                        return;
                    }
                    const e = j.errors ? Object.values(j.errors).flat() : [];
                    this.galat = e.length ? [...new Set(e)] : ['Gagal menyimpan. Muat ulang halaman lalu coba lagi.'];
                } catch (e) {
                    this.galat = ['Gagal menyimpan. Periksa koneksi.'];
                }
                this.sibuk = false;
            },
        };
    }
</script>

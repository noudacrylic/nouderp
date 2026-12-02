{{-- Tab "Custom": hitung harga produk custom sambil membalas chat (1 Des 2026).
     Isian dimuat dari Analisa › Harga Custom saat tab pertama dibuka (bukan saat halaman
     dimuat — kebanyakan chat tidak butuh). Hasil cukup harga + teks siap kirim; rinciannya
     dibuka di Analisa lewat tautan "Rincian". --}}
<div x-data="hargaCustomCrm()" @tab-rail.window="$event.detail.tab === 'custom' && muat()" class="space-y-3">

    <div x-show="memuat && !html" class="text-xs text-gray-400 px-1">Memuat…</div>
    <div x-html="html"></div>

    <template x-for="g in galat" :key="g">
        <div class="text-xs text-red-600 bg-red-50 border border-red-200 rounded-lg px-2 py-1.5" x-text="g"></div>
    </template>

    <template x-if="hasil">
        <div class="border border-gray-200 rounded-lg p-3 space-y-2 bg-white">
            <template x-if="!hasil.multi">
                <div>
                    <div class="text-[11px] font-bold uppercase tracking-wide text-gray-400">
                        Non-MP per pcs @ <span x-text="hasil.qty"></span> pcs
                    </div>
                    <div class="text-2xl font-black text-gray-800" x-text="rp(hasil.price)"></div>
                    <div class="text-xs text-gray-500">Total <span x-text="rp(hasil.total)"></span></div>
                    <div class="flex flex-wrap gap-1 mt-2">
                        <template x-for="k in hasil.kanal" :key="k.label">
                            <div class="bg-orange-50 border border-orange-100 rounded px-2 py-1">
                                <div class="text-[10px] font-bold text-orange-700" x-text="k.label"></div>
                                <div class="text-xs font-black text-gray-800" x-text="rp(k.price)"></div>
                            </div>
                        </template>
                    </div>
                </div>
            </template>

            <template x-if="hasil.multi">
                <div>
                    <div class="text-[11px] font-bold uppercase tracking-wide text-gray-400">
                        Total <span x-text="hasil.qty"></span> pcs &middot; Non-MP
                    </div>
                    <div class="text-2xl font-black text-gray-800" x-text="rp(hasil.total)"></div>
                    <table class="w-full text-xs tabular-nums mt-2">
                        <template x-for="b in hasil.baris" :key="b.ukuran + b.qty">
                            <tr class="border-t border-gray-100">
                                <td class="py-1" x-text="b.ukuran"></td>
                                <td class="py-1 text-right whitespace-nowrap" x-text="b.qty + ' × ' + rp(b.price)"></td>
                            </tr>
                        </template>
                    </table>
                    <div class="flex flex-wrap gap-1 mt-2">
                        <template x-for="k in hasil.kanal" :key="k.label">
                            <div class="bg-orange-50 border border-orange-100 rounded px-2 py-1">
                                <div class="text-[10px] font-bold text-orange-700" x-text="k.label + ' (total)'"></div>
                                <div class="text-xs font-black text-gray-800" x-text="rp(k.total)"></div>
                            </div>
                        </template>
                    </div>
                </div>
            </template>

            <textarea readonly rows="4" x-ref="teksCustom" :value="hasil.teks"
                      class="w-full border border-gray-200 rounded-lg px-2 py-1.5 text-xs bg-gray-50"></textarea>
            <div class="flex flex-wrap gap-1.5">
                <button type="button" @click="sisipkan()"
                        class="bg-emerald-600 hover:bg-emerald-700 text-white rounded px-2.5 py-1 text-xs font-semibold">Sisipkan ke balasan</button>
                <button type="button" @click="salinTeks()"
                        class="border border-gray-300 bg-white hover:bg-gray-50 rounded px-2.5 py-1 text-xs font-semibold"
                        x-text="tersalin ? 'Tersalin' : 'Salin'">Salin</button>
                <a :href="hasil.rincian" target="_blank" rel="noopener"
                   class="border border-gray-300 bg-white hover:bg-gray-50 rounded px-2.5 py-1 text-xs font-semibold">Rincian &#8599;</a>
            </div>
        </div>
    </template>
</div>

{{-- Isian dimuat lewat fetch (skrip di dalamnya tidak jalan), jadi pemilih bahan dipasang di sini. --}}
@include('erp.analisa.harga-custom._pilih-bahan-js')
<script>
    function hargaCustomCrm() {
        return {
            html: '', kategori: '', memuat: false, sibuk: false, hasil: null, galat: [], tersalin: false,

            async muat(kode) {
                if (kode) {
                    this.kategori = kode;
                } else if (this.html) {
                    return; // sudah dimuat; buka tab lagi tidak mengulang
                }
                this.memuat = true;
                this.hasil = null;
                this.galat = [];
                try {
                    const q = this.kategori ? ('?kategori=' + encodeURIComponent(this.kategori)) : '';
                    const r = await fetch(@js(route('crm.inbox.harga-custom.form')) + q, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
                    this.html = r.ok ? await r.text() : '<p class="text-xs text-red-600">Gagal memuat isian harga custom.</p>';
                } finally {
                    this.memuat = false;
                }
            },

            async hitung(form) {
                this.sibuk = true;
                this.galat = [];
                try {
                    const q = new URLSearchParams(new FormData(form)).toString();
                    const r = await fetch(@js(route('crm.inbox.harga-custom.hitung')) + '?' + q, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                    const j = await r.json();
                    if (j.ok) {
                        this.hasil = j;
                    } else {
                        this.hasil = null;
                        this.galat = j.errors || ['Gagal menghitung.'];
                    }
                } catch (e) {
                    this.hasil = null;
                    this.galat = ['Gagal menghitung, coba lagi.'];
                } finally {
                    this.sibuk = false;
                }
            },

            rp(v) {
                return v === null || v === undefined ? '—' : 'Rp' + Math.round(v).toLocaleString('id-ID');
            },

            sisipkan() {
                window.dispatchEvent(new CustomEvent('sisip-teks', { detail: { teks: this.hasil.teks } }));
            },

            salinTeks() {
                navigator.clipboard.writeText(this.hasil.teks);
                this.tersalin = true;
                setTimeout(() => { this.tersalin = false; }, 1500);
            },
        };
    }
</script>

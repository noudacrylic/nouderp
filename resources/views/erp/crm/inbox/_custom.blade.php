{{-- Tab "Custom": hitung harga produk custom sambil membalas chat (1 Des 2026).
     Isian dimuat dari Analisa › Harga Custom saat tab pertama dibuka (bukan saat halaman
     dimuat — kebanyakan chat tidak butuh). Hasil cukup harga + teks siap kirim; rinciannya
     dibuka di Analisa lewat tautan "Rincian".
     Isian disimpan per chat (9 Des 2026) di order_draft['custom'] — sama dengan draft tab
     Pesanan — jadi muat ulang / pindah perangkat tidak menghapus ukuran yang sudah diketik;
     saat dibuka lagi isian dipulihkan dan harganya dihitung ulang (harga selalu yang terbaru).
     Tanpa chat terpilih, isian disimpan di browser saja. --}}
<div x-data="hargaCustomCrm(@js(($terpilih ?? null) ? data_get($terpilih->order_draft, 'custom.q') : null), @js(($terpilih ?? null) ? route('crm.inbox.draft-pesanan', $terpilih) : null))" @tab-rail.window="$event.detail.tab === 'custom' && muat()" class="space-y-3">

    <div x-show="memuat && !html" class="text-xs text-gray-400 px-1">Memuat…</div>
    <div x-ref="wadah" x-html="html" @input="simpanNanti()" @change="simpanNanti()" @click="simpanNanti()"></div>

    <div x-show="html && adaDraft" x-cloak class="text-right -mt-1">
        <button type="button" @click="kosongkan()" class="text-[11px] text-gray-400 hover:text-red-600 underline">Kosongkan isian</button>
    </div>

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
                    <template x-for="baris in (hasil.info || [])" :key="baris">
                        <div class="text-xs font-semibold text-blue-700" x-text="baris"></div>
                    </template>
                    <template x-if="hasil.berat">
                        <div class="flex items-center justify-between gap-2 mt-1">
                            <div class="text-xs text-gray-600">
                                Berat <span x-text="hasil.qty"></span> pcs:
                                akrilik <span class="font-semibold" x-text="kg(hasil.berat.akrilik_kg * hasil.qty)"></span>
                                &middot; volumetrik <span class="font-semibold" x-text="kg(hasil.berat.volumetrik_kg * hasil.qty)"></span>
                            </div>
                            <button type="button" @click="keOngkir()"
                                    class="shrink-0 border border-blue-300 bg-white text-blue-700 hover:bg-blue-50 rounded px-2 py-1 text-xs font-semibold">Cek ongkir</button>
                        </div>
                    </template>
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
            @include('erp.analisa.harga-custom._simpan-pesanan', [
                'sumberQ' => 'hasilQ', 'percakapanId' => ($terpilih ?? null)?->id,
                'urlCari' => route('crm.inbox.harga-custom.pesanan'), 'urlSimpan' => route('crm.inbox.harga-custom.pesanan.simpan'),
            ])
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
@include('erp.analisa.harga-custom._simpan-pesanan-js')
<script>
    function hargaCustomCrm(draf = null, urlDraf = null) {
        return {
            html: '', kategori: '', memuat: false, sibuk: false, hasil: null, hasilQ: '', galat: [], tersalin: false,
            // Draft isian: query string form terakhir ("kategori=...&p=...&bahan[utama]=...").
            draf, urlDraf,
            kunciLokal: 'crm-harga-custom-draft',
            jamSimpan: null, adaDraft: false,

            async muat(kode, simpanBaru = true) {
                let q = '';
                let pulihkan = false;
                if (kode) {
                    this.kategori = kode;           // ganti produk = isian baru
                    q = 'kategori=' + encodeURIComponent(kode);
                } else if (this.html) {
                    return; // sudah dimuat; buka tab lagi tidak mengulang
                } else {
                    if (!this.urlDraf) this.draf = localStorage.getItem(this.kunciLokal);
                    if (this.draf) {
                        q = this.draf;
                        pulihkan = true;
                        this.kategori = new URLSearchParams(q).get('kategori') || '';
                    }
                }
                this.memuat = true;
                this.hasil = null;
                this.galat = [];
                try {
                    const r = await fetch(@js(route('crm.inbox.harga-custom.form')) + (q ? '?' + q : ''), { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' } });
                    this.html = r.ok ? await r.text() : '<p class="text-xs text-red-600">Gagal memuat isian harga custom.</p>';
                } finally {
                    this.memuat = false;
                }
                this.adaDraft = pulihkan;
                // Isian lama dipulihkan → langsung hitung ulang supaya harganya tampil lagi (harga terbaru).
                if (pulihkan) {
                    this.$nextTick(() => {
                        const form = this.formIsian();
                        if (form) this.hitung(form, true);
                    });
                } else if (kode && simpanBaru) {
                    this.$nextTick(() => this.simpan());
                }
            },

            /* ---------------------------------------------- draft isian per chat */
            // Lewat $refs, BUKAN this.$el: di Alpine 3 $el = elemen pemicu kejadian. Dari tombol
            // "Hitung harga" $el = <form> itu sendiri → querySelector('form') null → draft
            // tersimpan KOSONG dan isian hilang saat chat dibuka lagi (10 Des 2026).
            formIsian() {
                return this.$refs.wadah?.querySelector('form') ?? null;
            },

            simpanNanti() {
                clearTimeout(this.jamSimpan);
                this.jamSimpan = setTimeout(() => this.simpan(), 800);
            },

            simpan(kosong = false) {
                const form = this.formIsian();
                if (!kosong && !form) return; // isian belum termuat: jangan pernah menghapus draft diam-diam
                const q = kosong ? null : new URLSearchParams(new FormData(form)).toString();
                if (q === this.draf) return;
                this.draf = q;
                this.adaDraft = !!q;
                if (!this.urlDraf) {
                    q ? localStorage.setItem(this.kunciLokal, q) : localStorage.removeItem(this.kunciLokal);
                    return;
                }
                fetch(this.urlDraf, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                    },
                    body: JSON.stringify({ bagian: 'custom', data: q ? { q } : null }),
                // Sengaja diam saat gagal: draft cuma kenyamanan, seperti draft tab Pesanan.
                }).catch(() => {});
            },

            kosongkan() {
                clearTimeout(this.jamSimpan);
                this.simpan(true);
                this.html = '';
                this.kategori ? this.muat(this.kategori, false) : this.muat();
            },

            async hitung(form, diam = false) {
                this.sibuk = true;
                this.galat = [];
                try {
                    const q = new URLSearchParams(new FormData(form)).toString();
                    const r = await fetch(@js(route('crm.inbox.harga-custom.hitung')) + '?' + q, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                    const j = await r.json();
                    if (j.ok) {
                        this.hasilQ = q;        // isian yang menghasilkan angka ini, untuk "Simpan ke pesanan"
                        this.hasil = j;
                        this.simpan();
                    } else if (diam) {
                        this.hasil = null;      // draft belum lengkap: tampilkan isiannya saja, tanpa galat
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

            kg(v) {
                return (Math.round(v * 100) / 100).toLocaleString('id-ID') + ' kg';
            },

            /*
             * Berat ke tab Ongkir sebagai satu baris penimbang (tanpa id produk — tidak ikut ke
             * keranjang pesanan), lalu pindah tab. Berat = terbesar antara akrilik & volumetrik
             * (yang ditagih kurir); dimensi = ukuran luar + bubble. Pola sama dengan keOngkir()
             * di tab Pesanan: baris dikirim DULU supaya tab Ongkir tidak menarik keranjang Pesanan.
             */
            keOngkir() {
                const b = this.hasil?.berat;
                if (!b) return;
                window.dispatchEvent(new CustomEvent('hitung-ulang-ongkir', {
                    detail: { produk: [{ id: null, nama: b.nama, harga: 0, berat: b.gram, qty: this.hasil.qty || 1, dim: b.dim }] },
                }));
                window.dispatchEvent(new CustomEvent('buka-tab', { detail: { tab: 'ongkir' } }));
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

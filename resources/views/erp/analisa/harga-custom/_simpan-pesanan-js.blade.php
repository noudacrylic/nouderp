<script>
    // Tombol "Simpan ke pesanan" (partial _simpan-pesanan). Dipasang sekali per halaman.
    window.simpanKePesanan = window.simpanKePesanan || function (urlCari, urlSimpan, percakapan) {
        return {
            q: '', open: false, cari: '', daftar: [], memuat: false, pilih: '', ganti: '1', sibuk: false, galat: '', tersimpan: '', urut: 0,
            // Hitungan baru → keadaan "tersimpan" milik hitungan lama tidak berlaku lagi.
            pakai(q) {
                if (q === this.q) return;
                this.q = q;
                this.tersimpan = '';
                this.galat = '';
            },
            buka() {
                this.open = true;
                this.pilih = '';
                this.galat = '';
                this.muat();
            },
            terpilih() {
                return this.daftar.find(o => o.kunci === this.pilih) || null;
            },
            async muat() {
                const urut = ++this.urut;
                this.memuat = true;
                try {
                    const p = new URLSearchParams({ q: this.cari });
                    if (percakapan) p.set('percakapan', percakapan);
                    const r = await fetch(urlCari + '?' + p, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                    const j = await r.json();
                    if (urut !== this.urut) return; // jawaban ketikan lama
                    this.daftar = j.hasil || [];
                    if (!this.terpilih()) this.pilih = this.daftar.length === 1 ? this.daftar[0].kunci : '';
                } catch (e) {
                    if (urut === this.urut) this.galat = 'Gagal memuat pesanan.';
                } finally {
                    if (urut === this.urut) this.memuat = false;
                }
            },
            async simpan() {
                const o = this.terpilih();
                if (!o || this.sibuk) return;
                this.sibuk = true;
                this.galat = '';
                try {
                    const r = await fetch(urlSimpan, {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content ?? '',
                        },
                        body: JSON.stringify({ q: this.q, sales_order_id: o.so_id, product_id: o.product_id, ganti: o.lama ? this.ganti === '1' : true }),
                    });
                    const j = await r.json().catch(() => ({}));
                    if (r.ok && j.ok) {
                        this.tersimpan = j.pesan;
                        this.open = false;
                    } else {
                        this.galat = (j.errors ? Object.values(j.errors).flat().join(' ') : '') || 'Gagal menyimpan.';
                    }
                } catch (e) {
                    this.galat = 'Gagal menyimpan. Periksa koneksi.';
                } finally {
                    this.sibuk = false;
                }
            },
        };
    };
</script>

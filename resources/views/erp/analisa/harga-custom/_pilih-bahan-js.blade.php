<script>
    // Pilihan bahan berpencarian (partial _pilih-bahan). Dipasang sekali per halaman.
    window.pilihBahan = window.pilihBahan || function (opsi, nilai, kosong) {
        return {
            opsi, nilai, kosong, buka: false, cari: '',
            tampil() {
                const o = this.opsi.find(x => x.id === this.nilai);
                if (o) return o.sku;
                return this.kosong !== null ? this.kosong : '— pilih bahan —';
            },
            saring() {
                const q = this.cari.trim().toLowerCase();
                if (!q) return this.opsi;
                return this.opsi.filter(o => o.sku.toLowerCase().includes(q) || o.nama.toLowerCase().includes(q));
            },
            bukaDaftar() {
                this.buka = !this.buka;
                if (this.buka) {
                    this.cari = '';
                    this.$nextTick(() => this.$refs.cari.focus());
                }
            },
            pilih(id) {
                this.nilai = id;
                this.buka = false;
                this.$nextTick(() => this.$refs.nilai.dispatchEvent(new Event('change', { bubbles: true })));
            },
            pilihPertama() {
                const o = this.saring()[0];
                if (o) this.pilih(o.id);
            },
        };
    };
</script>

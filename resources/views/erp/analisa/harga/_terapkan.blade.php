{{--
    Tombol "Terapkan ke marketplace" (hanya ada di kanal Website).

    Dua hal yang dikerjakan di sini, dan keduanya penting:

    1. Harga yang dikirim diambil dari kolom yang SEDANG DIKETIK, bukan dari yang tersimpan.
       Tanpa ini orang mengetik harga baru, menekan tombol ini, lalu seluruh marketplace
       disamakan dengan harga lama — tanpa satu pun tanda bahwa yang berlaku bukan angka
       yang barusan diketik.

    2. Konfirmasi yang menyebut kanalnya satu per satu, LENGKAP dengan harganya: harga tiap
       kanal dihitung dari harga dasar dengan rumus config/harga_kanal.php (cermin JS dari
       App\Modules\Analysis\Support\HargaKanal — server tetap menghitung ulang sendiri). Tombol ini menimpa harga khusus
       tiap marketplace sekaligus mengirimnya ke toko sungguhan; sekali tekan, harga di
       Shopee & Tokopedia benar-benar berubah. Itu bukan aksi yang boleh terjadi karena
       kursor meleset.
--}}
<script>
(function () {
    const tabel = document.getElementById('tabel-harga');
    if (!tabel) return;

    const KANAL = @json($kanalPasar);
    const RUMUS = @json(config('harga_kanal'));
    const LABEL = @json($channels->reject(fn ($c) => $c['kind'] === 'internal')->pluck('label', 'key'));

    const naik = function (x) {
        x = Math.round(x * 100) / 100;
        return x < RUMUS.batas_bulat_ratusan ? Math.ceil(x / 100) * 100 : Math.ceil((x + 100) / 500) * 500 - 100;
    };
    const hargaKanal = function (dasar, kanal) {
        const aturan = RUMUS.kanal[kanal];
        if (!aturan) return null;
        const shopee = naik(dasar / (1 - RUMUS.web_lebih_murah_persen / 100));
        if (kanal === 'shopee' || aturan.ikut === 'shopee') return shopee;
        const acuan  = RUMUS.kanal.shopee;
        const bersih = shopee * (1 - acuan.persen / 100) - acuan.tetap;
        const harga  = (bersih + (aturan.tetap || 0)) / (1 - aturan.persen / 100);
        return harga <= shopee ? shopee : naik(harga);
    };

    tabel.addEventListener('submit', function (e) {
        const form = e.target.closest('.js-terapkan');
        if (!form) return;

        const baris = form.closest('tr');
        const input = baris.querySelector('.js-harga');
        // Input rupiah diketik dengan titik ribuan; ambil digitnya saja.
        const harga = parseInt(String(input ? input.value : '').replace(/[^\d]/g, ''), 10) || 0;

        if (!harga) {
            e.preventDefault();
            alert('Isi harga dasarnya dulu — harga semua marketplace dihitung dari angka ini.');
            if (input) input.focus();
            return;
        }

        const nama = (baris.querySelector('td .font-semibold') || {}).textContent || 'produk ini';
        const rp   = function (v) { return 'Rp' + Number(v).toLocaleString('id-ID'); };
        const daftar = Object.keys(RUMUS.kanal)
            .filter(function (k) { return LABEL[k]; })
            .map(function (k) { return '• ' + LABEL[k] + ': ' + rp(hargaKanal(harga, k)); })
            .join('\n');

        if (!confirm(
            nama.trim() + '\n\n'
            + 'Harga dasar ' + rp(harga) + ' (web, ERP, Kasir) akan disimpan. Harga marketplace dihitung darinya:\n'
            + daftar + '\n\n'
            + 'Semuanya langsung dikirim ke tokonya. Harga khusus kanal yang berbeda akan ditimpa. Lanjutkan?'
        )) {
            e.preventDefault();
            return;
        }

        form.querySelector('input[name="price"]').value = harga;
    });
})();
</script>

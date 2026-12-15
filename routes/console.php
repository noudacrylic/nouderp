<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('production:auto-manage-sessions')->everyMinute();
// Sinyal mesin CNC lewat LAN (server satu jaringan dgn mesin): pantau ±55 dtk tiap menit.
Schedule::command('cnc:pantau')->everyMinute()->name('cnc-pantau')->withoutOverlapping(5)->runInBackground();
Schedule::command('production:run-auto')->everyThirtyMinutes();

// Periode akuntansi — buat periode bulan berjalan otomatis tiap tanggal 1 jam 00:01
Schedule::command('period:ensure-current')
    ->monthlyOn(1, '00:01')->name('ensure-current-period')->withoutOverlapping();

// Periode penggajian/absensi — buat periode bulan berjalan otomatis tiap tanggal 1 jam 00:01
Schedule::command('periode-gaji:ensure-current')
    ->monthlyOn(1, '00:01')->name('ensure-current-payroll-period')->withoutOverlapping();

// Kotak Porto: unggahan HP yang tak pernah dilampirkan ke kartu Meja dibuang (config galeri.kotak_hari).
Artisan::command('galeri:sapu-kotak', function () {
    $this->info(app(\App\Modules\Galeri\Services\KotakPortoService::class)->sapu() . ' berkas Kotak Porto dibuang.');
})->purpose('Buang berkas Kotak Porto yang tak dilampirkan');
Schedule::command('galeri:sapu-kotak')->dailyAt('03:30')->name('galeri-sapu-kotak')->withoutOverlapping();

// Video Packing: lewat masa simpan (config packing.simpan_hari) dibuang; pesanan yang punya retur disimpan.
Artisan::command('packing:sapu-video', function () {
    $this->info(app(\App\Modules\POS\Services\PackingVideoService::class)->sapu() . ' video packing dibuang.');
})->purpose('Buang video packing yang lewat masa simpan');
Schedule::command('packing:sapu-video')->dailyAt('03:45')->name('packing-sapu-video')->withoutOverlapping();

// Alarm Telegram bila mount NAS video packing putus (jam kerja; sekali per episode + ulang tiap 2 jam).
Artisan::command('packing:pantau-nas', function () {
    $this->info(app(\App\Modules\POS\Services\PackingVideoService::class)->pantau());
})->purpose('Kabari owner via Telegram bila NAS video packing tidak tersambung');
Schedule::command('packing:pantau-nas')->everyFiveMinutes()->name('packing-pantau-nas')->withoutOverlapping(10);

// Bank kata kunci SEO. Riset AI (±1–3 menit/jenis) tak boleh di request web: tombol di halaman
// hanya menandai riset_diminta_at, penjadwal tiap menit mengerjakan satu jenis.
Artisan::command('seo:riset-kata-kunci {jenis? : id atau nama jenis} {--antrean : kerjakan satu jenis yang diminta dari halaman}', function () {
    $svc = app(\App\Modules\Seo\Services\RisetKataKunciService::class);
    $q = \App\Modules\Seo\Models\SeoJenis::query();
    if ($this->option('antrean')) {
        $q->whereNotNull('riset_diminta_at')->orderBy('riset_diminta_at')->limit(1);
    } elseif ($j = $this->argument('jenis')) {
        $q->where(fn ($w) => $w->where('id', $j)->orWhere('nama', $j));
    } else {
        $q->where('aktif', true)->orderBy('urutan');
    }
    foreach ($q->get() as $jenis) {
        try {
            $h = $svc->riset($jenis);
            $this->info("{$jenis->nama}: {$h['baru']} baru, {$h['ada']} sudah ada, {$h['cari']} pencarian, Rp{$h['biaya_rp']}");
            // Lalu saran Google Autocomplete (gratis) — bukti kata yang benar-benar sering diketik.
            try {
                $a = app(\App\Modules\Seo\Services\AutocompleteService::class)->jalankan($jenis->fresh());
                $this->info("  Autocomplete: {$a['baru']} baru, {$a['terlihat']} sudah ada");
                $k = app(\App\Modules\Seo\Services\KelompokKataKunciService::class)->kelompokkan();
                $this->info("  Diperiksa AI: {$k['berubah']} dipindah/dinonaktifkan");
                app(\App\Modules\Seo\Services\SkorKataKunciService::class)->hitung();
            } catch (\Throwable $e) {
                $this->warn('  Autocomplete gagal: ' . $e->getMessage()); // riset AI tetap tercatat berhasil
            }
        } catch (\Throwable $e) {
            $jenis->update(['riset_diminta_at' => null, 'riset_ringkasan' => 'Gagal: ' . mb_substr($e->getMessage(), 0, 200)]);
            $this->error("{$jenis->nama}: " . $e->getMessage());
        }
    }
})->purpose('Riset kata kunci SEO per jenis produk (Claude + pencarian web)');
Schedule::command('seo:riset-kata-kunci --antrean')->everyMinute()->name('seo-riset-antrean')->withoutOverlapping(30)->runInBackground();

Artisan::command('seo:tarik-gsc', function () {
    $gsc = app(\App\Modules\Seo\Services\SearchConsoleService::class);
    if (!$gsc->tersambung()) return $this->warn('Search Console belum disambungkan (kunci service account belum dipasang).');
    $h = $gsc->tarik();
    $this->info("{$h['baris']} kata pencarian ditarik, {$h['baru']} kata baru.");
    // Kata baru langsung dikelompokkan AI (Haiku, murah); gagal tak menggagalkan tarikan.
    try {
        $k = app(\App\Modules\Seo\Services\KelompokKataKunciService::class)->kelompokkan();
        $this->info("Dikelompokkan AI: {$k['diperiksa']} diperiksa, {$k['berubah']} berubah.");
        app(\App\Modules\Seo\Services\SkorKataKunciService::class)->hitung();
    } catch (\Throwable $e) {
        $this->warn('Kelompok AI gagal: ' . $e->getMessage());
    }
})->purpose('Tarik kata pencarian Google Search Console ke bank kata kunci');

// Laporan "tampil tapi tak diklik" + usulan judul/deskripsi AI. Tombol halaman menandai antrean;
// otomatis tiap Senin pagi (data GSC seminggu terakhir sudah masuk).
Artisan::command('seo:saran-halaman {--antrean : hanya bila diminta dari halaman}', function () {
    if ($this->option('antrean') && !\Illuminate\Support\Facades\Cache::pull(\App\Modules\Seo\Services\SaranHalamanService::KUNCI_ANTREAN)) return;
    if (!app(\App\Modules\Seo\Services\SearchConsoleService::class)->tersambung()) return $this->warn('Search Console belum disambungkan.');
    try {
        $h = app(\App\Modules\Seo\Services\SaranHalamanService::class)->susun();
        \Illuminate\Support\Facades\Cache::forever('seo.saran.terakhir', ['waktu' => now()->toDateTimeString()] + $h);
        $this->info("{$h['halaman']} halaman tampil-tapi-tak-diklik, {$h['diusulkan']} diberi usulan.");
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Cache::forever('seo.saran.terakhir', ['waktu' => now()->toDateTimeString(), 'galat' => mb_substr($e->getMessage(), 0, 300)]);
        $this->error($e->getMessage());
    }
})->purpose('Laporan halaman tampil tapi tak diklik + usulan judul/deskripsi (Claude)');
Schedule::command('seo:saran-halaman --antrean')->everyMinute()->name('seo-saran-antrean')->withoutOverlapping(30)->runInBackground();
Schedule::command('seo:saran-halaman')->weeklyOn(1, '05:00')->name('seo-saran-mingguan')->withoutOverlapping();

Artisan::command('seo:autocomplete {jenis? : id atau nama jenis; kosong = semua jenis aktif}', function () {
    $q = \App\Modules\Seo\Models\SeoJenis::where('aktif', true)->orderBy('urutan');
    if ($j = $this->argument('jenis')) $q->where(fn ($w) => $w->where('id', $j)->orWhere('nama', $j));
    foreach ($q->get() as $jenis) {
        $a = app(\App\Modules\Seo\Services\AutocompleteService::class)->jalankan($jenis);
        $this->info("{$jenis->nama}: {$a['baru']} baru, {$a['terlihat']} sudah ada ({$a['permintaan']} ketikan)");
    }
    $k = app(\App\Modules\Seo\Services\KelompokKataKunciService::class)->kelompokkan();
    $this->info("Diperiksa AI: {$k['diperiksa']} kata, {$k['berubah']} pindah/nonaktif.");
    app(\App\Modules\Seo\Services\SkorKataKunciService::class)->hitung();
})->purpose('Ambil saran Google Autocomplete per jenis ke bank kata kunci (gratis)');

Artisan::command('seo:skor', function () {
    $h = app(\App\Modules\Seo\Services\SkorKataKunciService::class)->hitung();
    $this->info("{$h['dinilai']} kata dinilai: {$h['utama']} Utama, {$h['pendukung']} Pendukung.");
})->purpose('Hitung skor & peran Utama/Pendukung kata kunci per jenis');
Schedule::command('seo:skor')->dailyAt('04:40')->name('seo-skor')->withoutOverlapping();

Artisan::command('seo:kelompokkan', function () {
    $k = app(\App\Modules\Seo\Services\KelompokKataKunciService::class)->kelompokkan();
    $this->info("{$k['diperiksa']} kata diperiksa, {$k['berubah']} berubah jenis.");
    app(\App\Modules\Seo\Services\SkorKataKunciService::class)->hitung();
})->purpose('Kelompokkan kata kunci tanpa jenis / hasil alias ke jenis produk (Claude Haiku)');
Schedule::command('seo:tarik-gsc')->dailyAt('04:10')->name('seo-tarik-gsc')->withoutOverlapping();

// Hutang PPh Final UMKM masa bulan lalu (Dr 5012 / Cr 2114). Tombol manual: rincian masa Laporan Pajak.
Schedule::command('pajak:bukukan-hutang')
    ->monthlyOn(1, '02:15')->name('pajak-bukukan-hutang')->withoutOverlapping();

// Auto-attendance batch DINONAKTIFKAN (2026-06-17): jam absensi WAJIB 100% dari log
// fingerprint asli (via AdmsService::mergeIntoAttendance). Auto-inject dulu memfabrikasi
// jam masuk 08:00 / pulang 16:00 / lembur 20:00 untuk karyawan tanpa scan — termasuk di hari
// libur nasional (16:00 "pulang" padahal tak ada scan) sehingga absensi TIDAK sesuai log.
// Hari kerja tanpa scan kini tampil kosong; izin/sakit/cuti/lupa-absen diisi manual HRD
// lewat dropdown status / Upload Excel. Lihat AutoAttendanceService (kini tak terjadwal).

// Task Manager — generate tugas terjadwal setiap 5 menit
Schedule::call(fn() => app(\App\Modules\Tasks\Services\TaskScheduleService::class)->runScheduled())
    ->everyFiveMinutes()->name('task-scheduler')->withoutOverlapping(60);

// Pengingat absensi karyawan (Web Push) — cek tiap 5 menit sesuai jadwal masing-masing.
Schedule::command('sdm:send-attendance-reminders')
    ->everyFiveMinutes()->name('attendance-reminders')->withoutOverlapping(60);

// withoutOverlapping() tanpa angka = kunci kedaluwarsa 24 JAM. Proses yang mati di tengah jalan
// (reboot 28/9 05:12) meninggalkan kunci → tugas berhenti diam-diam seharian. Tugas sering diberi
// batas 60 menit (≫ durasi run terlama; sync-orders ±12–20 menit).
// Jubelio — sinkron pesanan tiap 5 menit, retur tiap 15 menit (andalan localhost; webhook akselerator).
// Shopee Open Platform: jaga access token hidup (refresh token ikut bergeser 30 hari).
Schedule::command('shopee:perbarui-token')->hourly()->name('shopee-perbarui-token')->withoutOverlapping(30);
// Ingatkan (Telegram) sebelum Live Partner Key Shopee kedaluwarsa / bila toko Live perlu dihubungkan ulang.
Schedule::command('shopee:ingatkan-kedaluwarsa')->dailyAt('08:00')->name('shopee-ingatkan-kedaluwarsa');
// Meja Kerja Admin: Skill Admin → task (QC, desain, persetujuan owner) + tutup otomatis.
Schedule::command('meja-kerja:sinkron')->everyTwoMinutes()->name('meja-kerja-sinkron')->withoutOverlapping(10);
// Shopee tahap 2 (bayangan, baca saja): pesanan tiap 15 menit. Katalog/peta SKU tiap jam
// sejak tahap 3 (30 Okt 2026): kolom "Di marketplace" Analisa ▸ Harga kanal Shopee membacanya.
Schedule::command('shopee:tarik-bayangan --jam=1')->everyFifteenMinutes()->name('shopee-tarik-bayangan')->withoutOverlapping(30);
Schedule::command('shopee:tarik-bayangan --katalog --jam=1')->hourlyAt(40)->name('shopee-tarik-katalog')->withoutOverlapping(60);
// Chat Shopee → CRM — cadangan Live Push (/shopee/push). Riwayat lama: jalankan manual `shopee:tarik-chat --riwayat --halaman=0`.
Schedule::command('shopee:tarik-chat')->everyMinute()->name('shopee-tarik-chat')->withoutOverlapping(10);
// Tahap 1b — mutasi saldo Shopee via API → draft Transfer (penarikan) & Pengeluaran (iklan).
Schedule::command('shopee:tarik-saldo')->hourlyAt(20)->name('shopee-tarik-saldo')->withoutOverlapping(30);
// Iklan Shopee (baca saja): daftar, saldo & kinerja per jam; harian 7 hari karena pesanan atribusi broad menyusul.
Schedule::command('shopee:tarik-iklan --hari=1')->hourlyAt(5)->name('shopee-tarik-iklan')->withoutOverlapping(30);
Schedule::command('shopee:tarik-iklan --hari=7')->dailyAt('04:35')->name('shopee-tarik-iklan-7hari')->withoutOverlapping(30);
// Jadwal jam ramai + rotasi kelompok iklan tiap 5 menit (menit 1, 6, 11, …). Sejak modal Shopee
// naik ke Rp100 rb (1 Des), iklan yang baru dilanjutkan bisa menghabiskan Rp20 rb+ dalam 30 menit,
// jadi modal ERP perlu dicek lebih rapat.
Schedule::command('shopee:jadwal-iklan')->cron('1-59/5 * * * *')->name('shopee-jadwal-iklan')->withoutOverlapping(10);
// Rincian potongan pesanan Shopee (escrow) + penyesuaian retur setelah dana dilepas — angka kartu Potongan Marketplace.
Schedule::command('shopee:tarik-rincian-dana')->everyThirtyMinutes()->name('shopee-tarik-rincian-dana')->withoutOverlapping(30);
// Manajer Admin — retur Shopee yang dibatalkan pembeli ditutup & fakturnya dicairkan sesuai rincian dana.
Schedule::command('shopee:retur-tidak-jadi')->hourlyAt(35)->name('shopee-retur-tidak-jadi')->withoutOverlapping(30);
// Manajer Admin — paket hilang yang sudah diganti Shopee diposting sesuai rincian dana.
Schedule::command('shopee:retur-paket-hilang')->hourlyAt(50)->name('shopee-retur-paket-hilang')->withoutOverlapping(30);
// Status pengajuan retur Shopee → shopee_returns (bahan kartu retur Meja Kerja); hasil final → draft diisi Manajer Admin.
Schedule::command('shopee:tarik-retur')->everyFifteenMinutes()->name('shopee-tarik-retur')->withoutOverlapping(30);
// Ulasan pembeli Shopee → shopee_ulasan + draf balasan AI ulasan jelek (kartu Balas ulasan, Meja Layanan).
Schedule::command('shopee:tarik-ulasan')->everyFifteenMinutes()->name('shopee-tarik-ulasan')->withoutOverlapping(30);
Schedule::command('shopee:retur-isi-hasil')->hourlyAt(10)->name('shopee-retur-isi-hasil')->withoutOverlapping(30);
Schedule::command('jubelio:sync-orders')->everyFiveMinutes()->name('jubelio-sync-orders')->withoutOverlapping(60);
Schedule::command('jubelio:sync-returns')->everyFifteenMinutes()->name('jubelio-sync-returns')->withoutOverlapping(60);
// Jubelio stok — push perubahan tiap 5 menit (near-realtime), rekonsiliasi penuh tiap 2 jam.
Schedule::command('jubelio:push-stock')->everyFiveMinutes()->name('jubelio-push-stock')->withoutOverlapping(60);
Schedule::command('jubelio:reconcile-stock')->everyTwoHours()->name('jubelio-reconcile-stock')->withoutOverlapping(110);
// Jubelio harga — push perubahan harga tiap 15 menit (promo tetap diatur di Jubelio).
Schedule::command('jubelio:push-prices')->everyFifteenMinutes()->name('jubelio-push-prices')->withoutOverlapping(60);
// Pengiriman — segarkan status kurir Jubelio Shipment & tandai paket yang sudah sampai.
// Webhook Jubelio yang jadi andalan (real-time); ini penyapu bila ada webhook yang terlewat.
Schedule::command('shipping:sync-status')->everyThirtyMinutes()->name('shipping-sync-status')->withoutOverlapping(60);
Schedule::command('shipping:tangkap-driver')->everyFiveMinutes()->name('shipping-tangkap-driver')->withoutOverlapping(10);
// Store — garbage collector media: hapus file foto/video yang sudah di-soft-delete
// & lewat masa jeda (config store.media_gc_days). Harian dini hari.
// Antrean notifikasi WhatsApp pelanggan. Tiap 5 menit: pesan "siap diambil" yang
// ditunda ke jam buka berangkat sendiri tanpa ada yang perlu menekan tombol.
Schedule::command('crm:kirim-notifikasi')->everyFiveMinutes()->name('crm-kirim-notifikasi')->withoutOverlapping(60);

// Denyut jantung sesi WAHA. Sesi yang putus TIDAK menimbulkan gejala apa pun:
// ERP tetap mengantre dengan rapi, cuma pelanggan tak menerima apa-apa. Kalau
// hanya diperiksa saat mengirim, jeda antar-pesanan bisa berjam-jam.
// Titipan "kabari kalau stok ada". Observer stok sudah menyalakan pemeriksaan
// seketika; ini jaring pengaman untuk perubahan stok yang tidak lewat ledger
// (impor, koreksi langsung, perintah yang mematikan event model).
Schedule::command('crm:cek-stok-titipan')->everyFifteenMinutes()->name('crm-cek-stok-titipan')->withoutOverlapping(60);

// Karyawan virtual CS Shopee, mode SARAN: usulan balasan untuk chat Shopee yang belum dibalas
// (tidak mengirim apa pun). Mati selama CRM_AGEN_SARAN_AKTIF=false.
Schedule::command('crm:saran-ai')->everyMinute()->name('crm-saran-ai')->withoutOverlapping(10)->runInBackground();

// Pesanan Ambil di Toko yang barangnya sudah siap: pemindaian otomatis DIMATIKAN
// 22 Okt 2026. Barang stok siap langsung masuk bucket Siap Proses/Belum Lunas begitu
// dibayar, sehingga pemindaian ini menandai "Siap Diambil" (dan mengabari pembeli)
// sebelum ada yang menyiapkan barangnya. Kini hanya tombol "Tandai Siap Diambil" di
// Pemrosesan Pesanan; command `pos:pindai-siap-diambil` tetap ada untuk dijalankan manual.
// Schedule::command('pos:pindai-siap-diambil')->everyFifteenMinutes()->name('pos-pindai-siap-diambil')->withoutOverlapping(60);
// 1 Des 2026 (keputusan owner, sementara): pesanan ambil-toko yang semua OP-nya SELESAI ditandai
// siap otomatis → pembeli dikabari. Selesai produksi = barangnya terbukti ada, beda dengan stok siap
// yang membuat pemindaian penuh di atas dimatikan. Pesanan tanpa OP tetap lewat tombol.
Schedule::command('pos:pindai-siap-diambil --selesai-produksi')->everyFiveMinutes()->name('pos-siap-diambil-selesai-produksi')->withoutOverlapping(30);
// Kabari pembeli pesanan kirim yang barangnya siap tapi belum lunas (tanpa tautan bayar).
Schedule::command('pos:pindai-pelunasan')->everyFifteenMinutes()->name('pos-pindai-pelunasan')->withoutOverlapping(60);

// Penagihan pesanan yang tautan bayarnya belum dibayar — dan pembatalan yang
// lewat batas. SEKALI SEHARI di jam kerja: jadwalnya berbasis hari penuh, jadi
// jalan berkali-kali sehari tak menghasilkan apa pun selain risiko, dan pesan
// tagihan yang tiba tengah malam mengundang blokir.
// Pengingat jatuh tempo pesanan tempo (H-3 & hari-H). Jalur RESMI berbayar,
// apa pun driver yang sedang dipilih — lihat TemplateResmi::wajibResmi().
Schedule::command('crm:ingatkan-jatuh-tempo')->dailyAt('09:00')->name('crm-ingatkan-jatuh-tempo')->withoutOverlapping();

Schedule::command('crm:tagih-pembayaran')->dailyAt('09:15')->name('crm-tagih-pembayaran')->withoutOverlapping();

// Pancingan jendela 24 jam. Tiap 15 menit karena jendela habis di menit mana
// saja: jarak antar-jalan itulah yang menentukan seberapa mepet pancingan
// terkirim, dan yang terkirim lima menit sebelum tutup hampir pasti mubazir.
Schedule::command('crm:pancing-jendela')->everyFifteenMinutes()->name('crm-pancing-jendela')->withoutOverlapping(60);

// Close otomatis chat Selesai & Tanya Harga yang sepi 3 hari (distributor tidak pernah). Ada tombol manualnya di layar CRM > Label.
Schedule::command('crm:tutup-otomatis')->hourly()->name('crm-tutup-otomatis')->withoutOverlapping(60);

// Chat yang sepi 3 hari (pesan terakhir dari toko, tanpa pesanan berjalan) dilepas ke AI — 7 Des 2026.
Schedule::command('crm:lepas-ke-ai')->hourly()->name('crm-lepas-ke-ai')->withoutOverlapping(60);

// Follow-up penawaran AI (7 Des 2026): nilai antrean & kirim maks 1 pesan per jalan — jam, batas
// harian, jeda acak & rem diatur FollowupService. Tiap 5 menit supaya jedanya terasa alami.
Schedule::command('crm:followup')->everyFiveMinutes()->name('crm-followup')->withoutOverlapping(30);

// Sapaan request nama instansi (7 Des 2026): pesanan Shopee KS/BC tanpa catatan & tanpa chat
// disapa; tanpa balasan sampai jam 12.00 → kartu Desain jadi stiker standar. SapaDesainService.
Schedule::command('crm:sapa-desain')->everyFiveMinutes()->name('crm-sapa-desain')->withoutOverlapping(30);

// Tombol "Tarik pesan tertinggal" (Pengaturan → WAHA): impor riwayat nomor utama bila diminta.
Schedule::command('crm:tarik-tertinggal-waha')->everyMinute()->name('crm-tarik-tertinggal-waha')->withoutOverlapping(30)->runInBackground();
Schedule::command('crm:pantau-waha')->everyFiveMinutes()->name('crm-pantau-waha')->withoutOverlapping(60);

// Lampiran chat diunduh ke penyimpanan sendiri secepat mungkin: media di sisi
// Meta hanya bertahan ~30 hari, dan diskusi custom menggantung lebih lama.
Schedule::command('crm:unduh-lampiran')->everyMinute()->name('crm-unduh-lampiran')->withoutOverlapping(60);

// Nama profil WhatsApp untuk lead yang masih tampil sebagai nomor. Webhook tidak
// membawa nama, jadi ditanyakan ke vendor — hanya untuk yang belum bernama.
Schedule::command('crm:ambil-nama-kontak')->everyMinute()->name('crm-ambil-nama-kontak')->withoutOverlapping(60);

// Penyapu masa simpan — hanya lampiran yang tidak tertaut dokumen ERP.
Schedule::command('crm:gc-lampiran')->dailyAt('03:20')->name('crm-gc-lampiran')->withoutOverlapping();

Schedule::command('store:gc-media')->dailyAt('03:10')->name('store-gc-media')->withoutOverlapping();

// Pembayaran toko online (Transfer Bank + Kode Unik, dan QRIS/QRISLY):
//  1) poll mutasi (email/moota) & cocokkan nominal unik → posting pembayaran, tiap 2 menit;
//  1b) poll status QRIS — jaring pengaman bila webhook QRISLY tak sampai (baca saja,
//      tidak generate QR sehingga tidak menambah biaya), tiap 2 menit;
//  2) eskalasi ke Telegram bila belum tercocokkan setelah N menit, tiap menit;
//  3) backstop auto-batal order belum-bayar yang kedaluwarsa (24 jam), tiap jam.
Schedule::command('payments:poll-mutations')->everyTwoMinutes()->name('payments-poll-mutations')->withoutOverlapping(60);
Schedule::command('payments:poll-qris')->everyTwoMinutes()->name('payments-poll-qris')->withoutOverlapping(60);
Schedule::command('payments:escalate')->everyMinute()->name('payments-escalate')->withoutOverlapping(60);
Schedule::command('payments:cancel-expired')->hourly()->name('payments-cancel-expired')->withoutOverlapping(60);

// Midtrans — jaring pengaman kalau notifikasi webhook tidak sampai (server restart, deploy
// berjalan, URL notifikasi salah). Tanpa ini pembayaran yang notifikasinya hilang tidak
// pernah tersusul. Tiap 15 menit sudah cukup: webhook tetap jalur utama yang seketika.
Schedule::command('midtrans:reconcile-pending')->everyFifteenMinutes()->name('midtrans-reconcile-pending')->withoutOverlapping(60);

// Midtrans — pencairan saldo ke bank (±04.15, email ±04.55) dicatat dari email "Payout Request".
// Tiap jam: kalau Gmail sempat gagal, jam berikutnya menyusul. Mati bila sakelar di Pengaturan → Midtrans mati.
Schedule::command('midtrans:catat-pencairan')->hourlyAt(20)->name('midtrans-catat-pencairan')->withoutOverlapping(30);

// Pengingat mutasi bank: email BRI dibaca tiap jam; mutasi yang 2 jam kemudian belum ada di
// buku dikirim ke Telegram owner (tombol akun → langsung tercatat). Mati bila sakelar di
// Pengaturan → Pembayaran mati.
Schedule::command('bank:mutasi-email')->hourlyAt(40)->name('bank-mutasi-email')->withoutOverlapping(30);

// Jubelio riwayat sinkron — buang log lebih lama dari 90 hari (jejak audit, bukan sumber kebenaran).
Schedule::call(fn() => \App\Modules\Marketplace\Jubelio\Models\JubelioSyncLog::where('created_at', '<', now()->subDays(90))->delete())
    ->dailyAt('02:30')->name('jubelio-prune-sync-logs');

// Analisa — hitung angka HPP/Harga/Kuota lebih dulu supaya halamannya terbuka seketika.
// Angkanya sudah dijaga sidik jari data (AnalysisCache), jadi kalau tidak ada yang berubah
// perintah ini hampir tanpa biaya; kalau ada, ongkos hitung ulang dibayar di sini, bukan
// oleh orang yang sedang membuka halaman.
Schedule::command('analisa:hangatkan')->everyFifteenMinutes()->name('analisa-hangatkan')->withoutOverlapping(60);

// Sapu entri cache yang sudah lewat masa berlakunya. Driver cache database TIDAK punya
// pembersih sendiri: entri kedaluwarsa cuma diabaikan saat dibaca, tidak pernah dihapus.
// Kunci cache Analisa mengandung sidik jari data, jadi setiap kali data berubah kunci
// ikut berganti dan entri lama ditinggalkan begitu saja sampai TTL 12 jamnya lewat —
// sementara isinya besar (satu jawaban waktu.buildAll ~330 KB). Ditambah penghangat yang
// jalan tiap 15 menit, tabel `cache` sempat menggelembung jadi 338 MB berisi 2.959 entri
// mati, dan ikut terbawa dump DB harian: ukurannya naik 5,9 MB -> 31,8 MB dalam 5 hari.
Schedule::call(fn () => DB::table('cache')->where('expiration', '<', now()->getTimestamp())->delete())
    ->hourly()->name('cache-prune-expired');

// Pelanggan kembar (nomor HP + nama sama) digabung otomatis. Observer sudah menangani
// yang baru disimpan; sapuan ini jaring pengaman bila observer gagal.
Schedule::command('pelanggan:gabung-kembar')->hourly()->name('pelanggan-gabung-kembar')->withoutOverlapping(60);

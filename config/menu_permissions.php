<?php

/*
|--------------------------------------------------------------------------
| Menu Permission Registry
|--------------------------------------------------------------------------
|
| Tree definisi semua menu/sub-menu di sidebar. Dipakai untuk:
| 1. Render daftar checkbox di halaman Settings → User & Akses
| 2. Resolve route name → menu_key di middleware EnsureMenuAccess
| 3. Render top-tabs partial generic
| 4. Wrap sidebar @if(user_can_access('xxx'))
|
| Field per leaf:
|   'label'          → display name
|   'url'            → URL (string langsung) atau dipakai oleh top-tabs/sidebar landing
|   'route_patterns' → pattern Str::is untuk match route name → menu_key
|
| Field per group:
|   'icon'           → emoji icon di sidebar/header
|   'always_visible' → true → semua user yang login bisa akses
|   'role_gate'      → [...]  → hanya role tertentu yang lihat
|
*/

return [

    'dashboard' => [
        'label' => 'Dashboard',
        'icon' => '🏠',
        // Semua user yang login boleh buka Dashboard. Bagian sensitif (keuangan/penjualan)
        // hanya dirender untuk super_admin & admin; role 'user' hanya lihat kartu operasional,
        // Stok Menipis, & Proses Produksi per Divisi (lihat erp/dashboard.blade.php $isAdmin).
        'always_visible' => true,
        'url' => '/erp/dashboard',
        'route_patterns' => ['dashboard', 'dashboard.*'],
    ],

    'tasks' => [
        'label' => 'Task Manager',
        'icon' => '✅',
        'children' => [
            // Tiap orang punya meja sendiri (isi dibatasi di controller) → selalu terlihat.
            // active_patterns: Tugas dari Owner (tasks.meja.tugas.*) & Riwayat ikut izin ini tapi punya tab sendiri.
            'tasks.meja'       => ['label' => 'Meja Kerja',      'url' => '/erp/tasks/meja',      'route_patterns' => ['tasks.meja.*', 'tasks.list'], 'active_patterns' => ['tasks.meja.index'], 'always_visible' => true],
            // Papan tugas pribadi: isinya hanya tugas milik sendiri (dibatasi di controller) → selalu terlihat.
            'tasks.saya'       => ['label' => 'Tugas saya',      'url' => '/erp/tasks',           'route_patterns' => ['tasks.index', 'tasks.move', 'tasks.status', 'tasks.create', 'tasks.store', 'tasks.show', 'tasks.edit', 'tasks.update', 'tasks.destroy', 'tasks.subtasks.*', 'tasks.visible_categories.*', 'tasks.priority', 'tasks.description', 'tasks.json', 'tasks.links.*', 'tasks.categories.*', 'tasks.schedules.*', 'tasks.unhide'], 'always_visible' => true],
            // Izin Manajer Admin (karyawan_virtual.akses), bukan pintu halaman lagi.
            'tasks.board'      => ['label' => 'Manajer Admin',   'url' => '/erp/tasks',           'hidden' => true, 'route_patterns' => []],
        ],
        // Tab pintasan, bukan izin menu: tidak ikut daftar centang di User & Akses.
        'tab_tambahan' => [
            ['label' => 'Tugas dari Owner', 'url' => '/erp/tasks/meja/tugas', 'route_patterns' => ['tasks.meja.tugas.*'], 'badge' => 'tugas_owner'],
            ['label' => 'Manajer Admin',    'url' => '/erp/karyawan-virtual/manajer-admin', 'role_gate' => ['super_admin']],
            ['label' => 'Asisten Owner',    'url' => '/erp/karyawan-virtual/asisten-owner', 'role_gate' => ['super_admin']],
            ['label' => 'Riwayat selesai',  'url' => '/erp/tasks/list?sumber=semua&status=done', 'route_patterns' => ['tasks.list']],
        ],
    ],

    // Karyawan Virtual: izin tersendiri (bukan ikut menu divisi) — hanya yang dicentang.
    // Siapa yang menerima & memutus usulan tetap ikut `akses` di config/karyawan_virtual.php.
    'karyawan_virtual' => [
        'label' => 'Karyawan Virtual',
        'icon' => '🤖',
        'children' => [
            'karyawan-virtual' => ['label' => 'Karyawan Virtual', 'url' => '/erp/karyawan-virtual', 'route_patterns' => ['karyawan-virtual.*']],
        ],
    ],

    'inventory' => [
        'label' => 'Inventory',
        'icon' => '📦',
        'children' => [
            'inventory.warehouses'  => ['label' => 'Warehouse',         'url' => '/erp/inventory/warehouses', 'route_patterns' => ['inventory.warehouses.*']],
            'inventory.products'    => ['label' => 'Produk',            'url' => '/erp/inventory/products',   'route_patterns' => ['inventory.products.*', 'products.*']],
            'inventory.stocks'      => ['label' => 'Stock',             'url' => '/erp/inventory/stocks',     'route_patterns' => ['inventory.stocks.*', 'inventory.product-stock']],
            'inventory.transfers'   => ['label' => 'Transfer Stock',    'url' => '/erp/inventory/transfers',  'route_patterns' => ['inventory.transfers.*']],
            'inventory.adjustments' => ['label' => 'Penyesuaian Stock', 'url' => '/erp/inventory/adjustments','route_patterns' => ['inventory.adjustments.*']],
        ],
    ],

    'sales' => [
        'label' => 'Sales',
        'icon' => '🛍️',
        'children' => [
            // Tab Customer ikut menyala di halaman Kredit Pelanggan — pintunya kini tab
            // di halaman Customer (7 Des 2026), bukan lagi tab sendiri di bar Sales.
            'sales.customers'   => ['label' => 'Customer',    'url' => '/erp/master/customers',     'route_patterns' => ['customers.*'], 'active_patterns' => ['customers.*', 'sales.kredit.*']],
            'sales.quotations'  => ['label' => 'Penawaran',   'url' => '/erp/sales/quotations',     'route_patterns' => ['sales.quotations.*', 'quotations.*']],
            'sales.orders'      => ['label' => 'Sales Order', 'url' => '/erp/sales/orders',         'route_patterns' => ['sales.orders.*']],
            'sales.deliveries'  => ['label' => 'Pengiriman',  'url' => '/erp/sales/deliveries',     'route_patterns' => ['sales.deliveries.*']],
            'sales.invoices'    => ['label' => 'Invoice',     'url' => '/erp/sales/invoices',       'route_patterns' => ['sales.invoices.*']],
            'sales.billing'     => ['label' => 'Billing',     'url' => '/erp/sales/billing',        'route_patterns' => ['sales.billing.*']],
            // `sales.midtrans.admin.*` = aksi bayar Midtrans (link/QRIS/poll status) yang
            // hidup di /erp/sales/payment/*. Tanpa pola ini route-nya tak punya menu_key →
            // EnsureMenuAccess menolak SEMUA user non-admin (mis. QRIS Kasir gagal terbuka).
            'sales.payment'     => ['label' => 'Payment',     'url' => '/erp/sales/payment',        'route_patterns' => ['sales.payment.*', 'sales.payments.*', 'sales.midtrans.admin.*']],
            'sales.returns'     => ['label' => 'Retur',       'url' => '/erp/sales/returns',        'route_patterns' => ['sales.returns.*']],
            'sales.kredit'      => ['label' => 'Kredit Pelanggan', 'url' => '/erp/sales/kredit-pelanggan', 'hidden' => true, 'route_patterns' => ['sales.kredit.*']],
            'sales.mitra'       => ['label' => 'Mitra Dropship', 'url' => '/erp/sales/mitra',          'route_patterns' => ['sales.mitra.*'], 'role_gate' => ['super_admin', 'admin']],
            'sales.warranty'    => ['label' => 'Garansi',     'url' => '/erp/sales/warranty',       'route_patterns' => ['sales.warranty.*']],
            /*
             * Cek Ongkir pindah ke rail CRM (tab "Ongkir") — ongkir hampir selalu
             * ditanyakan di tengah chat, dan berpindah menu untuk menghitungnya
             * adalah alasan pertanyaan itu dijawab dengan tebakan.
             *
             * Entrinya DISEMBUNYIKAN, bukan dihapus. EnsureMenuAccess menolak
             * setiap route bernama yang tidak punya menu, jadi menghapus baris
             * ini membuat endpoint yang dipakai panel CRM, form gudang, popup
             * alamat pelanggan, dan cek ongkir di SO/Faktur balas 403 untuk
             * semua user non-super-admin.
             */
            'sales.cek-ongkir'  => ['label' => 'Cek Ongkir',  'url' => '/erp/sales/cek-ongkir',     'hidden' => true, 'route_patterns' => ['sales.cek-ongkir*']],
            'sales.promosi'     => ['label' => 'Promosi',     'url' => '/erp/sales/promosi',        'route_patterns' => ['sales.promosi.*']],
            'sales.iklan-shopee' => ['label' => 'Iklan Shopee', 'url' => '/erp/sales/iklan-shopee', 'route_patterns' => ['sales.iklan-shopee.*'], 'role_gate' => ['super_admin', 'admin']],
        ],
    ],

    'pos' => [
        'label' => 'POS',
        'icon' => '🧾',
        'children' => [
            // Kasir — layar buat transaksi langsung (Invoice + Bayar, tanpa Sales Order).
            'pos.kasir' => [
                'label' => 'Kasir',
                'url'   => '/erp/pos/kasir',
                'route_patterns' => ['pos.kasir*'],
            ],
            // Pemrosesan Pesanan — dashboard fulfillment tim packing (umbrella + 3 sub-tab gaya Absensi).
            // Bukan halaman: izin menyembunyikan/menampilkan produk di layar Kasir.
            // Super admin & admin selalu boleh; staf lain dicentang di User & Akses.
            'pos.kasir-atur-produk' => [
                'label'  => 'Kasir: Atur Produk Tampil',
                'url'    => '/erp/pos/kasir',
                'hidden' => true,
                'route_patterns' => ['pos.atur-produk-kasir'],
            ],
            'pos.fulfillment' => [
                'label' => 'Pemrosesan Pesanan',
                'url'   => '/erp/pos/fulfillment/perlu-diproses',
                'route_patterns' => ['pos.fulfillment.*'],
                'subtabs' => [
                    // "Semua" sengaja TANPA badge: isinya seluruh riwayat, angkanya tidak menuntut tindakan.
                    ['label' => 'Semua',          'url' => '/erp/pos/fulfillment/semua',          'route_patterns' => ['pos.fulfillment.semua*']],
                    ['label' => 'Belum Bayar',    'url' => '/erp/pos/fulfillment/belum-bayar',    'route_patterns' => ['pos.fulfillment.belum-bayar*'], 'badge' => 'belum_bayar'],
                    // Badge = yang benar-benar siap dikerjakan; yang tertahan punya badge di sub-tab-nya.
                    ['label' => 'Perlu Diproses', 'url' => '/erp/pos/fulfillment/perlu-diproses', 'route_patterns' => ['pos.fulfillment.perlu-diproses*', 'pos.fulfillment.belum-siap*'], 'badge' => 'perlu_diproses'],
                    ['label' => 'Telah Diproses', 'url' => '/erp/pos/fulfillment/telah-diproses', 'route_patterns' => ['pos.fulfillment.telah-diproses*'], 'badge' => 'telah_diproses'],
                    ['label' => 'Dikirim',        'url' => '/erp/pos/fulfillment/dikirim',        'route_patterns' => ['pos.fulfillment.dikirim*'], 'badge' => 'dikirim'],
                    ['label' => 'Retur',          'url' => '/erp/pos/fulfillment/retur',          'route_patterns' => ['pos.fulfillment.retur*'], 'badge' => 'retur', 'badge_style' => 'alert'],
                    ['label' => 'Selesai',        'url' => '/erp/pos/fulfillment/selesai',        'route_patterns' => ['pos.fulfillment.selesai*']],
                    ['label' => 'Pembatalan',     'url' => '/erp/pos/fulfillment/pembatalan',     'route_patterns' => ['pos.fulfillment.pembatalan*'], 'badge' => 'pembatalan', 'badge_style' => 'alert'],
                    ['label' => '📦 Meja Packing', 'url' => '/erp/pos/fulfillment/meja-packing',  'route_patterns' => ['pos.fulfillment.meja-packing*']],
                ],
            ],
            // FUTURE: 'pos.direct-invoice' => ['label' => 'Buat Order POS', 'url' => '/erp/pos/direct-invoice', 'route_patterns' => ['pos.direct-invoice.*']],
        ],
    ],

    'store' => [
        'label' => 'Store',
        'icon' => '🏪',
        'children' => [
            'store.homepage'   => ['label' => 'Beranda',        'url' => '/erp/store/homepage',   'route_patterns' => ['store.homepage.*']],
            // "Kategori" = tab induk dengan 2 sub-tab: Kategori Produk & Kategori Blog.
            // route_patterns menampung keduanya agar tab aktif & akses menu berlaku untuk keduanya.
            'store.categories' => ['label' => 'Kategori', 'url' => '/erp/store/categories',
                'route_patterns' => ['store.categories.*', 'store.article-categories.*'],
                'subtabs' => [
                    ['label' => 'Kategori Produk', 'url' => '/erp/store/categories',         'route_patterns' => ['store.categories.*']],
                    ['label' => 'Kategori Blog',   'url' => '/erp/store/article-categories', 'route_patterns' => ['store.article-categories.*']],
                ],
            ],
            'store.products'   => ['label' => 'Produk Store',   'url' => '/erp/store/products',   'route_patterns' => ['store.products.*']],
            'store.kata-kunci' => ['label' => 'Kata Kunci SEO', 'url' => '/erp/store/kata-kunci', 'route_patterns' => ['store.kata-kunci.*']],
            'store.articles'   => ['label' => 'Blog / Artikel', 'url' => '/erp/store/articles',   'route_patterns' => ['store.articles.*']],
            'store.tutorials'  => ['label' => 'Tutorial',       'url' => '/erp/store/tutorials',  'route_patterns' => ['store.tutorials.*']],
            'store.web-payments' => ['label' => 'Pembayaran Web', 'url' => '/erp/store/web-payments', 'route_patterns' => ['store.web-payments.*']],
        ],
    ],

    'crm' => [
        'label' => 'CRM',
        'icon' => '💬',
        'children' => [
            'crm.inbox'      => ['label' => 'Inbox',              'url' => '/erp/crm',           'route_patterns' => ['crm.inbox.*']],
            'crm.notifikasi' => ['label' => 'Notifikasi Pesanan', 'url' => '/erp/crm/notifikasi','route_patterns' => ['crm.notifikasi.*']],
            'crm.template'   => ['label' => 'Template Pesan',     'url' => '/erp/crm/template', 'route_patterns' => ['crm.template.*']],
            'crm.agen'       => ['label' => 'Agen AI',            'url' => '/erp/crm/agen',     'route_patterns' => ['crm.agen.*']],
            'crm.label'      => ['label' => 'Label',              'url' => '/erp/crm/label',    'route_patterns' => ['crm.label.*']],
            // Bukan halaman ERP: izin menu Galeri di PWA HP (/cs/galeri) — foto & video
            // produk ke shared folder Synology "Foto Produk". Dijaga di GaleriController.
            'crm.galeri'     => ['label' => 'Galeri Foto Produk (HP)', 'url' => '/cs/galeri', 'hidden' => true, 'route_patterns' => ['cs.galeri*']],
        ],
    ],

    'purchasing' => [
        'label' => 'Purchasing',
        'icon' => '🛒',
        'children' => [
            'purchasing.suppliers' => ['label' => 'Supplier',         'url' => '/erp/purchasing/suppliers', 'route_patterns' => ['purchasing.suppliers.*']],
            'purchasing.orders'    => ['label' => 'Purchase Order',   'url' => '/erp/purchasing/orders',    'route_patterns' => ['purchasing.orders.*']],
            'purchasing.invoices'  => ['label' => 'Purchase Invoice', 'url' => '/erp/purchasing/invoices',  'route_patterns' => ['purchasing.invoices.*']],
            'purchasing.payments'  => ['label' => 'Payment',          'url' => '/erp/purchasing/payments',  'route_patterns' => ['purchasing.payments.*']],
            'purchasing.returns'   => ['label' => 'Return',           'url' => '/erp/purchasing/returns',   'route_patterns' => ['purchasing.returns.*']],
        ],
    ],

    'fixed-assets' => [
        'label' => 'Aset Tetap',
        'icon' => '🏢',
        'children' => [
            'fixed-assets.categories' => ['label' => 'Kategori',    'url' => '/erp/fixed-assets/categories', 'route_patterns' => ['fixed-assets.categories.*']],
            'fixed-assets.assets'     => ['label' => 'Daftar Aset', 'url' => '/erp/fixed-assets',            'route_patterns' => ['fixed-assets.index', 'fixed-assets.create', 'fixed-assets.show', 'fixed-assets.edit', 'fixed-assets.store', 'fixed-assets.update', 'fixed-assets.destroy']],
            'fixed-assets.transfers'  => ['label' => 'Transfer',    'url' => '/erp/fixed-assets/transfers',  'route_patterns' => ['fixed-assets.transfers.*']],
            'fixed-assets.disposals'  => ['label' => 'Disposisi',   'url' => '/erp/fixed-assets/disposals',  'route_patterns' => ['fixed-assets.disposals.*']],
            'fixed-assets.settings'   => ['label' => 'Settings',    'url' => '/erp/fixed-assets/settings',   'route_patterns' => ['fixed-assets.settings.*']],
        ],
    ],

    'sdm' => [
        'label' => 'SDM',
        'icon' => '👥',
        'children' => [
            'sdm.fingerprint-machines' => ['label' => 'Mesin Fingerprint', 'url' => '/erp/sdm/mesin',                  'route_patterns' => ['sdm.mesin.*']],
            'sdm.departments'          => ['label' => 'Divisi',            'url' => '/erp/production/departments',     'route_patterns' => ['production.departments.*']],
            'sdm.karyawan'             => ['label' => 'Karyawan',          'url' => '/erp/sdm/karyawan',               'route_patterns' => ['sdm.karyawan.*']],
            'sdm.absensi'              => [
                'label' => 'Absensi',
                'url'   => '/erp/sdm/absensi',
                'route_patterns' => [
                    'sdm.absensi.*', 'sdm.periode-gaji.*', 'sdm.slip-gaji.*',
                    'sdm.attendance.*', 'sdm.izin.*', 'sdm.sp.*',
                    'sdm.kebijakan.*', 'sdm.libur.*',
                    'sdm.kasbon.*', 'sdm.kasbon-pembayaran.*',
                ],
            ],
            'sdm.pengajuan-izin' => [
                'label' => 'Penerimaan Izin',
                'url'   => '/erp/sdm/pengajuan-izin',
                'route_patterns' => ['sdm.pengajuan-izin.*'],
                'role_gate' => ['super_admin'],
            ],
            // Penilaian kinerja & bonus semua divisi — owner saja (dipindah dari Produksi 29 Nov 2026).
            'sdm.penilaian' => [
                'label' => 'Penilaian Karyawan',
                'url'   => '/erp/sdm/penilaian',
                'route_patterns' => ['sdm.penilaian.*'],
                'role_gate' => ['super_admin'],
                'subtabs' => [
                    ['label' => 'Ringkasan',            'url' => '/erp/sdm/penilaian',            'route_patterns' => ['sdm.penilaian.index']],
                    ['label' => 'Assembling',           'url' => '/erp/sdm/penilaian/assembling', 'route_patterns' => ['sdm.penilaian.assembling']],
                    ['label' => 'Operator CNC',         'url' => '/erp/sdm/penilaian/cnc',        'route_patterns' => ['sdm.penilaian.cnc']],
                    ['label' => 'Packing',              'url' => '/erp/sdm/penilaian/packing',    'route_patterns' => ['sdm.penilaian.packing*']],
                    ['label' => 'Pengaturan & Analisa', 'url' => '/erp/sdm/penilaian/pengaturan', 'route_patterns' => ['sdm.penilaian.pengaturan*']],
                ],
            ],
        ],
    ],

    'production' => [
        'label' => 'Produksi',
        'icon' => '🏭',
        'children' => [
            'production.executors'           => ['label' => 'Eksekutor',         'url' => '/erp/production/executors',          'route_patterns' => ['production.executors.*']],
            'production.perbaikan'           => ['label' => 'Barang Perbaikan',  'url' => '/erp/production/perbaikan',          'route_patterns' => ['production.perbaikan.*']],
            'production.boms'                => ['label' => 'Bill of Materials', 'url' => '/erp/production/boms',               'route_patterns' => ['production.boms.*']],
            'production.orders'              => ['label' => 'Order Produksi',    'url' => '/erp/production/orders',             'route_patterns' => ['production.orders.*']],
            'production.process'             => ['label' => 'Proses Produksi',   'url' => '/erp/production/process',            'route_patterns' => ['production.process.*'], 'dynamic_dept' => true],
            'production.qc'                  => ['label' => 'QC',                'url' => '/erp/production/qc',                 'route_patterns' => ['production.qc.*']],
            // Pintunya tab di dalam halaman QC. Keduanya lewat centang user: Admin Layanan yang membuat acuan.
            'production.qc-acuan'            => ['label' => 'QC — Sampel Acuan', 'url' => '/erp/production/qc/acuan', 'route_patterns' => ['production.qc-acuan.index', 'production.qc-acuan.create', 'production.qc-acuan.produk', 'production.qc-acuan.store', 'production.qc-acuan.edit', 'production.qc-acuan.update'], 'hidden' => true],
            'production.qc-toleransi'        => ['label' => 'QC — Toleransi', 'url' => '/erp/production/qc/toleransi', 'route_patterns' => ['production.qc-acuan.toleransi*'], 'hidden' => true],
            'production.material-additions'  => ['label' => 'Penambahan Bahan',  'url' => '/erp/production/material-additions', 'route_patterns' => ['production.material-additions.*']],
            'production.completed'           => ['label' => 'Finalisasi',        'url' => '/erp/production/completed',          'route_patterns' => ['production.completed.*']],
            // Waktu standar per SKU (dasar target & penilaian) — owner saja. Halaman penilaiannya
            // pindah ke SDM → Penilaian Karyawan (29 Nov 2026); alamat lama dialihkan.
            'production.waktu-standar'       => ['label' => 'Waktu Standar',     'url' => '/erp/production/waktu-standar',      'route_patterns' => ['production.waktu-standar.*'], 'role_gate' => ['super_admin']],
        ],
    ],

    'analisa' => [
        'label' => 'Analisa',
        'icon' => '📈',
        'children' => [
            // Pola wildcard mencakup .index/.show/.exclusions.save/.export sekaligus,
            // sehingga endpoint POST tidak perlu dinamai `.api.*` agar lolos EnsureMenuAccess.
            // Urutan sengaja mengikuti alur pikirnya, bukan abjad: mengamati → menyimpulkan
            // kapasitas → mengukur waktu → menjumlah biaya → merakit HPP. Halaman yang di
            // kanan selalu memakai angka dari yang di kirinya.
            'analisa.kalender'       => ['label' => 'Kalender Produksi',    'url' => '/erp/analisa/kalender',       'route_patterns' => ['analisa.kalender*']],
            'analisa.kuota'          => ['label' => 'Kuota Produksi',       'url' => '/erp/analisa/kuota',          'route_patterns' => ['analisa.kuota*']],
            'analisa.waktu-produksi' => ['label' => 'Waktu Produksi',       'url' => '/erp/analisa/waktu-produksi', 'route_patterns' => ['analisa.waktu-produksi*']],
            'analisa.biaya-divisi'   => ['label' => 'Fixed Cost',           'url' => '/erp/analisa/biaya-divisi',   'route_patterns' => ['analisa.biaya-divisi*'], 'role_gate' => ['super_admin', 'admin']],
            // Dua sub-tab, satu izin: Ready diukur dari OP, Bundle dirakit dari HPP komponennya.
            // Produk preorder tetap di Ready — yang membedakan bundle bukan cara jualnya,
            // melainkan bahwa HPP-nya dirakit, bukan diukur.
            'analisa.hpp'            => [
                'label' => 'HPP Produk',
                'url'   => '/erp/analisa/hpp',
                'route_patterns' => ['analisa.hpp*'],
                'subtabs' => [
                    ['label' => 'Ready',  'url' => '/erp/analisa/hpp',        'route_patterns' => ['analisa.hpp.index', 'analisa.hpp.show', 'analisa.hpp.packing-cost.*']],
                    ['label' => 'Bundle', 'url' => '/erp/analisa/hpp/bundle', 'route_patterns' => ['analisa.hpp.bundle.*']],
                    // Harga bahan andaian: penyusun variable cost, bukan halaman terpisah —
                    // hasilnya langsung terbaca di dua sub-tab di kirinya.
                    ['label' => 'Asumsi Bahan', 'url' => '/erp/analisa/hpp/asumsi', 'route_patterns' => ['analisa.hpp.asumsi.*']],
                ],
            ],
            // Harga jual per kanal — memakai HPP di kirinya lalu menambahkan potongan tiap
            // kanal. Dikelompokkan per skenario (harga / afiliasi / grosir) karena yang
            // dibandingkan saat menetapkan harga adalah kanalnya, bukan skenarionya.
            'analisa.harga'          => [
                'label' => 'Harga Produk',
                'url'   => '/erp/analisa/harga',
                // Sengaja `analisa.harga.*`, bukan `analisa.harga*`: yang terakhir ikut
                // menelan `analisa.harga-custom.*` milik menu Harga Custom di bawah.
                'route_patterns' => ['analisa.harga.*'],
                'role_gate' => ['super_admin', 'admin'],
                'subtabs' => [
                    ['label' => 'Harga',    'url' => '/erp/analisa/harga',          'route_patterns' => ['analisa.harga.index', 'analisa.harga.save', 'analisa.harga.push', 'analisa.harga.terapkan', 'analisa.harga.tarik', 'analisa.harga.component.*']],
                    ['label' => 'Afiliasi', 'url' => '/erp/analisa/harga/afiliasi', 'route_patterns' => ['analisa.harga.afiliasi*']],
                    ['label' => 'Grosir',   'url' => '/erp/analisa/harga/grosir',   'route_patterns' => ['analisa.harga.grosir*']],
                    // Harga beli standar partner dropship (Sales ▸ Mitra Dropship) + saran jual Shopee partner.
                    ['label' => 'Dropship', 'url' => '/erp/analisa/harga/dropship', 'route_patterns' => ['analisa.harga.dropship*']],
                    // Simulasi diskon: dua bentuk (keranjang & per produk) di balik satu sub-tab,
                    // karena keduanya menjawab pertanyaan yang sama dari dua arah.
                    ['label' => 'Promo',    'url' => '/erp/analisa/harga/promo',    'route_patterns' => ['analisa.harga.promo*']],
                ],
            ],
            // Harga produk custom yang belum pernah dibuat, dihitung dari ukurannya. Satu rumus
            // untuk semua jenis produk; tiap jenis hanya beda resep. Faktor Waktu memakai OP
            // sampel supaya waktu kerjanya terukur, bukan perasaan.
            'analisa.harga-custom'   => [
                'label' => 'Harga Custom',
                'url'   => '/erp/analisa/harga-custom',
                'route_patterns' => ['analisa.harga-custom.*'],
                'role_gate' => ['super_admin', 'admin'],
                'subtabs' => [
                    ['label' => 'Hitung',       'url' => '/erp/analisa/harga-custom',              'route_patterns' => ['analisa.harga-custom.index']],
                    ['label' => 'Faktor Waktu', 'url' => '/erp/analisa/harga-custom/faktor-waktu', 'route_patterns' => ['analisa.harga-custom.faktor*', 'analisa.harga-custom.sampel.*']],
                    ['label' => 'Pengaturan',   'url' => '/erp/analisa/harga-custom/pengaturan',   'route_patterns' => ['analisa.harga-custom.pengaturan*']],
                ],
            ],
        ],
    ],

    'cash-bank' => [
        'label' => 'Kas & Bank',
        'icon' => '💵',
        'children' => [
            // Pengeluaran — umbrella (1 permission key) dengan sub-tab tier-2 (gaya Absensi).
            'cash-bank.disbursements' => [
                'label' => 'Pengeluaran',
                'url'   => '/erp/finance/cash-bank/disbursements/general',
                'route_patterns' => ['finance.cash-bank.disbursements.*', 'finance.cash-bank.salary-payments.*'],
                'subtabs' => [
                    ['label' => 'Pengeluaran Umum',    'url' => '/erp/finance/cash-bank/disbursements/general',  'route_patterns' => ['finance.cash-bank.disbursements.general*']],
                    ['label' => 'Bayar Ongkir',        'url' => '/erp/finance/cash-bank/disbursements/freight',  'route_patterns' => ['finance.cash-bank.disbursements.freight*']],
                    ['label' => 'Refund Customer',     'url' => '/erp/finance/cash-bank/disbursements/refund',   'route_patterns' => ['finance.cash-bank.disbursements.refund*']],
                    ['label' => 'Bayar Gaji',          'url' => '/erp/finance/cash-bank/salary-payments',        'route_patterns' => ['finance.cash-bank.salary-payments.*']],
                    ['label' => 'Biaya API Biteship',  'url' => '/erp/finance/cash-bank/disbursements/api-cost', 'route_patterns' => ['finance.cash-bank.disbursements.api-cost*']],
                ],
            ],
            // Pemasukan — umbrella dengan sub-tab tier-2.
            'cash-bank.receipts' => [
                'label' => 'Pemasukan',
                'url'   => '/erp/finance/cash-bank/receipts/general',
                'route_patterns' => ['finance.cash-bank.receipts.*'],
                'subtabs' => [
                    ['label' => 'Pemasukan Umum',  'url' => '/erp/finance/cash-bank/receipts/general', 'route_patterns' => ['finance.cash-bank.receipts.general*']],
                    ['label' => 'Refund Supplier', 'url' => '/erp/finance/cash-bank/receipts/refund',  'route_patterns' => ['finance.cash-bank.receipts.refund*']],
                ],
            ],
            'cash-bank.transfers'       => ['label' => 'Transfer Antar Bank',   'url' => '/erp/finance/cash-bank/transfers',       'route_patterns' => ['finance.cash-bank.transfers.*']],
            'cash-bank.reconciliations' => ['label' => 'Rekonsiliasi Bank',     'url' => '/erp/finance/cash-bank/reconciliations', 'route_patterns' => ['finance.cash-bank.reconciliations.*']],
            'cash-bank.settlements'     => ['label' => 'Rekonsiliasi Marketplace', 'url' => '/erp/finance/cash-bank/settlements',     'route_patterns' => ['finance.cash-bank.settlements.*']],
        ],
    ],

    'accounting' => [
        'label' => 'Accounting',
        'icon' => '💰',
        'children' => [
            'accounting.coa'              => ['label' => 'Chart of Accounts', 'url' => '/erp/accounting/accounts',                  'route_patterns' => ['accounts.index', 'accounts.create', 'accounts.store', 'accounts.edit', 'accounts.update', 'accounts.destroy', 'accounts.show', 'accounts.archive', 'accounts.restore', 'accounts.next-code', 'accounts.search']],
            'accounting.opening-balance'  => ['label' => 'Opening Balance',   'url' => '/erp/accounting/accounts/opening-balance', 'route_patterns' => ['accounts.opening-balance.*']],
            'accounting.period'           => ['label' => 'Accounting Period', 'url' => '/erp/accounting/period/list',              'route_patterns' => ['accounting.period.*']],
        ],
    ],

    'reports' => [
        'label' => 'Laporan',
        'icon' => '📊',
        'children' => [
            'reports.balance-sheet'    => ['label' => 'Neraca',                'url' => '/erp/accounting/reports/balance-sheet',    'route_patterns' => ['accounting.reports.balance-sheet']],
            'reports.income-statement' => ['label' => 'Laba Rugi',             'url' => '/erp/accounting/reports/income-statement', 'route_patterns' => ['accounting.reports.income-statement']],
            'reports.product-sales'    => ['label' => 'Laporan Penjualan',     'url' => '/erp/sales/reports/product-sales',         'route_patterns' => ['sales.reports.product-sales', 'sales.reports.manual-sales*']],
            'reports.inventory-flow'   => ['label' => 'Arus Barang & HPP',    'url' => '/erp/inventory/reports/flow',              'route_patterns' => ['inventory.reports.flow']],
            'reports.pajak'            => ['label' => 'Pajak',                 'url' => '/erp/accounting/reports/pajak',            'route_patterns' => ['accounting.reports.pajak.*']],
        ],
    ],

    'panduan' => [
        'label' => 'Panduan',
        'icon' => '📖',
        'always_visible' => true,
        'url' => '/erp/panduan',
        'route_patterns' => ['panduan.*'],
    ],

    'settings' => [
        'label' => 'Settings',
        'icon' => '⚙️',
        'role_gate' => ['super_admin', 'admin'],
        'children' => [
            'settings.business-profile' => ['label' => 'Profil Bisnis',      'url' => '/erp/settings/business-profile', 'route_patterns' => ['settings.business-profile.*']],
            'settings.inventory'        => ['label' => 'Inventory Settings', 'url' => '/erp/settings/inventory',        'route_patterns' => ['settings.inventory', 'settings.inventory.update']],
            'settings.integrations'     => ['label' => 'Integrasi',          'url' => '/erp/settings/integrations',     'route_patterns' => ['settings.integrations.*', 'settings.midtrans.*', 'settings.payment.*', 'settings.r2.*', 'settings.storefront.*', 'settings.shipping.biteship*', 'settings.jubelio.*', 'settings.marketplace.*', 'settings.crm.*', 'settings.waha.*']],
            'settings.payment-fee'      => ['label' => 'Payment Fee',        'url' => '/erp/settings/payment-fee',      'route_patterns' => ['settings.payment-fee.*']],
            'settings.freight'          => ['label' => 'Pengaturan Ongkir',  'url' => '/erp/settings/freight',          'route_patterns' => ['settings.freight.*']],
            'settings.shipping-couriers'=> ['label' => 'Jasa Kirim',         'url' => '/erp/settings/shipping-couriers','route_patterns' => ['settings.shipping-couriers.*']],
            'settings.production'       => ['label' => 'Pengaturan Produksi', 'url' => '/erp/production/settings',       'route_patterns' => ['production.settings', 'production.settings.update', 'production.settings.byproducts.*', 'production.settings.raw-materials.*', 'production.settings.produk-andalan.*', 'production.settings.testing.*', 'production.settings.merk-akrilik.*']],
            'settings.users'            => ['label' => 'User & Akses',       'url' => '/erp/settings/users',            'route_patterns' => ['settings.users.*'], 'role_gate' => ['super_admin', 'admin']],
        ],
    ],

];

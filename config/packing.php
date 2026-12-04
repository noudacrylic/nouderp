<?php

/*
| Video Packing (2 Des 2026): HP di atas area packing merekam dari scan resi pertama sampai scan
| kedua; potongan video dikirim ke server dan ditulis langsung ke shared folder NAS `packing`.
|
| Di server: PACKING_VIDEO_ROOT=/mnt/nas/packing. Penjaga mount ikut GALERI_WAJIB_MOUNT —
| selama mount putus, potongan ditolak (HP menahan & mengirim ulang) supaya video tidak
| mendarat diam-diam di disk server.
*/

return [
    'video_root' => env('PACKING_VIDEO_ROOT', storage_path('app/packing-video-dev')),

    // Masa simpan video (hari sejak dipacking). Lewat itu dibuang tiap malam, KECUALI pesanannya
    // punya retur (bukti banding/klaim) — itu disimpan terus.
    'simpan_hari' => (int) env('PACKING_VIDEO_SIMPAN_HARI', 60),

    // Alarm Telegram NAS putus (packing:pantau-nas tiap 5 menit, jam kerja): diulang tiap N menit.
    'alarm_ulang_menit' => (int) env('PACKING_ALARM_ULANG_MENIT', 120),
];

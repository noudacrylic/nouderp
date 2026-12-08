{{-- Kolom KIRI: antrean, filter, dan daftar percakapan.
     Bentuknya daftar (bukan tabel) karena lebarnya sempit — tabel di kolom
     sesempit ini memaksa gulir mendatar dan tak ada yang mau memakainya. --}}
@php
    $akuId       = auth()->id();
    // Bawaan "belum" (Belum dioper) — lihat CrmInboxController::pemilikKini().
    $pemilikKini = $pemilikKini ?? (request('pemilik') ?: 'belum');
    $milikSaya   = $pemilikKini === (string) $akuId;
    $semuaOrang  = $pemilikKini === 'semua';
    $belumTab    = $pemilikKini === 'belum';
    $agenLain    = ! $milikSaya && ! $belumTab;   // id agen lain / 'semua' — menyalakan dropdown
    $sedangCari  = filled(request('search'));
    $tabAktif    = 'px-2 py-1 rounded border border-emerald-600 bg-emerald-600 text-white';
    $tabDiam     = 'px-2 py-1 rounded border border-gray-300 bg-white hover:bg-gray-50';

    /* Aksi titik-tiga menuju URL yang MEMBAWA penyaring saat ini: sebagian aksi
       melempar balik ke daftar, dan tanpa kueri ini filter yang sedang dipakai
       ikut hilang. Dua '%s' diisi di sisi Alpine (id percakapan, lalu aksinya). */
    /* Penyaring yang sedang aktif, TANPA parameter milik penyegar otomatis.
       `sidik`/`terpilih`/`aplikasi` cuma dipakai endpoint daftar-segar; ikut
       terbawa ke tautan layar, ia membuat alamat yang dibagikan orang
       mengandung sidik jari data yang sudah basi sejak detik berikutnya. */
    $kueriBersih = collect(request()->query())
        ->except(['sidik', 'terpilih', 'aplikasi', 'page'])
        ->reject(fn ($v) => $v === null || $v === '');

    $kueriKini = $kueriBersih->isEmpty() ? '' : http_build_query($kueriBersih->all());
    $basisAksi = route('crm.inbox.index') . '/%s/%s' . ($kueriKini ? '?' . $kueriKini : '');

    /* ALAMAT LAYAR tempat chip penyaring bermuara.
     *
     * WAJIB diserahkan dari luar, TIDAK BOLEH dari request()->fullUrlWithQuery().
     * Kolom ini dirender ulang oleh penyegar otomatis di /erp/crm/daftar-segar,
     * yang mengembalikan JSON — dan di sana "request saat ini" adalah endpoint
     * itu. Chipnya jadi menunjuk ke JSON, dan begitu daftar menyegarkan diri
     * sekali saja, SETIAP tautan di kolom ini membuka halaman teks mentah.
     * Gejalanya menipu karena muncul belakangan: saat halaman baru dimuat
     * semuanya benar.
     */
    $basisFilter = $basisFilter ?? url()->current();

    /* Satu perangkai untuk semua chip: ganti sebagian parameter, buang yang
       kosong, sisanya dipertahankan. Ditulis sekali supaya chip berikutnya
       tidak lahir dengan lagi-lagi memanggil fullUrlWithQuery(). */
    $tautanSaring = function (array $ganti) use ($basisFilter, $kueriBersih) {
        $q = $kueriBersih->merge($ganti)->reject(fn ($v) => $v === null || $v === '')->all();

        return $basisFilter . ($q ? '?' . http_build_query($q) : '');
    };

    /* Tautan tiap baris MEMBAWA keadaan daftar (penyaring + berapa banyak yang
       sudah dimuat). Tanpa ini, membuka chat yang ditemukan setelah menggulir
       jauh akan mengembalikan daftar ke 20 baris teratas — tempat chat itu
       justru tidak ada, dan orangnya harus menggulir ulang dari awal. */
    $kueriBaris = collect(request()->query())
        ->except(['page', 'sidik', 'terpilih'])
        ->merge(['muat' => $muat])
        ->reject(fn ($v) => $v === null || $v === '')
        ->all();

    /* Dipakai dua aplikasi: kolom kiri ERP desktop dan layar daftar chat di PWA
       CRM (`/cs`). Yang berbeda cuma KE MANA satu baris membawa — endpoint,
       penyaring, dan aksi titik-tiganya sama persis, jadi daftarnya tidak boleh
       ditulis dua kali. Aksi POST tetap menuju `/erp/crm/*`: semuanya menutup
       dengan back(), yang mengembalikan orang ke layar asalnya sendiri. */
    $rutaChat   = $rutaChat   ?? 'crm.inbox.show';
    /* Penggulir otomatis hanya dipasang layar yang ikut memuat skripnya
       (workspace ERP). PWA /cs memakai partial yang sama tanpa skrip itu —
       di sana "Muat lagi" tetap jalan karena ia tautan sungguhan, bukan
       tombol yang menunggu JavaScript. */
    $tumbuhOtomatis = $tumbuhOtomatis ?? false;
    $gayaWadah  = $gayaWadah  ?? 'bg-white border border-gray-200 rounded-lg';

    /* Dihitung di dataDaftar(); bawaan 0 supaya layar mana pun yang memakai
       partial ini tanpa penghitungnya tetap tergambar, bukan meledak. */
    $belumDibacaSaya = $belumDibacaSaya ?? 0;
@endphp

<div class="flex flex-col h-full min-h-0 overflow-hidden {{ $gayaWadah }}"
     x-data="menuChatDaftar(@js($basisAksi), @js($terpilih?->id))">

    {{-- Kepala kolom: TIGA baris, tidak lebih.

         Urutannya menirukan cara pertanyaan datang: "chat siapa" (baris 1),
         "chat yang mana" (baris 2, pencarian), lalu "yang bagaimana" (baris 3,
         label). Sebelumnya kepala ini enam baris dan memakan sepertiga tinggi
         layar — di kolom chat, tinggi yang dimakan penyaring adalah percakapan
         yang tidak terlihat. --}}
    <div class="shrink-0 px-2 pt-2 pb-2 border-b border-gray-200 bg-gray-50 space-y-1.5">

    {{-- ---------------------------------------------------- 1. chat siapa --}}
    {{-- Tab pertama = "Belum dioper": antrean kerja bersama (chat Open tanpa
         pemilik). "Semua" turun pangkat jadi opsi di dropdown (super admin)
         atau ikon kecil (agen) — ia alat mencari, bukan tempat bekerja. --}}
    <div class="{{ ($lihatSemua ?? false) ? 'grid grid-cols-3' : 'flex' }} gap-1 text-xs">
        @php
            $belumPerPemilik = $belumDibacaPerPemilik ?? [];
            $belumDibacaSemua = array_sum($belumPerPemilik);
            $belumDibacaTanpaPemilik = (int) ($belumPerPemilik[''] ?? 0);
            $angkaLencana = fn (int $n) => $n > 99 ? '99+' : $n;
        @endphp
        <a href="{{ $tautanSaring(['pemilik' => 'belum']) }}"
           class="flex-1 min-w-0 flex items-center justify-center gap-1 {{ $belumTab ? $tabAktif : $tabDiam }}"
           title="Chat Open yang dipegang AI (belum dioper ke manusia){{ $belumDibacaTanpaPemilik > 0 ? ' — ' . $belumDibacaTanpaPemilik . ' belum dibaca' : '' }}">
            <span class="truncate">🤖 Milik AI</span>
            <span data-lencana-belum-dioper
                  class="shrink-0 inline-flex items-center justify-center min-w-[16px] h-4 px-1 rounded-full
                         text-[10px] font-bold leading-none
                         {{ $belumTab ? 'bg-white text-emerald-700' : ($belumDibacaTanpaPemilik > 0 ? 'bg-red-600 text-white' : 'bg-gray-200 text-gray-600') }}">{{ $angkaLencana((int) $belumDioper) }}</span>
        </a>

        {{-- Angka belum-dibaca menempel di tab ini, bukan cuma di chip "Belum
             dibaca" di bawahnya: chip itu menghitung daftar yang SEDANG
             disaring, jadi selama agen melihat antrean orang lain ia diam di
             0 — persis saat chat sendiri menumpuk tanpa ada yang memberitahu. --}}
        @php $milikSayaAktif = $milikSaya; @endphp
        <a href="{{ $tautanSaring(['pemilik' => $akuId]) }}"
           class="flex-1 min-w-0 flex items-center justify-center gap-1 {{ $milikSayaAktif ? $tabAktif : $tabDiam }}"
           title="Chat yang saya pegang{{ $belumDibacaSaya > 0 ? ' — ' . $belumDibacaSaya . ' belum dibaca' : '' }}">
            <span class="truncate">Milik Saya</span>
            @if($belumDibacaSaya > 0)
                <span data-lencana-milik-saya
                      class="shrink-0 inline-flex items-center justify-center min-w-[16px] h-4 px-1 rounded-full
                             text-[10px] font-bold leading-none
                             {{ $milikSayaAktif ? 'bg-white text-emerald-700' : 'bg-red-600 text-white' }}">{{ $belumDibacaSaya > 99 ? '99+' : $belumDibacaSaya }}</span>
            @endif
        </a>

        @if($lihatSemua ?? false)
            {{-- Dropdown agen lain hanya untuk super admin: bagi agen biasa,
                 daftar nama rekan tidak menambah apa pun selain kebingungan —
                 yang ia butuh cuma miliknya dan yang belum dipegang siapa pun. --}}
            <form method="GET" class="contents">
                <input type="hidden" name="antrean" value="{{ request('antrean') }}">
                <input type="hidden" name="belum_dibaca" value="{{ request('belum_dibaca') }}">
                <input type="hidden" name="menunggu_admin" value="{{ request('menunggu_admin') }}">
                <input type="hidden" name="status" value="{{ request('status') }}">
                <input type="hidden" name="search" value="{{ request('search') }}">
                <input type="hidden" name="kanal" value="{{ request('kanal') }}">
                <select name="pemilik" onchange="if (this.value) this.form.submit()"
                        class="border rounded px-1 py-1 text-xs w-full {{ $agenLain ? 'border-emerald-600 text-emerald-700 font-medium' : 'border-gray-300' }}">
                    <option value="" @selected(! $agenLain)>Agen lain…</option>
                    <option value="semua" @selected($semuaOrang)>Semua chat{{ $belumDibacaSemua > 0 ? ' · ' . $belumDibacaSemua . ' belum dibaca' : '' }}</option>
                    {{-- Chat milik AI punya tab sendiri ("🤖 Milik AI", 3 Des 2026). --}}
                    @foreach(($pemilikSaringOpsi ?? $pemilikOpsi) as $u)
                        @continue($u->id === $akuId)
                        <option value="{{ $u->id }}" @selected($pemilikKini === (string) $u->id)>{{ $u->name }}{{ ($belumPerPemilik[(string) $u->id] ?? 0) > 0 ? ' · ' . $belumPerPemilik[(string) $u->id] . ' belum dibaca' : '' }}</option>
                    @endforeach
                </select>
            </form>
        @else
            {{-- Agen: "Semua" cukup ikon kecil. Dipakai sesekali (mencari
                 pelanggan lama), jadi tak pantas selebar dua tab kerja. --}}
            <a href="{{ $tautanSaring(['pemilik' => 'semua']) }}"
               class="shrink-0 w-8 flex items-center justify-center {{ $semuaOrang ? $tabAktif : $tabDiam }}"
               title="Semua chat — termasuk yang Close dan milik agen lain (hanya bisa dibaca)"
               aria-label="Semua chat">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/>
                </svg>
            </a>
        @endif
    </div>

    {{-- ------------------------------------------------------ 2. pencarian --}}
    <form method="GET" class="flex gap-1">
        <input type="hidden" name="antrean" value="{{ request('antrean') }}">
        <input type="hidden" name="belum_dibaca" value="{{ request('belum_dibaca') }}">
                <input type="hidden" name="menunggu_admin" value="{{ request('menunggu_admin') }}">
        <input type="hidden" name="status" value="{{ request('status') }}">
        <input type="hidden" name="pemilik" value="{{ request('pemilik') }}">
        <input type="hidden" name="kanal" value="{{ request('kanal') }}">
        <input type="text" name="search" value="{{ request('search') }}"
               placeholder="Cari nama, nomor, pesanan, atau isi chat…"
               class="border rounded px-2 py-1.5 text-sm w-full">
        @if(request('search'))
            <a href="{{ $tautanSaring(['search' => null]) }}"
               class="shrink-0 border border-gray-300 rounded px-2 py-1.5 text-xs text-gray-500 hover:bg-gray-100"
               title="Hapus pencarian">✕</a>
        @endif
        {{-- Popup, bukan pindah halaman: memulai chat itu sisipan di tengah
             kerja, dan meninggalkan layar berarti membuang thread yang sedang
             dibaca beserta filter kolom ini. --}}
        <button type="button" @click="$dispatch('mulai-chat', {})"
                class="shrink-0 bg-emerald-600 hover:bg-emerald-700 text-white rounded px-2.5 py-1.5 text-sm font-medium leading-5"
                title="Mulai chat baru">＋</button>

        {{-- Ekspor mengikuti SARINGAN YANG SEDANG AKTIF, bukan seluruh chat:
             yang dipakai menyusun pengetahuan agen adalah kumpulan yang sudah
             dipilih orang (satu label, satu pemilik, satu kata kunci), dan
             mengunduh semuanya cuma memindahkan pekerjaan memilah ke luar. --}}
        {{-- Saluran (Semua / WhatsApp / Shopee) + Unduh chat dalam satu tombol: kolom ini
             sudah penuh, dan Unduh jarang dipakai. Warnanya mengikuti saluran terpilih
             supaya saringan yang aktif kelihatan tanpa membuka menunya. --}}
        @php
            $kanalKini  = in_array(request('kanal'), ['whatsapp', 'shopee'], true) ? request('kanal') : '';
            $gayaKanal  = match ($kanalKini) {
                'shopee'   => 'border-orange-500 bg-orange-500 text-white',
                'whatsapp' => 'border-emerald-600 bg-emerald-600 text-white',
                default    => 'border-gray-300 text-gray-500 hover:bg-gray-100',
            };
            $pilihKanal = ['' => ['Semua saluran', 'bg-gray-400'], 'whatsapp' => ['WhatsApp', 'bg-emerald-500'], 'shopee' => ['Shopee', 'bg-orange-500']];
        @endphp
        <div class="relative shrink-0" x-data="{ buka: false }" @click.outside="buka = false" @keydown.escape.window="buka = false">
            <button type="button" @click="buka = ! buka"
                    class="h-full border rounded px-1.5 py-1.5 text-xs leading-5 flex items-center gap-0.5 {{ $gayaKanal }}"
                    title="Saluran: {{ $pilihKanal[$kanalKini][0] }} — klik untuk ganti / unduh chat">
                @if($kanalKini === '')
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 5h18l-7 8v5l-4 2v-7L3 5z"/>
                    </svg>
                @else
                    <span class="font-semibold">{{ $kanalKini === 'shopee' ? 'SP' : 'WA' }}</span>
                @endif
                <svg class="w-3 h-3" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="m6 9 6 6 6-6"/></svg>
            </button>
            <div x-show="buka" x-cloak
                 class="absolute right-0 z-40 mt-1 w-48 rounded border border-gray-200 bg-white py-1 text-sm shadow-lg">
                <div class="px-3 pt-1 pb-0.5 text-[10px] font-semibold uppercase text-gray-400">Saluran</div>
                @foreach($pilihKanal as $kode => [$nama, $titik])
                    <a href="{{ $tautanSaring(['kanal' => $kode ?: null]) }}"
                       class="flex items-center gap-2 px-3 py-1.5 hover:bg-gray-50 {{ $kanalKini === $kode ? 'font-semibold text-gray-900' : 'text-gray-700' }}">
                        <span class="w-2 h-2 rounded-full {{ $titik }}"></span>{{ $nama }}
                        @if($kanalKini === $kode)<span class="ml-auto text-emerald-600">✓</span>@endif
                    </a>
                @endforeach
                <div class="my-1 border-t border-gray-100"></div>
                {{-- Ekspor mengikuti SARINGAN YANG SEDANG AKTIF (termasuk saluran). --}}
                <a href="{{ route('crm.inbox.ekspor') . ($kueriKini ? '?' . $kueriKini : '') }}"
                   class="flex items-center gap-2 px-3 py-1.5 text-gray-700 hover:bg-gray-50"
                   title="Unduh chat sesuai saringan ini sebagai teks — bahan menyusun pengetahuan agen">⭳ Unduh chat</a>
            </div>
        </div>
    </form>

    {{-- ---------------------------------------------------------- 3. label --}}
    @php
        $antreanAktif     = request('antrean');
        $belumDibacaAktif = request()->boolean('belum_dibaca');
        $menungguAktif    = request()->boolean('menunggu_admin');
        $jumlahMenungguAdmin = $jumlahMenungguAdmin ?? 0;
        $semuaAktif       = ! $antreanAktif && ! $belumDibacaAktif && ! $menungguAktif;
        $chip             = 'px-1.5 py-0.5 rounded border text-[11px] leading-4';
    @endphp
    <div class="relative flex flex-wrap gap-1">
        <a href="{{ $tautanSaring(['antrean' => null, 'belum_dibaca' => null, 'menunggu_admin' => null]) }}"
           class="{{ $chip }} {{ $semuaAktif ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-gray-300 bg-white hover:bg-gray-50' }}">
            Semua <span class="{{ $semuaAktif ? 'text-emerald-100' : 'text-gray-500' }}">{{ $jumlahSemua }}</span>
        </a>

        {{-- "Belum dibaca" berdiri di sebelah "Semua", bukan di tengah label:
             ini bukan keadaan chat, melainkan pekerjaan yang belum disentuh. --}}
        <a href="{{ $tautanSaring(['belum_dibaca' => 1, 'antrean' => null, 'menunggu_admin' => null]) }}"
           class="{{ $chip }} {{ $belumDibacaAktif ? 'border-red-600 bg-red-600 text-white' : ($jumlahBelumDibaca > 0 ? 'border-red-300 bg-red-50 text-red-700 hover:bg-red-100' : 'border-gray-300 bg-white hover:bg-gray-50') }}">
            Belum dibaca <span class="{{ $belumDibacaAktif ? 'text-red-100' : '' }}">{{ $jumlahBelumDibaca }}</span>
        </a>

        {{-- Lemparan AI yang belum dibalas orang (18 Nov 2026). Hanya muncul bila ada:
             daftar inilah yang dibuka admin pagi hari untuk menjawab chat semalam. --}}
        @if($jumlahMenungguAdmin > 0 || $menungguAktif)
            <a href="{{ $tautanSaring(['menunggu_admin' => 1, 'belum_dibaca' => null, 'antrean' => null]) }}"
               title="Chat yang dilempar AI ke admin dan belum dibalas orang"
               class="{{ $chip }} {{ $menungguAktif ? 'border-amber-600 bg-amber-600 text-white' : 'border-amber-400 bg-amber-50 text-amber-800 hover:bg-amber-100' }}">
                ⏳ Menunggu admin <span class="{{ $menungguAktif ? 'text-amber-100' : '' }}">{{ $jumlahMenungguAdmin }}</span>
            </a>
        @endif

        {{-- Chip label PER ADMIN: yang disematkan tampil di sini, sisanya di
             dropdown "Lainnya". Tiap admin bekerja dengan label yang berbeda,
             dan memajang semuanya membuat kepala kolom memakan 5-6 baris. --}}
        @php
            $labelTampil = $labelTampil ?? $labelOpsi->pluck('kode')->all();
            $labelDisemat = $labelOpsi->filter(fn ($l) => in_array($l->kode, $labelTampil, true));
            $labelLainnya = $labelOpsi->reject(fn ($l) => in_array($l->kode, $labelTampil, true));
            $aktifDiLainnya = $labelLainnya->firstWhere('kode', $antreanAktif);
        @endphp
        @foreach($labelDisemat as $l)
            <a href="{{ $tautanSaring(['antrean' => $l->kode, 'belum_dibaca' => null, 'menunggu_admin' => null]) }}"
               class="{{ $chip }} {{ $antreanAktif === $l->kode ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-gray-300 bg-white hover:bg-gray-50' }}">
                {{ $l->nama }}
                <span class="{{ $antreanAktif === $l->kode ? 'text-emerald-100' : 'text-gray-500' }}">{{ $jumlah[$l->kode] ?? 0 }}</span>
            </a>
        @endforeach

        {{-- Close (dulu Arsip) jadi chip, bukan dropdown sendiri: ia dipakai
             sesekali dan tidak pantas menempati satu baris penuh selamanya. --}}
        @php $diArsip = request('status') === 'arsip'; @endphp
        <a href="{{ $tautanSaring(['status' => $diArsip ? null : 'arsip']) }}"
           class="{{ $chip }} {{ $diArsip ? 'border-gray-700 bg-gray-700 text-white' : 'border-gray-300 bg-white text-gray-500 hover:bg-gray-50' }}"
           title="Hanya chat yang sudah Close">
            Close
        </a>

        {{-- <details>, bukan komponen Alpine: penyegar otomatis menukar HTML
             kolom ini, dan selama dropdown terbuka ia menahan diri (lihat
             sedangDipakai() di _daftar_segar). Panelnya berlabuh ke baris chip
             (bukan ke tombolnya) supaya selebar kolom dan tak melar keluar. --}}
        <details data-label-lainnya class="inline-block"
                 @click.outside="$el.open = false" @keydown.escape.window="$el.open = false">
            <summary class="{{ $chip }} list-none cursor-pointer select-none [&::-webkit-details-marker]:hidden
                            {{ $aktifDiLainnya ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-gray-300 bg-white text-gray-600 hover:bg-gray-50' }}"
                     title="Label lain & atur chip yang tampil">
                @if($aktifDiLainnya)
                    {{ $aktifDiLainnya->nama }} <span class="text-emerald-100">{{ $jumlah[$aktifDiLainnya->kode] ?? 0 }}</span>
                @else
                    Lainnya{{ $labelLainnya->isNotEmpty() ? ' ' . $labelLainnya->count() : '' }}
                @endif
                ▾
            </summary>

            <div class="absolute left-0 right-0 top-full mt-1 z-30 bg-white border border-gray-200 rounded-lg shadow-lg p-2 text-xs">
                @if($labelLainnya->isNotEmpty())
                    <div class="grid grid-cols-2 gap-1">
                        @foreach($labelLainnya as $l)
                            <a href="{{ $tautanSaring(['antrean' => $l->kode, 'belum_dibaca' => null, 'menunggu_admin' => null]) }}"
                               class="flex items-center justify-between gap-1 px-2 py-1 rounded border
                                      {{ $antreanAktif === $l->kode ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-gray-200 hover:bg-gray-50' }}">
                                <span class="truncate">{{ $l->nama }}</span>
                                <span class="shrink-0 {{ $antreanAktif === $l->kode ? 'text-emerald-100' : 'text-gray-500' }}">{{ $jumlah[$l->kode] ?? 0 }}</span>
                            </a>
                        @endforeach
                    </div>
                @else
                    <div class="text-gray-500 px-1">Semua label sudah tampil sebagai chip.</div>
                @endif

                <details class="mt-2 pt-2 border-t border-gray-100">
                    <summary class="cursor-pointer text-gray-600 hover:text-gray-800 px-1">⚙ Atur chip yang tampil</summary>
                    <form method="POST" action="{{ route('crm.inbox.label-tampil') }}" class="mt-2 space-y-2">
                        @csrf
                        <div class="text-[11px] text-gray-500 px-1">Centang label yang ingin selalu terlihat. Hanya berlaku untuk akun Anda.</div>
                        <div class="grid grid-cols-2 gap-x-2 gap-y-1 px-1">
                            @foreach($labelOpsi as $l)
                                <label class="flex items-center gap-1.5 min-w-0">
                                    <input type="checkbox" name="kode[]" value="{{ $l->kode }}" class="rounded"
                                           @checked(in_array($l->kode, $labelTampil, true))>
                                    <span class="truncate">{{ $l->nama }}</span>
                                </label>
                            @endforeach
                        </div>
                        <div class="flex justify-end">
                            <button class="px-3 py-1 rounded border border-emerald-600 text-emerald-700 hover:bg-emerald-50">Simpan</button>
                        </div>
                    </form>
                </details>
            </div>
        </details>
    </div>

    {{-- Pencarian selalu menyisir SEMUA chat (Open & Close, milik siapa pun):
         pertanyaannya hampir selalu "chat orang ini yang mana", bukan "di tab
         ini ada siapa". Disebut terang-terangan supaya tab yang tetap menyala
         tidak disangka ikut membatasi hasilnya. --}}
    @if($sedangCari)
        <div class="text-[11px] text-gray-500">Mencari di semua chat — Open maupun Close.</div>
    @endif

    </div>

    <div class="flex-1 min-h-0 overflow-y-auto divide-y divide-gray-100">
        @forelse($percakapan as $p)
            @php
                $aktif   = $terpilih && $terpilih->id === $p->id;
                $namaTampil = $p->customer->name ?? $p->display_name ?? $p->contact_key;

                /* Belum dibaca ditandai di EMPAT tempat sekaligus — nama, cuplikan,
                   jam, dan lencana — meniru cara aplikasi pesan menandainya.
                   Sebelumnya cuma lencana kecil pucat di pojok, dan di daftar
                   sepanjang 500 baris satu titik sekecil itu hilang begitu saja:
                   yang dicari mata saat menggulir cepat adalah baris yang
                   BERBEDA, bukan angka yang harus ditemukan dulu. */
                $belum = $p->perluDibaca();

                /* Satu berkas data untuk SEMUA pintu masuk aksi cepat di baris ini
                   (titik tiga, chip label, chip pemilik). Ditulis sekali karena
                   tiga salinan yang hampir sama pasti menyimpang, dan yang
                   menyimpang diam-diam adalah popup yang terbuka dengan label
                   atau pemilik terpilih yang keliru. */
                $dataChat = [
                    'id' => $p->id, 'nama' => $namaTampil, 'label' => $p->queue_state, 'pemilik' => $p->owner_user_id,
                    'namaKontak' => $p->display_name, 'namaManual' => $p->name_source === \App\Modules\CRM\Models\CrmConversation::NAMA_MANUAL,
                    'pelanggan' => $p->customer?->name,
                    'terbuka' => $p->terbuka(),
                ];
            @endphp
            {{-- Barisnya BUKAN <a> lagi: tombol titik tiga tak boleh bersarang di
                 dalam tautan. Tautannya dibentangkan jadi lapisan tak terlihat dan
                 isinya dibuat tembus-klik — tampilan sama, tapi tombolnya sah. --}}
            {{-- `data-baris-aktif` bukan hiasan: kelas warnanya dipakai juga oleh
                 chip filter yang sedang menyala, dan chip itu berdiri lebih dulu
                 di DOM — mencari baris aktif lewat kelas akan menemukan chip. --}}
            {{-- Baris aktif menang atas penanda belum-dibaca: chat yang sedang
                 dibuka memang sedang dibaca, dan dua latar berwarna bertumpuk
                 membuat keduanya sama-sama tak terbaca. --}}
            <div {{ $aktif ? 'data-baris-aktif' : '' }}
                 class="relative {{ $p->shopee() ? 'hover:bg-orange-50' : 'hover:bg-emerald-50' }}
                        {{ $p->shopee()
                            ? ($aktif ? 'bg-orange-50 border-l-4 border-orange-600'
                                      : ($belum ? 'bg-orange-50/60 border-l-4 border-orange-500' : 'border-l-4 border-orange-200'))
                            : ($aktif ? 'bg-emerald-50 border-l-4 border-emerald-600'
                                      : ($belum ? 'bg-emerald-50/40 border-l-4 border-emerald-500' : '')) }}">
                <a href="{{ route($rutaChat, array_merge([$p->id], $kueriBaris)) }}" class="absolute inset-0 z-0"
                   aria-label="Buka chat {{ $namaTampil }}"></a>

                <div class="relative z-10 pointer-events-none px-3 py-2">
                    <div class="flex items-start justify-between gap-2">
                        {{-- Nomor TIDAK diulang di bawah nama. Ia sudah jadi judul
                             baris saat kontaknya belum bernama, dan mengulangnya
                             pada kontak yang sudah bernama memakan satu baris utuh
                             untuk keterangan yang tak pernah dibaca — padahal baris
                             itu jauh lebih berguna untuk cuplikan chat terakhir,
                             satu-satunya petunjuk isi tanpa membuka threadnya. --}}
                        <div class="min-w-0">
                            <div class="flex items-center gap-1 min-w-0">
                                <span class="truncate {{ $belum ? 'font-bold text-gray-900' : 'font-medium' }}">{{ $namaTampil }}</span>
                                @if($p->shopee())
                                    <span class="shrink-0 px-1 rounded text-[10px] font-semibold bg-orange-100 text-orange-700 uppercase"
                                          title="Chat Shopee">Shopee</span>
                                @else
                                    <span class="shrink-0 px-1 rounded text-[10px] font-semibold bg-green-100 text-green-700 uppercase"
                                          title="Chat WhatsApp{{ $p->customer_id ? '' : ' — belum tertaut pelanggan di ERP' }}">WhatsApp</span>
                                @endif
                            </div>
                            @if($cari = ($cuplikanCari ?? [])[$p->id] ?? null)
                                {{-- Pencarian isi pesan: pesan yang cocok (≤3 baris, kata dicari ditebalkan) +
                                     satu pesan sebelumnya sebagai konteks. Gaya inline: daftar ini juga dipakai
                                     PWA /cs yang CSS-nya dibuild (kelas baru tak otomatis ada). --}}
                                @if($cari['sebelum'])
                                    <div class="text-[11px] text-gray-400 truncate">{{ $cari['sebelum']['keluar'] ? 'Kami: ' : '' }}{{ $cari['sebelum']['teks'] }}</div>
                                @endif
                                <div class="text-xs text-gray-600" title="Cocok dengan pencarian"
                                     style="display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;word-break:break-word">
                                    🔍 @if($cari['keluar'])<span class="text-gray-400">Kami:</span>@endif
                                    {{ $cari['awal'] }}<b style="background:#fef08a;color:#111827;border-radius:2px">{{ $cari['cocok'] }}</b>{{ $cari['akhir'] }}
                                </div>
                            @else
                            <div class="text-xs truncate {{ $belum ? 'text-gray-800 font-semibold' : 'text-gray-500' }}">
                                @if($p->pesanTerakhir)
                                    {{-- Siapa yang bicara terakhir menentukan apakah
                                         bola ada di kita; tanpa penanda ini cuplikan
                                         balasan sendiri terbaca seperti pertanyaan
                                         pelanggan yang belum dijawab. --}}
                                    @if($p->pesanTerakhir->direction === \App\Modules\CRM\Models\CrmMessage::KELUAR)
                                        <span class="text-gray-400">Kami:</span>
                                    @endif
                                    {{ $p->pesanTerakhir->ringkas(60) }}
                                @else
                                    <span class="text-gray-400">Belum ada pesan</span>
                                @endif
                            </div>
                            @endif
                        </div>
                        {{-- Ruang kanan disisakan buat tombol titik tiga supaya jam
                             kirim tidak tertimpa olehnya di kolom sesempit ini. --}}
                        <div class="text-right shrink-0 pr-7">
                            <div class="text-[11px] {{ $belum ? 'text-emerald-700 font-semibold' : 'text-gray-400' }}">{{ $p->last_message_at?->diffForHumans() ?? '—' }}</div>
                            @if($p->menunggu_admin_at)
                                <span class="inline-flex items-center mt-1 h-5 px-1.5 rounded-full text-[10px] font-bold bg-amber-500 text-white shadow-sm"
                                      title="Dilempar AI ke admin {{ $p->menunggu_admin_at->translatedFormat('j M H:i') }} — hilang setelah dibalas orang">⏳ Admin</span>
                            @endif
                            @if((int) $p->unread_count > 0)
                                {{-- Padat berisi, bukan pucat: lencana ini satu-satunya
                                     yang menyebut BERAPA, dan angkanya yang membedakan
                                     "satu sapaan" dari "sudah menunggu lima pesan". --}}
                                <span data-belum-dibaca
                                      class="inline-flex items-center justify-center mt-1 min-w-[20px] h-5 px-1.5 rounded-full
                                             text-[11px] font-bold bg-emerald-600 text-white shadow-sm">{{ $p->unread_count > 99 ? '99+' : $p->unread_count }}</span>
                            @endif
                        </div>
                    </div>
                    {{-- Dua chip ini BUKAN hiasan: keduanya tombol yang membuka
                         dropdown di tempat — label dan pemilik diganti langsung
                         dari barisnya, dua klik, tanpa meninggalkan daftar. Dua
                         aksi yang dipakai puluhan kali sehari tidak boleh
                         bersembunyi di balik titik tiga, apalagi ketika
                         targetnya sudah tercetak di baris itu juga.
                         `pointer-events-auto` dipasang per tombol, bukan pada
                         wadahnya: wadah yang bisa diklik akan memakan ruang
                         kosong di sebelah chip, padahal di situ orang menekan
                         untuk membuka chatnya. --}}
                    <div class="mt-1 flex flex-wrap items-center gap-1">
                        <button type="button" @click.prevent.stop="bukaChip($event, @js($dataChat), 'label')"
                                class="pointer-events-auto px-1.5 py-0.5 rounded text-[10px] hover:ring-1 hover:ring-gray-400
                                       {{ \App\Modules\CRM\Models\CrmLabel::kelas($p->queue_state) }}"
                                title="Ganti label">
                            {{ \App\Modules\CRM\Models\CrmLabel::nama($p->queue_state) }}
                        </button>
                        <button type="button" @click.prevent.stop="bukaChip($event, @js($dataChat), 'oper')"
                                class="pointer-events-auto px-1.5 py-0.5 rounded text-[10px] hover:ring-1 hover:ring-gray-400
                                       {{ $p->owner ? 'bg-gray-100 text-gray-600' : 'border border-dashed border-gray-300 text-gray-400' }}"
                                title="Oper chat ke agen lain">
                            {{ $p->owner->name ?? '🤖 AI · oper…' }}
                        </button>
                        {{-- Lencana jendela hanya sah untuk jalur BERBAYAR (Cloud
                             API). Di thread nomor utama lewat WAHA tak ada jendela
                             24 jam sama sekali, jadi menampilkannya di sana membuat
                             hampir setiap baris memakai lencana peringatan yang
                             tidak menghalangi apa pun — persis alarm palsu yang
                             sudah dibereskan di pita "pesan masuk tidak sampai". --}}
                        {{-- Close hanya terlihat di "Semua" & hasil pencarian; tab
                             kerja memang cuma berisi yang Open. --}}
                        @unless($p->terbuka())
                            <span class="px-1.5 py-0.5 rounded text-[10px] bg-gray-700 text-white"
                                  title="Chat ini sudah Close{{ $p->selalu_tutup ? ' — nomor selalu ditutup' : '' }}">{{ $p->selalu_tutup ? 'close · selalu' : 'close' }}</span>
                        @endunless
                        @if(! $p->tanpaJendela() && ! $p->windowIsOpen())
                            <span class="px-1.5 py-0.5 rounded text-[10px] bg-gray-100 text-gray-500"
                                  title="Hanya template berbayar yang bisa dikirim">jendela tutup</span>
                        @endif
                    </div>
                </div>

                {{-- 28px, bukan 24px, dan isinya dipusatkan: di HP tombol ini
                     ditekan dengan jempol, dan sasaran sekecil ikonnya sendiri
                     lebih sering membuka chatnya daripada menunya. --}}
                <button type="button"
                        @click.prevent.stop="buka($event, @js($dataChat))"
                        class="absolute top-1 right-0.5 z-20 w-7 h-7 flex items-center justify-center rounded
                               text-gray-400 hover:text-gray-700 hover:bg-gray-200 leading-none"
                        title="Aksi cepat">⋮</button>
            </div>
        @empty
            <p class="px-3 py-6 text-center text-sm text-gray-500">Belum ada percakapan.</p>
        @endforelse

        {{-- Penanda ujung daftar. Harus tinggal DI DALAM wadah yang menggulir:
             kaki di bawah sana selalu terlihat, jadi memakainya sebagai pemicu
             akan memuat semua halaman sekaligus begitu layar dibuka. --}}
        @if($adaLagi && $tumbuhOtomatis)
            <div data-daftar-ujung class="px-3 py-3 text-center text-[11px] text-gray-400">
                Memuat chat berikutnya…
            </div>
        @endif
    </div>

    {{-- Tombol manual tetap ada di samping pemuatan otomatis: penggulir otomatis
         mati kalau IntersectionObserver tak tersedia, dan daftar yang buntu tanpa
         jalan keluar jauh lebih buruk daripada satu tombol yang jarang dipakai. --}}
    <div class="shrink-0 px-3 py-2 border-t border-gray-200 bg-gray-50 text-xs text-gray-500
                flex items-center justify-between gap-2"
         data-daftar-kaki data-sidik="{{ $sidikDaftar ?? '' }}" data-muat="{{ $muat }}" data-ada-lagi="{{ $adaLagi ? 1 : 0 }}">
        <span>{{ $percakapan->count() }} dari {{ $percakapan->total() }} chat</span>
        {{-- Jalan keluar dari antrean kerja ke seluruh chat — disepakati di
             ujung daftar "Belum dioper", tempat orang tiba saat antreannya habis. --}}
        @if($belumTab && ! $sedangCari)
            <a href="{{ $tautanSaring(['pemilik' => 'semua', 'antrean' => null, 'belum_dibaca' => null, 'menunggu_admin' => null, 'muat' => null]) }}"
               class="ml-auto px-2 py-1 rounded border border-gray-300 bg-white hover:bg-gray-50 text-gray-600">
                Semua pesan →
            </a>
        @endif
        @if($adaLagi)
            <a href="{{ $tautanSaring(['muat' => $muat + 1]) }}"
               data-muat-lagi
               class="px-2 py-1 rounded border border-gray-300 bg-white hover:bg-gray-50">
                Muat lagi
            </a>
        @endif
    </div>

    {{-- --------------------------------------------------- menu & popup aksi --}}
    {{-- Baris menu dalam mode lembar dibuat setinggi jempol lewat CSS biasa,
         bukan kelas Tailwind bersyarat: berkas CSS ERP dibangun di muka, jadi
         kelas yang hanya lahir dari ekspresi Alpine tidak ikut terkompilasi dan
         di desktop diam-diam tidak berefek apa pun. --}}
    <style>
        [data-lembar="1"] button,
        [data-lembar="1"] a { padding-top: .7rem; padding-bottom: .7rem; }
        [data-lembar="1"] { font-size: .9375rem; }
    </style>

    {{-- Ditumpangkan ke <body>: daftar percakapan menggulir di dalam wadah
         overflow-hidden, jadi menu yang tinggal di dalamnya akan terpotong. --}}
    <template x-teleport="body">
        <div>
            {{-- Di layar sempit (HP/PWA) kedua menu di bawah ini BUKAN kotak
                 melayang lagi melainkan lembar yang menempel di tepi bawah.
                 Kotak selebar 192px yang dilabuhkan ke barisnya selalu kalah di
                 HP: kalau tidak separuhnya keluar layar, ia menutupi persis
                 baris yang sedang dilihat, dan targetnya terlalu kecil untuk
                 jempol. Lembar bawah tidak bisa meleset ke mana pun. --}}
            <div x-show="lembar && (menu || chip)" x-cloak
                 @click="menu = false; chip = null"
                 class="fixed inset-0 z-40 bg-black/40"></div>

            {{-- menu titik tiga --}}
            <div id="crmMenuBaris" :data-lembar="lembar ? '1' : '0'"
                 x-show="menu" x-cloak @click.outside="menu = false" @keydown.escape.window="menu = false"
                 :style="gaya()" :class="lembar ? 'w-full' : 'w-48'"
                 class="fixed z-50 bg-white border border-gray-200 rounded-lg shadow-lg text-sm py-1">

                <form :action="aksi('belum-dibaca')" method="POST">
                    @csrf
                    <input type="hidden" name="terbuka" :value="terbukaId ?? ''">
                    <button class="w-full text-left px-3 py-2 hover:bg-gray-50">Tandai belum dibaca</button>
                </form>

                <button type="button" @click="popup = 'nama'; menu = false; $nextTick(() => $refs.inputNama?.select())"
                        class="w-full text-left px-3 py-2 hover:bg-gray-50">Nama kontak…</button>

                {{-- Dua aksi ini membuka dropdown yang SAMA dengan chip di baris.
                     Posisinya sudah terisi saat menu ini dibuka, jadi dropdownnya
                     muncul di tempat yang sama — dan tidak ada dua layar berbeda
                     untuk satu pekerjaan yang sama. --}}
                <button type="button" @click.stop="chip = 'label'; menu = false"
                        class="w-full text-left px-3 py-2 hover:bg-gray-50">Label…</button>

                <button type="button" @click.stop="chip = 'oper'; menu = false"
                        class="w-full text-left px-3 py-2 hover:bg-gray-50">Oper chat…</button>

                {{-- Close langsung dari daftar: chat promo tidak perlu dibuka
                     dulu cuma untuk disingkirkan. --}}
                <form :action="aksi('arsip')" method="POST" class="border-t border-gray-100">
                    @csrf
                    <button class="w-full text-left px-3 py-2 hover:bg-gray-50"
                            x-text="chat.terbuka ? 'Close' : 'Open lagi'"></button>
                </form>
            </div>

            {{-- dropdown label / oper: BERLABUH ke chip yang diklik --}}
            {{-- Tiap pilihan adalah tombol kirim form-nya sendiri, bukan <select>
                 + tombol Simpan. Itu yang membedakannya dari popup lama: memilih
                 SUDAH berarti menyimpan, jadi ganti label selesai dalam dua klik
                 tanpa pernah meninggalkan daftar. --}}
            {{-- Batas tingginya 70vh — angka TETAP, bukan sisa ruang di bawah
                 chip. Kalau ia dihitung dari posisi chipnya, dropdown yang
                 dibuka dekat tepi bawah akan memendek jadi dua baris alih-alih
                 naik ke atas, dan koreksi rapikan() tak pernah kebagian kerja. --}}
            <div id="crmDropdownChip" :data-lembar="lembar ? '1' : '0'"
                 x-show="chip" x-cloak @click.outside="chip = null" @keydown.escape.window="chip = null"
                 :style="gaya()" :class="lembar ? 'w-full' : 'w-48'"
                 class="fixed z-50 max-h-[70vh] overflow-y-auto bg-white border border-gray-200 rounded-lg shadow-lg text-sm py-1">

                <div class="px-3 py-1 text-[11px] text-gray-400 truncate" x-text="chat.nama"></div>

                <template x-if="chip === 'label'">
                    <div>
                        @foreach(\App\Modules\CRM\Models\CrmLabel::terpakai() as $l)
                            <form :action="aksi('antrean')" method="POST">
                                @csrf
                                <input type="hidden" name="queue_state" value="{{ $l->kode }}">
                                <button class="w-full text-left px-3 py-1.5 hover:bg-gray-50 flex items-center gap-2">
                                    <span class="w-3 text-emerald-600" x-text="chat.label === @js($l->kode) ? '✓' : ''"></span>
                                    <span class="px-1.5 py-0.5 rounded text-[10px] {{ \App\Modules\CRM\Models\CrmLabel::kelas($l->kode) }}">{{ $l->nama }}</span>
                                </button>
                            </form>
                        @endforeach
                    </div>
                </template>

                <template x-if="chip === 'oper'">
                    <div>
                        <form :action="aksi('oper')" method="POST">
                            @csrf
                            {{-- PWA /cs: operan ke orang lain kembali ke daftar chat PWA, bukan Inbox web. --}}
                            @if($rutaChat === 'cs.thread')<input type="hidden" name="aplikasi" value="cs">@endif
                            <input type="hidden" name="owner_user_id" value="">
                            <button class="w-full text-left px-3 py-1.5 hover:bg-gray-50 flex items-center gap-2 text-gray-500">
                                <span class="w-3 text-emerald-600" x-text="! chat.pemilik ? '✓' : ''"></span>
                                <span>🤖 Serahkan ke AI</span>
                            </button>
                        </form>
                        @foreach($pemilikOpsi as $u)
                            <form :action="aksi('oper')" method="POST">
                                @csrf
                                @if($rutaChat === 'cs.thread')<input type="hidden" name="aplikasi" value="cs">@endif
                                <input type="hidden" name="owner_user_id" value="{{ $u->id }}">
                                <button class="w-full text-left px-3 py-1.5 hover:bg-gray-50 flex items-center gap-2">
                                    <span class="w-3 text-emerald-600" x-text="chat.pemilik === {{ $u->id }} ? '✓' : ''"></span>
                                    <span class="truncate">{{ $u->name }}</span>
                                </button>
                            </form>
                        @endforeach
                    </div>
                </template>
            </div>

            {{-- popup ganti label / oper chat --}}
            <div x-show="popup" x-cloak class="fixed inset-0 z-50 lapis-layar flex items-center justify-center p-4">
                <div class="absolute inset-0 bg-black/40" @click="popup = null"></div>

                <div class="relative bg-white rounded-lg shadow-xl w-full max-w-sm p-4"
                     @keydown.escape.window="popup = null">
                    {{-- Modal ini tinggal melayani satu hal: nama kontak. Label dan
                         oper chat sudah pindah ke dropdown berlabuh di barisnya. --}}
                    <div class="text-sm font-semibold">Nama kontak</div>
                    <div class="text-xs text-gray-500 mb-3" x-text="chat.nama"></div>

                    {{-- Nama kontak: untuk mengenali lead yang belum beli. Tidak
                         membuat pelanggan di master — itu baru lahir saat ada
                         dokumen. Nama profil WhatsApp terisi sendiri; yang diketik
                         di sini menang dan tak pernah ditimpa otomatis. --}}
                    <div x-show="popup === 'nama'">
                        <form :action="aksi('nama')" method="POST">
                            @csrf
                            <input type="text" name="display_name" maxlength="100" x-ref="inputNama"
                                   :value="chat.namaKontak ?? ''" placeholder="mis. Bu Ferina — tanya kotak kepuasan"
                                   class="border rounded px-2 py-1.5 text-sm w-full">
                            <p class="mt-1.5 text-[11px] text-gray-500">
                                <span x-show="chat.namaKontak && ! chat.namaManual">Saat ini memakai nama profil WhatsApp.</span>
                                <span x-show="chat.namaManual">Nama ini diketik manual — tidak akan ditimpa nama WhatsApp.</span>
                                Kosongkan untuk kembali ke nama profil WhatsApp.
                            </p>
                            <p x-show="chat.pelanggan" class="mt-1 text-[11px] text-amber-700">
                                Chat ini sudah tertaut pelanggan <b x-text="chat.pelanggan"></b> — yang tampil tetap nama pelanggan itu.
                            </p>
                            <div class="mt-4 flex items-center justify-end gap-2">
                                <button type="submit" form="formAmbilNamaWa"
                                        class="mr-auto px-2 py-1 rounded border border-gray-300 text-xs text-gray-600 hover:bg-gray-50"
                                        title="Ganti dengan nama profil WhatsApp pelanggan">Ambil dari WhatsApp</button>
                                <button type="button" @click="popup = null"
                                        class="px-3 py-1.5 rounded border border-gray-300 text-sm hover:bg-gray-50">Batal</button>
                                <button class="px-3 py-1.5 rounded border border-emerald-600 text-emerald-700 text-sm hover:bg-emerald-50">Simpan</button>
                            </div>
                        </form>
                        <form id="formAmbilNamaWa" :action="aksi('nama')" method="POST" class="hidden">
                            @csrf
                            <input type="hidden" name="ambil_wa" value="1">
                        </form>
                    </div>

                </div>
            </div>
        </div>
    </template>
</div>

<script>
function menuChatDaftar(basis, terbukaId) {
    return {
        basis, terbukaId,
        menu: false,
        popup: null,
        chip: null,          // 'label' | 'oper' — dropdown berlabuh di chip baris
        lembar: false,       // layar sempit (HP/PWA) → menu jadi lembar bawah
        chat: { id: null, nama: '', label: null, pemilik: null, namaKontak: null, namaManual: false, pelanggan: null, terbuka: true },
        posisi: { x: 0, y: 0 },

        /* Ambang 640px, bukan deteksi "ini PWA": yang menentukan bisa-tidaknya
           menu ditekan adalah lebar layar saat itu, dan jendela ERP yang
           disempitkan di laptop punya persoalan yang sama persis. */
        sempit() {
            return window.innerWidth < 640;
        },

        /* OBJEK, bukan string. `:style` berupa string MENIMPA seluruh atribut
           style — termasuk `display:none` milik x-show — jadi dropdown chip
           yang mestinya tersembunyi ikut muncul kosong dan menutupi menu
           titik tiga (di web baris "Tandai belum dibaca" hilang di baliknya,
           di PWA baris paling bawah). Objek digabung Alpine per properti. */
        gaya() {
            return this.lembar
                ? { left: '0', right: '0', bottom: '0', top: 'auto', maxHeight: '70vh', overflowY: 'auto',
                    borderRadius: '1rem 1rem 0 0', paddingBottom: 'env(safe-area-inset-bottom, 0px)' }
                : { top: `${this.posisi.y}px`, left: `${this.posisi.x}px`, right: 'auto', bottom: 'auto',
                    maxHeight: '', overflowY: '', borderRadius: '', paddingBottom: '' };
        },

        buka(e, data) {
            this.chat = data;
            this.lembar = this.sempit();
            this.posisi = this.letak(e.currentTarget);
            this.menu = true;
            this.chip = null;
            this.rapikan('crmMenuBaris');
        },

        /* Chip dirapatkan ke tepi KIRI pemicunya, tombol titik tiga ke tepi
           kanan — dan bedanya bukan selera. Chip duduk di ujung kiri kolom:
           merapatkannya ke kanan seperti menu titik tiga membuat dropdownnya
           melar ke luar kolom dan tertimpa sidebar, tinggal separuh terbaca. */
        bukaChip(e, data, jenis) {
            this.chat = data;
            this.lembar = this.sempit();
            this.posisi = this.letak(e.currentTarget, 'kiri');
            this.menu = false;
            this.chip = jenis;
            this.rapikan('crmDropdownChip');
        },

        /*
         * Penempat bersama untuk menu titik tiga dan dropdown chip.
         *
         * Batas kirinya BUKAN tepi layar melainkan tepi kolom ini ($el): di
         * desktop, delapan piksel dari tepi layar itu berada di bawah sidebar,
         * jadi menu yang "sudah masuk layar" tetap tak terbaca. Di PWA kolomnya
         * selebar layar, jadi rumus yang sama tetap benar tanpa cabang.
         */
        letak(el, rata = 'kanan') {
            const r     = el.getBoundingClientRect();
            const kolom = this.$el.getBoundingClientRect();
            const lebar = 192;                                  // w-48
            const kiri  = Math.max(8, kolom.left);
            const kanan = Math.max(kiri, Math.min(kolom.right, window.innerWidth - 8) - lebar);

            return {
                x: Math.max(kiri, Math.min(rata === 'kiri' ? r.left : r.right - lebar, kanan)),
                y: r.bottom + 180 > window.innerHeight ? Math.max(8, r.top - 172) : r.bottom + 4,
            };
        },

        /*
         * Koreksi tegak SESUDAH menunya tergambar.
         *
         * Tingginya tak bisa ditebak di muka: daftar label bisa tiga baris bisa
         * belasan, dan tebakan 172px yang meleset menenggelamkan pilihan
         * terbawah di luar layar — persis pilihan yang sedang dicari orangnya.
         */
        rapikan(id) {
            if (this.lembar) {
                return;     // lembar bawah tidak punya posisi tegak untuk dikoreksi
            }

            this.$nextTick(() => {
                const el = document.getElementById(id);

                if (! el) {
                    return;
                }

                const tinggi = el.offsetHeight;

                if (this.posisi.y + tinggi > window.innerHeight - 8) {
                    this.posisi.y = Math.max(8, window.innerHeight - tinggi - 8);
                }
            });
        },

        aksi(sufiks) {
            return this.basis.replace('%s', this.chat.id ?? '').replace('%s', sufiks);
        },
    };
}
</script>

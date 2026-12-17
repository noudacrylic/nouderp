@extends('layouts.erp')

@section('content')
<div class="max-w-3xl mx-auto">
    <a href="{{ route('settings.integrations.index') }}" class="inline-block text-xs text-blue-600 hover:underline mb-3">← Integrasi</a>

    <div class="bg-white shadow rounded-lg border p-6">
        <h2 class="text-xl font-bold text-gray-800 mb-2">Pembayaran — Transfer Bank + Kode Unik</h2>
        <p class="text-sm text-gray-500 mb-6">
            Pembeli toko online transfer ke rekening BRI / BCA dengan nominal <b>unik</b> (grand total dikurangi
            kode unik Rp1–999). Konfirmasi lewat <b>Telegram</b>, dan pesanan <b>auto-batal</b> bila lewat batas waktu.
        </p>

        <form method="POST" action="{{ route('settings.payment.update') }}" class="space-y-6">
            @csrf

            <label class="inline-flex items-center gap-2 text-sm font-semibold text-gray-700">
                <input type="checkbox" name="is_active" value="1" {{ old('is_active', $setting->is_active) ? 'checked' : '' }}
                       class="rounded border-gray-300">
                Aktifkan pembayaran transfer bank
            </label>

            {{-- Rekening tujuan (bisa lebih dari satu: mis. BRI auto-email + BCA manual-Telegram) --}}
            @php
                $initRows = collect(old('bank_accounts', $setting->accounts()))->map(fn($r) => [
                    'bank_name'       => $r['bank_name'] ?? '',
                    'account_number'  => $r['account_number'] ?? '',
                    'account_holder'  => $r['account_holder'] ?? '',
                    'cash_account_id' => isset($r['cash_account_id']) ? (string) $r['cash_account_id'] : '',
                    'confirmation'    => ($r['confirmation'] ?? 'email') === 'manual' ? 'manual' : 'email',
                ])->values();
                if ($initRows->isEmpty()) {
                    $initRows = collect([['bank_name' => '', 'account_number' => '', 'account_holder' => '', 'cash_account_id' => '', 'confirmation' => 'email']]);
                }
            @endphp
            <div class="border-t border-gray-100 pt-5"
                 x-data="{ rows: @js($initRows) }">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-sm font-bold text-gray-700">Rekening Tujuan</h3>
                    <button type="button" class="text-xs text-blue-600 hover:underline"
                            @click="rows.push({bank_name:'',account_number:'',account_holder:'',cash_account_id:'',confirmation:'email'})">+ Tambah Rekening</button>
                </div>

                <template x-for="(row, i) in rows" :key="i">
                    <div class="border border-gray-100 rounded p-3 mb-3 bg-gray-50/50">
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div>
                                <label class="block text-xs font-semibold text-gray-600 mb-1">Bank</label>
                                <input type="text" x-model="row.bank_name" :name="`bank_accounts[${i}][bank_name]`"
                                       placeholder="BRI / BCA" class="w-full border rounded px-3 py-2 text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-gray-600 mb-1">No. Rekening</label>
                                <input type="text" x-model="row.account_number" :name="`bank_accounts[${i}][account_number]`"
                                       class="w-full border rounded px-3 py-2 text-sm font-mono">
                            </div>
                            <div>
                                <label class="block text-xs font-semibold text-gray-600 mb-1">Atas Nama</label>
                                <input type="text" x-model="row.account_holder" :name="`bank_accounts[${i}][account_holder]`"
                                       class="w-full border rounded px-3 py-2 text-sm">
                            </div>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mt-3 items-end">
                            <div class="sm:col-span-1">
                                <label class="block text-xs font-semibold text-gray-600 mb-1">Akun Kas ERP</label>
                                {{-- Opsi dirender server-side (BUKAN <template x-for>): x-model menyeleksi
                                     nilai awal dengan menelusuri el.options saat init, sedangkan x-for bersarang
                                     baru mengisi <option> setelahnya → pilihan tersimpan tampil kosong dan
                                     ikut terkirim kosong saat disimpan ulang. --}}
                                <select x-model="row.cash_account_id" :name="`bank_accounts[${i}][cash_account_id]`"
                                        class="w-full border rounded px-3 py-2 text-sm">
                                    <option value="">— akun kas —</option>
                                    @foreach ($cashAccounts as $a)
                                        <option value="{{ $a->id }}">{{ $a->code }} — {{ $a->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <input type="hidden" :name="`bank_accounts[${i}][confirmation]`" value="manual">
                            <div class="sm:col-span-1 text-right">
                                <button type="button" class="text-xs text-red-600 hover:underline"
                                        @click="rows.splice(i, 1)" x-show="rows.length > 1">Hapus rekening</button>
                            </div>
                        </div>
                    </div>
                </template>
                <p class="text-xs text-gray-400">
                    Pembayaran ke rekening ini dikonfirmasi lewat tombol di Telegram.
                </p>
            </div>

            {{-- Kode unik & timer --}}
            <div class="border-t border-gray-100 pt-5">
                <h3 class="text-sm font-bold text-gray-700 mb-3">Kode Unik &amp; Batas Waktu</h3>
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1">Kode Min</label>
                        <input type="number" name="unique_code_min" value="{{ old('unique_code_min', $setting->unique_code_min ?: 1) }}"
                               class="w-full border rounded px-3 py-2 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1">Kode Maks</label>
                        <input type="number" name="unique_code_max" value="{{ old('unique_code_max', $setting->unique_code_max ?: 999) }}"
                               class="w-full border rounded px-3 py-2 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1">Eskalasi (menit)</label>
                        <input type="number" name="escalation_minutes" value="{{ old('escalation_minutes', $setting->escalation_minutes ?: 10) }}"
                               class="w-full border rounded px-3 py-2 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold text-gray-600 mb-1">Kedaluwarsa (jam)</label>
                        <input type="number" name="expiry_hours" value="{{ old('expiry_hours', $setting->expiry_hours ?: 24) }}"
                               class="w-full border rounded px-3 py-2 text-sm">
                    </div>
                </div>
                <p class="text-xs text-gray-400 mt-2">
                    Kode unik dikurangkan dari total agar nominal transfer unik (dipakai mencocokkan pembayaran).
                    Eskalasi = kirim ke Telegram bila belum tercocokkan setelah pembeli menyatakan sudah transfer.
                </p>
            </div>

            <input type="hidden" name="confirmation_provider" value="manual">

            <div class="pt-2 border-t border-gray-100">
                <button type="submit" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded text-sm font-semibold">Simpan</button>
            </div>
        </form>
    </div>

    {{-- Pengingat mutasi bank dari email — form terpisah dari form utama. --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 mt-6">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h3 class="text-sm font-bold text-gray-700 mb-1">
                    Pengingat Mutasi Bank (Email BRI &amp; BCA)
                    @if($setting->mutasi_email_aktif)
                        <span class="ml-1 text-[11px] font-semibold bg-emerald-600 text-white rounded px-1.5 py-0.5">AKTIF</span>
                    @else
                        <span class="ml-1 text-[11px] font-semibold bg-gray-400 text-white rounded px-1.5 py-0.5">MATI</span>
                    @endif
                </h3>
                <p class="text-xs text-gray-500">
                    Tiap jam ERP membaca email <b>"Notification BRI"</b> (keluar &amp; masuk) dan <b>"Internet Transaction Journal"</b> BCA (transaksi myBCA — uang masuk BCA tidak ada emailnya). Mutasi yang <b>2 jam</b> kemudian belum ada di buku
                    dikirim ke <b>Telegram owner</b> dengan tombol akun — sekali tekan langsung tercatat (Pengeluaran / Pemasukan /
                    Transfer Bank, posted). Akun yang dipilih diingat untuk keterangan serupa. Gmail & sandi aplikasi memakai yang
                    diisi di <a href="{{ route('settings.midtrans.edit') }}" class="text-blue-600 hover:underline">Pengaturan → Midtrans</a>.
                    Rekening dikenali dari daftar rekening di atas.
                </p>
                @if($setting->mutasi_cek_at)
                    <p class="text-xs text-gray-600 mt-2">Terakhir dicek {{ $setting->mutasi_cek_at->format('d/m/Y H:i') }}: {{ $setting->mutasi_hasil }}</p>
                @endif
                @if($mutasi->isNotEmpty())
                    <p class="text-xs text-gray-600 mt-1">
                        Mutasi tersimpan:
                        {{ (int) ($mutasi['baru'] ?? 0) }} menunggu ·
                        {{ (int) ($mutasi['tercatat'] ?? 0) }} dicatat lewat Telegram ·
                        {{ (int) ($mutasi['sudah_ada'] ?? 0) }} sudah ada di buku ·
                        {{ (int) ($mutasi['diabaikan'] ?? 0) }} diabaikan
                    </p>
                @endif
            </div>
            <form method="POST" action="{{ route('settings.payment.mutasi-tarik') }}">
                @csrf
                <button class="border border-gray-300 hover:bg-gray-50 text-gray-700 px-4 py-2 rounded text-sm font-semibold whitespace-nowrap">Tarik Sekarang</button>
            </form>
        </div>
        <form method="POST" action="{{ route('settings.payment.mutasi') }}" class="mt-4 flex flex-wrap items-end gap-4">
            @csrf
            <label class="flex items-center gap-2 text-sm font-semibold text-gray-700">
                <input type="checkbox" name="mutasi_email_aktif" value="1" class="rounded border-gray-300" {{ $setting->mutasi_email_aktif ? 'checked' : '' }}>
                Nyalakan pengingat
            </label>
            <div>
                <label class="block text-xs font-semibold text-gray-600 mb-1">Mulai dari tanggal</label>
                <input type="date" name="mutasi_mulai" value="{{ $setting->mutasi_mulai?->toDateString() }}" class="border rounded px-3 py-1.5 text-sm">
            </div>
            <button class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded text-sm font-semibold">Simpan</button>
        </form>
    </div>

</div>
@endsection

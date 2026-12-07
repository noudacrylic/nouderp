@extends('layouts.erp')

@section('content')
@php $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.'); @endphp
<div class="flex items-center justify-between mb-4">
    <div>
        <h1 class="text-lg font-semibold">{{ $mitra->nama_toko }}
            <span class="ml-1 px-2 py-0.5 rounded text-xs align-middle {{ $mitra->is_active ? 'bg-green-100 text-green-700' : 'bg-gray-200 text-gray-500' }}">{{ $mitra->is_active ? 'Aktif' : 'Nonaktif' }}</span>
        </h1>
        <p class="text-xs text-gray-500 mt-0.5">
            Pelanggan: {{ $mitra->customer->name ?? '—' }} · Setor tiap {{ \App\Modules\Sales\Models\MitraDropship::HARI[$mitra->hari_setor] ?? '—' }}
        </p>
    </div>
    <div class="flex gap-2">
        <a href="{{ route('sales.mitra.index') }}" class="text-sm text-gray-500 hover:underline self-center">← Daftar</a>
        <a href="{{ route('sales.mitra.harga', $mitra->id) }}" class="border px-3 py-2 rounded text-sm">Harga beli ({{ $jumlahHarga }})</a>
        <a href="{{ route('sales.mitra.edit', $mitra->id) }}" class="border px-3 py-2 rounded text-sm">Edit</a>
    </div>
</div>

<div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
    <div class="bg-white rounded shadow p-3">
        <div class="text-xs text-gray-500">Pesanan berjalan (belum ditagih)</div>
        <div class="text-lg font-semibold">{{ $ringkasan['berjalan_jumlah'] }} · {{ $rp($ringkasan['berjalan_nilai']) }}</div>
    </div>
    <div class="bg-white rounded shadow p-3">
        <div class="text-xs text-gray-500">Tagihan belum disetor</div>
        <div class="text-lg font-semibold">{{ $rp($ringkasan['piutang']) }}</div>
    </div>
    <div class="bg-white rounded shadow p-3">
        <div class="text-xs text-gray-500">Sisa batas kredit</div>
        <div class="text-lg font-semibold {{ ($ringkasan['sisa_kredit'] ?? 0) < 0 ? 'text-red-600' : '' }}">
            {{ $ringkasan['sisa_kredit'] === null ? 'Tanpa batas' : $rp($ringkasan['sisa_kredit']) }}
        </div>
    </div>
    <div class="bg-white rounded shadow p-3">
        <div class="text-xs text-gray-500">Omzet ke mitra bulan ini</div>
        <div class="text-lg font-semibold">{{ $rp($ringkasan['omzet_bulan_ini']) }}</div>
    </div>
</div>

@if($toko->isEmpty())
    <div class="bg-yellow-50 border border-yellow-200 text-yellow-800 rounded p-3 text-sm mb-4">
        Belum ada toko Jubelio yang dipetakan ke pelanggan ini. Petakan toko partner di
        <a href="{{ route('settings.jubelio.edit') }}" class="underline">Settings → Jubelio</a> supaya pesanannya masuk sebagai pesanan mitra.
        Matikan juga <b>sinkron harga</b> toko partner di Jubelio supaya harga jual partner tidak tertimpa harga Noud.
    </div>
@else
    <p class="text-xs text-gray-500 mb-4">Toko Jubelio terpetakan:
        @foreach($toko as $t)<span class="inline-block bg-gray-100 rounded px-2 py-0.5 mr-1">{{ $t->store }}{{ $t->is_active ? '' : ' (nonaktif)' }}</span>@endforeach
    </p>
@endif

@php $menunggu = $setoran->where('status', 'menunggu'); @endphp
<div class="bg-white rounded shadow mb-4">
    <h2 class="font-semibold text-sm px-3 py-2 border-b">Setoran partner
        @if($menunggu->isNotEmpty())<span class="ml-1 px-2 py-0.5 rounded-full text-xs bg-amber-100 text-amber-700">{{ $menunggu->count() }} menunggu verifikasi</span>@endif
    </h2>
    <table class="w-full text-sm">
        <thead class="bg-gray-50 text-gray-600">
            <tr>
                <th class="px-3 py-2 text-left">Tanggal</th>
                <th class="px-3 py-2 text-right">Jumlah</th>
                <th class="px-3 py-2 text-left">Catatan</th>
                <th class="px-3 py-2 text-left">Status</th>
                <th class="px-3 py-2 text-right">Aksi</th>
            </tr>
        </thead>
        <tbody>
            @forelse($setoran as $st)
                @php [$stLabel, $stWarna] = \App\Modules\Sales\Models\MitraSetoran::STATUS[$st->status] ?? [$st->status, '']; @endphp
                <tr class="border-t align-top">
                    <td class="px-3 py-2">{{ $st->tanggal->format('d/m/Y') }}
                        <div><a href="{{ route('sales.mitra.setoran.bukti', [$mitra->id, $st->id]) }}" target="_blank" class="text-xs text-blue-700 hover:underline">Lihat bukti</a></div>
                    </td>
                    <td class="px-3 py-2 text-right font-semibold">{{ $rp($st->jumlah) }}</td>
                    <td class="px-3 py-2 text-xs text-gray-600">{{ $st->catatan_mitra ?: '—' }}
                        @if($st->alasan_tolak)<div class="text-red-600">Ditolak: {{ $st->alasan_tolak }}</div>@endif
                    </td>
                    <td class="px-3 py-2"><span class="px-2 py-0.5 rounded text-xs {{ $stWarna }}">{{ $stLabel }}</span></td>
                    <td class="px-3 py-2 text-right">
                        @if($st->status === 'menunggu')
                            <div class="flex flex-col gap-1 items-end">
                                <form method="POST" action="{{ route('sales.mitra.setoran.terima', [$mitra->id, $st->id]) }}" class="flex gap-1"
                                      onsubmit="return confirm('Terima setoran {{ $rp($st->jumlah) }}? Akan dicatat sebagai pembayaran yang melunasi faktur tertua dulu.')">
                                    @csrf
                                    <select name="cash_account_id" required class="border rounded px-1 py-1 text-xs">
                                        <option value="">— masuk ke akun —</option>
                                        @foreach($akunKas as $a)
                                            <option value="{{ $a->id }}">{{ $a->code }} {{ $a->name }}</option>
                                        @endforeach
                                    </select>
                                    <button class="bg-green-600 text-white px-2 py-1 rounded text-xs">Terima</button>
                                </form>
                                <form method="POST" action="{{ route('sales.mitra.setoran.tolak', [$mitra->id, $st->id]) }}" class="flex gap-1">
                                    @csrf
                                    <input name="alasan" required maxlength="500" placeholder="Alasan tolak" class="border rounded px-1 py-1 text-xs">
                                    <button class="border border-red-300 text-red-700 px-2 py-1 rounded text-xs">Tolak</button>
                                </form>
                            </div>
                        @elseif($st->status === 'diterima')
                            <span class="text-xs text-gray-500">{{ $st->diverifikasi_at?->format('d/m/Y H:i') }}</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="px-3 py-4 text-center text-gray-400">Belum ada setoran dari partner.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="grid md:grid-cols-2 gap-4">
    <div class="bg-white rounded shadow">
        <div class="flex items-center justify-between px-3 py-2 border-b">
            <h2 class="font-semibold text-sm">Terkirim, belum ditagih</h2>
            <form method="POST" action="{{ route('sales.mitra.tagihkan-tertunda', $mitra->id) }}">
                @csrf
                <button class="border px-2 py-1 rounded text-xs" title="Terbitkan faktur pesanan SELESAI yang masih tertunda (mis. harga beli baru diisi)">Tagihkan yang selesai</button>
            </form>
        </div>
        <table class="w-full text-sm">
            <thead class="bg-gray-50 text-gray-600">
                <tr>
                    <th class="px-3 py-2 text-left">Pesanan</th>
                    <th class="px-3 py-2 text-left">Status</th>
                    <th class="px-3 py-2 text-right">Nilai</th>
                    <th class="px-3 py-2 text-right w-64">Penyelesaian</th>
                </tr>
            </thead>
            <tbody>
                @forelse($belumTagih as $l)
                    <tr class="border-t">
                        <td class="px-3 py-2">
                            <div>{{ $l->jubelio_salesorder_no ?: $l->jubelio_salesorder_id }}</div>
                            @if($l->salesOrder)
                                <a href="{{ route('sales.orders.show', $l->sales_order_id) }}" class="text-xs text-blue-700 hover:underline">{{ $l->salesOrder->order_number }}</a>
                            @endif
                        </td>
                        <td class="px-3 py-2 text-xs">{{ $l->last_status ?: '—' }}</td>
                        <td class="px-3 py-2 text-right">{{ $rp($l->salesOrder->grand_total ?? 0) }}</td>
                        <td class="px-3 py-2 text-right">
                            {{-- Pesanan yang tak akan "selesai" (retur / batal setelah dikirim) diputuskan di sini
                                 sesuai kesepakatan: salah produksi/kirim = Noud, selain itu = partner. --}}
                            <form method="POST" action="{{ route('sales.mitra.selesaikan', [$mitra->id, $l->id]) }}" class="flex gap-1 justify-end"
                                  onsubmit="return confirm('Selesaikan pesanan ini: ' + this.cara.options[this.cara.selectedIndex].text + '?')">
                                @csrf
                                <select name="cara" class="border rounded px-1 py-1 text-xs">
                                    @foreach($penyelesaian as $val => $lbl)
                                        <option value="{{ $val }}">{{ $lbl }}</option>
                                    @endforeach
                                </select>
                                <button class="border px-2 py-1 rounded text-xs">OK</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="px-3 py-4 text-center text-gray-400">Tidak ada.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="space-y-4">
        <div class="bg-white rounded shadow">
            <h2 class="font-semibold text-sm px-3 py-2 border-b">Faktur belum lunas</h2>
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-gray-600">
                    <tr>
                        <th class="px-3 py-2 text-left">Faktur</th>
                        <th class="px-3 py-2 text-left">Tanggal</th>
                        <th class="px-3 py-2 text-right">Sisa</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($faktur as $f)
                        <tr class="border-t">
                            <td class="px-3 py-2"><a href="{{ route('sales.invoices.show', $f->id) }}" class="text-blue-700 hover:underline">{{ $f->invoice_number }}</a></td>
                            <td class="px-3 py-2">{{ \Illuminate\Support\Carbon::parse($f->invoice_date)->format('d/m/Y') }}</td>
                            <td class="px-3 py-2 text-right">{{ $rp($f->remaining_amount) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="px-3 py-4 text-center text-gray-400">Tidak ada.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="bg-white rounded shadow">
            <h2 class="font-semibold text-sm px-3 py-2 border-b">Omzet ke mitra per bulan</h2>
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-gray-600">
                    <tr>
                        <th class="px-3 py-2 text-left">Bulan</th>
                        <th class="px-3 py-2 text-right">Faktur</th>
                        <th class="px-3 py-2 text-right">Omzet</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($omzet as $o)
                        <tr class="border-t">
                            <td class="px-3 py-2">{{ \Illuminate\Support\Carbon::parse($o['bulan'] . '-01')->translatedFormat('F Y') }}</td>
                            <td class="px-3 py-2 text-right">{{ $o['faktur'] }}</td>
                            <td class="px-3 py-2 text-right">{{ $rp($o['omzet']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="px-3 py-4 text-center text-gray-400">Belum ada faktur.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="bg-white rounded shadow">
            <h2 class="font-semibold text-sm px-3 py-2 border-b">Akun Aplikasi Mitra (/mitra)</h2>
            <div class="divide-y">
                @forelse($akun as $u)
                    <div class="flex items-center justify-between px-3 py-2 text-sm {{ $u->is_active ? '' : 'opacity-50' }}">
                        <div>
                            <span class="font-mono">{{ $u->username }}</span> · {{ $u->name }}
                            <div class="text-[11px] text-gray-400">Login terakhir: {{ $u->last_login_at?->format('d/m/Y H:i') ?? 'belum pernah' }}</div>
                        </div>
                        <form method="POST" action="{{ route('sales.mitra.akun.aktif', [$mitra->id, $u->id]) }}">
                            @csrf
                            <button class="border px-2 py-1 rounded text-xs">{{ $u->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button>
                        </form>
                    </div>
                @empty
                    <p class="px-3 py-3 text-sm text-gray-400">Belum ada akun.</p>
                @endforelse
            </div>
            <form method="POST" action="{{ route('sales.mitra.akun', $mitra->id) }}" class="border-t p-3 grid grid-cols-3 gap-2 text-sm">
                @csrf
                <input name="username" value="{{ old('username') }}" placeholder="Username" required class="border rounded px-2 py-1.5">
                <input name="name" value="{{ old('name') }}" placeholder="Nama" required class="border rounded px-2 py-1.5">
                <input name="password" type="password" placeholder="Kata sandi (min 6)" required minlength="6" class="border rounded px-2 py-1.5">
                @error('username')<p class="col-span-3 text-xs text-red-600">{{ $message }}</p>@enderror
                <p class="col-span-2 text-[11px] text-gray-400 self-center">Username yang sudah ada di mitra ini = ganti kata sandi.</p>
                <button class="bg-blue-600 text-white rounded px-3 py-1.5">Simpan akun</button>
            </form>
        </div>

        @if($mitra->catatan)
            <div class="bg-white rounded shadow p-3 text-sm whitespace-pre-line">{{ $mitra->catatan }}</div>
        @endif
    </div>
</div>
@endsection

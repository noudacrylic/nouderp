@extends('layouts.erp')

@section('content')
<div class="flex items-center justify-between mb-4">
    <div>
        <h1 class="text-lg font-semibold">Mitra Dropship</h1>
        <p class="text-xs text-gray-500 mt-0.5">
            Toko partner yang pesanannya diproduksi &amp; dikirim Noud. Pesanan masuk lewat Jubelio, dihargai harga beli mitra,
            dan baru difakturkan ke partner saat pesanan selesai.
        </p>
    </div>
    <a href="{{ route('sales.mitra.create') }}" class="bg-blue-600 text-white px-3 py-2 rounded text-sm">+ Mitra Baru</a>
</div>

<div class="bg-white rounded shadow overflow-x-auto">
    <table class="w-full text-sm">
        <thead class="bg-gray-50 border-b text-gray-600">
            <tr>
                <th class="px-3 py-2 text-left">Toko</th>
                <th class="px-3 py-2 text-left">Pelanggan</th>
                <th class="px-3 py-2 text-right">Pesanan berjalan</th>
                <th class="px-3 py-2 text-right">Piutang</th>
                <th class="px-3 py-2 text-right">Batas kredit</th>
                <th class="px-3 py-2 text-right">Omzet bulan ini</th>
                <th class="px-3 py-2 text-center">Status</th>
                <th class="px-3 py-2 text-right w-36">Action</th>
            </tr>
        </thead>
        <tbody>
            @forelse($mitra as $m)
                @php $r = $ringkasan[$m->id]; @endphp
                <tr class="border-b hover:bg-gray-50 {{ $m->is_active ? '' : 'opacity-50' }}">
                    <td class="px-3 py-2 font-medium"><a href="{{ route('sales.mitra.show', $m->id) }}" class="text-blue-700 hover:underline">{{ $m->nama_toko }}</a>
                        @if(!empty($setoranMenunggu[$m->id]))<span class="ml-1 px-2 py-0.5 rounded-full text-[11px] bg-amber-100 text-amber-700">{{ $setoranMenunggu[$m->id] }} setoran menunggu</span>@endif
                    </td>
                    <td class="px-3 py-2">{{ $m->customer->name ?? '—' }}</td>
                    <td class="px-3 py-2 text-right">{{ $r['berjalan_jumlah'] }} · Rp {{ number_format($r['berjalan_nilai'], 0, ',', '.') }}</td>
                    <td class="px-3 py-2 text-right">Rp {{ number_format($r['piutang'], 0, ',', '.') }}</td>
                    <td class="px-3 py-2 text-right">
                        @if((float) $m->batas_kredit > 0)
                            Rp {{ number_format($m->batas_kredit, 0, ',', '.') }}
                            <div class="text-[11px] {{ $r['sisa_kredit'] < 0 ? 'text-red-600 font-semibold' : 'text-gray-400' }}">sisa Rp {{ number_format($r['sisa_kredit'], 0, ',', '.') }}</div>
                        @else
                            <span class="text-gray-400">tanpa batas</span>
                        @endif
                    </td>
                    <td class="px-3 py-2 text-right">Rp {{ number_format($r['omzet_bulan_ini'], 0, ',', '.') }}</td>
                    <td class="px-3 py-2 text-center">
                        <span class="px-2 py-0.5 rounded text-xs {{ $m->is_active ? 'bg-green-100 text-green-700' : 'bg-gray-200 text-gray-500' }}">{{ $m->is_active ? 'Aktif' : 'Nonaktif' }}</span>
                    </td>
                    <td class="px-3 py-2 text-right">
                        <div class="flex gap-1 flex-row-reverse">
                            <a href="{{ route('sales.mitra.edit', $m->id) }}" class="border px-2 py-1 rounded text-xs">Edit</a>
                            <a href="{{ route('sales.mitra.harga', $m->id) }}" class="border px-2 py-1 rounded text-xs">Harga</a>
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="px-3 py-6 text-center text-gray-400">Belum ada mitra dropship.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@endsection

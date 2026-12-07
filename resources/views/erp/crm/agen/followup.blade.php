@extends('layouts.erp')

@section('content')
<div class="flex items-center justify-between mb-4">
    <div>
        <h1 class="text-lg font-semibold">Follow-up AI</h1>
        <p class="text-xs text-gray-500">
            Chat WhatsApp yang sepi 3 hari &amp; sudah mendapat harga dari kita dikirimi satu pesan pendek dari nomor utama.
            Maks {{ \App\Modules\CRM\Services\FollowupService::MAKS_PER_HARI }}/hari, Senin–Sabtu
            {{ sprintf('%02d.00–%02d.00', \App\Modules\CRM\Services\FollowupService::JAM_MULAI, \App\Modules\CRM\Services\FollowupService::JAM_SELESAI) }}, tanpa link &amp; emoji.
        </p>
    </div>
    <a href="{{ route('crm.agen.index') }}" class="text-sm text-emerald-700 hover:underline">← Agen AI</a>
</div>

@if($rem)
    <div class="mb-3 rounded border border-red-300 bg-red-50 px-3 py-2 text-sm text-red-800">
        <b>Rem aktif sampai {{ $rem->translatedFormat('d M H:i') }}</b> — ada kiriman follow-up yang gagal, semua follow-up dihentikan.
        Bila galatnya kode 463, WhatsApp sedang membatasi nomor utama: jangan restart/logout sesi WAHA, tunggu pulih sendiri.
    </div>
@endif

<form method="POST" action="{{ route('crm.agen.followup.simpan') }}" class="bg-white rounded shadow p-4 mb-4 text-sm flex flex-wrap items-end gap-4">
    @csrf
    <label class="flex items-center gap-2">
        <input type="hidden" name="aktif" value="0">
        <input type="checkbox" name="aktif" value="1" @checked($aktif)> Aktif
    </label>
    <div>
        <label class="block text-xs text-gray-500 mb-1">Mode</label>
        <select name="mode" class="border rounded px-2 py-1.5">
            <option value="bayangan" @selected($mode === 'bayangan')>Bayangan — AI menyusun, tidak mengirim</option>
            <option value="otomatis" @selected($mode === 'otomatis')>Otomatis — dikirim dari nomor utama</option>
        </select>
    </div>
    <label class="flex items-center gap-2" title="Follow-up kedua di hari ke-7 bila follow-up pertama tidak dibalas">
        <input type="hidden" name="ke2" value="0">
        <input type="checkbox" name="ke2" value="1" @checked($ke2)> Follow-up ke-2 (hari ke-7)
    </label>
    @if($rem)
        <label class="flex items-center gap-2 text-red-700">
            <input type="hidden" name="lepas_rem" value="0">
            <input type="checkbox" name="lepas_rem" value="1"> Lepas rem sekarang
        </label>
    @endif
    <button class="px-3 py-1.5 rounded bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-medium">Simpan</button>
    <span class="text-xs text-gray-500 ml-auto">Terkirim hari ini: {{ $hariIni }}/{{ \App\Modules\CRM\Services\FollowupService::MAKS_PER_HARI }}</span>
</form>

<form method="GET" class="filter-auto flex flex-wrap items-end gap-2 mb-3 text-sm">
    <div>
        <label class="block text-xs text-gray-500 mb-1">Status</label>
        <select name="status" class="border rounded px-2 py-1.5">
            <option value="">Semua</option>
            @foreach(\App\Modules\CRM\Models\CrmFollowup::LABEL as $kode => $label)
                <option value="{{ $kode }}" @selected($status === $kode)>{{ $label }} ({{ $jumlah[$kode] ?? 0 }})</option>
            @endforeach
        </select>
    </div>
    @include('erp._partials.per-page-select')
</form>

<div class="bg-white rounded shadow overflow-x-auto">
    <table class="min-w-full text-sm">
        <thead class="bg-gray-50 text-xs text-gray-500">
            <tr>
                <th class="px-3 py-2 text-left">Tanggal</th>
                <th class="px-3 py-2 text-left">Chat</th>
                <th class="px-3 py-2 text-left">Ke</th>
                <th class="px-3 py-2 text-left">Status</th>
                <th class="px-3 py-2 text-left">Pesan follow-up</th>
                <th class="px-3 py-2 text-left">Alasan AI</th>
            </tr>
        </thead>
        <tbody class="divide-y">
            @forelse($daftar as $f)
                <tr class="align-top">
                    <td class="px-3 py-2 whitespace-nowrap text-xs text-gray-500">
                        {{ $f->created_at?->format('d/m H:i') }}
                        @if($f->dikirim_at)<div class="text-emerald-700">kirim {{ $f->dikirim_at->format('d/m H:i') }}</div>@endif
                    </td>
                    <td class="px-3 py-2">
                        <a href="{{ route('crm.inbox.show', $f->conversation_id) }}" class="font-medium text-emerald-700 hover:underline">{{ $f->conversation?->display_name ?: $f->conversation?->contact_key }}</a>
                        @if($f->conversation?->pemilikTerakhir)<div class="text-xs text-gray-500">admin terakhir: {{ $f->conversation->pemilikTerakhir->name }}</div>@endif
                    </td>
                    <td class="px-3 py-2">{{ $f->ke }}</td>
                    <td class="px-3 py-2 whitespace-nowrap">
                        <span @class(['px-1.5 rounded text-xs',
                            'bg-emerald-100 text-emerald-800' => $f->status === 'terkirim',
                            'bg-violet-100 text-violet-800'   => $f->status === 'bayangan',
                            'bg-amber-100 text-amber-800'     => in_array($f->status, ['antre', 'siap'], true),
                            'bg-red-100 text-red-700'         => $f->status === 'gagal',
                            'bg-gray-100 text-gray-600'       => in_array($f->status, ['dilewati', 'batal'], true),
                        ])>{{ \App\Modules\CRM\Models\CrmFollowup::LABEL[$f->status] ?? $f->status }}</span>
                    </td>
                    <td class="px-3 py-2 whitespace-pre-wrap">{{ $f->teks ?: '—' }}</td>
                    <td class="px-3 py-2 text-xs text-gray-600">{{ $f->alasan ?: '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="px-3 py-6 text-center text-gray-500">Belum ada follow-up.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<div class="mt-3">{{ $daftar->links() }}</div>
@endsection

{{--
    Isian ringkas Harga Custom untuk tab "Custom" di panel kanan CRM. Dimuat lewat fetch ke dalam
    komponen hargaCustomCrm() (erp/crm/inbox/_custom), jadi muat()/hitung()/sibuk milik komponen itu.
    Field ukuran & bahan = field resep yang sama dengan layar Analisa; setting/markup/grosir/packing
    tambahan tidak ditampilkan — itu urusan layar Analisa.

    Butuh: $category, $categories, $recipe, $materials, $hinges, $raw.
--}}
@php
    $banyakUkuran = isset($raw['baris']);
    $kecil = 'block text-[11px] font-bold text-slate-500 mb-1';
    $kotak = 'border border-slate-200 rounded-xl px-3 py-2 text-sm w-full';
@endphp

<form @submit.prevent="hitung($el)" class="space-y-3 text-sm">
    <input type="hidden" name="kategori" value="{{ $category->code }}">

    <div>
        <label class="{{ $kecil }}">Produk</label>
        <select @change="muat($event.target.value)" class="{{ $kotak }}">
            @foreach($categories as $c)
                <option value="{{ $c->code }}" @selected($c->id === $category->id)>{{ $c->name }}</option>
            @endforeach
        </select>
    </div>

    @include($recipe->formView())

    <div class="grid {{ $banyakUkuran ? 'grid-cols-1' : 'grid-cols-2' }} gap-2">
        @unless($banyakUkuran)
            <div>
                <label class="{{ $kecil }}">Jumlah (pcs)</label>
                <input type="text" inputmode="numeric" name="qty" value="{{ $raw['qty'] ?? 1 }}" class="{{ $kotak }} text-right">
            </div>
        @endunless
        <div>
            <label class="{{ $kecil }}">Packing</label>
            <select name="packing" class="{{ $kotak }}">
                <option value="instant">Instant</option>
                <option value="kayu" @selected(($raw['packing'] ?? 'instant') === 'kayu')>Packing kayu</option>
            </select>
        </div>
    </div>

    <button class="w-full bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg py-2 text-sm font-bold disabled:opacity-60"
            :disabled="sibuk" x-text="sibuk ? 'Menghitung…' : 'Hitung harga'">Hitung harga</button>
</form>

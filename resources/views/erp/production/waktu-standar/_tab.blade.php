{{-- Tab layar Waktu Standar: per SKU | produk custom. Butuh: $aktif. --}}
<div class="flex gap-4 border-b border-gray-200 my-3 text-sm font-semibold">
    @foreach(['sku' => ['Per SKU', route('production.waktu-standar.index')], 'custom' => ['Produk custom', route('production.waktu-standar.custom')]] as $k => [$l, $u])
        <a href="{{ $u }}" class="pb-2 -mb-px border-b-2 {{ $aktif === $k ? 'border-blue-600 text-blue-700' : 'border-transparent text-gray-500 hover:text-gray-700' }}">{{ $l }}</a>
    @endforeach
</div>

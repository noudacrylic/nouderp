{{--
    Tab halaman Customer: daftar pelanggan & Kredit Pelanggan (saldo yang diberikan tanpa
    uang bergerak). Kredit Pelanggan tak lagi punya tab sendiri di bar Sales (7 Des 2026).
    Param: $aktif — 'customer' | 'kredit'
--}}
@if(user_can_access('sales.kredit'))
<div class="flex gap-1 border-b border-gray-200 mb-4 text-sm">
    @foreach([
        'customer' => ['Customer', route('customers.index'), 'sales.customers'],
        'kredit'   => ['Kredit Pelanggan', route('sales.kredit.index'), 'sales.kredit'],
    ] as $kunci => [$label, $url, $menu])
        @continue(!user_can_access($menu))
        <a href="{{ $url }}"
           class="px-3 py-2 -mb-px border-b-2 {{ $aktif === $kunci ? 'border-blue-600 text-blue-700 font-semibold' : 'border-transparent text-gray-500 hover:text-gray-700' }}">{{ $label }}</a>
    @endforeach
</div>
@endif

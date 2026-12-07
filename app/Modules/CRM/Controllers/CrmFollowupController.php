<?php

namespace App\Modules\CRM\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\CRM\Models\CrmFollowup;
use App\Modules\CRM\Services\FollowupService;
use Illuminate\Http\Request;

/** Layar Follow-up AI: saklar, mode Bayangan/Otomatis, follow-up ke-2, rem, dan daftarnya. */
class CrmFollowupController extends Controller
{
    public function index(Request $request, FollowupService $followup)
    {
        $status = (string) $request->input('status', '');

        $daftar = CrmFollowup::query()
            ->with('conversation:id,display_name,contact_key,pemilik_terakhir_user_id', 'conversation.pemilikTerakhir:id,name')
            ->when(array_key_exists($status, CrmFollowup::LABEL), fn ($q) => $q->where('status', $status))
            ->latest('id')
            ->paginate(per_page_size())
            ->withQueryString();

        $jumlah = CrmFollowup::query()->selectRaw('status, COUNT(*) n')->groupBy('status')->pluck('n', 'status');

        return view('erp.crm.agen.followup', [
            'daftar'    => $daftar,
            'jumlah'    => $jumlah,
            'status'    => $status,
            'aktif'     => $followup->aktif(),
            'mode'      => $followup->mode(),
            'ke2'       => $followup->ke2Aktif(),
            'rem'       => $followup->remSampai(),
            'hariIni'   => $followup->terkirimHariIni(),
        ]);
    }

    public function simpan(Request $request, FollowupService $followup)
    {
        $data = $request->validate([
            'mode'      => ['required', 'in:' . FollowupService::MODE_BAYANGAN . ',' . FollowupService::MODE_OTOMATIS],
            'aktif'     => ['nullable', 'boolean'],
            'ke2'       => ['nullable', 'boolean'],
            'lepas_rem' => ['nullable', 'boolean'],
        ]);

        $s = $followup->setelan();
        $s->is_enabled = (bool) ($data['aktif'] ?? false);
        $config = array_merge($s->config ?? [], ['mode' => $data['mode'], 'ke2' => (bool) ($data['ke2'] ?? false)]);
        if ($data['lepas_rem'] ?? false) {
            unset($config['rem_sampai']);
        }
        $s->config = $config;
        $s->save();

        return back()->with('success', 'Pengaturan follow-up disimpan.');
    }
}

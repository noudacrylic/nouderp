<?php

namespace App\Modules\Production\Models;

use Illuminate\Database\Eloquent\Model;

class ProductionOrder extends Model
{
    protected $fillable = [
        'order_number', 'type', 'bom_id', 'sales_order_id', 'warehouse_id',
        'planned_cycles', 'planned_qty', 'production_date',
        'repair_source_type', 'repair_source_ref', 'repair_source_id',
        'score_type', 'priority_level',
        'status', 'created_via', 'kv_skill', 'merged_into_id', 'finalized_at', 'notes', 'description', 'image_paths',
        'merk_bahan', 'merk_jumlah',
    ];

    protected $casts = [
        'production_date' => 'date',
        'finalized_at'    => 'datetime',
        'planned_cycles'  => 'decimal:4',
        'planned_qty'     => 'decimal:4',
        'image_paths'     => 'array',
        'merk_bahan'      => 'array',   // merk akrilik dipilih operator CNC saat Mulai
        'merk_jumlah'     => 'array',   // lembar per merk, mis. {"MAG":2,"NN":1}
    ];

    /**
     * Tipe "repair-like": input=output produk sama, konsumsi/kredit akun 1131 Persediaan
     * Perbaikan. 'perbaikan' = berbasis SKU di Gudang Perbaikan; 'garansi' = berbasis dokumen
     * warranty; 'repair' = legacy (data lama sebelum dipecah). Semua diperlakukan sama di
     * akuntansi & lifecycle.
     */
    public const REPAIR_TYPES = ['repair', 'perbaikan', 'garansi'];

    public function isRepairLike(): bool
    {
        return in_array($this->type, self::REPAIR_TYPES, true);
    }

    public static function isRepairType(?string $type): bool
    {
        return in_array($type, self::REPAIR_TYPES, true);
    }

    public function bom()
    {
        return $this->belongsTo(Bom::class);
    }

    public function salesOrder()
    {
        return $this->belongsTo(\App\Modules\Sales\Models\SalesOrder::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(\App\Core\Inventory\Warehouse::class);
    }

    public function materials()
    {
        return $this->hasMany(ProductionOrderMaterial::class);
    }

    /**
     * Batas lembar akrilik per OP (untuk jumlah per merk): Σ bahan lembaran (SKU LBR-…)
     * dibulatkan ke atas — 0,51 lembar → 1. order_id => maks; OP tanpa bahan lembaran tak muncul.
     *
     * @param  array<int>  $orderIds
     * @return array<int, int>
     */
    public static function maksLembarAkrilik(array $orderIds): array
    {
        if (!$orderIds) return [];

        return \Illuminate\Support\Facades\DB::table('production_order_materials as m')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->whereIn('m.production_order_id', $orderIds)
            ->where('p.sku', 'like', 'LBR-%')
            ->groupBy('m.production_order_id')
            ->selectRaw('m.production_order_id as id, SUM(m.qty_required) as qty')
            ->pluck('qty', 'id')
            ->map(fn ($q) => (int) ceil((float) $q - 1e-6))
            ->filter(fn ($n) => $n > 0)
            ->all();
    }

    public function outputs()
    {
        return $this->hasMany(ProductionOrderOutput::class);
    }

    public function steps()
    {
        return $this->hasMany(ProductionOrderStep::class)->orderBy('step_number');
    }

    /** Ukuran produk custom bebas (CS) — dasar target waktu rakit, lihat WaktuCustomService. */
    public function customSizes()
    {
        return $this->hasMany(ProductionOrderCustomSize::class)->orderBy('id');
    }

    public function sources()
    {
        return $this->hasMany(ProductionOrderSource::class);
    }

    public function costs()
    {
        return $this->hasMany(ProductionOrderCost::class);
    }

    /** Batch pelepasan hasil ke stok (partial + penutup), urut sesuai urutan pengambilan. */
    public function finalizations()
    {
        return $this->hasMany(ProductionFinalization::class)->orderBy('sequence');
    }

    /** Batch yang masih berlaku (belum dibatalkan). */
    public function activeFinalizations()
    {
        return $this->finalizations()->whereNull('voided_at');
    }

    public function targetRevisions()
    {
        return $this->hasMany(ProductionTargetRevision::class)->latest('id');
    }

    /** Bahan yang ditambahkan setelah order berjalan — ikut menambah WIP. */
    public function materialAdditions()
    {
        return $this->hasMany(ProductionMaterialAddition::class)->orderBy('id');
    }

    /** Kelompok Perbaikan yang dikerjakan OP ini (hanya tipe 'perbaikan'). */
    public function repairGroup()
    {
        return $this->hasOne(RepairGroup::class);
    }

    /** OP induk tempat OP ini diserap (hasil penggabungan task). */
    public function mergedInto()
    {
        return $this->belongsTo(ProductionOrder::class, 'merged_into_id');
    }

    /** OP-OP lain yang diserap ke OP ini. */
    public function mergedChildren()
    {
        return $this->hasMany(ProductionOrder::class, 'merged_into_id');
    }

    public function getEffectiveScoreAttribute(): float
    {
        if ($this->score_type === 'priority') {
            return match($this->priority_level) {
                'urgent'    => 400.0,
                'very_high' => 300.0,
                'high'      => 200.0,
                'medium'    => 100.0,
                default     => 0.0,
            };
        }

        // Order custom/preorder skor Otomatis: FLAT 300, tanpa skor BOM (demand dsb). Semua
        // pre-order setara, sehingga urutan ditentukan pembanding antrean: OP yang lahir lebih
        // dulu (= DP masuk lebih dulu) dikerjakan lebih dulu. Dulu max(300, skor BOM) —
        // produk yang banyak dipesan menyalip pesanan lain yang datang lebih awal.
        if ($this->type === 'custom') {
            return 300.0;
        }

        // Tanpa BOM (mis. NM dirakit dari BNM) tak ada skor BOM — pakai bobot stok hasil
        // utamanya (minus 400 / habis 200 / menipis 100 / aman 0), supaya "Otomatis" tetap
        // naik saat stoknya menipis. Diingat per instance: accessor ini dipanggil berulang
        // oleh comparator pengurutan antrean.
        $bomScore = $this->bom_id
            ? (float) ($this->bom?->score ?? 0)
            : ($this->skorStokTanpaBom ??= $this->hitungSkorStokTanpaBom());

        return $bomScore;
    }

    private ?float $skorStokTanpaBom = null;

    private function hitungSkorStokTanpaBom(): float
    {
        $utama = $this->outputs->firstWhere('output_type', 'main')?->product;

        return $utama ? app(\App\Modules\Production\Services\BomScoreService::class)->getStockBobot($utama) : 0.0;
    }

    public function getPriorityLabelAttribute(): string
    {
        return match($this->priority_level) {
            'urgent'    => 'Mendesak',
            'very_high' => 'Sangat Tinggi',
            'high'      => 'Tinggi',
            'medium'    => 'Sedang',
            'low'       => 'Rendah',
            default     => '—',
        };
    }

    public function getTypeLabelAttribute(): string
    {
        return match($this->type) {
            'ready_stock' => 'Ready Stock',
            'custom'      => 'Preorder',
            'perbaikan'   => 'Perbaikan',
            'garansi'     => 'Garansi',
            'repair'      => 'Perbaikan',
            default       => ucfirst($this->type),
        };
    }

    public function getStatusLabelAttribute(): string
    {
        return match($this->status) {
            'draft'       => 'Draft',
            'confirmed'   => 'Dikonfirmasi',
            'in_progress' => 'Dalam Proses',
            'partial'     => 'Selesai Sebagian',
            'completed'   => 'Menunggu Finalisasi',
            'pending'     => 'Menunggu Stok',
            'finalized'   => 'Selesai',
            'cancelled'   => 'Dibatalkan',
            'merged'      => 'Digabung',
            default       => ucfirst($this->status),
        };
    }

    public function getCurrentStepAttribute(): ?ProductionOrderStep
    {
        return $this->steps->where('status', 'in_progress')->first()
            ?? $this->steps->where('status', 'pending')->first();
    }

    /**
     * Boleh dibatalkan?
     *  • Draft   → selalu (belum ada konsumsi stok).
     *  • Dikonfirmasi → hanya selama BELUM dikerjakan: semua langkah masih
     *    antre (pending) & belum ada yang mulai (started_at null). Begitu langkah
     *    pertama mulai dikerjakan, tidak bisa lagi (material/WIP sudah jalan).
     *  Tidak berlaku untuk order hasil/sumber penggabungan task.
     */
    public function canBeCancelled(): bool
    {
        if ($this->status === 'draft') {
            return true;
        }

        if ($this->status !== 'confirmed') {
            return false;
        }

        if ($this->merged_into_id !== null || $this->mergedChildren()->exists()) {
            return false;
        }

        // Penambahan bahan/biaya di tengah jalan tidak ikut dibalik saat batal — harus
        // di-void dulu, kalau tidak WIP-nya nyangkut. Lihat ProductionOrderService::cancel().
        if ($this->materialAdditions()->whereNull('voided_at')->exists()) {
            return false;
        }

        return $this->steps->every(
            fn ($s) => $s->status === 'pending' && $s->started_at === null
        );
    }
}

<?php

namespace Tests\Unit;

use App\Modules\Payment\Services\MidtransFeeCalculator;
use Tests\TestCase;

class MidtransQrisMdrKecilTest extends TestCase
{
    public function test_qris_sampai_seratus_ribu_tanpa_mdr(): void
    {
        $fees = app(MidtransFeeCalculator::class);

        $this->assertSame(0, $fees->mdrFee(97_900, 'qris'));
        $this->assertSame(0, $fees->mdrFee(100_000, 'qris'));
        $this->assertGreaterThan(0, $fees->mdrFee(100_001, 'qris'));
        // VA tidak terpengaruh nominal kecil.
        $this->assertGreaterThan(0, $fees->mdrFee(50_000, 'va'));
    }
}

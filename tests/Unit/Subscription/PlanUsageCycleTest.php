<?php

namespace Tests\Unit\Subscription;

use App\Models\Subscription;
use App\Services\Subscription\PlanUsage;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * دورة الحدود الشهرية: تبدأ من تاريخ الدفع (start_date)، وتُحسب بحساب
 * valid_until نفسه: UTC و«+k شهر» كما يفعل strtotime، من الـ anchor الأصلي.
 */
class PlanUsageCycleTest extends TestCase
{
    private function subscription(?string $startDate, ?string $createdAt = '2025-01-01 00:00:00'): Subscription
    {
        return (new Subscription())->setRawAttributes([
            'start_date' => $startDate,
            'created_at' => $createdAt,
        ], true);
    }

    /** @return array{0: string, 1: string} */
    private function cycleAt(Subscription $subscription, string $now): array
    {
        $cycle = PlanUsage::cycle($subscription, CarbonImmutable::parse($now, 'UTC'));

        return [$cycle['start']->format('Y-m-d H:i:s'), $cycle['end']->format('Y-m-d H:i:s')];
    }

    public function test_the_month_starts_at_the_payment_moment(): void
    {
        $paid = $this->subscription('2026-11-15 10:30:00');

        $this->assertSame(['2026-11-15 10:30:00', '2026-12-15 10:30:00'], $this->cycleAt($paid, '2026-11-24 09:00:00'));
        // يوم الدفع نفسه، قبل الساعة: ما زال شهر الدفع.
        $this->assertSame(['2026-11-15 10:30:00', '2026-12-15 10:30:00'], $this->cycleAt($paid, '2026-12-15 10:29:59'));
        // عند الثانية نفسها يبدأ الشهر الجديد.
        $this->assertSame(['2026-12-15 10:30:00', '2027-01-15 10:30:00'], $this->cycleAt($paid, '2026-12-15 10:30:00'));
        // ولحظة الدفع نفسها أوّل الشهر الأول.
        $this->assertSame(['2026-11-15 10:30:00', '2026-12-15 10:30:00'], $this->cycleAt($paid, '2026-11-15 10:30:00'));
    }

    /**
     * دفعٌ يوم 31: valid_until = 3 مارس (strtotime يفيض)، فالشهر ينتهي معه
     * لا يوم 28 فبراير. كان ينتهي قبله فيُعطي رصيداً كاملاً ثانياً ثلاثة أيام
     * في الشهر المدفوع نفسه.
     */
    public function test_a_payment_on_the_31st_ends_its_month_with_valid_until(): void
    {
        $paid = $this->subscription('2026-01-31 10:00:00');

        $this->assertSame(['2026-01-31 10:00:00', '2026-03-03 10:00:00'], $this->cycleAt($paid, '2026-02-20 00:00:00'));
        $this->assertSame(['2026-01-31 10:00:00', '2026-03-03 10:00:00'], $this->cycleAt($paid, '2026-03-01 00:00:00'));
        // ومن الـ anchor الأصلي: anchor + شهرين = 31 مارس.
        $this->assertSame(['2026-03-03 10:00:00', '2026-03-31 10:00:00'], $this->cycleAt($paid, '2026-03-15 00:00:00'));
        $this->assertSame(['2026-03-31 10:00:00', '2026-05-01 10:00:00'], $this->cycleAt($paid, '2026-04-05 00:00:00'));
        $this->assertSame(['2026-03-31 10:00:00', '2026-05-01 10:00:00'], $this->cycleAt($paid, '2026-05-01 09:59:59'));
        $this->assertSame(['2026-05-01 10:00:00', '2026-05-31 10:00:00'], $this->cycleAt($paid, '2026-05-01 10:00:00'));
    }

    public function test_a_leap_year_february(): void
    {
        $paid = $this->subscription('2028-01-31 08:00:00');

        $this->assertSame(['2028-01-31 08:00:00', '2028-03-02 08:00:00'], $this->cycleAt($paid, '2028-02-10 00:00:00'));
        $this->assertSame(['2028-01-31 08:00:00', '2028-03-02 08:00:00'], $this->cycleAt($paid, '2028-03-01 00:00:00'));
        $this->assertSame(['2028-03-02 08:00:00', '2028-03-31 08:00:00'], $this->cycleAt($paid, '2028-03-02 08:00:00'));
    }

    /**
     * 30 يناير 22:00 UTC هو 31 يناير 01:00 بتوقيت الرياض. valid_until يُحسب
     * بـ UTC (2 مارس 22:00)، فالشهر ينتهي معه أياً كان توقيت المنشأة.
     */
    public function test_the_month_does_not_depend_on_the_organization_timezone(): void
    {
        $paid = $this->subscription('2026-01-30 22:00:00');

        $this->assertSame(['2026-01-30 22:00:00', '2026-03-02 22:00:00'], $this->cycleAt($paid, '2026-02-28 12:00:00'));
    }

    /**
     * الباقة الشهرية: نهاية الشهر الأول = valid_until كما يكتبه
     * createBillingInvoice، لكل يوم في السنة (وفي سنة كبيسة) وفي ساعات آخر
     * اليوم UTC حيث يختلف تاريخ الرياض. والسنوية: الشهر الثاني عشر ينتهي
     * مع valid_until بعد سنة.
     */
    public function test_the_first_month_ends_exactly_at_valid_until_every_day_of_the_year(): void
    {
        $mismatches = [];

        foreach (['2026-01-01', '2028-01-01'] as $firstDay) {
            for ($day = 0; $day < 366; $day++) {
                foreach (['00:00:00', '10:30:00', '21:00:00', '23:59:59'] as $time) {
                    $paidAt = date('Y-m-d', strtotime("+{$day} days", strtotime($firstDay))) . ' ' . $time;
                    $paid = $this->subscription($paidAt);
                    $monthly = date('Y-m-d H:i:s', strtotime('+1 month', strtotime($paidAt)));
                    $yearly = date('Y-m-d H:i:s', strtotime('+1 year', strtotime($paidAt)));

                    $first = $this->cycleAt($paid, $paidAt);
                    $twelfth = $this->cycleAt($paid, date('Y-m-d H:i:s', strtotime($yearly) - 1));

                    if ($first[1] !== $monthly) {
                        $mismatches[] = "monthly {$paidAt}: {$first[1]} != {$monthly}";
                    }
                    if ($twelfth[1] !== $yearly) {
                        $mismatches[] = "yearly {$paidAt}: {$twelfth[1]} != {$yearly}";
                    }
                }
            }
        }

        $this->assertSame([], array_slice($mismatches, 0, 10));
    }

    /** الباقة السنوية: اثنا عشر شهراً من يوم الدفع نفسه. */
    public function test_a_yearly_plan_resets_every_month_from_the_payment_day(): void
    {
        $paid = $this->subscription('2026-01-10 12:00:00');

        $this->assertSame(['2026-07-10 12:00:00', '2026-08-10 12:00:00'], $this->cycleAt($paid, '2026-07-20 00:00:00'));
        $this->assertSame(['2026-12-10 12:00:00', '2027-01-10 12:00:00'], $this->cycleAt($paid, '2026-12-31 00:00:00'));
    }

    /** اشتراك بلا start_date (اختبارات قديمة) يبدأ من إنشائه. */
    public function test_without_a_start_date_the_creation_time_anchors(): void
    {
        $subscription = $this->subscription(null, '2026-11-02 06:00:00');

        $this->assertSame(['2026-11-02 06:00:00', '2026-12-02 06:00:00'], $this->cycleAt($subscription, '2026-11-24 00:00:00'));
    }

    /** دفعٌ جديد (ترقية، تجديد) يكتب start_date جديداً: شهر جديد من لحظته. */
    public function test_a_new_payment_starts_a_new_month(): void
    {
        $this->assertSame(['2026-11-15 10:30:00', '2026-12-15 10:30:00'], $this->cycleAt($this->subscription('2026-11-15 10:30:00'), '2026-12-03 09:00:00'));
        $this->assertSame(['2026-12-03 08:00:00', '2027-01-03 08:00:00'], $this->cycleAt($this->subscription('2026-12-03 08:00:00'), '2026-12-03 09:00:00'));
    }
}

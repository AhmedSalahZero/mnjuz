<?php

namespace Tests\Feature\Salla;

use App\Models\SallaAutomationRun;
use App\Models\SallaConnection;
use App\Services\Salla\SallaReport;

/** «سلات تحولت لطلب بعد الرسالة»: خلال 3 أيام من إرسالها، والسلة مرة واحدة. */
class SallaReportTest extends SallaTestCase
{
    private SallaConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->connect();
    }

    private function sent(int $cart, array $merge = []): SallaAutomationRun
    {
        return SallaAutomationRun::create(array_merge([
            'organization_id' => $this->organization->id, 'connection_id' => $this->connection->id, 'automation_id' => $this->rule('cart_abandoned')->id,
            'kind' => 'cart_abandoned', 'object_id' => $cart, 'status' => 'sent', 'sent_at' => now(), 'due_at' => now(),
        ], $merge));
    }

    private function bought(int $cart, float $total = 350, string $currency = 'SAR'): void
    {
        $this->deliver('abandoned.cart.purchased', ['id' => $cart, 'status' => 'purchased', 'currency' => $currency, 'total' => $total])->assertOk();
    }

    public function test_a_purchase_counts_inside_three_days_only(): void
    {
        $this->sent(1);
        $this->sent(2);
        $this->travelTo('2026-12-27 08:59:00');
        $this->bought(1);
        $this->travelTo('2026-12-27 09:01:00');
        $this->bought(2);

        $this->assertSame(['days' => 30, 'sent' => 2, 'purchased' => 1, 'totals' => [['currency' => 'SAR', 'amount' => 350.0]]], SallaReport::summary($this->organization->id));
    }

    public function test_a_purchase_before_the_message_or_without_one_does_not_count(): void
    {
        $this->sent(1, ['sent_at' => now()->addHour()]);
        $this->sent(2, ['status' => 'cancelled', 'sent_at' => null]);
        foreach ([1, 2, 3] as $cart) {
            $this->bought($cart);
        }

        $this->assertSame(0, SallaReport::summary($this->organization->id)['purchased']);
    }

    /** قاعدتان راسلتا السلة نفسها، وحدث الشراء وصل مرتين بنص مختلف. */
    public function test_a_cart_counts_once_and_currencies_stay_apart(): void
    {
        $first = $this->sent(1);
        $this->travel(1)->hours();
        $last = $this->sent(1);
        $this->sent(2);
        $this->travel(1)->hours();
        $this->bought(1, 350.5);
        $this->travel(1)->minutes();
        $this->bought(1, 350.5);
        $this->bought(2, 20, 'KWD');

        $this->assertNull($first->fresh()->purchased_at);
        $this->assertNotNull($last->fresh()->purchased_at);
        $summary = SallaReport::summary($this->organization->id);
        $this->assertSame([2, 2, [['currency' => 'KWD', 'amount' => 20.0], ['currency' => 'SAR', 'amount' => 350.5]]], [$summary['sent'], $summary['purchased'], $summary['totals']]);
    }

    public function test_another_organization_and_old_messages_are_left_out(): void
    {
        $this->sent(1, ['organization_id' => $this->otherOrganization()->id]);
        $this->sent(2, ['sent_at' => now()->subDays(31)]);

        $this->assertSame(0, SallaReport::summary($this->organization->id)['sent']);
    }

    public function test_the_fils_of_a_purchase_are_kept(): void
    {
        $this->sent(1);
        $this->travel(1)->hours();
        $this->bought(1, 12.345, 'KWD');

        $this->assertSame([['currency' => 'KWD', 'amount' => 12.345]], SallaReport::summary($this->organization->id)['totals']);
    }
}

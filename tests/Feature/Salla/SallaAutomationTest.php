<?php

namespace Tests\Feature\Salla;

use App\Jobs\SendSallaAutomationRun;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\SallaAutomationRun;
use App\Models\SallaConnection;
use App\Models\Subscription;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** قاعدة سلة: حدث في متجر نورة ← قالب واتساب لسارة (+966500000001). */
class SallaAutomationTest extends SallaTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->connect();
    }

    private function run1(): SallaAutomationRun
    {
        return SallaAutomationRun::sole();
    }

    /** @return array{0: string, 1: ?string} */
    private function outcome(): array
    {
        return [$this->run1()->status, $this->run1()->reason];
    }

    // ------------------------------------------------- لكل قاعدة: متى تُرسل ومتى لا

    public function test_a_shipped_order_messages_the_customer_after_the_delay(): void
    {
        $template = $this->template([], [['type' => 'BODY', 'text' => '{{1}} {{2}} {{3}} {{4}} {{5}} {{6}}']]);
        $this->rule('shipped', ['delay_minutes' => 30, 'template_id' => $template->id, 'variables' => array_map(
            fn ($v) => ['source' => 'salla', 'value' => $v], ['customer', 'reference', 'total', 'status', 'order_url', 'items'])]);
        $this->deliverOrder('shipped');

        $this->travel(29)->minutes();
        $this->runDue();
        $this->assertSame([], $this->templatesSent());

        $this->travel(1)->minutes();
        $this->runDue();

        $this->assertSame('+966500000001', $this->templatesSent()[0]['to']);
        $this->assertSame(['سارة', '308126728', '350 ريال', 'تم الشحن', 'https://noura.example/orders/AeyWWYO', 'عباية سوداء، طرحة × 2'], $this->values());
        $this->assertSame('sent', $this->run1()->status);
        // تُعرف في التقارير برسالة آلية.
        $this->assertStringContainsString('"salla_auto":true', Chat::find($this->run1()->chat_id)->getRawOriginal('metadata'));
    }

    /** @return array<string, array{0: string, 1: string, 2: array, 3: string}> القاعدة، الحال، الطلب، الحال التي تلغيها. */
    public static function orderRules(): array
    {
        return [
            'cod under review' => ['cod_confirm', 'under_review', [], 'in_progress'],
            'cod waiting for payment' => ['cod_confirm', 'payment_pending', [], 'canceled'],
            'payment reminder' => ['payment_pending', 'payment_pending', ['payment_method' => 'bank'], 'in_progress'],
            'in progress' => ['in_progress', 'in_progress', [], 'shipped'],
            'shipped' => ['shipped', 'shipped', [], 'delivered'],
            'delivered' => ['delivered', 'delivered', [], 'canceled'],
            'canceled' => ['canceled', 'canceled', [], 'in_progress'],
            'rating' => ['rating', 'delivered', [], 'canceled'],
            'new order' => ['new_order', 'under_review', [], 'canceled'],
        ];
    }

    /** @dataProvider orderRules */
    public function test_each_rule_sends_while_the_order_still_fits(string $event, string $slug, array $merge, string $after): void
    {
        $this->rule($event, ['delay_minutes' => 60]);
        $this->deliverOrder($slug, $merge);
        $this->travel(61)->minutes();
        $this->runDue();

        $this->assertCount(1, $this->templatesSent());
        $this->assertSame($event === 'new_order' ? '+966555555555' : '+966500000001', $this->templatesSent()[0]['to']);
    }

    /** @dataProvider orderRules */
    public function test_each_rule_is_cancelled_when_the_order_moved_on(string $event, string $slug, array $merge, string $after): void
    {
        $this->rule($event, ['delay_minutes' => 60]);
        $this->deliverOrder($slug, $merge);
        $this->orders[self::ORDER] = $this->order($after, $merge);
        $this->travel(61)->minutes();
        $this->runDue();

        $this->assertSame([], $this->templatesSent());
        $this->assertSame(['cancelled', 'order_changed'], $this->outcome());
    }

    public function test_the_wrong_kind_of_order_makes_no_message(): void
    {
        $this->rule('cod_confirm');
        $this->rule('payment_pending');
        // مدفوع إلكترونياً وينتظر المراجعة: ليس دفعاً عند الاستلام، ولا ينتظر دفعاً.
        $this->deliverOrder('under_review', ['payment_method' => 'mada']);
        // دفع عند الاستلام «بانتظار الدفع»: يُؤكَّد ولا يُذكَّر بالدفع.
        $this->deliverOrder('payment_pending', ['id' => 2]);

        $this->assertSame(['cod_confirm'], SallaAutomationRun::pluck('kind')->all());
    }

    public function test_an_abandoned_cart_is_reminded_once_however_often_it_changes(): void
    {
        $this->rule('cart_abandoned', ['delay_minutes' => 60]);
        $this->carts[self::CART] = $this->cart();
        for ($i = 0; $i < 3; $i++) {
            $this->deliver('abandoned.cart', $this->cart(['age_in_minutes' => 60 + $i]));
            $this->travel(5)->minutes();
        }
        $this->travel(60)->minutes();
        $this->runDue();
        $this->deliver('abandoned.cart', $this->cart(['age_in_minutes' => 300]));
        $this->travel(120)->minutes();
        $this->runDue();

        $this->assertCount(1, $this->templatesSent());
        $this->assertSame(['سارة أحمد', 'https://noura.example/checkout/1097962121'], $this->values());
    }

    public function test_a_bought_or_deleted_cart_is_not_reminded(): void
    {
        $this->rule('cart_abandoned');
        $this->deliver('abandoned.cart', $this->cart());
        $this->carts[self::CART] = $this->cart(['status' => 'purchased']);
        $this->runDue();
        $this->assertSame(['cancelled', 'cart_changed'], $this->outcome());

        $this->deliver('abandoned.cart', $this->cart(['id' => 5]));
        $this->runDue();
        $this->assertSame('cart_changed', SallaAutomationRun::where('object_id', 5)->value('reason'));
        $this->assertSame([], $this->templatesSent());
    }

    /** أول حدث بلا رقم لا يمنع الحدث التالي الذي فيه الرقم. */
    public function test_a_cart_without_a_phone_waits_for_the_event_that_has_it(): void
    {
        $this->rule('cart_abandoned');
        $this->carts[self::CART] = $this->cart();
        $this->deliver('abandoned.cart', $this->cart(['customer' => ['id' => 1, 'name' => 'زائرة', 'mobile' => '']]));
        $this->assertSame(0, SallaAutomationRun::count());

        $this->deliver('abandoned.cart', $this->cart());
        $this->runDue();
        $this->assertCount(1, $this->templatesSent());
    }

    public function test_the_tracking_link_is_sent_when_it_arrives_and_once_for_each_shipment(): void
    {
        $this->rule('tracking', ['variables' => [['source' => 'salla', 'value' => 'reference'], ['source' => 'salla', 'value' => 'tracking_url']]]);
        // «تم الشحن» بلا رابط بعد: null و"0" كما أرسلتهما سلة.
        $this->deliverOrder('shipped');
        $this->deliver('shipment.created', ['id' => 777, 'order_id' => self::ORDER, 'tracking_link' => '0']);
        $this->assertSame(0, SallaAutomationRun::count());

        $this->shipments = [['id' => 777, 'order_id' => self::ORDER, 'tracking_link' => 'https://track.example/777']];
        $this->deliver('shipment.updated', $this->shipments[0]);
        $this->deliver('shipment.updated', $this->shipments[0] + ['x' => 1]);
        $this->runDue();
        $this->assertSame(['308126728', 'https://track.example/777'], $this->values());
        $this->assertCount(1, $this->templatesSent());

        // شحنة ثانية للطلب نفسه، ورابطها جاء داخل الطلب.
        $this->shipments[] = ['id' => 888, 'order_id' => self::ORDER, 'tracking_link' => 'https://track.example/888'];
        $this->deliverOrder('shipped', ['shipments' => $this->shipments, 'updated' => 1]);
        $this->runDue();
        $this->assertCount(2, $this->templatesSent());
        $this->assertSame('https://track.example/888', $this->values(1)[1]);
    }

    /** رابط التقييم ينتهي بعد 7 أيام ويتجدد مع كل قراءة: يُقرأ وقت الإرسال. */
    public function test_the_rating_link_is_read_when_the_message_is_sent(): void
    {
        $this->rule('rating', ['delay_minutes' => 2880, 'variables' => [['source' => 'salla', 'value' => 'customer'], ['source' => 'salla', 'value' => 'rating_url']]]);
        $this->deliverOrder('delivered');
        $this->orders[self::ORDER]['urls']['rating'] = 'https://noura.example/rating/206822307?expires=2';
        $this->travel(2)->days();
        $this->runDue();

        $this->assertSame('https://noura.example/rating/206822307?expires=2', $this->values()[1]);
    }

    public function test_a_message_whose_link_is_missing_is_not_sent(): void
    {
        $this->rule('rating', ['variables' => [['source' => 'salla', 'value' => 'customer'], ['source' => 'salla', 'value' => 'rating_url']]]);
        $this->deliverOrder('delivered', ['urls' => ['customer' => 'https://noura.example/o', 'rating' => null]]);
        $this->runDue();

        $this->assertSame([], $this->templatesSent());
        $this->assertSame(['cancelled', 'link_missing'], $this->outcome());
    }

    public function test_unproven_rules_do_nothing_until_they_are_opened(): void
    {
        $this->rule('cart_abandoned');
        $this->rule('tracking');
        config(['services.salla.unproven_rules' => false]);
        $this->deliver('abandoned.cart', $this->cart());
        $this->deliver('shipment.updated', ['id' => 1, 'order_id' => self::ORDER, 'tracking_link' => 'https://track.example/1']);

        $this->assertSame(0, SallaAutomationRun::count());
    }

    // ------------------------------------------------- مرة واحدة، وللجديد فقط

    public function test_repeated_events_and_jobs_send_once(): void
    {
        $this->rule('in_progress');
        $this->deliverOrder('in_progress');
        // ملاحظة على الطلب بلا تغيير حالته تصل بالحدث نفسه.
        $this->travel(1)->minutes();
        $this->deliverOrder('in_progress');
        $run = $this->run1();
        (new SendSallaAutomationRun($run->id))->handle();
        (new SendSallaAutomationRun($run->id))->handle();
        $this->runDue();

        $this->assertCount(1, $this->templatesSent());
    }

    public function test_the_status_event_may_come_before_the_created_event(): void
    {
        $this->rule('new_order');
        $this->deliverOrder('under_review', [], 'order.status.updated');
        $this->travel(1)->minutes();
        $this->deliverOrder('under_review');
        $this->runDue();

        $this->assertCount(1, $this->templatesSent());
    }

    public function test_a_rule_ignores_orders_from_before_it(): void
    {
        $old = ['date' => ['date' => '2026-12-01 10:00:00.000000', 'timezone_type' => 3, 'timezone' => 'Asia/Riyadh']];
        foreach (['new_order', 'cod_confirm', 'shipped'] as $event) {
            $this->rule($event);
        }
        // ملاحظة على طلب قديم ما زال ينتظر: ليس طلباً جديداً.
        $this->deliverOrder('under_review', $old, 'order.status.updated');
        $this->assertSame(0, SallaAutomationRun::count());

        // شحن الطلب القديم حدث جديد.
        $this->deliverOrder('shipped', $old);
        $this->assertSame(['shipped'], SallaAutomationRun::pluck('kind')->all());
    }

    public function test_an_inactive_rule_and_another_organization_make_no_message(): void
    {
        $this->rule('new_order', ['is_active' => false]);
        $this->rule('new_order', ['organization_id' => $this->otherOrganization()->id]);
        $this->deliverOrder('under_review');

        $this->assertSame(0, SallaAutomationRun::count());
    }

    // ------------------------------------------------- سلة لا ترد

    public function test_salla_being_down_delays_the_message_and_does_not_lose_it(): void
    {
        $this->rule('shipped');
        $this->deliverOrder('shipped');
        $this->override = fn () => throw new ConnectionException('timeout');
        $this->runDue();
        $this->assertSame(['pending', null], $this->outcome());

        $this->travel(5)->minutes();
        $this->override = null;
        $this->runDue();
        $this->assertSame([], $this->templatesSent());
        $this->travel(6)->minutes();
        $this->runDue();
        $this->assertCount(1, $this->templatesSent());
    }

    public function test_the_salla_limit_delays_and_twelve_hours_end_it(): void
    {
        $this->rule('shipped');
        $this->deliverOrder('shipped');
        $this->override = fn () => Http::response(['success' => false], 429);
        $this->runDue();
        $this->travel(11)->hours();
        $this->runDue();
        $this->assertSame('pending', $this->run1()->status);
        $this->travel(2)->hours();
        $this->override = null;
        $this->runDue();

        $this->assertSame([], $this->templatesSent());
        $this->assertSame(['cancelled', 'too_late'], $this->outcome());
    }

    /** بعد أن كلمنا Meta لا إعادة: قد تكون الرسالة وصلت. */
    public function test_a_failure_at_meta_is_not_repeated(): void
    {
        $this->rule('shipped');
        $this->deliverOrder('shipped');
        $this->fakeGraphSequence([131026]);
        $this->runDue();
        $this->travel(15)->minutes();
        $this->runDue();

        $this->assertSame(['failed', 'send_failed'], $this->outcome());
        $this->assertCount(1, $this->templatesSent());
    }

    public function test_a_worker_that_stopped_while_sending_is_not_repeated(): void
    {
        $this->rule('shipped');
        $this->deliverOrder('shipped');
        $this->run1()->update(['status' => 'sending']);
        $this->travel(31)->minutes();
        $this->runDue();

        $this->assertSame(['failed', 'unknown'], $this->outcome());
    }

    // ------------------------------------------------- الموانع

    /** @return array<string, array{0: callable, 1: string, 2: string}> */
    public static function gates(): array
    {
        return [
            'subscription' => [fn ($t) => Subscription::query()->update(['valid_until' => now()->subDay()]), 'cancelled', 'subscription_ended'],
            'addon' => [fn ($t) => $t->planAddons([]), 'cancelled', 'addon_off'],
            'rule off' => [fn ($t) => \App\Models\SallaAutomation::query()->update(['is_active' => false]), 'cancelled', 'rule_off'],
            'rule event changed' => [fn ($t) => \App\Models\SallaAutomation::query()->update(['event' => 'rating']), 'cancelled', 'rule_off'],
            'uninstalled' => [fn ($t) => SallaConnection::query()->update(['status' => 'uninstalled']), 'cancelled', 'not_connected'],
            'reconnect' => [fn ($t) => SallaConnection::query()->update(['status' => 'reconnect_required']), 'cancelled', 'not_connected'],
            'whatsapp' => [fn ($t) => \App\Models\Organization::query()->update(['metadata' => '{}']), 'cancelled', 'whatsapp_not_connected'],
            'template deleted' => [fn ($t) => \App\Models\Template::query()->delete(), 'cancelled', 'template_unavailable'],
            'template paused' => [fn ($t) => \App\Models\Template::query()->update(['status' => 'PAUSED']), 'cancelled', 'template_unavailable'],
            'contact deleted' => [fn ($t) => Contact::query()->update(['deleted_at' => now()]), 'skipped', 'contact_deleted'],
            'other channel' => [fn ($t) => Contact::query()->update(['channel' => 'webchat']), 'skipped', 'contact_other_channel'],
        ];
    }

    /** @dataProvider gates */
    public function test_a_closed_gate_stops_the_message_with_its_reason(callable $close, string $status, string $reason): void
    {
        $this->rule('shipped', ['delay_minutes' => 10]);
        $this->deliverOrder('shipped');
        $this->travel(11)->minutes();
        $close($this);
        \Illuminate\Support\Facades\Cache::flush();
        \App\Support\RequestLookupCache::forget('subscription:');
        $this->runDue();

        $this->assertSame([$status, $reason], $this->outcome());
        $this->assertSame([], $this->templatesSent());
    }

    public function test_the_message_limit_and_the_contacts_limit_stop_it(): void
    {
        $this->rule('shipped');
        $this->limits(['message_limit' => 0]);
        $this->deliverOrder('shipped');
        $this->runDue();
        $this->assertSame(['cancelled', 'message_limit'], $this->outcome());

        SallaAutomationRun::query()->delete();
        $this->limits(['message_limit' => -1, 'contacts_limit' => 1]);
        $this->travel(1)->minutes();
        $this->deliverOrder('shipped', ['customer' => $this->customer(['mobile' => 511112222])]);
        $this->runDue();
        $this->assertSame(['skipped', 'contacts_limit'], $this->outcome());
    }

    private function limits(array $limits): void
    {
        $plan = \App\Models\SubscriptionPlan::find(Subscription::where('organization_id', $this->organization->id)->value('plan_id'));
        $plan->update(['metadata' => json_encode($limits + json_decode($plan->metadata, true))]);
        \Illuminate\Support\Facades\Cache::flush();
        \App\Support\RequestLookupCache::forget('subscription:');
    }

    public function test_only_marketing_templates_respect_the_marketing_opt_out(): void
    {
        $this->contact->update(['marketing_opted_out_at' => now()]);
        $this->rule('shipped');
        $this->rule('shipped', ['template_id' => $this->template(['category' => 'MARKETING'])->id]);
        $this->deliverOrder('shipped');
        $this->runDue();

        $this->assertSame(['sent' => null, 'skipped' => 'opted_out'], SallaAutomationRun::orderBy('id')->pluck('reason', 'status')->all());
    }

    public function test_a_new_customer_becomes_a_contact(): void
    {
        $this->rule('shipped');
        $this->deliverOrder('shipped', ['customer' => $this->customer(['first_name' => 'هدى', 'mobile' => 511112222])]);
        $this->runDue();

        $contact = Contact::where('phone', '+966511112222')->sole();
        $this->assertSame(['هدى', $contact->id], [$contact->first_name, (int) $this->run1()->contact_id]);
    }

    /** المتجر انتقل لمنشأة أخرى والرسالة تنتظر: لا تُرسل من أي منهما. */
    public function test_a_message_of_a_store_that_moved_to_another_organization_is_cancelled(): void
    {
        $this->rule('shipped', ['delay_minutes' => 10]);
        $this->deliverOrder('shipped');
        SallaConnection::query()->update(['organization_id' => $this->otherOrganization()->id]);
        $this->travel(11)->minutes();
        $this->runDue();

        $this->assertSame(['cancelled', 'not_connected'], $this->outcome());
    }

    // ------------------------------------------------- الليل

    /** @return array<string, array{0: string, 1: string}> وقت الاستحقاق ووقت الإرسال بالرياض. */
    public static function nights(): array
    {
        return [
            '9:58 pm' => ['2026-12-24 21:58', '2026-12-24 21:58'],
            '10 pm' => ['2026-12-24 22:00', '2026-12-25 09:00'],
            'after midnight' => ['2026-12-25 00:30', '2026-12-25 09:00'],
            '8:59 am' => ['2026-12-25 08:59', '2026-12-25 09:00'],
            '9 am' => ['2026-12-25 09:00', '2026-12-25 09:00'],
        ];
    }

    /** @dataProvider nights */
    public function test_a_cart_message_waits_for_the_morning(string $due, string $expected): void
    {
        $this->rule('cart_abandoned');
        $this->carts[self::CART] = $this->cart();
        $this->travelTo(\Carbon\Carbon::parse($due, 'Asia/Riyadh')->utc());
        $this->deliver('abandoned.cart', $this->cart());

        $this->assertSame($expected, $this->run1()->due_at->setTimezone('Asia/Riyadh')->format('Y-m-d H:i'));
        $this->runDue();
        $this->assertCount($due === $expected ? 1 : 0, $this->templatesSent());

        // حد الـ 12 ساعة من الموعد الجديد.
        $this->travelTo(\Carbon\Carbon::parse($expected, 'Asia/Riyadh')->utc()->addMinutes(2));
        $this->runDue();
        $this->assertCount(1, $this->templatesSent());
    }

    public function test_the_night_is_that_of_the_organization_and_only_for_some_rules(): void
    {
        // 12:00 ظهراً في الرياض = 10:00 مساءً في هونولولو.
        $this->travelTo('2026-12-24 09:00:00');
        $this->setMetadata(['timezone' => 'Pacific/Honolulu']);
        foreach (['rating', 'delivered'] as $event) {
            $this->rule($event);
        }
        $this->deliverOrder('delivered');

        $this->assertSame('2026-12-24 19:00:00', SallaAutomationRun::where('kind', 'rating')->sole()->due_at->toDateTimeString());
        $this->assertTrue(SallaAutomationRun::where('kind', 'delivered')->sole()->due_at->isSameMinute(now()));
    }

    public function test_a_cart_bought_in_the_night_is_not_reminded_in_the_morning(): void
    {
        $this->rule('cart_abandoned');
        $this->travelTo('2026-12-24 20:00:00');
        $this->deliver('abandoned.cart', $this->cart());
        $this->carts[self::CART] = $this->cart(['status' => 'purchased']);
        $this->travelTo('2026-12-25 06:01:00');
        $this->runDue();

        $this->assertSame(['cancelled', 'cart_changed'], $this->outcome());
    }

    /** سلة كانت متوقفة حتى بعد العاشرة: الرسالة تنتظر الصبح ولا تصل ليلاً. */
    public function test_a_retry_that_falls_in_the_night_waits_for_the_morning(): void
    {
        $this->rule('cart_abandoned');
        $this->carts[self::CART] = $this->cart();
        $this->travelTo('2026-12-24 18:55:00'); // 21:55
        $this->deliver('abandoned.cart', $this->cart());
        $this->override = fn () => Http::response('', 503);
        $this->runDue();
        $this->override = null;
        $this->travel(15)->minutes();
        $this->runDue();
        $this->assertSame([], $this->templatesSent());

        $this->travelTo('2026-12-25 06:01:00');
        $this->runDue();
        $this->assertCount(1, $this->templatesSent());
    }

    // ------------------------------------------------- عرض كبير

    /** 500 سلة في ساعة، وسلة تقبل 120 طلباً في الدقيقة: لا تضيع رسالة. */
    public function test_a_burst_over_the_salla_limit_loses_nothing(): void
    {
        $rule = $this->rule('shipped');
        for ($i = 1; $i <= 25; $i++) {
            $this->orders[$i] = $this->order('shipped', ['id' => $i]);
            SallaAutomationRun::create(['organization_id' => $this->organization->id, 'connection_id' => SallaConnection::sole()->id, 'automation_id' => $rule->id,
                'kind' => 'shipped', 'object_id' => $i, 'order_id' => $i, 'phone_e164' => '+966500000001', 'due_at' => now(), 'status' => 'pending']);
        }
        $left = 0;
        $this->override = function () use (&$left) {
            return $left-- > 0 ? null : Http::response(['success' => false], 429);
        };
        for ($round = 0; $round < 5; $round++) {
            $left = 6;
            $this->runDue();
            $this->travel(11)->minutes();
        }

        $this->assertSame(25, SallaAutomationRun::where('status', 'sent')->count());
    }

    // ------------------------------------------------- بعد المراجعة الأولى

    private function placed(string $date): array
    {
        return ['date' => ['date' => $date . ' 10:00:00.000000', 'timezone_type' => 3, 'timezone' => 'Asia/Riyadh']];
    }

    /** تعديل على طلب من السنة الماضية: التاجر يرتب طلباته، والعميل لا ينتظر رسالة. */
    public function test_a_status_rule_ignores_orders_from_long_before_it(): void
    {
        foreach (['delivered', 'rating'] as $event) {
            $this->rule($event); // بدأت 2026-12-23.
        }
        $this->deliverOrder('delivered', $this->placed('2026-11-22'));
        $this->assertSame(0, SallaAutomationRun::count());

        $this->deliverOrder('delivered', ['id' => 2] + $this->placed('2026-11-24'));
        $this->deliverOrder('delivered', ['id' => 3, 'date' => null]);
        $this->assertSame([2, 2, 3, 3], SallaAutomationRun::orderBy('object_id')->pluck('object_id')->all());
    }

    /** رابط التتبع يصل بلا تاريخ الطلب: العمر يُقرأ عند الإرسال. */
    public function test_a_tracking_link_of_an_old_order_is_not_sent(): void
    {
        $this->rule('tracking', ['variables' => [['source' => 'salla', 'value' => 'reference'], ['source' => 'salla', 'value' => 'tracking_url']]]);
        $this->orders[self::ORDER] = $this->order('shipped', $this->placed('2026-11-22'));
        $this->shipments = [['id' => 777, 'order_id' => self::ORDER, 'tracking_link' => 'https://track.example/777']];
        $this->deliver('shipment.updated', $this->shipments[0]);
        $this->runDue();

        $this->assertSame([], $this->templatesSent());
        $this->assertSame(['cancelled', 'order_old'], $this->outcome());
    }

    /** نورة حذفت القاعدة وأضافتها من جديد: من وصلته الرسالة لا تصله ثانية. */
    public function test_a_rule_added_again_does_not_repeat_what_was_sent(): void
    {
        $rule = $this->rule('shipped');
        $this->deliverOrder('shipped');
        $this->runDue();
        $rule->delete();
        $this->rule('shipped');
        $this->travel(1)->minutes();
        $this->deliverOrder('shipped');
        $this->deliverOrder('shipped', ['id' => 2]);
        $this->runDue();

        $this->assertCount(2, $this->templatesSent());
        $this->assertSame([self::ORDER, 2], SallaAutomationRun::orderBy('id')->pluck('object_id')->all());
    }

    public function test_two_live_rules_on_one_event_both_send(): void
    {
        $this->rule('shipped');
        $this->rule('shipped', ['delay_minutes' => 60]);
        $this->deliverOrder('shipped');
        $this->runDue();
        $this->travel(61)->minutes();
        $this->deliverOrder('shipped');
        $this->runDue();

        $this->assertCount(2, $this->templatesSent());
    }

    /** سارة ضغطت «إلغاء»: التذكير الثاني بعد ساعة لا يسألها من جديد. */
    public function test_a_second_confirmation_message_stops_after_the_customer_asked_to_cancel(): void
    {
        $this->rule('cod_confirm');
        $this->rule('cod_confirm', ['delay_minutes' => 60]);
        $this->rule('cod_confirm', ['delay_minutes' => 120]);
        $this->deliverOrder('under_review');
        $this->runDue();
        $first = SallaAutomationRun::orderBy('id')->first();
        $first->update(['outcome' => 'cancel_asked']);
        $this->travel(61)->minutes();
        $this->runDue();

        $this->assertCount(1, $this->templatesSent());
        $second = SallaAutomationRun::orderBy('id')->skip(1)->first();
        $this->assertSame(['cancelled', 'cancel_asked'], [$second->status, $second->reason]);

        // منشأة أخرى، أو طلب آخر: لا علاقة له.
        $first->update(['object_id' => 5]);
        $this->travel(60)->minutes();
        $this->runDue();
        $this->assertCount(2, $this->templatesSent());
    }

    /** الطلب رجع لحاله: «تم الشحن» بالخطأ، ثم تجهيز، ثم شُحن فعلاً. */
    public function test_a_cancelled_message_comes_back_when_the_order_fits_again(): void
    {
        $this->rule('shipped', ['delay_minutes' => 30]);
        $this->deliverOrder('shipped');
        $this->orders[self::ORDER] = $this->order('in_progress');
        $this->travel(31)->minutes();
        $this->runDue();
        $this->assertSame(['cancelled', 'order_changed'], $this->outcome());

        $this->deliverOrder('shipped');
        $this->assertSame(['pending', null], $this->outcome());
        $this->assertSame(now()->addMinutes(30)->toDateTimeString(), $this->run1()->due_at->toDateTimeString());
        $this->runDue();
        $this->assertSame([], $this->templatesSent());
        $this->travel(31)->minutes();
        $this->runDue();
        $this->assertCount(1, $this->templatesSent());
    }

    /** @return array<string, array{0: string, 1: ?string, 2: bool}> */
    public static function finished(): array
    {
        return [
            'link came late' => ['cancelled', 'link_missing', true],
            'cart' => ['cancelled', 'cart_changed', true],
            'store linked again' => ['cancelled', 'not_connected', true],
            'sent' => ['sent', null, false],
            'failed' => ['failed', 'send_failed', false],
            'result unknown' => ['failed', 'unknown', false],
            'opted out' => ['skipped', 'opted_out', false],
            'confirmed by the button' => ['cancelled', 'confirmed_by_button', false],
            'asked to cancel' => ['cancelled', 'cancel_asked', false],
            'rule off' => ['cancelled', 'rule_off', false],
            'too late' => ['cancelled', 'too_late', false],
        ];
    }

    /** @dataProvider finished */
    public function test_only_what_the_order_state_cancelled_comes_back(string $status, ?string $reason, bool $back): void
    {
        $this->rule('shipped');
        $this->deliverOrder('shipped');
        $this->run1()->update(['status' => $status, 'reason' => $reason, 'dispatched_at' => now()]);
        $this->travel(1)->minutes();
        $this->deliverOrder('shipped');

        $this->assertSame($back ? ['pending', null] : [$status, $reason], $this->outcome());
    }

    /** خطأ عندنا قبل أن نكلم Meta: الرسالة لم تخرج، فتُعاد. */
    public function test_an_error_before_meta_is_tried_again(): void
    {
        $this->rule('shipped');
        $this->deliverOrder('shipped');
        $fail = true;
        \DB::listen(function ($query) use (&$fail) {
            if ($fail && str_starts_with($query->sql, 'select * from `templates`')) {
                throw new \RuntimeException('db');
            }
        });
        $this->runDue();
        $this->assertSame(['pending', 'error'], $this->outcome());

        $fail = false;
        $this->travel(11)->minutes();
        $this->runDue();
        $this->assertCount(1, $this->templatesSent());
        $this->assertSame(['sent', null], $this->outcome());
    }

    public function test_an_error_that_never_ends_keeps_its_reason(): void
    {
        $this->rule('shipped');
        $this->deliverOrder('shipped');
        \DB::listen(fn ($query) => str_starts_with($query->sql, 'select * from `templates`') ? throw new \RuntimeException('db') : null);
        $this->runDue();
        $this->travel(13)->hours();
        $this->runDue();

        $this->assertSame(['cancelled', 'error'], $this->outcome());
    }

    /** خطأ بعد أن كلمنا Meta: قد تكون وصلت، فلا إعادة. */
    public function test_an_error_after_meta_is_not_tried_again(): void
    {
        $this->rule('shipped');
        $this->deliverOrder('shipped');
        \DB::listen(fn ($query) => $this->templatesSent() !== [] && str_starts_with($query->sql, 'update `chats` set `metadata`') ? throw new \RuntimeException('db') : null);
        $this->runDue();
        $this->travel(11)->minutes();
        $this->runDue();

        $this->assertCount(1, $this->templatesSent());
        $this->assertSame('failed', $this->run1()->status);
    }

    /** الدينار الكويتي والبحريني والريال العماني: ثلاث خانات. */
    public function test_three_decimal_currencies_keep_their_fils(): void
    {
        $this->rule('shipped', ['variables' => [['source' => 'salla', 'value' => 'reference'], ['source' => 'salla', 'value' => 'total']]]);
        foreach ([[2, 12.345, 'KWD'], [3, 1.505, 'BHD'], [4, 9.75, 'OMR'], [6, 12.345, 'JOD'], [5, 12.345, 'SAR']] as [$id, $amount, $currency]) {
            $this->deliverOrder('shipped', ['id' => $id, 'amounts' => ['total' => ['amount' => $amount, 'currency' => $currency]]]);
        }
        $this->runDue();

        $this->assertSame(['12.345 KWD', '1.505 BHD', '9.75 OMR', '12.345 JOD', '12.35 ريال'], array_map(fn ($i) => $this->values($i)[1], [0, 1, 2, 3, 4]));
    }

    /** شحنة الإرجاع رابطها للمتجر، لا لسارة. */
    public function test_a_return_shipment_is_not_a_tracking_message(): void
    {
        $this->rule('tracking', ['variables' => [['source' => 'salla', 'value' => 'reference'], ['source' => 'salla', 'value' => 'tracking_url']]]);
        $return = ['id' => 999, 'type' => 'return', 'order_id' => self::ORDER, 'tracking_link' => 'https://track.example/999'];
        $this->deliverOrder('shipped', ['shipments' => [$return]]);
        $this->assertSame(0, SallaAutomationRun::count());

        // كانت شحنة عادية وقت الحدث.
        $this->shipments = [$return];
        $this->deliver('shipment.updated', ['type' => 'shipment'] + $return);
        $this->runDue();
        $this->assertSame([], $this->templatesSent());
        $this->assertSame(['cancelled', 'link_missing'], $this->outcome());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function orderKinds(): array
    {
        return ['shipped' => ['shipped', 'shipped'], 'cod' => ['cod_confirm', 'under_review']];
    }

    /**
     * سارة كتبت رقماً خاطئاً وصححته نورة في سلة قبل الموعد: الرسالة للرقم الصحيح.
     *
     * @dataProvider orderKinds
     */
    public function test_the_message_goes_to_the_phone_the_order_has_now(string $event, string $slug): void
    {
        $this->rule($event, ['delay_minutes' => 60]);
        $this->deliverOrder($slug, ['customer' => $this->customer(['mobile' => 500000099, 'first_name' => 'سار'])]);
        $this->orders[self::ORDER] = $this->order($slug);
        $this->travel(61)->minutes();
        $this->runDue();

        $this->assertSame('+966500000001', $this->templatesSent()[0]['to']);
        $this->assertSame(['+966500000001', 'سارة'], [$this->run1()->phone_e164, $this->run1()->customer_name]);
        $this->assertSame(0, Contact::where('phone', '+966500000099')->count());
    }

    public function test_the_cart_reminder_goes_to_the_phone_the_cart_has_now(): void
    {
        $this->rule('cart_abandoned', ['delay_minutes' => 60]);
        $this->deliver('abandoned.cart', $this->cart(['customer' => ['id' => 1, 'name' => 'سارة', 'mobile' => '+966500000099']]));
        $this->carts[self::CART] = $this->cart();
        $this->travel(61)->minutes();
        $this->runDue();
        $this->assertSame('+966500000001', $this->templatesSent()[0]['to']);
    }

    /** رد سلة بلا رقم صالح: يبقى رقم الحدث. */
    public function test_the_saved_phone_is_kept_when_the_order_has_none(): void
    {
        $this->rule('shipped', ['delay_minutes' => 60]);
        $this->deliverOrder('shipped');
        $this->orders[self::ORDER] = $this->order('shipped', ['customer' => $this->customer(['mobile' => null, 'mobile_code' => null])]);
        $this->travel(61)->minutes();
        $this->runDue();
        $this->assertSame('+966500000001', $this->templatesSent()[0]['to']);
    }

    /** نورة غيّرت رقم التنبيه والرسالة تنتظر. والتنبيه لها، لا للعميل. */
    public function test_the_new_order_alert_goes_to_the_number_the_rule_has_now(): void
    {
        $rule = $this->rule('new_order', ['delay_minutes' => 60]);
        $this->deliverOrder('under_review');
        $rule->update(['notify_phone' => '+966577777777']);
        $this->travel(61)->minutes();
        $this->runDue();
        $this->assertSame('+966577777777', $this->templatesSent()[0]['to']);
    }
}

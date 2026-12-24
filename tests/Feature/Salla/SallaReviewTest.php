<?php

namespace Tests\Feature\Salla;

use App\Jobs\ProcessSallaEvent;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\SallaAutomation;
use App\Models\SallaAutomationRun;
use App\Models\SallaConnection;
use App\Models\SallaWebhookEvent;
use App\Models\Template;
use App\Services\AgentPerformanceService;
use App\Services\Salla\SallaClient;
use App\Services\Salla\SallaTemplateButton;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** حالات ظهرت في مراجعة 2026-12-24. */
class SallaReviewTest extends SallaTestCase
{
    private const URL = '/settings/plugins/salla/automations';

    /** @return array{0: string, 1: ?string} */
    private function outcome(): array
    {
        $run = SallaAutomationRun::sole();

        return [$run->status, $run->reason];
    }

    private function date(string $date): array
    {
        return ['date' => $date, 'timezone_type' => 3, 'timezone' => 'Asia/Riyadh'];
    }

    // ------------------------------------------------- طلب أقدم من القاعدة

    /** سجل حالات الطلب كما ترد به سلة: الأحدث أولاً، والحالة باسمها. */
    private function history(array $rows): void
    {
        $this->histories[self::ORDER] = array_map(fn ($row) => ['id' => 1, 'status' => $row[0], 'customized' => $row[2] ?? null, 'note' => '', 'type' => 'activity', 'created_at' => $this->date($row[1])], $rows);
    }

    /** @return array<string, array{0: string, 1: string, 2: list<array{0: string, 1: string}>, 3: bool}> */
    public static function oldOrders(): array
    {
        // القاعدة بدأت 2026-12-24 11:00 بتوقيت الرياض، والطلب من 14 ديسمبر.
        return [
            'delivered before the rule, a note today' => ['delivered', 'delivered', [['تم التوصيل', '2026-12-16 10:00:00'], ['تم الشحن', '2026-12-15 10:00:00']], false],
            'a note keeps the status' => ['delivered', 'delivered', [['تم التوصيل', '2026-12-24 11:30:00'], ['تم التوصيل', '2026-12-16 10:00:00']], false],
            'delivered after the rule' => ['delivered', 'delivered', [['تم التوصيل', '2026-12-24 11:30:00'], ['تم الشحن', '2026-12-15 10:00:00']], true],
            'delivered again after the rule' => ['delivered', 'delivered', [['تم التوصيل', '2026-12-24 11:30:00'], ['تم الشحن', '2026-12-24 11:20:00'], ['تم التوصيل', '2026-12-16 10:00:00']], true],
            'review of an old delivery' => ['rating', 'delivered', [['تم التوصيل', '2026-12-16 10:00:00']], false],
            'cancelled before the rule' => ['canceled', 'canceled', [['ملغي', '2026-12-16 10:00:00']], false],
            // التاجر أضاف حالة باسمه: سلة تكتب اسمه في السجل، واسمها هي في الطلب (قُرئ من المتجر التجريبي).
            'a status the merchant named, before the rule' => ['in_progress', 'in_progress', [['جاري الخياطة', '2026-12-16 10:00:00', ['id' => 5, 'slug' => 'in_progress']]], false],
            'moved between two names of one status' => ['in_progress', 'in_progress', [['قيد التنفيذ', '2026-12-24 11:30:00', ['id' => 4, 'slug' => 'in_progress']], ['جاري الخياطة', '2026-12-16 10:00:00', ['id' => 5, 'slug' => 'in_progress']]], false],
            'a status the merchant named, after the rule' => ['in_progress', 'in_progress', [['جاري الخياطة', '2026-12-24 11:30:00', ['id' => 5, 'slug' => 'in_progress']], ['بإنتظار المراجعة', '2026-12-16 10:00:00', ['id' => 6, 'slug' => 'under_review']]], true],
            'no history' => ['delivered', 'delivered', [], true],
            'a history that does not match' => ['delivered', 'delivered', [['اسم آخر', '2026-12-16 10:00:00']], true],
        ];
    }

    /** @dataProvider oldOrders */
    public function test_an_order_from_before_the_rule_is_messaged_only_for_a_new_status(string $event, string $slug, array $history, bool $sent): void
    {
        $this->connect();
        $this->rule($event, ['active_since' => now()->subHour()]);
        $this->history($history);
        $this->deliverOrder($slug, ['date' => $this->date('2026-12-14 10:00:00')], 'order.updated');
        $this->runDue();

        $this->assertCount($sent ? 1 : 0, $this->templatesSent());
        $this->assertSame($sent ? ['sent', null] : ['cancelled', 'order_old'], $this->outcome());
    }

    public function test_the_history_is_read_only_for_orders_from_before_the_rule(): void
    {
        $this->connect();
        $this->rule('delivered', ['active_since' => now()->subHour()]);
        $this->deliverOrder('delivered');
        $this->runDue();

        $this->assertCount(1, $this->templatesSent());
        $this->assertSame([], $this->sallaCalls('GET', '/histories'));
    }

    /** سلة لا ترد: ننتظرها. ولا تسمح بقراءة السجل: الرسالة لا تضيع. */
    public function test_an_unreadable_history(): void
    {
        $this->connect();
        $this->rule('delivered', ['active_since' => now()->subHour()]);
        $status = 503;
        $this->override = function ($r) use (&$status) {
            return str_contains($r->url(), '/histories') ? Http::response(['error' => ['message' => 'x']], $status) : null;
        };
        $this->deliverOrder('delivered', ['date' => $this->date('2026-12-14 10:00:00')], 'order.updated');
        $this->runDue();
        $this->assertSame(['pending', null], $this->outcome());

        $status = 403;
        $this->travel(11)->minutes();
        $this->runDue();
        $this->assertSame(['sent', null], $this->outcome());
    }

    /** أُلغيت رسالته لأن الحالة قديمة، ثم وصل من جديد: رسالته تعود. */
    public function test_an_old_order_comes_back_with_a_new_status(): void
    {
        $this->connect();
        $this->rule('delivered', ['active_since' => now()->subHour()]);
        $this->history([['تم التوصيل', '2026-12-16 10:00:00']]);
        $placed = ['date' => $this->date('2026-12-14 10:00:00')];
        $this->deliverOrder('delivered', $placed, 'order.updated');
        $this->runDue();
        $this->assertSame(['cancelled', 'order_old'], $this->outcome());

        $this->travel(5)->minutes();
        $this->history([['تم التوصيل', '2026-12-24 12:04:00'], ['تم الشحن', '2026-12-24 12:03:00'], ['تم التوصيل', '2026-12-16 10:00:00']]);
        $this->deliverOrder('delivered', $placed);
        $this->runDue();
        $this->assertSame(['sent', null], $this->outcome());
    }

    private function restart(SallaAutomation $rule): void
    {
        $rule->fresh()->update(['is_active' => false]);
        $this->travel(1)->minutes();
        $rule->fresh()->update(['is_active' => true]);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function waitingKinds(): array
    {
        return ['cod' => ['cod_confirm', 'under_review', 'بإنتظار المراجعة'], 'rating' => ['rating', 'delivered', 'تم التوصيل'],
            'payment' => ['payment_pending', 'payment_pending', 'بإنتظار الدفع'], 'new order' => ['new_order', 'under_review', 'بإنتظار المراجعة']];
    }

    /**
     * إيقاف القاعدة ثم تشغيلها لا يلغي رسالة تنتظر موعدها.
     *
     * @dataProvider waitingKinds
     */
    public function test_a_waiting_message_outlives_a_restart(string $event, string $slug, string $name): void
    {
        $this->connect();
        $rule = $this->rule($event, ['delay_minutes' => 120]);
        $now = now('Asia/Riyadh')->format('Y-m-d H:i:s');
        $this->history([[$name, $now]]);
        $this->deliverOrder($slug, ['date' => $this->date($now)] + ($event === 'payment_pending' ? ['payment_method' => 'mada'] : []));
        $this->travel(10)->minutes();
        $this->restart($rule);
        $this->travel(120)->minutes();
        $this->runDue();

        $this->assertSame(['sent', null], $this->outcome());
        $this->assertCount(1, $this->templatesSent());
    }

    /** ملاحظة على طلب قديم: لا رسالة، ولو أُعيد تشغيل القاعدة قبل الموعد أو بعده. */
    public function test_a_restart_does_not_message_an_old_order(): void
    {
        $this->connect();
        $rule = $this->rule('delivered', ['delay_minutes' => 60]);
        $this->history([['تم التوصيل', '2026-12-16 10:00:00']]);
        $placed = ['date' => $this->date('2026-12-14 10:00:00')];
        $this->deliverOrder('delivered', $placed, 'order.updated');
        $this->travel(10)->minutes();
        $this->restart($rule);
        $this->travel(60)->minutes();
        $this->runDue();
        $this->assertSame(['cancelled', 'order_old'], $this->outcome());

        $this->restart($rule);
        $this->travel(1)->minutes();
        $this->deliverOrder('delivered', $placed + ['note' => 'x'], 'order.updated');
        $this->travel(61)->minutes();
        $this->runDue();
        $this->assertSame(['cancelled', 'order_old'], $this->outcome());
        $this->assertSame([], $this->templatesSent());
    }

    // ------------------------------------------------- رابط التتبع

    private function trackingRule(array $merge = []): SallaAutomation
    {
        return $this->rule('tracking', ['variables' => [['source' => 'salla', 'value' => 'reference'], ['source' => 'salla', 'value' => 'tracking_url']]] + $merge);
    }

    private function shipment(mixed $status = 'created', int $id = 777): array
    {
        return ['id' => $id, 'order_id' => self::ORDER, 'type' => 'shipment', 'status' => $status, 'tracking_link' => "https://track.example/{$id}"];
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function shipmentStatuses(): array
    {
        return ['on the way' => ['in_transit', true], 'no status' => [null, true], 'an unknown shape' => [['slug' => 'x'], true],
            'delivered' => ['delivered', false], 'cancelled' => ['cancelled', false], 'canceled' => ['canceled', false], 'returned' => ['returned', false],
            'restoring' => ['restoring', false], 'restored' => ['restored', false]];
    }

    /** @dataProvider shipmentStatuses */
    public function test_a_finished_shipment_is_not_tracked(mixed $status, bool $sent): void
    {
        $this->connect();
        $this->trackingRule();
        $this->orders[self::ORDER] = $this->order('completed');
        $this->shipments = [$this->shipment($status)];
        $this->deliver('shipment.updated', $this->shipments[0]);
        $this->runDue();

        $this->assertCount($sent ? 1 : 0, $this->templatesSent());
        $this->assertSame($sent ? ['sent', null] : ['cancelled', 'shipment_done'], $this->outcome());
    }

    /** شحنة أُلغيت ثم عادت: العميل يحتاج رابطها، مرة واحدة. */
    public function test_a_shipment_that_is_active_again_is_tracked_once(): void
    {
        $this->connect();
        $this->trackingRule();
        $this->orders[self::ORDER] = $this->order('in_progress');
        foreach (['cancelled' => 'cancelled', 'created' => 'sent', 'in_transit' => 'sent'] as $status => $expected) {
            $this->shipments = [$this->shipment($status)];
            $this->deliver('shipment.updated', $this->shipments[0]);
            $this->runDue();
            $this->assertSame($expected, $this->outcome()[0]);
            $this->travel(5)->minutes();
        }
        $this->assertCount(1, $this->templatesSent());
    }

    /** شحن قبل القاعدة ووصل بعدها، ومندوب المتجر لا يحدّث حال الشحنة. */
    public function test_a_delivered_order_from_before_the_rule_is_not_tracked(): void
    {
        $this->connect();
        $this->trackingRule(['active_since' => now()->subHour()]);
        $this->shipments = [$this->shipment()];
        $this->deliverOrder('delivered', ['shipments' => $this->shipments, 'date' => $this->date('2026-12-22 10:00:00')]);
        $this->runDue();
        $this->assertSame(['cancelled', 'shipment_done'], $this->outcome());

        // طلب بعد القاعدة: طرد ثانٍ يخرج بعد وصول الأول.
        $this->shipments = [$this->shipment('created', 888)];
        $this->deliverOrder('delivered', ['shipments' => $this->shipments]);
        $this->runDue();
        $this->assertSame('sent', SallaAutomationRun::where('object_id', 888)->sole()->status);
    }

    /** «order.shipment.*» يحمل الطلب، و«shipment.*» يحمل الشحنة. */
    public function test_the_order_shipment_events_carry_the_order(): void
    {
        $this->connect();
        $this->trackingRule();
        $this->shipments = [$this->shipment()];
        $order = $this->order('in_progress', ['shipments' => $this->shipments]);
        $this->orders[self::ORDER] = $order;
        foreach (['order.shipment.creating', 'order.shipment.created'] as $event) {
            SallaAutomationRun::query()->delete();
            $this->deliver($event, $order)->assertOk();
            $this->assertSame(777, (int) SallaAutomationRun::sole()->object_id);
        }
    }

    public function test_the_switch_stops_the_messages_already_waiting(): void
    {
        $this->connect();
        $this->rule('cart_abandoned', ['delay_minutes' => 60]);
        $this->carts[self::CART] = $this->cart();
        $this->deliver('abandoned.cart', $this->cart());
        config(['services.salla.unproven_rules' => false]);
        $this->travel(61)->minutes();
        $this->runDue();

        $this->assertSame(['cancelled', 'rule_off'], $this->outcome());
        $this->assertSame([], $this->templatesSent());
    }

    /** المسودة كما ترد بها سلة: محذوفة وبلا عميل. */
    public function test_a_draft_order_makes_no_message(): void
    {
        $this->connect();
        foreach (['cod_confirm', 'new_order', 'payment_pending'] as $event) {
            $this->rule($event);
        }
        $this->deliverOrder('under_review', ['draft' => true, 'status' => ['id' => 99911771, 'name' => 'محذوف', 'slug' => 'deleted'], 'payment_method' => null, 'customer' => []], 'order.created');

        $this->assertSame(0, SallaAutomationRun::count());
    }

    // ------------------------------------------------- أزرار القالب

    /** @return array<string, array{0: list<array{0: string, 1: string}>, 1: ?int}> أزرار القالب بعد التعديل، ومكان «إلغاء». */
    public static function editedButtons(): array
    {
        return [
            'as saved' => [[['QUICK_REPLY', 'تأكيد'], ['QUICK_REPLY', 'إلغاء']], 1],
            'swapped' => [[['QUICK_REPLY', 'إلغاء'], ['QUICK_REPLY', 'تأكيد']], 0],
            'a link first' => [[['URL', 'المتجر'], ['QUICK_REPLY', 'تأكيد'], ['QUICK_REPLY', 'إلغاء']], 2],
            'renamed' => [[['QUICK_REPLY', 'نعم'], ['QUICK_REPLY', 'إلغاء']], null],
        ];
    }

    /** @dataProvider editedButtons */
    public function test_a_button_keeps_its_meaning_when_the_template_is_edited(array $buttons, ?int $cancelAt): void
    {
        $this->connect();
        $template = $this->template();
        $this->as($this->owner)->post(self::URL, $this->form(['template_id' => $template->id]))->assertSessionHasNoErrors();
        $this->editButtons($template, $buttons);
        $this->travel(1)->minutes();
        $this->deliverOrder('under_review');
        $this->runDue();

        if ($cancelAt === null) {
            $this->assertSame(['cancelled', 'buttons_changed'], $this->outcome());
            $this->assertSame([], $this->templatesSent());

            return;
        }
        $this->tap(SallaTemplateButton::payload(SallaAutomationRun::sole()->uuid, $cancelAt), 'إلغاء');
        $this->assertSame('under_review', $this->orders[self::ORDER]['status']['slug']);
        $this->assertSame('cancel_asked', SallaAutomationRun::sole()->outcome);
    }

    public function test_the_page_shows_each_button_where_it_is_now(): void
    {
        $this->connect();
        $template = $this->template();
        $this->as($this->owner)->post(self::URL, $this->form(['template_id' => $template->id]));
        $this->editButtons($template, [['QUICK_REPLY', 'إلغاء'], ['QUICK_REPLY', 'تأكيد']]);

        $rules = $this->as($this->owner)->get(self::URL)->viewData('page')['props']['rules'];
        $this->assertEquals(['0' => 'cancel', '1' => 'confirm'], (array) $rules[0]['buttons']);
    }

    /** الصفحة مفتوحة من قبل تعديل القالب: مكان الزر فيها لم يعد مكانه. */
    public function test_a_page_from_before_the_template_edit_cannot_swap_the_buttons(): void
    {
        $this->connect();
        $template = $this->template();
        $rule = $this->rule('cod_confirm', ['template_id' => $template->id]);
        $form = $this->form(['template_id' => $template->id, 'name' => 'اسم جديد']);
        $this->editButtons($template, [['QUICK_REPLY', 'إلغاء'], ['QUICK_REPLY', 'تأكيد']]);
        $url = self::URL . "/{$rule->uuid}";

        $this->as($this->owner)->from(self::URL)->put($url, $form)->assertSessionHasErrors('buttons');
        $this->as($this->owner)->from(self::URL)->put($url, ['button_texts' => []] + $form)->assertSessionHasErrors('buttons');
        $this->assertSame(['confirm', 'cancel'], [$rule->fresh()->buttons['تأكيد'], $rule->fresh()->buttons['إلغاء']]);

        $this->as($this->owner)->from(self::URL)->put($url, ['button_texts' => ['0' => 'إلغاء', '1' => 'تأكيد'], 'buttons' => ['0' => 'cancel', '1' => 'confirm']] + $form)->assertSessionHasNoErrors();
        $this->assertSame(['confirm', 'cancel'], [$rule->fresh()->buttons['تأكيد'], $rule->fresh()->buttons['إلغاء']]);
    }

    private function editButtons(Template $template, array $buttons): void
    {
        $template->update(['metadata' => json_encode(['components' => [
            ['type' => 'BODY', 'text' => 'أهلا {{1}}، بخصوص {{2}}'],
            ['type' => 'BUTTONS', 'buttons' => array_map(fn ($b) => ['type' => $b[0], 'text' => $b[1]] + ($b[0] === 'URL' ? ['url' => 'https://noura.example'] : []), $buttons)],
        ]], JSON_UNESCAPED_UNICODE)]);
    }

    private function form(array $merge = []): array
    {
        return array_merge([
            'name' => 'تأكيد', 'event' => 'cod_confirm', 'template_id' => null,
            'variables' => [['source' => 'salla', 'value' => 'customer'], ['source' => 'salla', 'value' => 'reference']],
            'buttons' => ['0' => 'confirm', '1' => 'cancel'], 'button_texts' => ['0' => 'تأكيد', '1' => 'إلغاء'], 'delay_minutes' => 0, 'notify_phone' => null, 'is_active' => true,
        ], $merge);
    }

    // ------------------------------------------------- الرموز

    /** @return array<string, array{0: string, 1: string}> */
    public static function refusals(): array
    {
        return ['ended' => ['invalid_grant', 'reconnect_required'], 'ended, old name' => ['token_inactive', 'reconnect_required'], 'no offline access' => ['scope_not_granted', 'reconnect_required'],
            'no app id' => ['invalid_request', 'active'], 'unknown' => ['temporarily_unavailable', 'active']];
    }

    /** @dataProvider refusals */
    public function test_only_a_refusal_of_this_store_asks_for_a_new_installation(string $error, string $status): void
    {
        $this->connect(['token_expires_at' => now()->addDay()]);
        $this->override = fn ($r) => str_contains($r->url(), '/oauth2/token') ? Http::response(['error' => $error], 400) : null;
        $this->artisan('salla:refresh-tokens')->assertSuccessful();

        $this->assertSame($status, SallaConnection::sole()->status);
    }

    public function test_without_our_app_keys_salla_is_not_asked(): void
    {
        $this->connect(['token_expires_at' => now()->addDay()]);
        config(['services.salla.app_id' => null]);
        $this->artisan('salla:refresh-tokens')->assertSuccessful();

        $this->assertSame([], $this->sallaCalls('POST', '/oauth2/token'));
        $this->assertSame('active', SallaConnection::sole()->status);
    }

    public function test_one_broken_store_does_not_stop_the_others(): void
    {
        $bad = $this->connect(['merchant_id' => 1, 'organization_id' => null, 'token_expires_at' => now()->addDay()]);
        $good = $this->connect(['merchant_id' => 2, 'organization_id' => null, 'token_expires_at' => now()->addDay()]);
        DB::table('salla_connections')->where('id', $bad->id)->update(['access_token' => 'broken']);
        $this->artisan('salla:refresh-tokens')->assertSuccessful();

        $this->assertSame('access-1', $good->fresh()->access_token);
    }

    /** تعذّر اسم المتجر لا يعيد حدث التثبيت: رموزه استُخدمت. */
    public function test_an_error_in_the_store_name_does_not_repeat_the_installation(): void
    {
        $this->override = fn ($r) => str_contains($r->url(), '/store/info') ? throw new \RuntimeException('x') : null;
        $this->authorizeStore();

        $this->assertSame('done', SallaWebhookEvent::sole()->status);
        $this->assertSame('active', SallaConnection::sole()->status);
    }

    // ------------------------------------------------- صفحة القواعد

    public function test_a_rule_whose_template_is_gone_can_be_turned_off(): void
    {
        $this->connect();
        $template = $this->template();
        $rule = $this->rule('cart_abandoned', ['template_id' => $template->id, 'name' => 'قديم']);
        $form = $this->form(['template_id' => $template->id, 'event' => 'cart_abandoned', 'buttons' => [], 'name' => 'جديد', 'variables' => $rule->variables]);
        $template->update(['status' => 'PAUSED']);
        $this->as($this->owner)->from(self::URL)->put(self::URL . "/{$rule->uuid}", $form)->assertSessionHasErrors('template_id');

        $this->as($this->owner)->from(self::URL)->put(self::URL . "/{$rule->uuid}", ['is_active' => false] + $form)->assertSessionHasNoErrors();
        $this->assertSame([false, 'جديد'], [$rule->fresh()->is_active, $rule->fresh()->name]);

        // وقاعدة أُقفل حدثها من الإعدادات.
        $rule->update(['is_active' => true]);
        config(['services.salla.unproven_rules' => false]);
        $this->as($this->owner)->from(self::URL)->put(self::URL . "/{$rule->uuid}", ['is_active' => false] + $form)->assertSessionHasNoErrors();
        $this->assertFalse($rule->fresh()->is_active);

        // قالب آخر لا يصلح: مرفوض ولو كانت القاعدة موقوفة.
        config(['services.salla.unproven_rules' => true]);
        $other = $this->template(['status' => 'REJECTED']);
        $this->as($this->owner)->from(self::URL)->put(self::URL . "/{$rule->uuid}", ['is_active' => false, 'template_id' => $other->id] + $form)->assertSessionHasErrors('template_id');
    }

    /** قالب معتمد تغيّر: الإيقاف يعمل، والصفحة تقول ما الذي حُفظ. */
    public function test_a_rule_whose_template_changed_can_be_turned_off(): void
    {
        $this->connect();
        $off = ['is_active' => false, 'name' => 'جديد', 'delay_minutes' => 120];
        $renamed = $this->rule('cod_confirm');
        $this->editButtons(Template::find($renamed->template_id), [['QUICK_REPLY', 'نعم'], ['QUICK_REPLY', 'إلغاء']]);
        $longer = $this->rule('shipped');
        Template::find($longer->template_id)->update(['metadata' => json_encode(['components' => [['type' => 'BODY', 'text' => 'أهلا {{1}} {{2}} {{3}}']]])]);
        $gone = $this->rule('delivered', ['is_active' => false]);
        Template::whereKey($gone->template_id)->update(['status' => 'PAUSED']);

        foreach ([[$renamed, ['buttons' => ['0' => null, '1' => 'cancel'], 'button_texts' => ['0' => 'نعم', '1' => 'إلغاء']]], [$longer, ['buttons' => []]], [$gone, ['buttons' => []]]] as [$rule, $buttons]) {
            $form = $this->form($buttons + ['event' => $rule->event, 'template_id' => $rule->template_id]);
            $url = self::URL . "/{$rule->uuid}";
            $this->as($this->owner)->from(self::URL)->put($url, $form)->assertSessionHasErrors();
            $this->as($this->owner)->from(self::URL)->put($url, $off + $form)->assertSessionHasNoErrors()
                ->assertSessionHas('status.message', __('The rule is off. Only its name and delay were saved, because the template no longer fits it.'));
            $this->assertSame([false, 'جديد', 120], [$rule->fresh()->is_active, $rule->fresh()->name, $rule->fresh()->delay_minutes]);
            $this->as($this->owner)->from(self::URL)->put($url, ['delay_minutes' => 99999] + $off + $form)->assertSessionHasErrors('delay_minutes');
        }

        // القالب يناسب القاعدة: خطأ التاجر نفسه يظهر له، والحفظ الصحيح يحفظ كل شيء.
        $fine = $this->rule('cod_confirm');
        $form = $this->form(['template_id' => $fine->template_id] + $off);
        $this->as($this->owner)->from(self::URL)->put(self::URL . "/{$fine->uuid}", ['buttons' => []] + $form)->assertSessionHasErrors('buttons');
        $this->assertTrue($fine->fresh()->is_active);
        $this->as($this->owner)->from(self::URL)->put(self::URL . "/{$fine->uuid}", $form)->assertSessionHas('status.message', __('The rule was saved.'));
        $this->assertFalse($fine->fresh()->is_active);
    }

    public function test_the_errors_speak_to_the_merchant(): void
    {
        $this->connect();
        $this->owner->update(['language' => 'ar']);
        $template = $this->template();
        foreach ([[['event' => 'new_order', 'notify_phone' => ''], 'notify_phone', 'اكتب رقم الجوال الذي تصله الرسالة.'], [['event' => 'shipped', 'delay_minutes' => 11520], 'delay_minutes', 'أقصى مدة 7 أيام.']] as [$merge, $field, $message]) {
            app()->setLocale('ar');
            $this->as($this->owner)->withSession(['locale' => 'ar'])->from(self::URL)->post(self::URL, $this->form(['template_id' => $template->id, 'buttons' => []] + $merge))
                ->assertSessionHasErrors([$field => $message]);
        }
    }

    /** المتجر رُبط قبل لحظة والصفحة لم تعرف: تعرضه مربوطاً. */
    public function test_a_code_for_a_linked_store_returns_to_the_page(): void
    {
        $this->connect();
        $this->as($this->owner)->from('/settings/plugins/salla')->post('/settings/plugins/salla/code')->assertRedirect('/settings/plugins/salla');

        $this->assertSame(0, \App\Models\SallaLinkCode::count());
    }

    // ------------------------------------------------- سرعة رد الموظفين

    private function chat(Contact $contact, string $type, ?int $userId = null): void
    {
        Chat::create(['uuid' => (string) Str::uuid(), 'organization_id' => $contact->organization_id, 'contact_id' => $contact->id, 'type' => $type, 'user_id' => $userId,
            'wam_id' => 'wamid.' . Str::random(8), 'metadata' => '{"type":"text","text":{"body":"x"}}', 'status' => 'delivered', 'created_at' => now()]);
    }

    /** @return array<string, array{0: int, 1: bool, 2: bool, 3: int}> الزر، سؤال قبله؟ سؤال بعده بيومين؟ الدقائق. */
    public static function taps(): array
    {
        return [
            'confirmed, then a new question' => [0, false, true, 5],
            'confirmed, then our own message' => [0, false, false, 0],
            'an older question still waits' => [0, true, false, 2 * 1440 + 65],
            'a cancel waits for the team' => [1, false, false, 2 * 1440 + 5],
        ];
    }

    /** @dataProvider taps */
    public function test_a_confirmed_order_is_not_a_customer_waiting(int $button, bool $before, bool $after, int $minutes): void
    {
        $this->connect();
        $this->rule('cod_confirm');
        $this->deliverOrder('under_review');
        $this->runDue();
        $run = SallaAutomationRun::sole();
        $contact = Contact::find($run->contact_id);
        if ($before) {
            $this->chat($contact, 'inbound');
            $this->travel(60)->minutes();
        }
        $this->tap(SallaTemplateButton::payload($run->uuid, $button), 'x');
        $this->travel(2)->days();
        if ($after) {
            $this->chat($contact, 'inbound');
        }
        $this->travel(5)->minutes();
        $this->chat($contact, 'outbound', $this->owner->id);

        $averages = (fn () => $this->firstResponseAverages(now()->subDays(7), now()->addDay()))->call(new AgentPerformanceService($this->organization->id));
        $this->assertSame($minutes === 0 ? [] : [$this->owner->id => $minutes * 60], array_map('intval', $averages));
    }
}

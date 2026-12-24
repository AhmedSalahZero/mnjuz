<?php

namespace Tests\Feature\Salla;

use App\Models\SallaAutomation;
use App\Models\SallaAutomationRun;
use App\Models\Template;
use Inertia\Testing\AssertableInertia as Assert;

/** نورة تضيف قواعد الرسائل من الإعدادات > الإضافات > سلة. */
class SallaRulesPageTest extends SallaTestCase
{
    private const URL = '/settings/plugins/salla/automations';
    private Template $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connect();
        $this->template = $this->template();
    }

    private function form(array $merge = []): array
    {
        return array_merge([
            'name' => 'تأكيد الدفع عند الاستلام',
            'event' => 'cod_confirm',
            'template_id' => $this->template->id,
            'variables' => [['source' => 'salla', 'value' => 'customer'], ['source' => 'text', 'value' => 'طلبك']],
            'buttons' => ['0' => 'confirm', '1' => 'cancel'],
            'button_texts' => ['0' => 'تأكيد', '1' => 'إلغاء'],
            'delay_minutes' => 5,
            'notify_phone' => null,
            'is_active' => true,
        ], $merge);
    }

    private function save(array $merge = [])
    {
        return $this->as($this->owner)->from(self::URL)->post(self::URL, $this->form($merge));
    }

    public function test_a_rule_is_added_changed_and_deleted(): void
    {
        $this->save()->assertSessionHasNoErrors();
        $rule = SallaAutomation::sole();
        $this->assertSame([$this->organization->id, 'cod_confirm', ['إلغاء' => 'cancel', 'تأكيد' => 'confirm'], 5], [(int) $rule->organization_id, $rule->event, array_map('strval', $rule->buttons), $rule->delay_minutes]);

        $this->as($this->owner)->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->component('User/Settings/SallaAutomations')
            ->has('rules', 1)
            ->where('rules.0.name', 'تأكيد الدفع عند الاستلام')
            ->has('templates', 1)
            ->where('fields.cart_abandoned', ['customer', 'total', 'cart_url'])
            ->has('report'));

        $this->as($this->owner)->put(self::URL . "/{$rule->uuid}", $this->form(['name' => 'اسم جديد', 'event' => 'new_order', 'notify_phone' => '0555555555 ', 'buttons' => []]))->assertSessionHasErrors('notify_phone');
        $this->as($this->owner)->put(self::URL . "/{$rule->uuid}", $this->form(['name' => 'اسم جديد', 'event' => 'new_order', 'notify_phone' => '966 555555555', 'buttons' => []]))->assertSessionHasNoErrors();
        $this->assertSame(['اسم جديد', '+966555555555'], [$rule->fresh()->name, $rule->fresh()->notify_phone]);

        $this->deliverOrder('under_review');
        $rule->update(['created_at' => now()->subDay(), 'delay_minutes' => 60]);
        $this->travel(1)->minutes();
        $this->deliverOrder('under_review', ['id' => 9]);
        $this->as($this->owner)->delete(self::URL . "/{$rule->uuid}");
        $this->assertSame(0, SallaAutomation::count());
        $this->assertSame(['cancelled', 'rule_off'], [SallaAutomationRun::where('object_id', 9)->sole()->status, SallaAutomationRun::where('object_id', 9)->sole()->reason]);
    }

    /** @return array<string, array{0: array, 1: string}> */
    public static function mistakes(): array
    {
        return [
            'event' => [['event' => 'nothing'], 'event'],
            'template' => [['template_id' => 0], 'template_id'],
            'few variables' => [['variables' => []], 'variables'],
            'cart link in an order rule' => [['variables' => [['source' => 'salla', 'value' => 'cart_url'], ['source' => 'text', 'value' => 'x']]], 'variables.0.value'],
            'contact field' => [['variables' => [['source' => 'contact', 'value' => 'nope'], ['source' => 'text', 'value' => 'x']]], 'variables.0.value'],
            'no confirm button' => [['buttons' => ['1' => 'cancel']], 'buttons'],
            'two confirm buttons' => [['buttons' => ['0' => 'confirm', '1' => 'confirm']], 'buttons'],
            'unknown button' => [['buttons' => ['0' => 'confirm', '7' => 'cancel']], 'buttons'],
            'unknown action' => [['buttons' => ['0' => 'refund']], 'buttons.0'],
            'long delay' => [['delay_minutes' => 10081], 'delay_minutes'],
            'owner phone' => [['event' => 'new_order', 'buttons' => []], 'notify_phone'],
            'owner phone is the store WhatsApp' => [['event' => 'new_order', 'buttons' => [], 'notify_phone' => '+966 50 000 0000'], 'notify_phone'],
        ];
    }

    /** @dataProvider mistakes */
    public function test_mistakes_are_refused_with_the_field(array $merge, string $field): void
    {
        $this->setMetadata(['whatsapp' => ['display_phone_number' => '+966 50-000-0000']]);
        $this->save($merge)->assertSessionHasErrors($field);

        $this->assertSame(0, SallaAutomation::count());
    }

    public function test_unusable_templates_are_not_offered_and_not_accepted(): void
    {
        $image = $this->template(['name' => 'image'], [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'x']]);
        $link = $this->template(['name' => 'link'], [['type' => 'BODY', 'text' => 'x'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'افتح', 'url' => 'https://x.example/{{1}}']]]]);
        $foreign = $this->template(['organization_id' => $this->otherOrganization()->id]);

        foreach ([$image, $link, $foreign] as $template) {
            $this->save(['template_id' => $template->id, 'variables' => [], 'buttons' => []])->assertSessionHasErrors('template_id');
        }
        $this->as($this->owner)->get(self::URL)->assertInertia(fn (Assert $page) => $page->has('templates', 1));
    }

    public function test_the_unproven_events_are_hidden_and_refused(): void
    {
        config(['services.salla.unproven_rules' => false]);
        $this->as($this->owner)->get(self::URL)->assertInertia(fn (Assert $page) => $page
            ->where('events', ['cod_confirm', 'payment_pending', 'in_progress', 'shipped', 'delivered', 'canceled', 'rating', 'new_order'])
            ->where('report', null));
        $this->save(['event' => 'cart_abandoned', 'buttons' => []])->assertSessionHasErrors('event');
    }

    public function test_agents_other_organizations_and_unlinked_stores_do_not_reach_the_rules(): void
    {
        $rule = $this->rule('shipped');
        $agent = $this->member('agent');
        $this->assertContains($this->as($agent)->get(self::URL)->getStatusCode(), [302, 403]);
        $this->as($agent)->delete(self::URL . "/{$rule->uuid}");

        $other = $this->otherOrganization();
        $this->connect(['merchant_id' => 2, 'organization_id' => $other->id]);
        $otherOwner = \App\Models\User::find($other->created_by);
        $this->as($otherOwner, $other)->delete(self::URL . "/{$rule->uuid}")->assertNotFound();
        $this->as($otherOwner, $other)->put(self::URL . "/{$rule->uuid}", $this->form())->assertNotFound();
        $this->assertSame(1, SallaAutomation::count());

        \App\Models\SallaConnection::where('organization_id', $this->organization->id)->update(['organization_id' => null]);
        $this->as($this->owner)->get(self::URL)->assertNotFound();
    }

    private function newOrder(array $merge = []): array
    {
        return $this->form(array_merge(['event' => 'new_order', 'buttons' => [], 'notify_phone' => '966555555555', 'delay_minutes' => 0], $merge));
    }

    /** القاعدة تبدأ من تشغيلها لا من كتابتها: طلبات أيام الإيقاف لا تخصها. */
    public function test_a_rule_starts_when_it_is_turned_on(): void
    {
        $this->as($this->owner)->post(self::URL, $this->newOrder(['is_active' => false]))->assertSessionHasNoErrors();
        $url = self::URL . '/' . SallaAutomation::sole()->uuid;
        $this->travel(2)->days();
        $old = $this->order('under_review');
        $this->travel(1)->hours();
        $this->as($this->owner)->put($url, $this->newOrder())->assertSessionHasNoErrors();

        $this->travel(1)->minutes();
        $this->deliver('order.updated', $old);
        $this->deliverOrder('under_review', ['date' => $old['date']]);
        $this->assertSame(0, SallaAutomationRun::count());

        $this->travel(2)->minutes();
        $this->deliverOrder('under_review', ['id' => 2]);
        $this->assertSame([2], SallaAutomationRun::pluck('object_id')->all());
    }

    /** حفظ الاسم أو المدة ليس بداية جديدة: طلب وصل قبل الحفظ بدقيقة تصله رسالته. */
    public function test_saving_a_live_rule_does_not_restart_it(): void
    {
        $this->as($this->owner)->post(self::URL, $this->newOrder());
        $url = self::URL . '/' . SallaAutomation::sole()->uuid;
        $this->travel(1)->hours();
        $order = $this->order('under_review');
        $this->as($this->owner)->put($url, $this->newOrder(['name' => 'اسم آخر']));
        $this->travel(1)->minutes();
        $this->deliverOrder('under_review', ['date' => $order['date']]);
        $this->assertSame(1, SallaAutomationRun::count());
    }

    public function test_changing_the_event_starts_the_rule_again(): void
    {
        $this->as($this->owner)->post(self::URL, $this->form(['event' => 'shipped', 'buttons' => []]));
        $url = self::URL . '/' . SallaAutomation::sole()->uuid;
        $this->travel(1)->hours();
        $order = $this->order('under_review');
        $this->as($this->owner)->put($url, $this->newOrder());
        $this->travel(1)->minutes();
        $this->deliverOrder('under_review', ['date' => $order['date']]);

        $this->assertSame(0, SallaAutomationRun::count());
    }

    /** @return array<string, array{0: string}> */
    public static function replacements(): array
    {
        return ['deleted' => ['delete'], 'turned off' => ['off'], 'given another event' => ['event'], 'store disconnected' => ['disconnect'], 'deleted, result unknown' => ['unknown']];
    }

    /**
     * نورة استبدلت القاعدة بأي طريقة: من وصلته الرسالة لا تصله ثانية.
     *
     * @dataProvider replacements
     */
    public function test_a_replaced_rule_does_not_repeat_what_was_sent(string $way): void
    {
        $form = $this->form(['event' => 'shipped', 'buttons' => [], 'delay_minutes' => 0]);
        $this->as($this->owner)->post(self::URL, $form)->assertSessionHasNoErrors();
        $url = self::URL . '/' . SallaAutomation::sole()->uuid;
        $this->travel(1)->minutes();
        $this->deliverOrder('shipped');
        $this->runDue();
        $this->assertCount(1, $this->templatesSent());
        if ($way === 'unknown') {
            SallaAutomationRun::query()->update(['status' => 'failed', 'reason' => 'unknown', 'sent_at' => null]);
        }

        $this->travel(5)->minutes();
        match ($way) {
            'off' => $this->as($this->owner)->put($url, ['is_active' => false] + $form),
            'event' => $this->as($this->owner)->put($url, ['event' => 'delivered'] + $form),
            'disconnect' => $this->as($this->owner)->delete('/settings/plugins/salla'),
            default => $this->as($this->owner)->delete($url),
        };
        \App\Models\SallaConnection::query()->update(['organization_id' => $this->organization->id]);
        $this->as($this->owner)->post(self::URL, ['name' => 'قالب أحسن'] + $form)->assertSessionHasNoErrors();

        $this->travel(5)->minutes();
        $this->deliverOrder('shipped');
        $this->deliverOrder('shipped', ['id' => 2]);
        $this->runDue();
        $this->assertCount(2, $this->templatesSent());
        $this->assertSame([self::ORDER, 2], SallaAutomationRun::orderBy('id')->pluck('object_id')->all());
    }
}

<?php

namespace Tests\Feature\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\Chat;
use App\Models\ContactField;
use App\Models\Organization;
use App\Models\Template;
use Illuminate\Support\Str;

/**
 * التاجر يضيف حقلاً لجهة الاتصال («عدد الطلبات») فيجده في قائمة «ديناميكي»
 * حين يرسل قالباً، ويصل كلَّ عميل رقمُه هو. الحملة تحفظه «field:<اسم الحقل>»،
 * والقيمة من contacts.metadata بمفتاح الاسم نفسه.
 */
class CampaignCustomFieldDynamicTest extends CampaignTestCase
{
    private function field(string $name, int $position, ?Organization $organization = null, bool $deleted = false): ContactField
    {
        return ContactField::create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'position' => $position,
            'name' => $name,
            'type' => 'input',
            'value' => 'text',
            'required' => 0,
            'deleted_at' => $deleted ? now() : null,
            'deleted_by' => $deleted ? $this->owner->id : null,
        ]);
    }

    private function asOwner(): static
    {
        return $this->actingAs($this->owner, 'user')
            ->withSession(['current_organization' => $this->organization->id]);
    }

    /** قالب بترويسة نصّية وزرّ رابط وزرّ ردّ سريع، كلٌّ بمتغيّر. */
    private function orderTemplate(): Template
    {
        return Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => (string) random_int(100000, 999999),
            'name' => 'order_update',
            'language' => 'ar',
            'category' => 'UTILITY',
            'status' => 'APPROVED',
            'metadata' => json_encode([
                'name' => 'order_update',
                'language' => 'ar',
                'category' => 'UTILITY',
                'components' => [
                    ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'طلبك {{1}}', 'example' => ['header_text' => ['A-1']]],
                    ['type' => 'BODY', 'text' => 'عدد طلباتك {{1}}', 'example' => ['body_text' => [['3']]]],
                    ['type' => 'BUTTONS', 'buttons' => [
                        ['type' => 'URL', 'text' => 'تتبّع', 'url' => 'https://shop.example.com/track/{{1}}', 'example' => ['https://shop.example.com/track/A-1']],
                        ['type' => 'QUICK_REPLY', 'text' => 'استفسار'],
                    ]],
                ],
            ]),
            'created_by' => $this->owner->id,
        ]);
    }

    private function orderForm(Template $template, string $contacts, array $header, array $body, array $urlButton, array $quickReply): array
    {
        return [
            'name' => 'تحديث الطلبات',
            'template' => (string) $template->uuid,
            'contacts' => $contacts,
            'skip_schedule' => true,
            'header' => ['format' => 'TEXT', 'text' => 'طلبك {{1}}', 'parameters' => [$header]],
            'body' => ['text' => 'عدد طلباتك {{1}}', 'parameters' => [$body]],
            'footer' => ['text' => null],
            'buttons' => [
                ['type' => 'URL', 'text' => 'تتبّع', 'value' => 'https://shop.example.com/track/{{1}}', 'parameters' => [$urlButton]],
                ['type' => 'QUICK_REPLY', 'text' => 'استفسار', 'value' => null, 'parameters' => [$quickReply]],
            ],
        ];
    }

    private function dynamic(string $id): array
    {
        return ['type' => 'text', 'selection' => 'dynamic', 'value' => $id];
    }

    private function bodyOf(array $message): array
    {
        return collect($message['template']['components'])->firstWhere('type', 'body');
    }

    // ───────────────────── الإرسال ─────────────────────

    public function test_each_customer_receives_their_own_value_of_the_custom_field(): void
    {
        $this->field('عدد الطلبات', 1);
        $sara = $this->customer('+966500000011', 'سارة', ['metadata' => json_encode(['عدد الطلبات' => '7'], JSON_UNESCAPED_UNICODE)]);
        $omar = $this->customer('+966500000012', 'عمر');
        $group = $this->group([$sara, $omar]);
        $template = $this->template();

        $form = $this->webForm($template, (string) $group->uuid);
        $form['body']['parameters'][1] = $this->dynamic('field:عدد الطلبات');

        $this->createFromWeb($form)->assertRedirect('/campaigns');
        $campaign = Campaign::where('organization_id', $this->organization->id)->sole();
        $stored = json_decode($campaign->getRawOriginal('metadata'), true);
        $this->assertSame($this->dynamic('field:عدد الطلبات'), $stored['body']['parameters'][1]);

        $this->schedulerMinute();

        $byPhone = collect($this->templatesSent())->keyBy('to');
        $this->assertSame(
            [['type' => 'text', 'text' => 'سارة'], ['type' => 'text', 'text' => '7']],
            $this->bodyOf($byPhone['+966500000011'])['parameters']
        );
        // بلا قيمة: «-» لا رقم الجوال (قرار المالك).
        $this->assertSame(
            [['type' => 'text', 'text' => 'عمر'], ['type' => 'text', 'text' => '-']],
            $this->bodyOf($byPhone['+966500000012'])['parameters']
        );

        // رسالة المحادثة تعرض ما وصل العميل فعلاً.
        $logs = CampaignLog::where('campaign_id', $campaign->id)->get()->keyBy('contact_id');
        $saraChat = json_decode(Chat::findOrFail($logs[$sara->id]->chat_id)->metadata, true);
        $omarChat = json_decode(Chat::findOrFail($logs[$omar->id]->chat_id)->metadata, true);
        $this->assertSame('أهلاً سارة، 7', $saraChat['image']['caption']);
        $this->assertSame('أهلاً عمر، -', $omarChat['image']['caption']);
    }

    // ───────────────────── التحقّق ─────────────────────

    /**
     * متغيّر ديناميكي ليس نصّاً يكتبه التاجر: قواعد الطول والرابط للقيمة
     * الثابتة وحدها. اسم حقل طويل في الترويسة (حدّها 60) أو في زرّ الردّ
     * السريع (25) أو في زرّ الرابط (url) كان يُرفض.
     */
    public function test_a_dynamic_field_in_the_header_and_buttons_is_not_checked_as_static_text(): void
    {
        $long = 'رقم الطلب الأخير الذي أتمّه العميل في المتجر الإلكتروني الرئيسي';
        $this->assertGreaterThan(60, mb_strlen('field:' . $long));
        $this->field($long, 1);
        $this->field('عدد الطلبات', 2);
        $sara = $this->customer('+966500000011', 'سارة', ['metadata' => json_encode([$long => 'A-1001', 'عدد الطلبات' => '3'], JSON_UNESCAPED_UNICODE)]);
        $template = $this->orderTemplate();

        $this->createFromWeb($this->orderForm(
            $template,
            (string) $this->group([$sara])->uuid,
            $this->dynamic('field:' . $long),
            $this->dynamic('field:عدد الطلبات'),
            ['type' => 'dynamic', 'value' => 'field:' . $long],
            ['type' => 'dynamic', 'value' => 'field:' . $long],
        ))->assertRedirect('/campaigns');

        $this->schedulerMinute();

        $this->assertSame([
            ['type' => 'header', 'parameters' => [['type' => 'text', 'text' => 'A-1001']]],
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => '3']]],
            ['type' => 'button', 'sub_type' => 'url', 'index' => 0, 'parameters' => [['type' => 'text', 'text' => 'A-1001']]],
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => 1, 'parameters' => [['type' => 'payload', 'payload' => 'A-1001']]],
        ], $this->templatesSent()[0]['template']['components']);
    }

    /** زرّ رابط بمتغيّر من الحقول الأساسية كان يُرفض بقاعدة url أيضاً. */
    public function test_a_dynamic_url_button_with_a_built_in_field_is_accepted(): void
    {
        $sara = $this->customer('+966500000011', 'سارة');
        $form = $this->webForm($this->template(), (string) $this->group([$sara])->uuid);
        $form['buttons'][0]['parameters'][0] = ['type' => 'dynamic', 'value' => 'first name'];

        $this->createFromWeb($form)->assertRedirect('/campaigns');
    }

    public function test_static_values_keep_their_rules(): void
    {
        $sara = $this->customer('+966500000011', 'سارة');
        $group = (string) $this->group([$sara])->uuid;
        $template = $this->orderTemplate();
        $static = fn (string $value) => ['type' => 'text', 'selection' => 'static', 'value' => $value];

        $this->createFromWeb($this->orderForm(
            $template,
            $group,
            $static(str_repeat('أ', 61)),
            $static('3'),
            ['type' => 'static', 'value' => 'not a url'],
            ['type' => 'static', 'value' => str_repeat('ب', 26)],
        ))->assertStatus(422)->assertJsonValidationErrors([
            'header.parameters.0.value',
            'buttons.0.parameters.0.value',
            'buttons.1.parameters.0.value',
        ]);

        $this->assertSame(0, Campaign::where('organization_id', $this->organization->id)->count());
    }

    /**
     * حقل منشأة أخرى، أو حقل حُذف بعد فتح الصفحة، أو قيمة لا يعرفها
     * المُرسِل: تُرفض برسالة، بدل أن يصل كلَّ عميل «-» أو رقم جواله.
     */
    public function test_only_the_organization_s_own_live_fields_are_accepted(): void
    {
        $other = Organization::factory()->create(['created_by' => $this->owner->id]);
        $this->field('عدد الطلبات', 1);
        $this->field('رصيد النقاط', 1, $other);
        $this->field('المدينة', 2, null, true);
        $sara = $this->customer('+966500000011', 'سارة');
        $group = (string) $this->group([$sara])->uuid;
        $template = $this->template();

        foreach (['field:رصيد النقاط', 'field:المدينة', 'favourite color', 'field:'] as $id) {
            $form = $this->webForm($template, $group);
            $form['body']['parameters'][0] = $this->dynamic($id);

            $this->createFromWeb($form)->assertStatus(422)->assertJsonValidationErrors(['body.parameters.0.value' => __('The selected contact field is no longer available.')]);
        }

        // متغيّر ديناميكي في غير الموضع الأول يُفحص أيضاً.
        $form = $this->webForm($template, $group);
        $form['body']['parameters'][1] = $this->dynamic('field:رصيد النقاط');
        $this->createFromWeb($form)->assertStatus(422)->assertJsonValidationErrors(['body.parameters.1.value']);

        // «ديناميكي» بلا حقل مختار: رسالة مفهومة لا اسم المفتاح بالإنجليزية.
        $form['body']['parameters'][1] = $this->dynamic('');
        $this->createFromWeb($form)->assertStatus(422)->assertJsonValidationErrors(['body.parameters.1.value' => __('This field is required.')]);

        // قيمة ليست نصّاً تُرفض بالرسالة نفسها، لا بخطأ.
        $form['body']['parameters'][1] = ['type' => 'text', 'selection' => 'dynamic', 'value' => ['field:عدد الطلبات']];
        $this->createFromWeb($form)->assertStatus(422)->assertJsonValidationErrors(['body.parameters.1.value' => __('The selected contact field is no longer available.')]);

        $this->assertSame(0, Campaign::where('organization_id', $this->organization->id)->count());

        $form = $this->webForm($template, $group);
        $form['body']['parameters'][0] = $this->dynamic('field:عدد الطلبات');
        $this->createFromWeb($form)->assertRedirect('/campaigns');
    }

    /**
     * Rule::in يبني قائمته نصّاً مفصولاً بفواصل: اسم حقل فيه فاصلة أو علامة
     * تنصيص يجب أن يبقى قيمة واحدة لا يُقسَم.
     */
    public function test_a_field_name_with_a_comma_or_quotes_is_one_value(): void
    {
        $this->field('City, area', 1);
        $this->field('VIP "gold"', 2);
        $sara = $this->customer('+966500000011', 'سارة', ['metadata' => json_encode(['City, area' => 'جدة، الروضة', 'VIP "gold"' => 'نعم'], JSON_UNESCAPED_UNICODE)]);

        $form = $this->webForm($this->template(), (string) $this->group([$sara])->uuid);
        $form['body']['parameters'] = [$this->dynamic('field:City, area'), $this->dynamic('field:VIP "gold"')];
        $this->createFromWeb($form)->assertRedirect('/campaigns');

        $this->schedulerMinute();

        $this->assertSame(
            [['type' => 'text', 'text' => 'جدة، الروضة'], ['type' => 'text', 'text' => 'نعم']],
            $this->bodyOf($this->templatesSent()[0])['parameters']
        );

        // جزء من الاسم ليس حقلاً.
        $form['body']['parameters'] = [$this->dynamic('field:City'), $this->dynamic('field:VIP')];
        $this->createFromWeb($form)->assertStatus(422)->assertJsonValidationErrors(['body.parameters.0.value', 'body.parameters.1.value']);
    }

    // ───────────────────── القائمة في الصفحات ─────────────────────

    /** @return list<array{id: string, label: string}> */
    private function expectedOptions(): array
    {
        return [
            ['id' => 'field:المدينة', 'label' => 'المدينة'],
            ['id' => 'field:عدد الطلبات', 'label' => 'عدد الطلبات'],
        ];
    }

    private function seedFields(): void
    {
        $other = Organization::factory()->create(['created_by' => $this->owner->id]);
        // بترتيب الإعدادات (position)، لا بترتيب الإنشاء.
        $this->field('عدد الطلبات', 2);
        $this->field('المدينة', 1);
        $this->field('حقل محذوف', 3, null, true);
        $this->field('حقل منشأة أخرى', 1, $other);
    }

    public function test_the_campaign_page_lists_the_organization_fields_in_order(): void
    {
        $this->seedFields();

        $props = $this->asOwner()->get('/campaigns/create')->assertOk()->viewData('page')['props'];

        $this->assertSame($this->expectedOptions(), $props['contactFieldOptions']);
    }

    /**
     * إرسال قالب من المحادثة: القائمة نفسها. وتصل في صفحة القائمة أيضاً،
     * لأن فتح محادثة منها طلبٌ جزئيّ يُبقي ما وصل في التحميل الأول.
     */
    public function test_the_inbox_carries_the_same_list(): void
    {
        $this->seedFields();
        $sara = $this->customer('+966500000011', 'سارة');

        $conversation = $this->asOwner()->get('/chats/' . $sara->uuid)->assertOk()->viewData('page')['props'];
        $this->assertSame($this->expectedOptions(), $conversation['contactFieldOptions']);

        $list = $this->asOwner()->get('/chats')->assertOk()->viewData('page')['props'];
        $this->assertSame($this->expectedOptions(), $list['contactFieldOptions']);
    }

    /** قالب التحقّق في الإعدادات العامة يستعمل نموذج الحملة نفسه. */
    public function test_the_general_settings_carry_the_same_list(): void
    {
        $this->seedFields();

        $props = $this->asOwner()->get('/settings')->assertOk()->viewData('page')['props'];

        $this->assertSame($this->expectedOptions(), $props['contactFieldOptions']);
    }
}

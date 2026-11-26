<?php

namespace Tests\Feature\LocationRequest;

use App\Models\Template;
use App\Services\TemplateSyncService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Carousel\CarouselTestCase;

/**
 * إنشاء قالب فيه زرّ «طلب الموقع» وتعديله.
 *
 * ما يُحرَس: أن Meta يصلها QUICK_REPLY عادي بلا أي مفتاح من مفاتيحنا، وأن
 * نصّ الزرّ ونصّ رسالة الطلب يُحفظان عندنا في عمود مستقلّ، وأن كل مخالفة
 * تُرفض قبل أي طلب إلى Meta، وأن القالب بلا الزرّ لم يتغيّر مساره.
 */
class TemplateLocationCreateEditTest extends CarouselTestCase
{
    private function input(array $buttons, string $category = 'MARKETING'): array
    {
        return [
            'name' => 'delivery_offer',
            'language' => 'ar',
            'category' => $category,
            'header' => ['format' => 'TEXT', 'text' => null],
            'body' => ['text' => 'مرحباً، نوصل طلبك اليوم'],
            'footer' => ['text' => null],
            'buttons' => $buttons,
        ];
    }

    private function locationButton(array $extra = []): array
    {
        return array_merge([
            'type' => 'QUICK_REPLY',
            'text' => 'مشاركة الموقع',
            'location_request' => 'true',
            'location_body' => 'شاركنا موقعك لنوصل طلبك',
        ], $extra);
    }

    private function create(array $input)
    {
        return $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->post('/templates/create', $input, ['Accept' => 'application/json']);
    }

    private function update(Template $template, array $input)
    {
        return $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->post('/templates/' . $template->uuid, $input, ['Accept' => 'application/json']);
    }

    private function metaButtons(): array
    {
        $calls = $this->graphCalls('/3/message_templates');
        $this->assertCount(1, $calls);

        $components = $this->graphJson($calls[0])['components'];
        $buttons = collect($components)->firstWhere('type', 'BUTTONS');

        return $buttons['buttons'] ?? [];
    }

    // ------------------------------------------------ الإنشاء

    public function test_meta_receives_a_plain_quick_reply_and_we_keep_the_config(): void
    {
        $this->create($this->input([
            ['type' => 'URL', 'text' => 'المتجر', 'url' => 'https://shop.test'],
            $this->locationButton(),
        ]))->assertJsonPath('success', true);

        // QUICK_REPLY في المقدّمة كما تفعل createTemplate، وبلا مفاتيحنا.
        $this->assertSame([
            ['type' => 'QUICK_REPLY', 'text' => 'مشاركة الموقع'],
            ['type' => 'URL', 'text' => 'المتجر', 'url' => 'https://shop.test'],
        ], $this->metaButtons());

        $template = Template::firstOrFail();
        $this->assertSame(
            ['text' => 'مشاركة الموقع', 'body' => 'شاركنا موقعك لنوصل طلبك'],
            json_decode($template->location_request, true)
        );
        $this->assertStringNotContainsString('location_body', $template->metadata);
    }

    public function test_a_template_without_the_button_stores_nothing(): void
    {
        $this->create($this->input([
            ['type' => 'QUICK_REPLY', 'text' => 'نعم'],
        ]))->assertJsonPath('success', true);

        $this->assertSame([['type' => 'QUICK_REPLY', 'text' => 'نعم']], $this->metaButtons());
        $this->assertNull(Template::firstOrFail()->location_request);
    }

    public static function invalidInputs(): array
    {
        return [
            'two location buttons' => [fn (self $t) => [$t->locationButton(), $t->locationButton(['text' => 'موقعي'])], 'Only one location request button is allowed.'],
            'label over 25' => [fn (self $t) => [$t->locationButton(['text' => str_repeat('ب', 26)])], 'The location request button text may not be greater than 25 characters.'],
            'empty message' => [fn (self $t) => [$t->locationButton(['location_body' => ''])], 'The location request message is required.'],
        ];
    }

    /** @dataProvider invalidInputs */
    public function test_invalid_location_buttons_never_reach_meta(callable $buttons, string $message): void
    {
        $this->create($this->input($buttons($this)))
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', $message);

        $this->assertSame([], $this->graphCalls('/3/message_templates'));
        $this->assertSame(0, Template::count());
    }

    public function test_authentication_templates_ignore_the_button(): void
    {
        $input = $this->input([$this->locationButton()], 'AUTHENTICATION');
        $input['body'] = ['add_security_recommendation' => true];
        $input['footer'] = ['code_expiration_minutes' => 5];
        $input['authentication_button'] = ['type' => 'otp', 'otp_type' => 'copy_code', 'text' => 'Copy'];

        $this->create($input)->assertJsonPath('success', true);

        $this->assertNull(Template::firstOrFail()->location_request);
    }

    public function test_a_meta_rejection_keeps_no_row(): void
    {
        $this->graphOverrides['/3/message_templates'] = fn () => $this->graphResponse(['error' => ['message' => 'Invalid parameter']], 400);

        $this->create($this->input([$this->locationButton()]))->assertJsonPath('success', false);

        $this->assertSame(0, Template::count());
    }

    // ------------------------------------------------ التعديل

    private function existingTemplate(?array $config = ['text' => 'مشاركة الموقع', 'body' => 'نص قديم']): Template
    {
        return Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '555',
            'name' => 'delivery_offer',
            'language' => 'ar',
            'category' => 'MARKETING',
            'status' => 'APPROVED',
            'metadata' => json_encode(['components' => [
                ['type' => 'BODY', 'text' => 'مرحباً'],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'مشاركة الموقع']]],
            ]]),
            'location_request' => $config ? json_encode($config, JSON_UNESCAPED_UNICODE) : null,
            'created_by' => $this->owner->id,
        ]);
    }

    private function fakeRefresh(array $buttons): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response([
            'id' => '555',
            'name' => 'delivery_offer',
            'status' => 'PENDING',
            'category' => 'MARKETING',
            'language' => 'ar',
            'components' => [
                ['type' => 'BODY', 'text' => 'مرحباً'],
                ['type' => 'BUTTONS', 'buttons' => $buttons],
            ],
        ])]);
    }

    public function test_editing_the_label_and_message_updates_meta_and_the_column(): void
    {
        $template = $this->existingTemplate();
        $this->fakeRefresh([['type' => 'QUICK_REPLY', 'text' => 'أرسل موقعك']]);

        $this->update($template, $this->input([
            $this->locationButton(['text' => 'أرسل موقعك', 'location_body' => 'نص جديد']),
        ]))->assertJsonPath('success', true);

        $calls = $this->graphCalls('/555');
        $this->assertCount(1, $calls);
        $buttons = collect($this->graphJson($calls[0])['components'])->firstWhere('type', 'BUTTONS')['buttons'];
        $this->assertSame([['type' => 'QUICK_REPLY', 'text' => 'أرسل موقعك']], $buttons);

        $this->assertSame(['text' => 'أرسل موقعك', 'body' => 'نص جديد'], json_decode($template->fresh()->location_request, true));
    }

    public function test_removing_the_button_clears_the_column(): void
    {
        $template = $this->existingTemplate();
        $this->fakeRefresh([['type' => 'QUICK_REPLY', 'text' => 'مشاركة الموقع']]);

        $this->update($template, $this->input([
            ['type' => 'QUICK_REPLY', 'text' => 'مشاركة الموقع'],
        ]))->assertJsonPath('success', true);

        $this->assertNull($template->fresh()->location_request);
    }

    public function test_an_invalid_edit_never_reaches_meta(): void
    {
        $template = $this->existingTemplate();

        $this->update($template, $this->input([
            $this->locationButton(['location_body' => str_repeat('م', 1025)]),
        ]))->assertJsonPath('success', false)
            ->assertJsonPath('message', 'The location request message may not be greater than 1024 characters.');

        $this->assertSame([], $this->graphCalls('/555'));
        $this->assertSame('نص قديم', json_decode($template->fresh()->location_request, true)['body']);
    }

    public function test_a_meta_rejected_edit_leaves_the_column_alone(): void
    {
        $template = $this->existingTemplate();
        $this->graphOverrides['/555'] = fn () => $this->graphResponse(['error' => ['message' => 'Edit limit reached']], 400);

        $this->update($template, $this->input([
            $this->locationButton(['location_body' => 'نص جديد']),
        ]))->assertJsonPath('success', false);

        $this->assertSame('نص قديم', json_decode($template->fresh()->location_request, true)['body']);
    }

    public function test_syncing_from_meta_keeps_the_column(): void
    {
        $template = $this->existingTemplate();
        $this->fakeRefresh([['type' => 'QUICK_REPLY', 'text' => 'مشاركة الموقع']]);

        $this->assertTrue(app(TemplateSyncService::class)->refreshOne($template));

        $this->assertSame('نص قديم', json_decode($template->fresh()->location_request, true)['body']);
    }

    public function test_the_edit_page_receives_the_config(): void
    {
        $template = $this->existingTemplate();

        $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->get('/templates/' . $template->uuid)
            ->assertInertia(fn ($page) => $page
                ->component('User/Templates/Edit')
                ->where('template.location_request', $template->location_request));
    }
}

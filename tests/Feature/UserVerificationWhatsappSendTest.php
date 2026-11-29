<?php

namespace Tests\Feature;

use App\Models\Template;
use App\Models\User;
use App\Services\UserVerificationService;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;

/**
 * رمز التحقق من الحساب عبر واتساب.
 *
 * الخدمة ترسله من ApiController::sendTemplateMessage (نفس /api/send/template)
 * وتقرأ data.success من الرد. هذا الاختبار يحرس قراءتها حين يتغيّر الرد.
 */
class UserVerificationWhatsappSendTest extends FlowBuilderTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        // الخدمة تبحث عن القالب رقم 4 في منشأة المستخدم.
        (new Template())->forceFill([
            'id' => 4,
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '444',
            'name' => 'account_code',
            'category' => 'AUTHENTICATION',
            'language' => 'ar',
            'metadata' => json_encode(['components' => [['type' => 'BODY', 'text' => 'رمزك {{1}}']]]),
            'status' => 'APPROVED',
            'created_by' => $this->owner->id,
        ])->save();

        $this->user = User::factory()->create([
            'role' => 'user',
            'phone' => '+966512345678',
            'current_web_organization_id' => $this->organization->id,
        ]);
    }

    public function test_the_code_goes_out_when_whatsapp_accepts_it(): void
    {
        app(UserVerificationService::class)->sendWhatsappCode($this->user, '482913');

        $sent = $this->sentMessages();
        $this->assertCount(1, $sent);
        $this->assertSame('+966512345678', $sent[0]['to']);
        $this->assertSame('account_code', $sent[0]['template']['name']);
        $this->assertSame('482913', $sent[0]['template']['components'][0]['parameters'][0]['text']);
    }

    /** @return array<string, array{0: string|int}> */
    public static function failures(): array
    {
        return [
            'Meta rejects the template' => [132001],
            'network failure' => ['connect'],
        ];
    }

    /** @dataProvider failures */
    public function test_a_code_whatsapp_did_not_accept_is_reported_as_not_sent(string|int $failure): void
    {
        $this->fakeGraphSequence([$failure]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(__('verification.whatsapp_send_failed'));

        app(UserVerificationService::class)->sendWhatsappCode($this->user, '482913');
    }
}

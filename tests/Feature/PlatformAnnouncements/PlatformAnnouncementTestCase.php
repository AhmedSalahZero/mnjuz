<?php

namespace Tests\Feature\PlatformAnnouncements;

use App\Models\Addon;
use App\Models\DeviceToken;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * الرسائل الجماعية من الأدمن إلى ملّاك المنشآت: ما تشترك فيه اختباراتها.
 *
 * منشأة باشتراك (أو بلا اشتراك)، ومالكها من جدول teams لا من
 * organizations.created_by: المنشأة التي ينشئها الأدمن تحمل رقمه هو هناك.
 */
abstract class PlatformAnnouncementTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Addon::factory()->create(['name' => 'Google Authenticator']);
        // صفحة الفوترة (حيث تُحوَّل المنشأة المنتهية) تقرأ هذا الإعداد بلا احتياط.
        Setting::updateOrCreate(['key' => 'is_tax_inclusive'], ['value' => '0']);
        Setting::updateOrCreate(['key' => 'company_name'], ['value' => 'Mnjz']);

        $this->admin = User::factory()->create(['role' => 'admin', 'first_name' => 'Platform', 'last_name' => 'Admin']);
    }

    protected function plan(string $name = 'Pro'): SubscriptionPlan
    {
        // fresh(): HasUuid يضع كائن Uuid لا نصّاً حتى يُقرأ الصفّ من القاعدة.
        return SubscriptionPlan::create([
            'name' => $name,
            'price' => 100,
            'period' => 'monthly',
            'metadata' => json_encode(['message_limit' => -1]),
            'status' => 'active',
        ])->fresh();
    }

    /**
     * منشأة ومالكها.
     *
     * @param  array{owner?: User|false, email?: string, subscription?: array|false, banned?: bool, name?: string, created_by?: int}  $options
     * @return array{0: Organization, 1: ?User}
     */
    protected function organization(array $options = []): array
    {
        $owner = $options['owner'] ?? null;
        if ($owner === null) {
            $owner = User::factory()->create([
                'role' => 'user',
                'email' => $options['email'] ?? fake()->unique()->safeEmail(),
            ]);
        }

        $organization = Organization::factory()->create([
            'name' => $options['name'] ?? fake()->company(),
            'created_by' => $options['created_by'] ?? ($owner instanceof User ? $owner->id : $this->admin->id),
            'is_banned' => $options['banned'] ?? false,
        ]);

        if ($owner instanceof User) {
            Team::factory()->create([
                'organization_id' => $organization->id,
                'user_id' => $owner->id,
                'role' => 'owner',
                'created_by' => $owner->id,
            ]);
        }

        $subscription = $options['subscription'] ?? ['status' => 'active', 'valid_until' => now()->addMonth()];
        if ($subscription !== false) {
            Subscription::create([
                'organization_id' => $organization->id,
                'plan_id' => array_key_exists('plan', $subscription) ? $subscription['plan']?->id : null,
                'status' => $subscription['status'] ?? 'active',
                'valid_until' => $subscription['valid_until'] ?? null,
            ]);
        }

        return [$organization->fresh(), $owner instanceof User ? $owner : null];
    }

    protected function member(Organization $organization, string $role): User
    {
        $user = User::factory()->create(['role' => 'user']);
        Team::factory()->create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => $role,
            'created_by' => $user->id,
        ]);

        return $user;
    }

    protected function deviceToken(User $user, ?string $token = null): void
    {
        DeviceToken::create([
            'device_token' => $token ?? 'token-' . $user->id . '-' . fake()->unique()->numberBetween(1, 999999),
            'device_name' => 'Phone',
            'device_type' => 'android',
            'model_type' => 'User',
            'model_id' => $user->id,
        ]);
    }

    /**
     * المالك داخلٌ تطبيق الجوال: الخروج منه يُفرغ current_mobile_organization_id
     * ولا يحذف device_tokens، فالرمز وحده لا يعني أن الجهاز جهازه الآن.
     */
    protected function signInToApp(User $user, Organization $organization): void
    {
        $user->forceFill(['current_mobile_organization_id' => $organization->id])->save();
    }

    protected function enableSmtp(bool $enabled = true): void
    {
        Setting::updateOrCreate(['key' => 'smtp_email_active'], ['value' => $enabled ? '1' : '0']);
    }

    /** بيانات Firebase كما يقرؤها FcmNotification: ملف يُقرأ ومعرّف مشروع. */
    protected function enablePush(bool $enabled = true): void
    {
        $path = storage_path('framework/testing/firebase-test.json');
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, '{}');

        config([
            'services.firebase.credentials' => $enabled ? $path : storage_path('framework/testing/missing-firebase.json'),
            'services.firebase.project_id' => $enabled ? 'test-project' : null,
        ]);
    }

    /** المهمّة كما يشغّلها العامل في محاولتها رقم $attempt (attempts() يقرؤها من الطابور). */
    protected function onAttempt(object $job, int $attempt): object
    {
        $queueJob = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $queueJob->shouldReceive('attempts')->andReturn($attempt);
        $queueJob->shouldIgnoreMissing();
        $job->setJob($queueJob);

        return $job;
    }

    protected function asAdmin(): static
    {
        return $this->actingAs($this->admin, 'admin');
    }

    /** طلب الإنشاء كما يرسله نموذج الأدمن. */
    protected function payload(array $overrides = []): array
    {
        return array_merge([
            'channel' => 'in_app',
            'title' => 'Update the app',
            'body' => "Please update the mobile app.\nThe old version stops on Friday.",
            'audience' => 'all',
            'plan_uuids' => [],
            'organization_uuids' => [],
            'request_key' => (string) \Illuminate\Support\Str::uuid(),
        ], $overrides);
    }
}

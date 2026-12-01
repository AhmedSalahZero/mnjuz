<?php

namespace Tests\Feature\Subscription;

use App\Helpers\CustomHelper;
use App\Helpers\SubscriptionHelper;
use App\Models\Addon;
use App\Models\Setting;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\MobileApi\MobileChannelsTestCase;

/**
 * الاشتراك ينتهي في لحظة valid_until نفسها، أياً كان توقيت المنشأة.
 *
 * كان valid_until يُقرأ من الـ accessor (نصٌّ بتوقيت المنشأة) ويُقارن بـ
 * now() (UTC) مقارنةَ نصّين: منشأة الرياض بقي اشتراكها سارياً ثلاث ساعات
 * بعد نهايته، ومنشأة غرب UTC كانت ستنتهي قبل موعدها. المنشأة هنا في الرياض.
 */
class SubscriptionEndTimeTest extends MobileChannelsTestCase
{
    protected function planMetadata(): array
    {
        return array_merge(parent::planMetadata(), [
            'message_limit' => 100,
            'contact_categories_enabled' => true,
            'addons' => ['Working Hours' => true, 'Mobile App' => true],
        ]);
    }

    private function endsAt(string $relative): void
    {
        Subscription::where('organization_id', $this->organization->id)
            ->update(['valid_until' => now()->modify($relative)->format('Y-m-d H:i:s')]);
    }

    private function useTimezone(string $timezone): void
    {
        $metadata = json_decode($this->organization->fresh()->metadata, true) ?: [];
        $this->organization->update(['metadata' => json_encode(array_merge($metadata, ['timezone' => $timezone]))]);
    }

    private function subscription(): Subscription
    {
        return Subscription::where('organization_id', $this->organization->id)->first();
    }

    public function test_a_subscription_that_ended_two_hours_ago_is_not_active(): void
    {
        $this->endsAt('-2 hours');
        $orgId = $this->organization->id;

        $this->assertFalse(SubscriptionService::isSubscriptionActive((string) $orgId));
        $this->assertFalse(SubscriptionHelper::isActive((string) $orgId));
        $this->assertTrue($this->subscription()->hasEnded());
        // حدود الباقة وميزاتها تُغلق معه.
        $this->assertTrue(SubscriptionService::isSubscriptionFeatureLimitReached($orgId, 'message_limit'));
        $this->assertSame(0, SubscriptionService::featureLimit($orgId, 'message_limit'));
        $this->assertFalse(SubscriptionService::isSubscriptionFeatureEnabled((string) $orgId, 'contact_categories_enabled'));
        $this->assertTrue(SubscriptionService::isSubscriptionLimitReachedForInboundMessages($orgId));
    }

    public function test_a_subscription_ending_in_two_hours_is_still_active(): void
    {
        $this->endsAt('+2 hours');
        $orgId = $this->organization->id;

        $this->assertTrue(SubscriptionService::isSubscriptionActive((string) $orgId));
        $this->assertTrue(SubscriptionHelper::isActive((string) $orgId));
        $this->assertFalse($this->subscription()->hasEnded());
        $this->assertFalse(SubscriptionService::isSubscriptionFeatureLimitReached($orgId, 'message_limit'));
        $this->assertSame(100, SubscriptionService::featureLimit($orgId, 'message_limit'));
        $this->assertTrue(SubscriptionService::isSubscriptionFeatureEnabled((string) $orgId, 'contact_categories_enabled'));
        $this->assertFalse(SubscriptionService::isSubscriptionLimitReachedForInboundMessages($orgId));
    }

    /** غرب UTC: كان الـ accessor يُنهيه قبل موعده بخمس ساعات. */
    public function test_an_organization_west_of_utc_keeps_its_last_hours(): void
    {
        $this->useTimezone('America/New_York');
        $this->endsAt('+2 hours');

        $this->assertTrue(SubscriptionService::isSubscriptionActive((string) $this->organization->id));
    }

    public function test_an_organization_in_utc_is_unchanged(): void
    {
        $this->useTimezone('UTC');

        $this->endsAt('-1 minute');
        $this->assertFalse(SubscriptionService::isSubscriptionActive((string) $this->organization->id));

        $this->endsAt('+1 minute');
        $this->assertTrue(SubscriptionService::isSubscriptionActive((string) $this->organization->id));
    }

    /** بلا valid_until: لا ينتهي، كما كان يقرؤه الـ accessor. */
    public function test_a_subscription_without_an_end_stays_active(): void
    {
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => null]);

        $this->assertFalse($this->subscription()->hasEnded());
        $this->assertTrue(SubscriptionService::isSubscriptionActive((string) $this->organization->id));
    }

    /** صفحات الويب المحميّة بـ check.subscription تحوّل إلى الفوترة في الموعد نفسه. */
    public function test_the_web_app_sends_an_ended_subscription_to_billing(): void
    {
        // باقة بسعر ولا رصيد يغطّيها: لا يجدّدها فتح الصفحة.
        Setting::updateOrCreate(['key' => 'is_tax_inclusive'], ['value' => '0']);
        $this->plan->update(['price' => 575]);

        $web = fn () => $this->actingAs($this->owner, 'user')
            ->withSession(['current_organization' => $this->organization->id]);

        $this->endsAt('-2 hours');
        $web()->get('/settings/usage')->assertRedirect(route('user.billing.index'));

        $this->endsAt('+2 hours');
        $web()->get('/settings/usage')->assertOk();
    }

    /** التجربة: ميزاتها وحدود جهات الاتصال تنتهي معها في موعدها. */
    public function test_a_trial_ends_on_time(): void
    {
        Addon::factory()->create(['name' => 'Webhooks', 'status' => 1, 'is_active' => 1]);
        Subscription::where('organization_id', $this->organization->id)->update(['status' => 'trial']);

        $this->endsAt('+2 hours');
        $this->assertTrue(CustomHelper::isModuleEnabled('Webhooks', $this->organization->id));

        $this->endsAt('-2 hours');
        $this->assertFalse(CustomHelper::isModuleEnabled('Webhooks', $this->organization->id));
    }

    /**
     * تجربة في نيويورك تنتهي بعد ساعتين: حدودها حدود التجربة. كان الـ accessor
     * يراها منتهية منذ ثلاث ساعات فيقيسها بحدّ الباقة.
     */
    public function test_a_trial_west_of_utc_keeps_its_trial_limits_until_it_ends(): void
    {
        $this->useTimezone('America/New_York');
        Subscription::where('organization_id', $this->organization->id)->update([
            'status' => 'trial',
            'start_date' => now()->subDay()->format('Y-m-d H:i:s'),
        ]);
        Setting::create(['key' => 'trial_limits', 'value' => json_encode(['messages' => 1, 'campaigns' => -1, 'contacts' => -1, 'automated_replies' => -1, 'users' => -1])]);
        $this->endsAt('+2 hours');
        $this->message($this->whatsappContact());

        $this->assertTrue(SubscriptionService::isSubscriptionFeatureLimitReached($this->organization->id, 'message_limit'));
    }

    /** استيراد جهات الاتصال: حدّ التجربة لا يبقى بعد انتهائها. */
    public function test_a_contacts_import_stops_using_trial_limits_when_the_trial_ends(): void
    {
        Subscription::where('organization_id', $this->organization->id)->update(['status' => 'trial']);
        Setting::create(['key' => 'trial_limits', 'value' => json_encode(['messages' => -1, 'campaigns' => -1, 'contacts' => 1, 'automated_replies' => -1, 'users' => -1])]);
        $phone = 500000010;
        $import = function () use (&$phone): int {
            $path = 'contact-imports/end-time-' . uniqid() . '.csv';
            \Illuminate\Support\Facades\Storage::disk('local')->put($path, "first_name,phone\nسارة,+966" . $phone++ . "\nخالد,+966" . $phone++ . "\n");
            $before = \App\Models\Contact::where('organization_id', $this->organization->id)->count();
            (new \App\Jobs\ProcessContactsImportJob($this->organization->id, $this->owner->id, $path))->handle();
            \Illuminate\Support\Facades\Storage::disk('local')->delete($path);

            return \App\Models\Contact::where('organization_id', $this->organization->id)->count() - $before;
        };

        // التجربة سارية: حدّها جهة اتصال واحدة، فيدخل صفٌّ من اثنين.
        $this->endsAt('+2 hours');
        $this->assertSame(1, $import());

        // انتهت قبل ساعتين: حدّ الباقة (بلا contacts_limit) لا حدّ التجربة.
        $this->endsAt('-2 hours');
        $this->assertSame(2, $import());
    }

    /**
     * التجديد من الرصيد في أول تشغيل بعد الانتهاء. كان الأمر يلتقط المنتهي
     * (بالقيمة الخام) ثم يرفضه التجديد (بالـ accessor) ثلاث ساعات.
     */
    public function test_renewal_from_credits_runs_right_after_the_end(): void
    {
        Mail::fake();
        Setting::updateOrCreate(['key' => 'is_tax_inclusive'], ['value' => '0']);
        $this->endsAt('-1 hour');

        $this->artisan('subscriptions:renew-from-credits')->assertSuccessful();

        $this->assertFalse($this->subscription()->hasEnded());
        $this->assertTrue(SubscriptionService::isSubscriptionActive((string) $this->organization->id));
    }

    /** ولا يُجدَّد اشتراك ساري قبل أوانه. */
    public function test_renewal_from_credits_leaves_a_running_subscription(): void
    {
        Setting::updateOrCreate(['key' => 'is_tax_inclusive'], ['value' => '0']);
        $this->endsAt('+2 hours');
        $before = $this->subscription()->getRawOriginal('valid_until');

        $this->assertFalse(SubscriptionService::activateSubscriptionIfInactiveAndExpiredWithCredits($this->organization->id));
        $this->assertSame($before, $this->subscription()->getRawOriginal('valid_until'));
    }
}

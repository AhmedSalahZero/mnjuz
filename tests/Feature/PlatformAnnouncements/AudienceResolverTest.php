<?php

namespace Tests\Feature\PlatformAnnouncements;

use App\Models\Organization;
use App\Services\PlatformAnnouncements\AnnouncementAudience;

/**
 * من تصله الرسالة: منشآت قائمة غير محظورة، ومالك كل منشأة من teams.
 *
 * «نشطة» و«منتهية» بقاعدة Subscription::hasEnded() نفسها: valid_until الخام
 * (UTC) مقابل الآن، وبلا valid_until لا ينتهي. والمنشأة بلا صفّ اشتراك تُحوَّل
 * إلى الفوترة (isSubscriptionActive)، فهي «منتهية».
 */
class AudienceResolverTest extends PlatformAnnouncementTestCase
{
    /** @return array<int, int> */
    private function organizationIds(array $audience): array
    {
        return app(AnnouncementAudience::class)->rows($audience)->pluck('organization_id')
            ->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    private function ids(Organization ...$organizations): array
    {
        return collect($organizations)->map(fn ($organization) => (int) $organization->id)->sort()->values()->all();
    }

    public function test_all_excludes_deleted_and_banned_organizations(): void
    {
        [$kept] = $this->organization();
        [$deleted] = $this->organization();
        $deleted->delete();
        [$banned] = $this->organization(['banned' => true]);

        $this->assertSame($this->ids($kept), $this->organizationIds(['type' => 'all']));
        $this->assertNotNull($banned->id);
    }

    public function test_the_owner_comes_from_teams_not_from_created_by(): void
    {
        // المدير والموظّف أقدم من المالك (أرقامهم أصغر): لو سقط شرط owner
        // لأخذ MIN(user_id) أحدهما.
        $manager = \App\Models\User::factory()->create(['role' => 'user']);
        $agent = \App\Models\User::factory()->create(['role' => 'user']);

        // أنشأها الأدمن: created_by رقمه، والمالك صفّ teams.
        [$organization, $owner] = $this->organization(['created_by' => $this->admin->id]);
        foreach ([[$manager, 'manager'], [$agent, 'agent']] as [$user, $role]) {
            \App\Models\Team::factory()->create(['organization_id' => $organization->id, 'user_id' => $user->id, 'role' => $role, 'created_by' => $user->id]);
        }

        $rows = app(AnnouncementAudience::class)->rows(['type' => 'all'])->get();

        $this->assertCount(1, $rows);
        $this->assertSame((int) $owner->id, (int) $rows->first()->user_id);
    }

    public function test_an_organization_without_a_usable_owner_is_kept_without_a_user(): void
    {
        [$noOwner] = $this->organization(['owner' => false]);

        [$deletedTeam, $teamOwner] = $this->organization();
        \App\Models\Team::where('organization_id', $deletedTeam->id)->where('user_id', $teamOwner->id)->delete();

        [$deletedUser, $userOwner] = $this->organization();
        $userOwner->delete();

        // موظّف المنصّة (role != user) مُلحَق مالكاً لا يُعدّ مالكاً.
        $staff = \App\Models\User::factory()->create(['role' => 'admin']);
        [$staffOwned] = $this->organization(['owner' => $staff]);

        $rows = app(AnnouncementAudience::class)->rows(['type' => 'all'])->get()->keyBy('organization_id');

        foreach ([$noOwner, $deletedTeam, $deletedUser, $staffOwned] as $organization) {
            $this->assertTrue($rows->has($organization->id), "organization {$organization->id} missing");
            $this->assertNull($rows[$organization->id]->user_id, "organization {$organization->id} got an owner");
        }
    }

    public function test_active_counts_trials_and_endless_subscriptions(): void
    {
        $plan = $this->plan();
        [$paid] = $this->organization(['subscription' => ['status' => 'active', 'plan' => $plan, 'valid_until' => now()->addDay()]]);
        [$trial] = $this->organization(['subscription' => ['status' => 'trial', 'plan' => null, 'valid_until' => now()->addDays(3)]]);
        [$endless] = $this->organization(['subscription' => ['status' => 'active', 'plan' => $plan, 'valid_until' => null]]);
        [$ended] = $this->organization(['subscription' => ['status' => 'active', 'plan' => $plan, 'valid_until' => now()->subMinute()]]);
        [$none] = $this->organization(['subscription' => false]);

        $this->assertSame($this->ids($paid, $trial, $endless), $this->organizationIds(['type' => 'active']));
        $this->assertSame($this->ids($ended, $none), $this->organizationIds(['type' => 'expired']));
    }

    public function test_trial_is_a_running_trial_only(): void
    {
        [$running] = $this->organization(['subscription' => ['status' => 'trial', 'valid_until' => now()->addDays(3)]]);
        $this->organization(['subscription' => ['status' => 'trial', 'valid_until' => now()->subDay()]]);
        $this->organization(['subscription' => ['status' => 'active', 'valid_until' => now()->addDays(3)]]);

        $this->assertSame($this->ids($running), $this->organizationIds(['type' => 'trial']));
    }

    /**
     * منشأة بتوقيت الرياض بقي على نهايتها نصف ساعة: الـ accessor يعيدها نصّاً
     * بتوقيت المنشأة، ومقارنته بالآن (UTC) مقارنة نصّين. المرجع العمود الخام.
     */
    public function test_the_raw_utc_valid_until_decides_not_the_organization_timezone(): void
    {
        [$organization] = $this->organization(['subscription' => ['status' => 'active', 'valid_until' => now()->addMinutes(30)]]);
        $organization->update(['metadata' => json_encode(['timezone' => 'Asia/Riyadh'])]);

        $this->assertSame($this->ids($organization), $this->organizationIds(['type' => 'active']));
        $this->assertSame([], $this->organizationIds(['type' => 'expired']));
    }

    /**
     * «المشتركون في باقة كذا» = اشتراكهم في تلك الباقة سارٍ الآن (قرار المالك):
     * من انتهى اشتراكه في الباقة له فلتر «المنتهية».
     */
    public function test_plans_match_current_subscribers_of_the_chosen_plans(): void
    {
        $pro = $this->plan('Pro');
        $basic = $this->plan('Basic');
        $other = $this->plan('Other');
        [$onPro] = $this->organization(['subscription' => ['plan' => $pro, 'valid_until' => now()->addDay()]]);
        [$onBasicEndless] = $this->organization(['subscription' => ['plan' => $basic, 'valid_until' => null]]);
        $this->organization(['subscription' => ['plan' => $basic, 'valid_until' => now()->subDay()]]);
        $this->organization(['subscription' => ['plan' => $other, 'valid_until' => now()->addDay()]]);
        $this->organization(['subscription' => ['status' => 'trial', 'plan' => null, 'valid_until' => now()->addDay()]]);
        $this->organization(['subscription' => false]);

        $this->assertSame($this->ids($onPro, $onBasicEndless), $this->organizationIds(['type' => 'plans', 'plan_ids' => [$pro->id, $basic->id]]));
        $this->assertSame([], $this->organizationIds(['type' => 'plans', 'plan_ids' => []]));
    }

    public function test_custom_takes_the_listed_organizations_but_still_skips_banned_and_deleted(): void
    {
        [$picked] = $this->organization();
        [$banned] = $this->organization(['banned' => true]);
        [$deleted] = $this->organization();
        $deleted->delete();
        $this->organization();

        $this->assertSame($this->ids($picked), $this->organizationIds(['type' => 'custom', 'organization_ids' => [$picked->id, $banned->id, $deleted->id]]));
        $this->assertSame([], $this->organizationIds(['type' => 'custom', 'organization_ids' => []]));
    }

    public function test_an_unknown_type_matches_nobody(): void
    {
        $this->organization();

        $this->assertSame([], $this->organizationIds(['type' => 'everyone']));
    }
}

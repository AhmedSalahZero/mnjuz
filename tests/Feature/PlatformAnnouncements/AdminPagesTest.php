<?php

namespace Tests\Feature\PlatformAnnouncements;

use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementRecipient;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * السجلّ وتفاصيل الرسالة والبحث عن المنشآت.
 */
class AdminPagesTest extends PlatformAnnouncementTestCase
{
    private function announcement(string $channel = 'in_app', array $audience = ['type' => 'all']): PlatformAnnouncement
    {
        return PlatformAnnouncement::create([
            'channel' => $channel,
            'title' => 'Update the app',
            'body' => 'Body',
            'audience' => $audience,
            'status' => 'sent',
            'created_by' => $this->admin->id,
            'sent_at' => now(),
        ])->fresh();
    }

    private function row(PlatformAnnouncement $announcement, string $status, array $options = []): PlatformAnnouncementRecipient
    {
        [$organization, $owner] = $this->organization($options);

        return PlatformAnnouncementRecipient::create([
            'announcement_id' => $announcement->id,
            'organization_id' => $organization->id,
            'user_id' => $owner?->id,
            'status' => $status,
            'sent_at' => in_array($status, ['sent', 'read'], true) ? now() : null,
            'read_at' => $status === 'read' ? now() : null,
            'skip_reason' => $status === 'skipped' ? 'no_email' : null,
            'error' => $status === 'failed' ? 'smtp_disabled' : null,
        ]);
    }

    public function test_the_history_lists_each_announcement_with_its_counts(): void
    {
        $announcement = $this->announcement('in_app', ['type' => 'plans', 'plan_ids' => [1], 'plan_names' => ['Pro'], 'organization_ids' => []]);
        $this->row($announcement, 'sent');
        $this->row($announcement, 'read');
        $this->row($announcement, 'read');
        $this->row($announcement, 'skipped', ['owner' => false]);

        $this->asAdmin()->get('/admin/announcements')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/PlatformAnnouncement/Index')
            ->has('rows.data', 1)
            ->has('rows.meta')
            ->where('rows.data.0.uuid', $announcement->uuid)
            ->where('rows.data.0.channel', 'in_app')
            ->where('rows.data.0.audience.type', 'plans')
            ->where('rows.data.0.audience.plan_names', ['Pro'])
            ->where('rows.data.0.counts.total', 4)
            ->where('rows.data.0.counts.read', 2)
            ->where('rows.data.0.counts.skipped', 1)
            ->where('rows.data.0.created_by', 'Platform Admin'));
    }

    public function test_the_details_page_counts_and_lists_each_organization(): void
    {
        $announcement = $this->announcement('email');
        $sent = $this->row($announcement, 'sent', ['name' => 'Alpha Store', 'email' => 'alpha@test.sa']);
        $this->row($announcement, 'failed', ['name' => 'Beta Store']);
        $this->row($announcement, 'skipped', ['name' => 'Gamma Store', 'email' => '']);

        $this->asAdmin()->get('/admin/announcements/' . $announcement->uuid)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/PlatformAnnouncement/Show')
            ->where('announcement.channel', 'email')
            ->where('counts', ['total' => 3, 'pending' => 0, 'sent' => 1, 'read' => 0, 'failed' => 1, 'skipped' => 1])
            ->has('rows.data', 3)
            ->has('rows.meta')
            ->where('rows.data.0.organization.name', 'Alpha Store')
            ->where('rows.data.0.owner.email', 'alpha@test.sa')
            ->where('rows.data.0.status', 'sent')
            ->where('rows.data.0.sent_at', fn ($value) => is_string($value) && str_contains($value, 'T'))
            ->where('rows.data.1.error', 'smtp_disabled')
            ->where('rows.data.2.skip_reason', 'no_email'));

        $this->assertNotNull($sent->id);
    }

    public function test_a_failed_fan_out_shows_its_error(): void
    {
        $announcement = $this->announcement('email');
        $announcement->update(['status' => 'failed', 'last_error' => 'database went away']);

        $this->asAdmin()->get('/admin/announcements/' . $announcement->uuid)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('announcement.status', 'failed')
            ->where('announcement.last_error', 'database went away'));
    }

    public function test_the_details_page_searches_and_filters(): void
    {
        $announcement = $this->announcement('in_app');
        $this->row($announcement, 'read', ['name' => 'Alpha Store']);
        $this->row($announcement, 'sent', ['name' => 'Beta Store', 'email' => 'beta-owner@test.sa']);

        $this->asAdmin()->get('/admin/announcements/' . $announcement->uuid . '?search=Alpha')->assertInertia(fn (Assert $page) => $page
            ->has('rows.data', 1)->where('rows.data.0.organization.name', 'Alpha Store'));
        $this->asAdmin()->get('/admin/announcements/' . $announcement->uuid . '?search=beta-owner')->assertInertia(fn (Assert $page) => $page
            ->has('rows.data', 1)->where('rows.data.0.organization.name', 'Beta Store'));
        $this->asAdmin()->get('/admin/announcements/' . $announcement->uuid . '?status=unread')->assertInertia(fn (Assert $page) => $page
            ->has('rows.data', 1)->where('rows.data.0.organization.name', 'Beta Store'));
        $this->asAdmin()->get('/admin/announcements/' . $announcement->uuid . '?status=read')->assertInertia(fn (Assert $page) => $page
            ->has('rows.data', 1)->where('rows.data.0.organization.name', 'Alpha Store'));
    }

    /** عدد الاستعلامات ثابت مهما كثرت الصفوف. */
    public function test_the_details_page_does_not_query_per_row(): void
    {
        $few = $this->announcement('email');
        $this->row($few, 'sent');
        $many = $this->announcement('email');
        for ($i = 0; $i < 15; $i++) {
            $this->row($many, $i % 2 ? 'sent' : 'failed');
        }

        $count = function (PlatformAnnouncement $announcement) {
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            $this->asAdmin()->get('/admin/announcements/' . $announcement->uuid)->assertOk();

            return $queries;
        };

        $this->assertSame($count($few), $count($many));
    }

    public function test_the_history_does_not_query_per_row(): void
    {
        $this->row($this->announcement(), 'sent');
        $count = function () {
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            $this->asAdmin()->get('/admin/announcements')->assertOk();

            return $queries;
        };
        $one = $count();
        for ($i = 0; $i < 6; $i++) {
            $this->row($this->announcement(), 'read');
        }

        $this->assertSame($one, $count());
    }

    public function test_the_organization_search_finds_by_name_and_owner_email(): void
    {
        $plan = $this->plan('Pro');
        [$alpha] = $this->organization(['name' => 'Alpha Store', 'email' => 'first@test.sa', 'subscription' => ['plan' => $plan, 'valid_until' => now()->addDay()]]);
        [$beta] = $this->organization(['name' => 'Beta Store', 'email' => 'second@test.sa', 'subscription' => ['valid_until' => now()->subDay()]]);
        [$banned] = $this->organization(['name' => 'Alpha Banned', 'banned' => true]);

        $this->asAdmin()->getJson('/admin/announcements/organizations?search=Alpha')->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonFragment(['uuid' => $alpha->uuid, 'name' => 'Alpha Store', 'owner_email' => 'first@test.sa', 'plan_name' => 'Pro', 'subscription_state' => 'active', 'selectable' => true])
            ->assertJsonFragment(['uuid' => $banned->uuid, 'selectable' => false]);
        $this->asAdmin()->getJson('/admin/announcements/organizations?search=second@test')->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.uuid', $beta->uuid)
            ->assertJsonPath('data.0.subscription_state', 'expired');
        $this->asAdmin()->getJson('/admin/announcements/organizations')->assertOk()
            ->assertJsonStructure(['data', 'current_page', 'last_page', 'total']);
    }

    public function test_the_create_page_lists_active_plans_and_channel_readiness(): void
    {
        $this->enableSmtp();
        $this->enablePush(false);
        $active = $this->plan('Pro');
        $deleted = $this->plan('Old');
        $deleted->update(['status' => 'deleted']);

        $this->asAdmin()->get('/admin/announcements/create')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('plans', [['uuid' => $active->uuid, 'name' => 'Pro']])
            ->where('channels', ['in_app' => true, 'email' => true, 'push' => false])
            // المفتاح يولَّد في المتصفّح عند كل فتح للصفحة: «السابق» يعيد
            // الصفحة من سجلّ المتصفّح بلا طلب، فمفتاح من الخادم كان يُستعاد.
            ->missing('requestKey'));
    }
}

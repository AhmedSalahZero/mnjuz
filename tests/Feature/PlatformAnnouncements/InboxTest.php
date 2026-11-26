<?php

namespace Tests\Feature\PlatformAnnouncements;

use App\Models\Organization;
use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementRecipient;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * النافذة المنبثقة عند المالك: أقدم رسالة «في لوحة التحكم» لم يقرأها، على
 * أي منشأة كان داخلها. وتعليم القراءة له وحده، ولكل منشآته معاً.
 */
class InboxTest extends PlatformAnnouncementTestCase
{
    private Organization $organization;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->organization, $this->owner] = $this->organization();
    }

    private function announcement(string $channel = 'in_app', string $title = 'Update the app'): PlatformAnnouncement
    {
        return PlatformAnnouncement::create([
            'channel' => $channel,
            'title' => $title,
            'body' => "Line one\nLine two",
            'audience' => ['type' => 'all'],
            'status' => 'sent',
            'created_by' => $this->admin->id,
        ])->fresh();
    }

    private function deliver(PlatformAnnouncement $announcement, User $user, Organization $organization, array $attributes = []): PlatformAnnouncementRecipient
    {
        return PlatformAnnouncementRecipient::create($attributes + [
            'announcement_id' => $announcement->id,
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'status' => 'sent',
            'sent_at' => now(),
        ]);
    }

    /**
     * المنشأة الحالية كما يحفظها الدخول: EnsureCurrentOrganization يتبع
     * users.current_web_organization_id، ومالكٌ لمنشأتين بلا اختيار يُحوَّل
     * إلى «اختيار المنشأة».
     */
    private function asOwner(?Organization $organization = null, array $session = []): static
    {
        $organization ??= $this->organization;
        $this->owner->forceFill(['current_web_organization_id' => $organization->id])->save();

        return $this->actingAs($this->owner)->withSession($session + ['current_organization' => $organization->id]);
    }

    private function sharedProp(string $url = '/dashboard', array $session = [])
    {
        return $this->asOwner(null, $session)->get($url)->assertOk()->viewData('page')['props']['platformAnnouncement'];
    }

    // ───────────────────── النافذة ─────────────────────

    public function test_a_full_page_load_carries_the_oldest_unread_announcement(): void
    {
        $older = $this->announcement('in_app', 'Older');
        $newer = $this->announcement('in_app', 'Newer');
        $this->deliver($newer, $this->owner, $this->organization);
        $this->deliver($older, $this->owner, $this->organization);

        $prop = $this->sharedProp();

        $this->assertSame([
            'uuid' => $older->uuid,
            'title' => 'Older',
            'body' => "Line one\nLine two",
        ], collect($prop)->only(['uuid', 'title', 'body'])->all());
        $this->assertArrayHasKey('created_at', $prop);
    }

    public function test_nothing_when_everything_is_read_or_not_in_app(): void
    {
        $read = $this->announcement();
        $this->deliver($read, $this->owner, $this->organization, ['status' => 'read', 'read_at' => now()]);
        $this->deliver($this->announcement('email'), $this->owner, $this->organization);
        $this->deliver($this->announcement('push'), $this->owner, $this->organization);

        $this->assertNull($this->sharedProp());
    }

    public function test_other_members_never_see_the_owners_announcement(): void
    {
        $manager = $this->member($this->organization, 'manager');
        $this->deliver($this->announcement(), $this->owner, $this->organization);

        $props = $this->actingAs($manager)->withSession(['current_organization' => $this->organization->id])
            ->get('/dashboard')->assertOk()->viewData('page')['props'];

        $this->assertNull($props['platformAnnouncement']);
    }

    /** مالك منشأتين، داخلٌ الآن على الأخرى: الرسالة له لا للمنشأة. */
    public function test_it_shows_whatever_organization_the_owner_is_in(): void
    {
        [$second] = $this->organization(['owner' => $this->owner]);
        $announcement = $this->announcement();
        $this->deliver($announcement, $this->owner, $this->organization);

        $props = $this->asOwner($second)->get('/dashboard')->assertOk()->viewData('page')['props'];

        $this->assertSame($announcement->uuid, $props['platformAnnouncement']['uuid']);
    }

    /** المنشأة المنتهية تُحوَّل إلى الفوترة، والنافذة تظهر هناك. */
    public function test_an_expired_organization_sees_it_on_the_billing_page(): void
    {
        \App\Models\Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => now()->subDay()]);
        $announcement = $this->announcement();
        $this->deliver($announcement, $this->owner, $this->organization);

        $this->asOwner()->get('/chats')->assertRedirect();
        $prop = $this->sharedProp('/billing');

        $this->assertSame($announcement->uuid, $prop['uuid']);
    }

    /** الأدمن داخلٌ «كمدير»: لا يرى رسالة المالك ولا يعلّمها مقروءة عنه. */
    public function test_nothing_while_the_admin_is_impersonating(): void
    {
        $this->deliver($this->announcement(), $this->owner, $this->organization);

        $this->assertNull($this->sharedProp('/dashboard', ['admin_org_impersonation' => true]));
    }

    public function test_partial_reloads_and_json_calls_do_not_look_it_up(): void
    {
        $this->deliver($this->announcement(), $this->owner, $this->organization);
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $version = app(\App\Http\Middleware\HandleInertiaRequests::class)->version(request());

        $this->asOwner()->get('/dashboard', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Inertia-Partial-Component' => 'User/Dashboard',
            'X-Inertia-Partial-Data' => 'flash',
        ])->assertOk();
        $this->asOwner()->postJson('/performance/heartbeat', ['visible' => true]);

        $this->assertFalse(collect($queries)->contains(fn ($sql) => str_contains($sql, 'platform_announcement')), implode("\n", $queries));
    }

    // ───────────────────── تعليم القراءة ─────────────────────

    public function test_reading_marks_every_row_of_the_owner_and_returns_the_next(): void
    {
        [$second] = $this->organization(['owner' => $this->owner]);
        $first = $this->announcement('in_app', 'First');
        $next = $this->announcement('in_app', 'Next');
        $this->deliver($first, $this->owner, $this->organization);
        $this->deliver($first, $this->owner, $second);
        $this->deliver($next, $this->owner, $this->organization);

        $response = $this->asOwner()->postJson('/platform-announcements/' . $first->uuid . '/read');

        $response->assertOk()->assertJsonPath('next.uuid', $next->uuid);
        foreach (PlatformAnnouncementRecipient::where('announcement_id', $first->id)->get() as $row) {
            $this->assertSame('read', $row->status);
            $this->assertNotNull($row->read_at);
        }
        $this->assertNull(PlatformAnnouncementRecipient::where('announcement_id', $next->id)->sole()->read_at);
    }

    public function test_reading_twice_keeps_the_first_time(): void
    {
        $announcement = $this->announcement();
        $row = $this->deliver($announcement, $this->owner, $this->organization);

        $this->asOwner()->postJson('/platform-announcements/' . $announcement->uuid . '/read')->assertOk();
        $firstRead = $row->fresh()->read_at;
        $this->travel(5)->minutes();
        $this->asOwner()->postJson('/platform-announcements/' . $announcement->uuid . '/read')->assertOk()->assertJsonPath('next', null);

        $this->assertEquals($firstRead, $row->fresh()->read_at);
    }

    public function test_someone_elses_announcement_is_not_found_and_untouched(): void
    {
        [$otherOrganization, $otherOwner] = $this->organization();
        $announcement = $this->announcement();
        $row = $this->deliver($announcement, $otherOwner, $otherOrganization);

        $this->asOwner()->postJson('/platform-announcements/' . $announcement->uuid . '/read')->assertNotFound();

        $this->assertNull($row->fresh()->read_at);
    }

    public function test_an_email_announcement_cannot_be_marked_read(): void
    {
        $announcement = $this->announcement('email');
        $row = $this->deliver($announcement, $this->owner, $this->organization);

        $this->asOwner()->postJson('/platform-announcements/' . $announcement->uuid . '/read')->assertNotFound();

        $this->assertNull($row->fresh()->read_at);
    }

    public function test_the_admin_impersonating_cannot_mark_it_read(): void
    {
        $announcement = $this->announcement();
        $row = $this->deliver($announcement, $this->owner, $this->organization);

        $this->asOwner(null, ['admin_org_impersonation' => true])
            ->postJson('/platform-announcements/' . $announcement->uuid . '/read')->assertForbidden();

        $this->assertNull($row->fresh()->read_at);
    }

    public function test_an_expired_organization_can_still_dismiss_it(): void
    {
        \App\Models\Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => now()->subDay()]);
        $announcement = $this->announcement();
        $row = $this->deliver($announcement, $this->owner, $this->organization);

        $this->asOwner()->postJson('/platform-announcements/' . $announcement->uuid . '/read')->assertOk();

        $this->assertNotNull($row->fresh()->read_at);
    }

    public function test_a_guest_cannot_mark_anything(): void
    {
        $announcement = $this->announcement();
        $row = $this->deliver($announcement, $this->owner, $this->organization);

        $this->postJson('/platform-announcements/' . $announcement->uuid . '/read')->assertUnauthorized();

        $this->assertNull($row->fresh()->read_at);
    }
}

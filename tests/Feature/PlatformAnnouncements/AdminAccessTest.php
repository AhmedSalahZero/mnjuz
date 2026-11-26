<?php

namespace Tests\Feature\PlatformAnnouncements;

use App\Models\PlatformAnnouncement;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * صفحات الرسائل الجماعية للأدمن وحده: لا الضيف، ولا دور Developer (يصل إلى
 * لوحة التحكم والمستخدمين وأدوات المطوّر فقط)، ولا صاحب منشأة.
 */
class AdminAccessTest extends PlatformAnnouncementTestCase
{
    private function announcement(): PlatformAnnouncement
    {
        return PlatformAnnouncement::create([
            'channel' => 'in_app',
            'title' => 'T',
            'body' => 'B',
            'audience' => ['type' => 'all'],
            'status' => 'sent',
            'created_by' => $this->admin->id,
        ])->fresh();
    }

    /** @return array<int, array{0: string, 1: string}> */
    private function endpoints(string $uuid): array
    {
        return [
            ['get', '/admin/announcements'],
            ['get', '/admin/announcements/create'],
            ['get', '/admin/announcements/organizations'],
            ['post', '/admin/announcements/preview'],
            ['post', '/admin/announcements'],
            ['get', '/admin/announcements/' . $uuid],
        ];
    }

    public function test_a_guest_is_sent_to_login(): void
    {
        $uuid = $this->announcement()->uuid;

        foreach ($this->endpoints($uuid) as [$method, $url]) {
            $response = $this->{$method}($url);
            $this->assertTrue($response->isRedirect(), "{$method} {$url} returned " . $response->status());
        }
    }

    public function test_the_developer_role_is_refused(): void
    {
        $developer = User::factory()->create(['role' => 'Developer']);
        $uuid = $this->announcement()->uuid;

        foreach ($this->endpoints($uuid) as [$method, $url]) {
            $this->actingAs($developer, 'admin')->{$method . 'Json'}($url)->assertForbidden();
        }
    }

    public function test_an_organization_owner_cannot_reach_the_admin_pages(): void
    {
        [, $owner] = $this->organization();

        $response = $this->actingAs($owner)->get('/admin/announcements');

        $this->assertTrue($response->isRedirect() || $response->status() === 403, 'owner reached the admin page: ' . $response->status());
    }

    public function test_an_admin_opens_each_page(): void
    {
        $announcement = $this->announcement();

        $this->asAdmin()->get('/admin/announcements')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/PlatformAnnouncement/Index')->has('rows.data', 1));
        $this->asAdmin()->get('/admin/announcements/create')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/PlatformAnnouncement/Create')
                ->has('plans')->has('channels.in_app')->has('channels.email')->has('channels.push')->missing('requestKey'));
        $this->asAdmin()->get('/admin/announcements/' . $announcement->uuid)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/PlatformAnnouncement/Show')
                ->where('announcement.uuid', $announcement->uuid));
    }

    public function test_an_unknown_announcement_is_not_found(): void
    {
        $this->asAdmin()->get('/admin/announcements/' . \Illuminate\Support\Str::uuid())->assertNotFound();
    }
}

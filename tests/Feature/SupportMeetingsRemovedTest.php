<?php

namespace Tests\Feature;

use App\Services\WazBusinessService;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Tests\Feature\Cycle\CycleTestCase;

/**
 * حجز مواعيد الدعم اتشال من منجز: اللي عايز موعد يفتح تذكرة.
 *
 * الرابط القديم /support/meetings يرجع لصفحة الدعم بدل ما يقع على
 * /support/{uuid?} ويفتح تذكرة اسمها "meetings". ومفيش طلب يوصل لتقويم واز:
 * لا حجز ولا قراءة ولا إلغاء.
 */
class SupportMeetingsRemovedTest extends CycleTestCase
{
    private Mockery\MockInterface $waz;

    protected function setUp(): void
    {
        parent::setUp();

        // منشأة مربوطة بواز، فلو المسارات لسه موجودة هتوصل للتقويم فعلاً.
        $this->organization->update(['waz_company_id' => 500]);

        $this->waz = Mockery::mock(WazBusinessService::class);
        $this->waz->shouldReceive('isConfigured')->andReturn(true);
        $this->waz->shouldReceive('listTickets')->andReturn([]);
        $this->waz->shouldNotReceive('bookMeeting', 'listMeetings', 'deleteMeeting');
        $this->app->instance(WazBusinessService::class, $this->waz);
    }

    private function asOwner(): static
    {
        return $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id]);
    }

    public function test_the_old_meetings_page_redirects_to_support(): void
    {
        $this->asOwner()
            ->get('/support/meetings')
            ->assertRedirect('/support');
    }

    public function test_posting_a_booking_redirects_without_reaching_waz(): void
    {
        $this->asOwner()
            ->post('/support/meetings', [
                'title' => 'موعد',
                'description' => 'عايز أفهم الحملات',
                'start' => now()->addDays(2)->format('Y-m-d H:i:s'),
                'reason' => 'campaigns',
            ])
            ->assertRedirect('/support');
    }

    public function test_cancelling_a_meeting_is_not_found(): void
    {
        $this->asOwner()
            ->delete('/support/meetings/5')
            ->assertNotFound();
    }

    /** تحكّم إيجابي: صفحة الدعم نفسها لسه شغالة لنفس المستخدم. */
    public function test_the_support_page_still_opens(): void
    {
        $this->asOwner()
            ->get('/support')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('User/Support/Index'));
    }
}

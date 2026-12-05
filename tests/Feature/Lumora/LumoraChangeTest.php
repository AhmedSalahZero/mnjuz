<?php

namespace Tests\Feature\Lumora;

use App\Models\ActivityLog;
use App\Models\ChatTicket;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** تغيير موعد حجز أو إلغاؤه، وإضافة العميل إلى لامورا، من المحادثة. */
class LumoraChangeTest extends LumoraTestCase
{
    private const BOOKED = 'booking-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->planAddons(['Lumora' => true], ['activity_log' => true]);
        (new \ReflectionProperty(\App\Services\ActivityLogger::class, 'featureCache'))->setValue(null, []);
        $this->saraWrote();
        $this->connect(['scopes' => [...array_values(array_diff(self::ALL_SCOPES, ['payments:confirm', 'clients:delete'])), 'bookings:update', 'bookings:cancel', 'cancellation_reasons:read', 'clients:create']]);
        $this->grantedScopes = [...self::ALL_SCOPES, 'bookings:update', 'bookings:cancel', 'cancellation_reasons:read', 'clients:create'];
        $this->bookings = [$this->booking(self::BOOKED, ['status' => 'confirmed', 'start_at' => '2026-12-05T07:00:00Z', 'end_at' => '2026-12-05T07:30:00Z'])];
        $this->reasons = [$this->reason('reason-1', 'ظرف طارئ'), $this->reason('reason-off', 'موقوف', false)];
        $this->times = [['time' => '13:00', 'start_at' => '2026-12-06T13:00:00+03:00', 'employee_ids' => [self::EMPLOYEE, self::EMPLOYEE_2]]];
    }

    private function url(string $path): string
    {
        return "/chats/{$this->contact->uuid}/lumora/{$path}";
    }

    private function reschedule(array $merge = [], ?User $user = null, string $booking = self::BOOKED)
    {
        return $this->as($user ?? $this->owner)->postJson($this->url("bookings/{$booking}/reschedule"), array_merge([
            'branch' => self::BRANCH,
            'start_at' => '2026-12-06T13:00:00+03:00',
        ], $merge));
    }

    private function cancel(array $merge = [], ?User $user = null, string $booking = self::BOOKED)
    {
        return $this->as($user ?? $this->owner)->postJson($this->url("bookings/{$booking}/cancel"), array_merge([
            'form_key' => (string) Str::uuid(),
            'branch' => self::BRANCH,
            'reason' => 'reason-1',
            'note' => 'العميلة مسافرة',
        ], $merge));
    }

    private function createClient(array $merge = [], ?User $user = null)
    {
        return $this->as($user ?? $this->owner)->postJson($this->url('clients'), array_merge([
            'branch' => self::BRANCH,
            'name' => 'سارة أحمد',
        ], $merge));
    }

    private function writes(string $suffix): array
    {
        return array_values(array_filter($this->lumora, fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with($this->path($r), $suffix)));
    }

    // ------------------------------------------------- الملف

    public function test_the_file_says_which_bookings_can_be_changed(): void
    {
        $this->bookings[] = $this->booking('past', ['status' => 'confirmed', 'start_at' => '2026-11-20T07:00:00Z', 'end_at' => '2026-11-20T07:30:00Z']);
        $this->bookings[] = $this->booking('done', ['status' => 'completed']);

        $items = collect($this->file()->assertJsonPath('state', 'ok')->json('bookings.items'))->keyBy('id');

        $this->assertTrue($items[self::BOOKED]['can_reschedule']);
        $this->assertTrue($items[self::BOOKED]['can_cancel']);
        $this->assertSame([self::SERVICE_2], $items[self::BOOKED]['service_ids']);
        $this->assertSame(self::EMPLOYEE, $items[self::BOOKED]['employee_id']);
        $this->assertFalse($items['past']['can_reschedule']);
        $this->assertFalse($items['done']['can_cancel']);
    }

    public function test_without_the_write_permissions_the_buttons_are_hidden(): void
    {
        \App\Models\LumoraConnection::query()->update(['scopes' => json_encode(array_values(array_diff(self::ALL_SCOPES, ['payments:confirm', 'clients:delete'])))]);

        $items = collect($this->file()->json('bookings.items'))->keyBy('id');
        $this->assertFalse($items[self::BOOKED]['can_reschedule']);
        $this->assertFalse($items[self::BOOKED]['can_cancel']);
        $this->reschedule()->assertJsonPath('state', 'missing_scope');
        $this->cancel()->assertJsonPath('state', 'missing_scope');
        $this->assertSame([], $this->writes('/reschedule'));
    }

    /**
     * «قص» مع منى و«أظافر» مع هبة في حجز واحد: تغيير الموعد من لامورا، والإلغاء
     * يبقى. الحجز بموظف واحد لخدمتين يبقى كما هو.
     */
    public function test_a_booking_with_two_employees_is_moved_from_lumora_only(): void
    {
        $two = [
            ['service_id' => self::SERVICE, 'service_name' => 'قص', 'employee_id' => self::EMPLOYEE, 'employee_name' => 'منى', 'quantity' => 1, 'price' => 100],
            ['service_id' => self::SERVICE_2, 'service_name' => 'صبغة', 'employee_id' => self::EMPLOYEE_2, 'employee_name' => 'هبة', 'quantity' => 1, 'price' => 290],
        ];
        $this->bookings[0]['services'] = $two;
        $this->bookings[] = $this->booking('one-employee', ['status' => 'confirmed', 'start_at' => '2026-12-07T07:00:00Z', 'end_at' => '2026-12-07T08:00:00Z',
            'services' => [$two[0], ['employee_id' => self::EMPLOYEE] + $two[1]]]);

        $items = collect($this->file()->json('bookings.items'))->keyBy('id');
        $this->assertFalse($items[self::BOOKED]['can_reschedule']);
        $this->assertSame('multi_employee', $items[self::BOOKED]['reschedule_note']);
        $this->assertTrue($items[self::BOOKED]['can_cancel']);
        $this->assertTrue($items['one-employee']['can_reschedule']);
        $this->assertNull($items['one-employee']['reschedule_note']);

        // من خارج الواجهة: يُرفض قبل أي طلب أوقات أو كتابة.
        $this->lumora = [];
        $this->reschedule()->assertJsonPath('state', 'not_changeable');
        $this->assertSame([], $this->writes('/reschedule'));
        $this->assertSame([], $this->calls('GET', '/availability/times'));
    }

    // ------------------------------------------------- تغيير الموعد

    public function test_rescheduling_sends_the_last_etag_and_keeps_the_employee(): void
    {
        $this->reschedule()->assertOk()
            ->assertJsonPath('state', 'rescheduled')
            ->assertJsonPath('booking.start_at', '2026-12-06T10:00:00Z');

        $sent = $this->writes('/reschedule');
        $this->assertCount(1, $sent);
        $this->assertSame('"booking-1-v1"', $sent[0]->header('If-Match')[0]);
        $this->assertSame(self::EMPLOYEE, $sent[0]->data()['employee_id']);
        $this->assertSame('2026-12-06T13:00:00+03:00', $sent[0]->data()['start_at']);
        $this->assertSame(1, ActivityLog::where('event', 'lumora_booking_rescheduled')->count());
    }

    public function test_a_chosen_employee_must_be_free_at_that_time(): void
    {
        // هند تقدّم الصبغة أيضاً.
        $this->services[1]['employee_ids'] = [self::EMPLOYEE, self::EMPLOYEE_2];
        $this->employees[1]['service_ids'] = [self::SERVICE, self::SERVICE_2];
        $this->times = [['time' => '13:00', 'start_at' => '2026-12-06T13:00:00+03:00', 'employee_ids' => [self::EMPLOYEE_2]]];

        $this->reschedule(['employee' => self::EMPLOYEE])->assertJsonPath('state', 'slot_taken');
        $this->assertSame([], $this->writes('/reschedule'));

        // «أي موظف»: الحالي مشغول، فتأخذه هند.
        $this->reschedule()->assertJsonPath('state', 'rescheduled');
        $this->assertSame(self::EMPLOYEE_2, $this->writes('/reschedule')[0]->data()['employee_id']);
    }

    public function test_another_clients_booking_cannot_be_changed(): void
    {
        $this->bookings = [$this->booking(self::BOOKED, ['status' => 'confirmed', 'customer' => ['id' => 'someone-else', 'name' => 'X', 'phone' => '+966511111111', 'email' => null]])];

        $this->reschedule()->assertJsonPath('state', 'booking_not_found');
        $this->cancel()->assertJsonPath('state', 'booking_not_found');
        $this->assertSame([], $this->writes('/reschedule'));
        $this->assertSame([], $this->writes('/cancel'));
    }

    public function test_a_cancelled_or_past_booking_is_not_moved(): void
    {
        $this->bookings[0]['status'] = 'cancelled';
        $this->reschedule()->assertJsonPath('state', 'not_changeable');

        $this->bookings[0] = $this->booking(self::BOOKED, ['status' => 'confirmed', 'start_at' => '2026-11-30T07:00:00Z', 'end_at' => '2026-11-30T07:30:00Z']);
        $this->reschedule()->assertJsonPath('state', 'not_changeable');
        $this->assertSame([], $this->writes('/reschedule'));
    }

    public function test_a_booking_changed_in_lumora_meanwhile_answers_412_as_changed(): void
    {
        $this->when('POST', '/bookings/' . self::BOOKED . '/reschedule', fn () => $this->error(412, 'precondition_failed'));

        $this->reschedule()->assertJsonPath('state', 'changed');
    }

    public function test_a_timeout_reads_the_booking_again(): void
    {
        // وصل لامورا وتغيّر، ثم انقطع الرد.
        $this->override = function (HttpRequest $r) {
            if ($r->method() === 'POST' && str_ends_with($this->path($r), '/reschedule')) {
                $this->bookings[0]['start_at'] = '2026-12-06T10:00:00Z';
                $this->timeout();
            }

            return null;
        };
        $this->reschedule()->assertJsonPath('state', 'rescheduled');

        // لم يصل.
        $this->bookings[0]['start_at'] = '2026-12-05T07:00:00Z';
        Cache::flush();
        $this->override = fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with($this->path($r), '/reschedule') ? $this->timeout() : null;
        $this->reschedule()->assertJsonPath('state', 'unknown');
    }

    public function test_a_second_press_after_success_does_not_move_it_again(): void
    {
        $this->reschedule()->assertJsonPath('state', 'rescheduled');
        $this->reschedule()->assertJsonPath('state', 'rescheduled');
        $this->assertCount(1, $this->writes('/reschedule'));
    }

    public function test_a_taken_time_asks_for_another(): void
    {
        $this->when('POST', '/bookings/' . self::BOOKED . '/reschedule', fn () => $this->error(422, 'slot_unavailable'));
        $this->reschedule()->assertJsonPath('state', 'slot_taken');
    }

    public function test_two_staff_on_one_booking_one_waits(): void
    {
        $lock = Cache::lock('lumora_change_' . \App\Models\LumoraConnection::first()->id . '_' . self::BOOKED, 30);
        $lock->get();

        $this->reschedule()->assertJsonPath('state', 'change_in_progress');
        $this->cancel()->assertJsonPath('state', 'change_in_progress');
        $this->assertSame([], $this->writes('/reschedule'));
        $lock->release();
    }

    public function test_an_agent_who_cannot_open_the_conversation_changes_nothing(): void
    {
        $this->settings(['tickets' => ['active' => true, 'allow_agents_to_view_all_chats' => false]]);
        ChatTicket::create(['contact_id' => $this->contact->id, 'assigned_to' => $this->owner->id, 'status' => 'open', 'is_latest' => true]);
        $agent = $this->member('agent');

        $this->reschedule([], $agent)->assertForbidden();
        $this->cancel([], $agent)->assertForbidden();
        $this->createClient([], $agent)->assertForbidden();
        $this->assertSame([], $this->lumora);
    }

    // ------------------------------------------------- الإلغاء

    public function test_the_cancellation_reasons_are_the_active_staff_ones(): void
    {
        $this->as($this->owner)->getJson($this->url('cancellation-reasons?branch=' . self::BRANCH))
            ->assertJsonPath('state', 'ok')
            ->assertJsonPath('reasons', [['id' => 'reason-1', 'label' => 'ظرف طارئ']]);
    }

    public function test_cancelling_sends_the_reason_and_note_with_a_key(): void
    {
        $this->cancel()->assertJsonPath('state', 'cancelled')->assertJsonPath('booking.status', 'cancelled');

        $sent = $this->writes('/cancel');
        $this->assertCount(1, $sent);
        $this->assertNotEmpty($sent[0]->header('Idempotency-Key')[0]);
        $this->assertSame(['cancellation_reason_id' => 'reason-1', 'cancellation_note' => 'العميلة مسافرة'], $sent[0]->data());
        $this->assertSame(1, ActivityLog::where('event', 'lumora_booking_cancelled')->count());
    }

    public function test_a_reason_outside_the_list_is_refused_before_sending(): void
    {
        $this->cancel(['reason' => 'reason-off'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame([], $this->writes('/cancel'));
    }

    /** النت قطع بعد الضغط: الضغطة الثانية بالمفتاح نفسه، وإلغاء واحد. */
    public function test_a_lost_answer_then_a_second_press_cancels_once(): void
    {
        $formKey = (string) Str::uuid();
        $reached = false;
        $this->override = function (HttpRequest $r) use (&$reached) {
            if (!$reached && str_ends_with($this->path($r), '/cancel')) {
                $reached = true;
                $this->bookings[0]['status'] = 'cancelled';
                $this->timeout();
            }

            return null;
        };

        $this->cancel(['form_key' => $formKey])->assertJsonPath('state', 'cancelled');
        $this->cancel(['form_key' => $formKey])->assertJsonPath('state', 'cancelled');
        $this->assertSame('cancelled', $this->bookings[0]['status']);
    }

    public function test_a_timeout_that_did_not_reach_lumora_says_unknown_and_retries_with_the_same_key(): void
    {
        $formKey = (string) Str::uuid();
        $this->override = fn (HttpRequest $r) => str_ends_with($this->path($r), '/cancel') ? $this->timeout() : null;
        $this->cancel(['form_key' => $formKey])->assertJsonPath('state', 'unknown');

        $this->override = null;
        Cache::flush();
        $this->cancel(['form_key' => $formKey])->assertJsonPath('state', 'cancelled');

        $keys = array_map(fn ($r) => $r->header('Idempotency-Key')[0], $this->writes('/cancel'));
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1]);
    }

    public function test_a_finished_booking_cannot_be_cancelled(): void
    {
        $this->bookings[0]['status'] = 'completed';
        $this->cancel()->assertJsonPath('state', 'not_changeable');
        $this->assertSame([], $this->writes('/cancel'));
    }

    // ------------------------------------------------- إضافة عميل

    public function test_a_new_client_is_created_with_the_contacts_own_number(): void
    {
        $this->clients = [];
        $this->file()->assertJsonPath('state', 'not_found')->assertJsonPath('can_create_client', true);

        $this->createClient(['phone' => '+966599999999', 'gender' => 'female', 'language' => 'ar'])
            ->assertJsonPath('state', 'created');

        $sent = $this->writes('/clients');
        $this->assertCount(1, $sent);
        $this->assertSame(['name' => 'سارة أحمد', 'phone' => '+966500000001', 'gender' => 'female', 'preferred_language' => 'ar'], $sent[0]->data());
        $this->assertNotEmpty($sent[0]->header('Idempotency-Key')[0]);
        $this->assertSame(1, ActivityLog::where('event', 'lumora_client_created')->count());

        // الملف يفتح بالعميل الجديد.
        $this->file()->assertJsonPath('state', 'ok')->assertJsonPath('customer.name', 'سارة أحمد');
    }

    public function test_a_client_that_already_exists_is_not_created_again(): void
    {
        $this->createClient()->assertJsonPath('state', 'created');
        $this->assertSame([], $this->writes('/clients'));
    }

    /** موظفتان في اللحظة نفسها بأسماء مختلفة: عميل واحد، والثانية تفتح ملفه. */
    public function test_two_staff_creating_together_end_with_one_client(): void
    {
        $this->clients = [];
        $this->createClient(['name' => 'سارة'])->assertJsonPath('state', 'created');
        // الثانية لم ترَ الأولى في البحث (قرأت قبلها)، فأرسلت بالمفتاح نفسه.
        $first = $this->clients;
        $this->clients = [];
        $this->override = function (HttpRequest $r) use ($first) {
            if ($r->method() === 'POST' && $this->path($r) === '/clients') {
                $this->clients = $first;
            }

            return null;
        };
        $this->createClient(['name' => 'سارة أحمد'])->assertJsonPath('state', 'created');

        $this->assertCount(1, $this->clients);
        $keys = array_map(fn ($r) => $r->header('Idempotency-Key')[0], $this->writes('/clients'));
        $this->assertSame($keys[0], $keys[1]);
    }

    public function test_without_the_create_permission_nothing_is_sent(): void
    {
        $this->clients = [];
        \App\Models\LumoraConnection::query()->update(['scopes' => json_encode(array_values(array_diff(self::ALL_SCOPES, ['payments:confirm', 'clients:delete'])))]);

        $this->file()->assertJsonPath('can_create_client', false);
        $this->createClient()->assertJsonPath('state', 'missing_scope');
        $this->assertSame([], $this->writes('/clients'));
    }

    public function test_a_telegram_contact_cannot_be_added(): void
    {
        $this->clients = [];
        $this->contact->forceFill(['channel' => 'telegram'])->saveQuietly();
        $this->createClient()->assertJsonPath('state', 'unsupported_channel');
        $this->assertSame([], $this->lumora);
    }

    public function test_the_name_is_required(): void
    {
        $this->createClient(['name' => ''])->assertJsonValidationErrors('name');
    }

    // ------------------------------------------------- بعد المراجعة

    /** نورة تبقي الموعد وتغيّر الموظفة فقط: يُرسل التغيير، لا «تم» بلا شيء. */
    public function test_the_same_time_with_another_employee_is_sent(): void
    {
        // هند تقدّم الصبغة أيضاً.
        $this->services[1]['employee_ids'] = [self::EMPLOYEE, self::EMPLOYEE_2];
        $this->employees[1]['service_ids'] = [self::SERVICE, self::SERVICE_2];
        $this->times = [['time' => '10:00', 'start_at' => '2026-12-05T10:00:00+03:00', 'employee_ids' => [self::EMPLOYEE_2]]];

        $this->reschedule(['start_at' => '2026-12-05T10:00:00+03:00', 'employee' => self::EMPLOYEE_2])->assertJsonPath('state', 'rescheduled');

        $sent = $this->writes('/reschedule');
        $this->assertCount(1, $sent);
        $this->assertSame(self::EMPLOYEE_2, $sent[0]->data()['employee_id']);
    }

    /** الموعد نفسه مع هند، وانقطع الرد ولم يتغيّر شيء في لامورا: «غير معروف» لا «تم». */
    public function test_a_lost_answer_for_another_employee_at_the_same_time_stays_unknown(): void
    {
        $this->services[1]['employee_ids'] = [self::EMPLOYEE, self::EMPLOYEE_2];
        $this->employees[1]['service_ids'] = [self::SERVICE, self::SERVICE_2];
        $this->times = [['time' => '10:00', 'start_at' => '2026-12-05T10:00:00+03:00', 'employee_ids' => [self::EMPLOYEE_2]]];
        $this->override = fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with($this->path($r), '/reschedule') ? $this->timeout() : null;

        $this->reschedule(['start_at' => '2026-12-05T10:00:00+03:00', 'employee' => self::EMPLOYEE_2])->assertJsonPath('state', 'unknown');
    }

    /** طلب يختار هند للصبغة وهي لا تقدّمها: يُرفض دون إرسال، ولو كانت متاحة في الوقت. */
    public function test_a_chosen_employee_who_does_not_offer_the_service_is_refused(): void
    {
        $this->times = [['time' => '10:00', 'start_at' => '2026-12-05T10:00:00+03:00', 'employee_ids' => [self::EMPLOYEE_2]]];

        $this->reschedule(['start_at' => '2026-12-05T10:00:00+03:00', 'employee' => self::EMPLOYEE_2])->assertJsonPath('state', 'slot_taken');
        $this->assertSame([], $this->writes('/reschedule'));
    }

    /** حجز أُلغي في لامورا ثم اختارت نورة موعده نفسه: لا «تغيّر الموعد». */
    public function test_a_cancelled_booking_at_the_same_time_is_not_reported_moved(): void
    {
        $this->bookings[0]['status'] = 'cancelled';

        $this->reschedule(['start_at' => '2026-12-05T10:00:00+03:00'])->assertJsonPath('state', 'not_changeable');
        $this->assertSame([], $this->writes('/reschedule'));
    }

    /** ربط يسمح بتغيير الموعد دون حجز جديد: الأيام والأوقات تُفتح، والحجز الجديد لا. */
    public function test_moving_works_without_the_new_booking_permission(): void
    {
        \App\Models\LumoraConnection::query()->update(['scopes' => json_encode([...\App\Services\Lumora\LumoraScopes::BASIC, ...\App\Http\Controllers\User\LumoraChangeController::RESCHEDULE_SCOPES])]);
        $this->grantedScopes = [...\App\Services\Lumora\LumoraScopes::BASIC, ...\App\Http\Controllers\User\LumoraChangeController::RESCHEDULE_SCOPES];

        $this->assertTrue(collect($this->file()->json('bookings.items'))->keyBy('id')[self::BOOKED]['can_reschedule']);
        $selection = ['branch' => self::BRANCH, 'services' => [self::SERVICE_2]];
        $this->as($this->owner)->getJson($this->url('booking-options?branch=' . self::BRANCH))->assertJsonPath('state', 'ok');
        $this->as($this->owner)->getJson($this->url('days?' . http_build_query($selection)))->assertJsonPath('state', 'ok');
        $this->as($this->owner)->getJson($this->url('times?' . http_build_query($selection + ['date' => '2026-12-06'])))->assertJsonPath('state', 'ok');
        $this->reschedule()->assertJsonPath('state', 'rescheduled');

        $this->as($this->owner)->postJson($this->url('bookings'), ['branch' => self::BRANCH, 'services' => [self::SERVICE_2], 'start_at' => '2026-12-06T13:00:00+03:00', 'form_key' => (string) Str::uuid()])
            ->assertJsonPath('state', 'missing_scope');
    }

    /** لامورا رفضت إضافة سابقة بالمفتاح نفسه: المحاولة بعد تصحيح البيانات تصل. */
    public function test_adding_a_client_again_after_a_refusal_is_sent(): void
    {
        $key = 'mnjz-client-' . substr(hash('sha256', $this->organization->id . ':' . self::BRANCH . ':+966500000001'), 0, 48);
        $this->idempotency[$key] = ['body' => '{"name":"x"}', 'json' => ['error' => ['code' => 'validation_failed']], 'status' => 422];
        $this->clients = [];

        $this->createClient()->assertJsonPath('state', 'created');
        $this->assertSame('سارة أحمد', collect($this->clients)->last()['name']);
    }

    /** لا أسباب في لامورا الآن: التاجر يضيف سبباً، والنموذج يراه فوراً. */
    public function test_an_empty_reasons_list_is_not_kept(): void
    {
        $this->reasons = [];
        $this->as($this->owner)->getJson($this->url('cancellation-reasons?branch=' . self::BRANCH))->assertJsonPath('reasons', []);

        $this->reasons = [$this->reason('reason-1', 'ظرف طارئ')];
        $this->as($this->owner)->getJson($this->url('cancellation-reasons?branch=' . self::BRANCH))
            ->assertJsonPath('reasons', [['id' => 'reason-1', 'label' => 'ظرف طارئ']]);
    }

    /** لامورا تذكر في الوقت موظفة لا تقدّم الصبغة: لا يُنقل الحجز إليها. */
    public function test_moving_never_picks_an_employee_who_does_not_offer_the_service(): void
    {
        $this->times = [['time' => '13:00', 'start_at' => '2026-12-06T13:00:00+03:00', 'employee_ids' => [self::EMPLOYEE_2]]];

        $this->reschedule()->assertJsonPath('state', 'slot_taken');
        $this->assertSame([], $this->writes('/reschedule'));
    }
}

<?php

namespace Tests\Feature\Lumora;

use App\Models\ActivityLog;
use App\Models\ChatTicket;
use App\Models\Contact;
use App\Models\LumoraBookingAttempt;
use App\Models\LumoraConnection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** حجز موعد من المحادثة: مرّة واحدة لا أكثر، ولو انقطع الاتصال. */
class LumoraBookingTest extends LumoraTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->saraWrote();
        $this->connect();
    }

    private function url(string $path = ''): string
    {
        return "/chats/{$this->contact->uuid}/lumora/{$path}";
    }

    private function book(array $merge = [], ?User $user = null)
    {
        return $this->as($user ?? $this->owner)->postJson($this->url('bookings'), array_merge([
            'form_key' => (string) Str::uuid(),
            'branch' => self::BRANCH,
            'services' => [self::SERVICE],
            'employee' => self::EMPLOYEE,
            'start_at' => '2026-12-03T17:00:00+03:00',
            'notes' => 'من المحادثة',
        ], $merge));
    }

    private function retry(?User $user = null)
    {
        return $this->as($user ?? $this->owner)->postJson($this->url('bookings/' . LumoraBookingAttempt::latest('id')->first()->uuid . '/retry'));
    }

    private function sent(): array
    {
        return $this->calls('POST', '/bookings');
    }

    // ------------------------------------------------- الاختيار

    public function test_the_options_show_bookable_services_their_employees_and_required_fields(): void
    {
        $this->services[] = ['booking_unit' => ['id' => 'room'], 'id' => 'stay'] + $this->service('stay', 'شاليه', 500);
        // بلا موظف مربوط تظهر: لامورا تعرض لها مواعيد وتقبل الحجز (قص شعر في فرع جدة، 2026-12-16).
        $this->services[] = ['employee_ids' => [], 'id' => 'unlinked'] + $this->service('unlinked', 'قص شعر بلا موظف', 50);
        $this->services[] = ['is_active' => false] + $this->service('off', 'موقوفة', 50);
        $this->customFields = [
            ['id' => 'f1', 'name' => 'لوحة السيارة', 'type' => 'text', 'options' => null, 'allow_multiple' => false, 'is_required' => true, 'is_active' => true, 'is_archived' => false, 'placement' => 'bookings'],
            ['id' => 'f2', 'name' => 'اختياري', 'type' => 'text', 'options' => null, 'allow_multiple' => false, 'is_required' => false, 'is_active' => true, 'is_archived' => false, 'placement' => 'bookings'],
        ];

        $this->as($this->owner)->getJson($this->url('booking-options?branch=' . self::BRANCH))->assertOk()
            ->assertJsonPath('state', 'ok')
            ->assertJsonPath('services.*.id', [self::SERVICE, self::SERVICE_2, 'unlinked'])
            ->assertJsonPath('services.0.price', 120)
            ->assertJsonPath('employees.*.id', [self::EMPLOYEE, self::EMPLOYEE_2])
            ->assertJsonPath('fields.*.id', ['f1'])
            ->assertJsonPath('blocked', false)
            ->assertJsonPath('incomplete', false);
    }

    /** @dataProvider unsupportedFields */
    public function test_a_required_field_we_cannot_show_closes_booking(array $field): void
    {
        $this->customFields = [$field + ['id' => 'f1', 'name' => 'صورة', 'options' => null, 'allow_multiple' => false, 'is_required' => true, 'is_active' => true, 'is_archived' => false]];
        $this->as($this->owner)->getJson($this->url('booking-options?branch=' . self::BRANCH))->assertJsonPath('blocked', true);
        $this->book()->assertJsonPath('state', 'fields_blocked');
        $this->assertSame([], $this->sent());
    }

    public static function unsupportedFields(): array
    {
        return [[['type' => 'file']], [['type' => 'location']], [['type' => 'date_range']], [['type' => 'select', 'allow_multiple' => true, 'options' => ['أ']]]];
    }

    public function test_long_lists_are_read_to_the_end(): void
    {
        $this->services = array_map(fn ($n) => $this->service("s{$n}", "خدمة {$n}", 10), range(1, 130));
        $this->customFields = array_map(fn ($n) => ['id' => "f{$n}", 'name' => "حقل {$n}", 'type' => 'text', 'options' => null, 'allow_multiple' => false, 'is_required' => $n === 120, 'is_active' => true, 'is_archived' => false], range(1, 120));
        $this->as($this->owner)->getJson($this->url('booking-options?branch=' . self::BRANCH))
            ->assertJsonCount(130, 'services')->assertJsonPath('fields.0.id', 'f120')->assertJsonPath('incomplete', false);
    }

    public function test_days_are_one_week_and_times_come_back_as_lumora_sent_them(): void
    {
        $query = 'branch=' . self::BRANCH . '&services[]=' . self::SERVICE;
        $this->as($this->owner)->getJson($this->url("days?{$query}&from=2026-12-05"))->assertOk()
            ->assertJsonPath('state', 'ok')->assertJsonPath('days.0.date', '2026-12-05');
        parse_str(parse_url($this->calls('GET', '/availability/days')[0]->url(), PHP_URL_QUERY), $sent);
        $this->assertSame(['2026-12-05', '2026-12-11', [self::SERVICE]], [$sent['from'], $sent['to'], $sent['service_ids']]);

        $this->as($this->owner)->getJson($this->url("times?{$query}&date=2026-12-03"))
            ->assertJsonPath('times.0.start_at', '2026-12-03T17:00:00+03:00')->assertJsonPath('times.0.time', '17:00');
    }

    /** عند منتصف الليل: «اليوم» يوم الفرع (الرياض) لا يوم الخادم. */
    public function test_the_first_day_is_today_in_the_branch(): void
    {
        $this->travelTo('2026-12-01 22:30:00');
        $this->as($this->owner)->getJson($this->url('days?branch=' . self::BRANCH . '&services[]=' . self::SERVICE))->assertOk();
        parse_str(parse_url($this->calls('GET', '/availability/days')[0]->url(), PHP_URL_QUERY), $sent);
        $this->assertSame('2026-12-02', $sent['from']);
    }

    public function test_times_that_no_single_employee_can_serve_are_hidden(): void
    {
        $this->times = [
            ['time' => '16:00', 'start_at' => '2026-12-03T16:00:00+03:00', 'employee_ids' => [self::EMPLOYEE_2]],
            ['time' => '17:00', 'start_at' => '2026-12-03T17:00:00+03:00', 'employee_ids' => [self::EMPLOYEE_2, self::EMPLOYEE]],
        ];
        $this->as($this->owner)->getJson($this->url('times?branch=' . self::BRANCH . '&services[]=' . self::SERVICE . '&services[]=' . self::SERVICE_2 . '&date=2026-12-03'))
            ->assertJsonPath('times.*.time', ['17:00']);
    }

    // ------------------------------------------------- الحجز

    public function test_booking_sends_one_request_with_the_customer_found_by_the_server(): void
    {
        $this->book(['customer_id' => 'someone-else'])->assertOk()
            ->assertJsonPath('state', 'booked')
            ->assertJsonPath('booking.reference', 'LUM-2026-000001')
            ->assertJsonPath('booking.status', 'pending')
            ->assertJsonPath('booking.total', 138);

        $this->assertCount(1, $this->sent());
        $body = json_decode($this->sent()[0]->body(), true);
        $this->assertSame(self::CUSTOMER, $body['customer_id']);
        $this->assertSame([['service_id' => self::SERVICE]], $body['services']);
        $this->assertSame(self::EMPLOYEE, $body['employee_id']);
        $this->assertSame('2026-12-03T17:00:00+03:00', $body['start_at']);
        $this->assertSame('staff', $body['source']);
        $this->assertArrayNotHasKey('expected_total', $body);
        $this->assertTrue($this->sent()[0]->hasHeader('Idempotency-Key'));

        $attempt = LumoraBookingAttempt::sole();
        $this->assertSame(['booked', 'new-booking', null], [$attempt->status, $attempt->booking_id, $attempt->open_key]);
        $this->assertStringNotContainsString('من المحادثة', json_encode(DB::table('lumora_booking_attempts')->first(), JSON_UNESCAPED_UNICODE));
    }

    public function test_two_services_keep_their_order(): void
    {
        $this->book(['services' => [self::SERVICE_2, self::SERVICE]])->assertJsonPath('state', 'booked');
        $this->assertSame([self::SERVICE_2, self::SERVICE], array_column(json_decode($this->sent()[0]->body(), true)['services'], 'service_id'));
    }

    /** «أي موظف»: أول موظف متاح يقدّم كل الخدمات، لا أول اسم في الرد. */
    public function test_any_employee_picks_one_who_does_every_service(): void
    {
        $this->book(['employee' => null, 'services' => [self::SERVICE, self::SERVICE_2]])->assertJsonPath('state', 'booked');
        $this->assertSame(self::EMPLOYEE, json_decode($this->sent()[0]->body(), true)['employee_id']);
    }

    /** «أي موظف متاح»: المربوط بالخدمة قبل من لا خدمات له، أياً كان ترتيب لامورا. */
    public function test_any_employee_prefers_one_linked_to_the_service(): void
    {
        $this->employees[] = ['id' => 'ahmed', 'name' => 'أحمد', 'title' => null, 'is_active' => true, 'service_ids' => []];
        $this->times = [['time' => '17:00', 'start_at' => '2026-12-03T17:00:00+03:00', 'employee_ids' => ['ahmed', self::EMPLOYEE]]];

        $this->book(['employee' => null, 'services' => [self::SERVICE_2]])->assertJsonPath('state', 'booked');
        $this->assertSame(self::EMPLOYEE, json_decode($this->sent()[0]->body(), true)['employee_id']);
    }

    /** لامورا ترفض خانات غير مقبولة كقائمة أسماء: لا تُحفظ أرقامها كأنها خانات. */
    public function test_a_list_of_unknown_fields_is_not_saved_as_refused_fields(): void
    {
        $this->when('POST', '/bookings', fn () => $this->error(422, 'unknown_fields', ['fields' => ['notes']]));

        $this->book()->assertJsonPath('state', 'refused')->assertJsonPath('refused', []);
        $this->assertNull(LumoraBookingAttempt::sole()->result);
    }

    public function test_any_employee_with_a_taken_time_is_slot_taken(): void
    {
        $this->times = [];
        $this->book(['employee' => null])->assertJsonPath('state', 'slot_taken');
        $this->assertSame([], $this->sent());
    }

    public function test_an_employee_who_does_not_do_the_service_is_refused(): void
    {
        $this->book(['employee' => self::EMPLOYEE_2, 'services' => [self::SERVICE_2]])->assertUnprocessable();
        $this->book(['services' => ['018f3a10-0000-7000-8000-00000000dead']])->assertUnprocessable();
        $this->assertSame([], $this->sent());
    }

    public function test_a_required_field_is_required_and_unknown_fields_are_dropped(): void
    {
        $this->customFields = [['id' => 'f1', 'name' => 'لوحة', 'type' => 'text', 'options' => null, 'allow_multiple' => false, 'is_required' => true, 'is_active' => true, 'is_archived' => false]];
        $this->book()->assertUnprocessable()->assertJsonValidationErrors('custom_fields.f1');
        $this->book(['custom_fields' => ['f1' => 'ABC 123', 'zz' => 'x']])->assertJsonPath('state', 'booked');
        $this->assertSame(['f1' => 'ABC 123'], json_decode($this->sent()[0]->body(), true)['custom_fields']);
    }

    /** لامورا الحقيقية رفضت false و"no" لحقل checkbox إلزامي، وقبلت true (تجربة 3 ديسمبر). */
    public function test_a_required_checkbox_must_be_ticked_before_anything_is_sent(): void
    {
        $this->customFields = [['id' => 'f1', 'name' => 'موافقة', 'type' => 'checkbox', 'options' => null, 'allow_multiple' => false, 'is_required' => true, 'is_active' => true, 'is_archived' => false]];

        $this->book()->assertUnprocessable()->assertJsonValidationErrors('custom_fields.f1');
        $this->book(['custom_fields' => ['f1' => false]])->assertUnprocessable()->assertJsonValidationErrors('custom_fields.f1');
        $this->assertSame([], $this->sent());

        $this->book(['custom_fields' => ['f1' => true]])->assertJsonPath('state', 'booked');
        $this->assertSame(['f1' => true], json_decode($this->sent()[0]->body(), true)['custom_fields']);
    }

    public function test_a_time_without_an_offset_a_foreign_branch_or_a_past_time_is_refused(): void
    {
        $this->book(['start_at' => '2026-12-03 17:00'])->assertUnprocessable();
        $this->book(['branch' => self::BRANCH_2])->assertUnprocessable();
        $this->book(['start_at' => '2026-11-30T17:00:00+03:00'])->assertUnprocessable();
        $this->assertSame([], $this->sent());
    }

    public function test_a_time_taken_a_moment_ago(): void
    {
        $this->when('POST', '/bookings', fn () => $this->error(409, 'slot_unavailable'));
        $this->book()->assertJsonPath('state', 'slot_taken');
        $this->assertSame(['failed', null], [LumoraBookingAttempt::sole()->status, LumoraBookingAttempt::sole()->open_key]);
        $this->override = null;
        $this->book()->assertJsonPath('state', 'booked');
    }

    public function test_a_refusal_shows_its_reason_and_frees_the_customer(): void
    {
        $this->when('POST', '/bookings', fn () => $this->error(422, 'validation_failed', ['fields' => ['notes' => ['Bad']]]));
        $this->book()->assertJsonPath('state', 'refused')->assertJsonPath('code', 'validation_failed');
        $this->override = null;
        $this->book()->assertJsonPath('state', 'booked');
    }

    public function test_the_cached_file_is_dropped_so_the_new_booking_shows(): void
    {
        $this->file()->assertJsonCount(0, 'bookings.items');
        $this->bookings = [$this->booking('b1')];
        $this->book(['confirm_overlap' => true]);
        $this->file()->assertJsonCount(1, 'bookings.items');
    }

    public function test_an_overlapping_booking_asks_first(): void
    {
        $this->bookings = [$this->booking('b1', ['start_at' => '2026-12-03T13:45:00Z', 'end_at' => '2026-12-03T14:15:00Z'])];
        $this->book()->assertJsonPath('state', 'overlap')->assertJsonPath('overlap.0.id', 'b1');
        $this->assertSame([], $this->sent());
        $this->book(['confirm_overlap' => true])->assertJsonPath('state', 'booked');
    }

    /** @dataProvider notOverlapping */
    public function test_what_is_not_an_overlap(array $booking): void
    {
        $this->bookings = [$this->booking('b1', $booking)];
        $this->book()->assertJsonPath('state', 'booked');
    }

    public static function notOverlapping(): array
    {
        return [
            'ends when it starts' => [['start_at' => '2026-12-03T13:30:00Z', 'end_at' => '2026-12-03T14:00:00Z']],
            'starts when it ends' => [['start_at' => '2026-12-03T14:30:00Z', 'end_at' => '2026-12-03T15:00:00Z']],
            'cancelled' => [['start_at' => '2026-12-03T14:00:00Z', 'end_at' => '2026-12-03T14:30:00Z', 'status' => 'cancelled']],
        ];
    }

    // ------------------------------------------------- نتيجة غير معروفة

    /** @dataProvider unknownAnswers */
    public function test_any_unclear_answer_is_unknown_and_the_retry_is_the_same_request(int|string $answer): void
    {
        $this->when('POST', '/bookings', fn () => match ($answer) {
            'timeout' => $this->timeout(),
            'html' => \Illuminate\Support\Facades\Http::response('<html>ok</html>', 200),
            'conflict' => $this->error(409, 'conflict_retry', [], ['Retry-After' => '5']),
            default => $this->error($answer, 'x'),
        });
        $this->book()->assertOk()->assertJsonPath('state', 'unknown');

        // بعد ثانية الانتظار التي يفرضها 429 نفسه.
        $this->travel(2)->seconds();

        // حجز جديد لنفس العميل ممنوع حتى تُعرف النتيجة، من أي موظف.
        $this->book(['start_at' => '2026-12-04T17:00:00+03:00'])->assertJsonPath('state', 'attempt_open');
        $this->assertCount(1, $this->sent());

        // الصفحة أُعيد فتحها: المحاولة ظاهرة.
        $this->file()->assertJsonPath('open_attempt.status', 'unknown')->assertJsonPath('open_attempt.can_retry', true);

        $this->override = null;
        $this->clients = [];   // حتى لو لم يعد العميل يُقرأ، الإعادة لا تقرؤه.
        $this->travel(31)->seconds();
        $this->retry()->assertJsonPath('state', 'booked');

        [$first, $second] = $this->sent();
        $this->assertSame($first->body(), $second->body());
        $this->assertSame($first->header('Idempotency-Key'), $second->header('Idempotency-Key'));
        $this->clients = [$this->lumoraClient()];
        $this->file()->assertJsonPath('open_attempt', null);
    }

    public static function unknownAnswers(): array
    {
        return ['timeout' => ['timeout'], '500' => [500], '502' => [502], '429' => [429], 'conflict_retry' => ['conflict'], 'html page' => ['html']];
    }

    /** الـ worker وقع بعد الحفظ وقبل الرد: تُعامَل كنتيجة غير معروفة. */
    public function test_a_worker_that_died_mid_request_leaves_an_attempt_that_can_be_retried(): void
    {
        $this->book();
        LumoraBookingAttempt::sole()->update(['status' => 'sending', 'sent_at' => now(), 'open_key' => $this->openKey()]);

        $this->retry()->assertJsonPath('state', 'sending');
        $this->travel(61)->seconds();
        $this->retry()->assertJsonPath('state', 'booked');
        $this->assertCount(2, $this->sent());
    }

    /** رفض الصلاحية عند الإعادة لا يقول شيئاً عن المحاولة الأولى. */
    public function test_a_retry_refused_for_access_stays_unknown(): void
    {
        $this->unknown();
        foreach ([[401, 'invalid_token'], [403, 'feature_unavailable'], [404, 'branch_not_found'], [422, 'idempotency_key_reused']] as [$status, $code]) {
            LumoraConnection::query()->update(['status' => 'active']);
            $this->when('POST', '/bookings', fn () => $this->error($status, $code));
            $this->retry()->assertJsonPath('state', 'unknown');
            $this->assertSame('unknown', LumoraBookingAttempt::sole()->status);
        }
    }

    public function test_a_retry_that_finds_the_slot_taken_is_a_clear_no(): void
    {
        $this->unknown();
        $this->when('POST', '/bookings', fn () => $this->error(409, 'slot_unavailable'));
        $this->retry()->assertJsonPath('state', 'slot_taken');
        $this->assertNull(LumoraBookingAttempt::sole()->open_key);
    }

    public function test_after_24_hours_it_is_not_sent_again_and_can_be_closed(): void
    {
        $this->unknown();
        $this->as($this->owner)->postJson($this->closeUrl())->assertJsonPath('state', 'retry_first');

        $this->travel(24)->hours();
        $this->file()->assertJsonPath('open_attempt.can_retry', false);
        $this->retry()->assertJsonPath('state', 'expired');
        $this->assertCount(1, $this->sent());

        $this->as($this->owner)->postJson($this->closeUrl())->assertJsonPath('state', 'closed');
        $this->override = null;
        $this->book(['start_at' => '2026-12-05T17:00:00+03:00'])->assertJsonPath('state', 'booked');
    }

    /** المفتاح خاص بالتطبيق: ربط تطبيق آخر يعني أن الإعادة قد تكرّر الحجز. */
    public function test_another_lumora_app_never_resends_the_old_attempt(): void
    {
        $this->unknown();
        LumoraConnection::first()->update(['app_id' => 'app-2', 'version' => 2]);
        $this->retry()->assertJsonPath('state', 'expired');
        $this->assertCount(1, $this->sent());
    }

    public function test_changing_the_number_before_the_retry_does_not_change_the_request(): void
    {
        $this->unknown();
        $this->contact->forceFill(['phone' => '+966500000077'])->saveQuietly();
        $this->override = null;
        $this->retry()->assertJsonPath('state', 'booked');
        $this->assertSame($this->sent()[0]->body(), $this->sent()[1]->body());
    }

    public function test_a_double_click_books_once_and_shows_the_same_answer(): void
    {
        $key = (string) Str::uuid();
        $this->book(['form_key' => $key])->assertJsonPath('state', 'booked');
        $this->book(['form_key' => $key])->assertJsonPath('state', 'booked')->assertJsonPath('booking.reference', 'LUM-2026-000001');
        $this->assertCount(1, $this->sent());
    }

    /** موظفتان في اللحظة نفسها: الثانية تصل والأولى ما زالت تُرسَل. */
    public function test_two_employees_at_the_same_moment_book_once(): void
    {
        $second = null;
        $this->when('POST', '/bookings', function () use (&$second) {
            $this->override = null;
            $second = LumoraBookingAttempt::sole();
            try {
                LumoraBookingAttempt::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'form_key' => 'other',
                    'contact_id' => $this->contact->id, 'user_id' => $this->owner->id, 'app_id' => 'app-1', 'branch_id' => self::BRANCH,
                    'customer_id' => self::CUSTOMER, 'idempotency_key' => 'k2', 'body' => '{}', 'status' => 'sending', 'open_key' => $second->open_key, 'sent_at' => now()]);
                $this->fail('محاولتان مفتوحتان للعميل نفسه');
            } catch (\Illuminate\Database\QueryException) {
            }

            return null;
        });
        $this->book()->assertJsonPath('state', 'booked');
        $this->assertNotNull($second);
    }

    public function test_the_secret_changed_before_booking_sends_nothing(): void
    {
        LumoraConnection::first()->update(['client_secret' => 'old']);
        $this->book()->assertJsonPath('state', 'reconnect');
        $this->assertSame(0, LumoraBookingAttempt::count());
    }

    /** الرمز انتهى بين القراءة والحجز: 401 رفضٌ قاطع، فيُجدَّد ويُرسل مرّة. */
    public function test_an_expired_token_at_booking_time_is_renewed(): void
    {
        $first = true;
        $this->when('POST', '/bookings', function () use (&$first) {
            $was = $first;
            $first = false;

            return $was ? $this->error(401, 'invalid_token') : null;
        });
        $this->book()->assertJsonPath('state', 'booked');
        $this->assertSame($this->sent()[0]->header('Idempotency-Key'), $this->sent()[1]->header('Idempotency-Key'));
    }

    /** ردّ الطلب الأول وصل بعد أن حسمت الإعادةُ المحاولة: لا يعيدها إلى «غير معروف». */
    public function test_a_late_answer_does_not_reopen_a_settled_attempt(): void
    {
        $this->when('POST', '/bookings', function () {
            LumoraBookingAttempt::sole()->update(['status' => 'booked', 'open_key' => null, 'reference' => 'LUM-9', 'result' => ['id' => 'x', 'reference' => 'LUM-9']]);
            $this->timeout();
        });
        $this->book()->assertJsonPath('state', 'booked')->assertJsonPath('booking.reference', 'LUM-9');
        $this->assertSame('booked', LumoraBookingAttempt::sole()->status);
    }

    /** موظفتان في اللحظة نفسها عبر المسار الحقيقي: محاولة الأولى حُفظت بعد فحص الثانية. */
    public function test_the_second_employee_is_told_an_attempt_is_open(): void
    {
        $this->when('GET', '/bookings', function () {
            LumoraBookingAttempt::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'form_key' => 'first',
                'contact_id' => $this->contact->id, 'user_id' => $this->owner->id, 'app_id' => 'app-1', 'branch_id' => self::BRANCH,
                'customer_id' => self::CUSTOMER, 'idempotency_key' => 'k1', 'body' => '{}', 'status' => 'sending', 'open_key' => $this->openKey(), 'sent_at' => now()]);

            return null;
        });
        $this->book()->assertJsonPath('state', 'attempt_open')->assertJsonPath('open_attempt.status', 'sending');
        $this->assertSame([], $this->sent());
    }

    public function test_an_inactive_employee_is_never_chosen(): void
    {
        $this->employees[0]['is_active'] = false;
        $this->times[0]['employee_ids'] = [self::EMPLOYEE, self::EMPLOYEE_2];
        $this->book(['employee' => null])->assertJsonPath('state', 'booked');
        $this->assertSame(self::EMPLOYEE_2, json_decode($this->sent()[0]->body(), true)['employee_id']);
        $this->book(['start_at' => '2026-12-04T17:00:00+03:00'])->assertUnprocessable();
    }

    public function test_a_retry_waits_for_the_time_lumora_asked(): void
    {
        $this->when('POST', '/bookings', fn () => $this->error(429, 'rate_limited', [], ['Retry-After' => '45']));
        $this->book()->assertJsonPath('state', 'unknown');
        $this->override = null;
        $this->retry()->assertJsonPath('state', 'busy');
        $this->assertCount(1, $this->sent());
        $this->travel(46)->seconds();
        $this->retry()->assertJsonPath('state', 'booked');
    }

    public function test_the_request_text_is_not_kept_after_the_answer_is_known(): void
    {
        $this->book();
        $this->assertSame('', LumoraBookingAttempt::sole()->body);
    }

    // ------------------------------------------------- من يحجز

    public function test_an_agent_with_the_conversation_can_book_and_it_is_logged(): void
    {
        $this->planAddons(['Lumora' => true], ['activity_log' => true]);
        (new \ReflectionProperty(\App\Services\ActivityLogger::class, 'featureCache'))->setValue(null, []);
        $agent = $this->member('agent');
        $this->book([], $agent)->assertJsonPath('state', 'booked');
        $log = ActivityLog::where('event', 'lumora_booking_created')->sole();
        $this->assertSame($agent->id, (int) $log->user_id);
        $this->assertStringNotContainsString('500000001', json_encode($log->toArray()));
    }

    public function test_an_agent_without_the_conversation_cannot_book_retry_or_close(): void
    {
        $this->unknown();
        $this->settings(['tickets' => ['active' => true, 'allow_agents_to_view_all_chats' => false]]);
        ChatTicket::create(['contact_id' => $this->contact->id, 'assigned_to' => $this->owner->id, 'status' => 'open', 'is_latest' => true]);
        $agent = $this->member('agent');
        $this->book([], $agent)->assertForbidden();
        $this->retry($agent)->assertForbidden();
        $this->as($agent)->postJson($this->closeUrl())->assertForbidden();
        $this->assertCount(1, $this->sent());
    }

    public function test_an_attempt_of_another_contact_or_organization_is_not_found(): void
    {
        $this->unknown();
        $attempt = LumoraBookingAttempt::sole();
        $other = Contact::create(['uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'first_name' => 'هدى', 'phone' => '+966500000002', 'created_by' => $this->owner->id]);
        $this->inbound('مرحبا', $other);
        $this->as($this->owner)->postJson("/chats/{$other->uuid}/lumora/bookings/{$attempt->uuid}/retry")->assertNotFound();

        $attempt->update(['organization_id' => $this->makeOrganization(User::factory()->create(['role' => 'user']))->id]);
        $this->retry()->assertNotFound();
    }

    public function test_without_the_booking_permission_nothing_is_sent(): void
    {
        LumoraConnection::first()->update(['scopes' => ['branches:read', 'clients:read', 'bookings:read']]);
        $this->book()->assertJsonPath('state', 'missing_scope');
        $this->as($this->owner)->getJson($this->url('booking-options?branch=' . self::BRANCH))->assertJsonPath('state', 'missing_scope');
        $this->assertSame([], $this->sent());
    }

    public function test_a_number_that_never_wrote_or_is_not_in_lumora_cannot_be_booked(): void
    {
        $this->clients = [];
        $this->book()->assertJsonPath('state', 'not_found');
        \App\Models\Chat::query()->delete();
        $this->book()->assertJsonPath('state', 'no_message');
        $this->assertSame([], $this->sent());
    }

    public function test_the_addon_switched_off_stops_booking(): void
    {
        $this->planAddons([]);
        $this->book()->assertNotFound();
    }

    private function unknown(): void
    {
        $this->when('POST', '/bookings', fn () => $this->timeout());
        $this->book()->assertJsonPath('state', 'unknown');
    }

    private function openKey(): string
    {
        return $this->organization->id . ':' . self::BRANCH . ':' . self::CUSTOMER;
    }

    private function closeUrl(): string
    {
        return $this->url('bookings/' . LumoraBookingAttempt::latest('id')->first()->uuid . '/close');
    }
}

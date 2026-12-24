<?php

namespace Tests\Feature\Salla;

use App\Jobs\HandleSallaButtonTap;
use App\Models\AutoReply;
use App\Models\Chat;
use App\Models\ChatTicketLog;
use App\Models\Contact;
use App\Models\SallaAutomationRun;
use App\Models\SallaConnection;
use App\Models\SubscriptionPlan;
use App\Services\Salla\SallaTemplateButton;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** سارة تضغط «تأكيد» أو «إلغاء» في رسالة طلب الدفع عند الاستلام. */
class SallaButtonTest extends SallaTestCase
{
    private SallaAutomationRun $run;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connect();
        $this->rule('cod_confirm');
        $this->deliverOrder('under_review');
        $this->runDue();
        $this->run = SallaAutomationRun::sole();
        $this->assertSame('sent', $this->run->status);
        $this->owner->update(['language' => 'ar']);
        $this->travel(1)->minutes();
    }

    private function confirm(string $from = '966500000001'): void
    {
        $this->tap(SallaTemplateButton::payload($this->run->uuid, 0), 'تأكيد', $from);
    }

    private function cancel(): void
    {
        $this->tap(SallaTemplateButton::payload($this->run->uuid, 1), 'إلغاء');
    }

    /** @return list<string> ما وصل العميل نصاً بعد القالب. */
    private function replies(): array
    {
        return array_values(array_map(fn ($m) => $m['text']['body'], array_filter($this->sentMessages(), fn ($m) => $m['type'] === 'text')));
    }

    /** @return list<string> */
    private function lines(): array
    {
        return ChatTicketLog::where('contact_id', $this->contact->id)->where('description', 'like', '%سلة%')->orderBy('id')->pluck('description')->all();
    }

    private function orderSlug(): string
    {
        return $this->orders[self::ORDER]['status']['slug'];
    }

    public function test_the_message_carries_the_two_buttons(): void
    {
        $buttons = collect($this->templatesSent()[0]['template']['components'])->where('type', 'button')->values();

        $this->assertSame([[0, SallaTemplateButton::payload($this->run->uuid, 0)], [1, SallaTemplateButton::payload($this->run->uuid, 1)]],
            $buttons->map(fn ($b) => [$b['index'], $b['parameters'][0]['payload']])->all());
    }

    public function test_confirm_moves_the_order_and_tells_both_sides(): void
    {
        $this->confirm();

        $this->assertSame('in_progress', $this->orderSlug());
        $sent = $this->sallaCalls('POST', '/orders/' . self::ORDER . '/status')[0]->data();
        $this->assertSame(['in_progress', false], [$sent['slug'], $sent['send_status_sms']]);
        $this->assertSame(['سلة: العميل أكد الطلب 308126728، والطلب الآن قيد التنفيذ.'], $this->lines());
        $this->assertSame(['تم تأكيد طلبك رقم 308126728، شكراً لك.'], $this->replies());
        $this->assertNotNull($this->run->fresh()->confirmed_at);
    }

    public function test_cancel_changes_nothing_in_salla(): void
    {
        $this->cancel();
        $this->cancel();

        $this->assertSame('under_review', $this->orderSlug());
        $this->assertSame([], $this->sallaCalls('POST', '/orders/'));
        $this->assertCount(1, $this->lines());
        $this->assertStringContainsString('طلب إلغاء الطلب 308126728', $this->lines()[0]);
        $this->assertSame(['وصلنا طلبك بإلغاء الطلب رقم 308126728، وسيتواصل معك فريقنا.'], $this->replies());
    }

    public function test_two_taps_confirm_once(): void
    {
        $this->confirm();
        $this->confirm();

        $this->assertCount(1, $this->sallaCalls('POST', '/orders/'));
        $this->assertCount(1, $this->lines());
        $this->assertCount(1, $this->replies());
    }

    public function test_cancel_then_confirm_confirms_and_confirm_then_cancel_only_tells_the_agent(): void
    {
        $this->cancel();
        $this->confirm();
        $this->assertSame('in_progress', $this->orderSlug());
        $this->assertCount(2, $this->lines());

        $this->cancel();
        $this->assertSame('in_progress', $this->orderSlug());
        $this->assertCount(3, $this->lines());
        $this->assertCount(1, $this->sallaCalls('POST', '/orders/'));
    }

    public function test_an_order_that_already_moved_is_not_touched(): void
    {
        $this->orders[self::ORDER] = $this->order('shipped');
        $this->confirm();

        $this->assertSame([], $this->sallaCalls('POST', '/orders/'));
        $this->assertSame(['سلة: العميل أكد الطلب 308126728، لكن حالته «تم الشحن» فلم نغيّرها.'], $this->lines());
        $this->assertSame(['وصلنا ردك على الطلب رقم 308126728، وسيتواصل معك فريقنا.'], $this->replies());
    }

    public function test_salla_refusing_or_being_down_is_told_to_the_agent_only(): void
    {
        foreach ([fn ($r) => $r->method() === 'POST' ? Http::response(['success' => false], 422) : null, fn () => throw new ConnectionException('timeout')] as $i => $answer) {
            $this->override = $answer;
            $this->confirm();
            $this->assertCount($i + 1, $this->lines());
            $this->assertStringContainsString('تعذّر تغيير الطلب', $this->lines()[$i]);
            $this->assertStringNotContainsString('تم تأكيد', implode($this->replies()));
        }
        $this->assertNull($this->run->fresh()->confirmed_at);

        // عادت سلة، وضغطت سارة من جديد.
        $this->override = null;
        $this->confirm();
        $this->assertSame('in_progress', $this->orderSlug());
    }

    /** سلة نفّذت التغيير ولم يصلنا الرد: الإعادة تعرف أنه تغييرنا. */
    public function test_a_lost_answer_counts_as_confirmed(): void
    {
        $lost = true;
        $this->override = function ($r) use (&$lost) {
            if ($r->method() === 'POST' && $lost) {
                $lost = false;
                $this->orders[self::ORDER]['status'] = $this->orderStatus('in_progress');
                throw new ConnectionException('timeout');
            }

            return null;
        };
        $this->confirm();

        $this->assertStringContainsString('والطلب الآن قيد التنفيذ', $this->lines()[0]);
        $this->assertSame(['تم تأكيد طلبك رقم 308126728، شكراً لك.'], $this->replies());
    }

    /** رسالة إلغاء وصلت والتأكيد ينتظر عودة سلة: آخر ضغطة هي التي تُنفذ. */
    public function test_a_waiting_confirm_does_not_beat_a_later_cancel(): void
    {
        $this->run->update(['last_tap_chat_id' => PHP_INT_MAX]);
        $this->confirm();

        $this->assertSame('under_review', $this->orderSlug());
        $this->assertSame([], $this->lines());
    }

    /** «إلغاء» لم تُنفّذ حتى آخر محاولة: الموظف يقرأ «طلب إلغاء» لا «أكد». */
    public function test_a_cancel_that_kept_failing_is_still_told_as_a_cancel(): void
    {
        $lock = Cache::lock("salla_tap_{$this->organization->id}_" . self::ORDER, 600);
        $lock->get();
        $this->cancel();

        $this->assertCount(1, $this->lines());
        $this->assertStringContainsString('طلب إلغاء الطلب 308126728', $this->lines()[0]);
        $this->assertSame(['وصلنا طلبك بإلغاء الطلب رقم 308126728، وسيتواصل معك فريقنا.'], $this->replies());
    }

    /** تعذّر حفظ سطر الموظف مرة: الإعادة تكتبه ولا تظن أن الضغطة نُفّذت. */
    public function test_a_line_that_was_not_saved_is_written_by_the_retry(): void
    {
        $fail = true;
        \DB::listen(function ($query) use (&$fail) {
            if ($fail && str_contains($query->sql, 'insert into `chat_ticket_logs`') && str_contains(json_encode($query->bindings, JSON_UNESCAPED_UNICODE), 'سلة')) {
                $fail = false;
                throw new \RuntimeException('db');
            }
        });

        $this->cancel();
        $this->assertCount(1, $this->lines());

        $fail = true;
        $this->confirm();
        $this->assertCount(2, $this->lines());
        $this->assertStringContainsString('والطلب الآن قيد التنفيذ', $this->lines()[1]);
        $this->assertCount(1, $this->sallaCalls('POST', '/orders/'));
        $this->assertCount(2, $this->replies());
    }

    public function test_a_tap_from_another_contact_does_nothing(): void
    {
        $this->confirm('966599999999');

        $this->assertSame('under_review', $this->orderSlug());
        $this->assertSame([], $this->replies());
    }

    /** زر رسالة قديمة بعد أن انتقل المتجر لمنشأة أخرى. */
    public function test_an_old_button_does_not_change_an_order_of_a_moved_store(): void
    {
        SallaConnection::query()->update(['organization_id' => $this->otherOrganization()->id]);
        $this->confirm();

        $this->assertSame([], $this->sallaCalls('POST', '/orders/'));
        $this->assertStringContainsString('تعذّر تغيير الطلب', $this->lines()[0]);
    }

    /** تعديل القاعدة أو حذفها بعد الإرسال لا يغيّر معنى زر وصل. */
    public function test_the_buttons_keep_the_meaning_they_were_sent_with(): void
    {
        \App\Models\SallaAutomation::query()->update(['buttons' => json_encode(['تأكيد' => 'cancel', 'إلغاء' => 'confirm'])]);
        \App\Models\SallaAutomation::query()->first()->delete();
        $this->confirm();

        $this->assertSame('in_progress', $this->orderSlug());
    }

    public function test_a_reached_message_limit_stops_the_reply_and_not_the_order(): void
    {
        $plan = SubscriptionPlan::find(\App\Models\Subscription::where('organization_id', $this->organization->id)->value('plan_id'));
        $plan->update(['metadata' => json_encode(['message_limit' => 0] + json_decode($plan->metadata, true))]);
        Cache::flush();
        \App\Support\RequestLookupCache::forget('subscription:');
        $this->confirm();

        $this->assertSame('in_progress', $this->orderSlug());
        $this->assertCount(1, $this->lines());
        $this->assertSame([], $this->replies());
    }

    public function test_the_in_progress_rule_does_not_repeat_the_confirmation(): void
    {
        $this->rule('in_progress');
        $this->confirm();
        $this->deliverOrder('in_progress');
        $this->runDue();

        $this->assertCount(1, $this->templatesSent());
        $this->assertSame('confirmed_by_button', SallaAutomationRun::where('kind', 'in_progress')->sole()->reason);
    }

    /** الضغطة ليست كلام عميل: لا رد آلي، ولا «خارج ساعات العمل»، والمساعد يقرأ نص الزر. */
    public function test_the_tap_does_not_reach_the_automatic_replies(): void
    {
        AutoReply::create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'أي شيء', 'trigger' => 'mnjz', 'match_criteria' => 'contains',
            'metadata' => json_encode(['type' => 'text', 'data' => ['text' => 'رد آلي']]), 'created_by' => $this->owner->id,
        ]);
        $this->cancel();

        $this->assertStringNotContainsString('رد آلي', implode($this->replies()));
        $tap = Chat::where('type', 'inbound')->latest('id')->first();
        $service = new \Modules\IntelliReply\Services\AIResponseService();
        $last = (fn () => $this->extractLastMessage((int) $tap->organization_id, (int) $tap->contact_id))->call($service);
        $this->assertSame('إلغاء', $last['message']);
    }

    /** قالب سلة ليس رد موظف: لا يُنهي انتظار العميل في تقرير سرعة الرد، ولا يوقف المساعد. */
    public function test_a_rule_message_does_not_count_as_an_answer(): void
    {
        Chat::query()->delete();
        $t = now();
        $row = fn (string $type, int $minute, ?int $user, array $meta = []) => \DB::table('chats')->insert([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'organization_id' => $this->organization->id, 'contact_id' => $this->contact->id, 'type' => $type, 'user_id' => $user,
            'metadata' => json_encode(['type' => 'text', 'text' => ['body' => 'x']] + $meta), 'status' => 'sent', 'created_at' => $t->copy()->addMinutes($minute),
        ]);
        $row('inbound', 0, null);
        $row('outbound', 1, null, ['salla_auto' => true]);
        $row('outbound', 10, $this->owner->id);

        $service = new \App\Services\AgentPerformanceService($this->organization->id);
        $averages = (fn () => $this->firstResponseAverages(\Illuminate\Support\Carbon::parse($t)->subMinute(), \Illuminate\Support\Carbon::parse($t)->addHour()))->call($service);
        $this->assertSame([$this->owner->id => 600], array_map('intval', $averages));
    }

    // ------------------------------------------------- بعد المراجعة الأولى

    /** خطأ قبل أن تبدأ المهمة عملها، والطابور لا يعيدها: ضغطة سارة لا تضيع. */
    public function test_a_tap_whose_job_broke_early_is_still_done(): void
    {
        $fail = true;
        \DB::listen(function ($query) use (&$fail) {
            if ($fail && str_contains($query->sql, 'from `salla_automation_runs` where `uuid`')) {
                $fail = false;
                throw new \RuntimeException('db');
            }
        });
        try {
            $this->confirm();
        } catch (\RuntimeException) {
        }

        $this->assertFalse($fail);
        $this->assertSame('in_progress', $this->orderSlug());
        $this->assertCount(1, $this->lines());
        $this->assertCount(1, $this->replies());
    }

    private function tapChat(): int
    {
        return (int) \DB::table('chats')->insertGetId(['uuid' => (string) \Illuminate\Support\Str::uuid(), 'organization_id' => $this->organization->id, 'contact_id' => $this->contact->id,
            'type' => 'inbound', 'metadata' => json_encode(['type' => 'button']), 'status' => 'received', 'created_at' => now()]);
    }

    /** المهمة قُتلت بعد أن كتبت «يجري التأكيد»: لارافيل ينادي failed. */
    public function test_a_killed_job_is_continued(): void
    {
        $this->run->update(['outcome' => 'confirming']);
        (new HandleSallaButtonTap($this->tapChat(), $this->run->uuid, 0))->failed(new \RuntimeException('killed'));

        $this->assertSame('in_progress', $this->orderSlug());
        $this->assertCount(1, $this->lines());
        $this->assertSame('confirmed', $this->run->fresh()->outcome);
    }

    public function test_a_job_killed_every_time_ends_with_a_line_for_the_agent(): void
    {
        $this->run->update(['outcome' => 'confirming']);
        (new HandleSallaButtonTap($this->tapChat(), $this->run->uuid, 0, 4))->failed(null);

        $this->assertStringContainsString('تعذّر تغيير الطلب', $this->lines()[0]);
        $this->assertSame('not_confirmed', $this->run->fresh()->outcome);
        $this->assertCount(1, $this->replies());
    }

    /** قُتلت بعد أن انتهت، أو بعدها ضغطة أحدث: لا سطر كاذب. */
    public function test_a_job_killed_after_its_work_adds_nothing(): void
    {
        $chat = $this->tapChat();
        $this->run->update(['outcome' => 'confirmed', 'confirmed_at' => now()]);
        (new HandleSallaButtonTap($chat, $this->run->uuid, 0, 4))->failed(null);
        $this->run->update(['outcome' => 'cancel_asked', 'last_tap_chat_id' => $chat + 1]);
        (new HandleSallaButtonTap($chat, $this->run->uuid, 0, 4))->failed(null);
        (new HandleSallaButtonTap(0, 'nothing', 0, 4))->failed(null);

        $this->assertSame([], $this->lines());
        $this->assertSame('cancel_asked', $this->run->fresh()->outcome);
    }

    /** سارة دفعت بالبطاقة بعد الرسالة، والطلب ما زال ينتظر المراجعة. */
    public function test_an_order_paid_another_way_is_not_moved(): void
    {
        $this->orders[self::ORDER] = $this->order('under_review', ['payment_method' => 'mada']);
        $this->confirm();

        $this->assertSame('under_review', $this->orderSlug());
        $this->assertSame([], $this->sallaCalls('POST', '/orders/'));
        $this->assertSame(['سلة: العميل أكد الطلب 308126728، لكن طريقة الدفع لم تعد «الدفع عند الاستلام» فلم نغيّره.'], $this->lines());
        $this->assertSame(['وصلنا ردك على الطلب رقم 308126728، وسيتواصل معك فريقنا.'], $this->replies());
    }

    /** الموظف حذف سارة بعد الرسالة، ثم ضغطت: جهة اتصال جديدة بالرقم نفسه. */
    public function test_a_tap_from_the_same_phone_in_a_new_contact_counts(): void
    {
        $this->run->update(['contact_id' => 999999]);
        $this->confirm();
        $this->assertSame('in_progress', $this->orderSlug());
        $this->assertCount(1, $this->lines());
    }

    public function test_the_same_phone_in_another_organization_does_nothing(): void
    {
        $this->run->update(['organization_id' => $this->otherOrganization()->id]);
        $this->confirm();
        $this->assertSame('under_review', $this->orderSlug());
    }

    /** رسالتا تأكيد لطلب واحد: سلة واقعة عند «تأكيد»، ثم «إلغاء» في الثانية. */
    public function test_a_waiting_confirm_does_not_beat_a_later_cancel_on_another_message(): void
    {
        $second = SallaAutomationRun::create(['automation_id' => $this->rule('cod_confirm')->id] + collect($this->run->getAttributes())->except(['id', 'uuid', 'buttons', 'created_at', 'updated_at'])->all() + ['buttons' => $this->run->buttons]);
        $first = $this->tapChat();
        $later = $this->tapChat();
        (new HandleSallaButtonTap($later, $second->uuid, 1))->handle();
        (new HandleSallaButtonTap($first, $this->run->uuid, 0, 1))->handle();
        (new HandleSallaButtonTap($first, $this->run->uuid, 0, 4))->failed(null);

        $this->assertSame('under_review', $this->orderSlug());
        $this->assertCount(1, $this->lines());
        $this->assertStringContainsString('طلب إلغاء', $this->lines()[0]);

        // ضغطة أحدث على الأولى تُنفّذ، ورسالة طلب آخر لا شأن لها.
        $second->update(['object_id' => 9, 'last_tap_chat_id' => PHP_INT_MAX]);
        $this->run->update(['last_tap_chat_id' => null]);
        (new HandleSallaButtonTap($this->tapChat(), $this->run->uuid, 0))->handle();
        $this->assertSame('in_progress', $this->orderSlug());
    }

    /** رسالتان للطلب نفسه: «إلغاء» في الثانية، ثم «تأكيد» في الأولى، ثم «إلغاء» في الثانية. */
    public function test_the_last_tap_is_told_even_when_that_message_had_the_same_answer_before(): void
    {
        $second = SallaAutomationRun::create(['automation_id' => $this->rule('cod_confirm')->id] + collect($this->run->getAttributes())->except(['id', 'uuid', 'buttons', 'created_at', 'updated_at'])->all() + ['buttons' => $this->run->buttons]);
        $otherOrder = SallaAutomationRun::create(['object_id' => 9, 'outcome' => 'cancel_asked'] + collect($second->getAttributes())->except(['id', 'uuid', 'buttons', 'created_at', 'updated_at'])->all());
        foreach ([[$second, 1], [$this->run, 0], [$second, 1], [$second, 1]] as [$message, $button]) {
            (new HandleSallaButtonTap($this->tapChat(), $message->uuid, $button))->handle();
        }

        // الضغطة الرابعة تكرار للثالثة: لا سطر لها.
        $this->assertCount(3, $this->lines());
        $this->assertStringContainsString('طلب إلغاء', $this->lines()[2]);
        $this->assertCount(3, $this->replies());
        $this->assertSame('cancel_asked', $otherOrder->fresh()->outcome);
        $this->assertCount(1, $this->sallaCalls('POST', '/orders/'));
    }

    /** آخر محاولة لضغطة قديمة، وضغطة أحدث وصلت في اللحظة نفسها: لا سطر «تعذّر» كاذب. */
    public function test_the_last_try_of_an_old_tap_is_silent_when_a_newer_tap_arrived(): void
    {
        Cache::lock("salla_tap_{$this->organization->id}_" . self::ORDER, 600)->get();
        $newer = true;
        \DB::listen(function ($query) use (&$newer) {
            if ($newer && str_starts_with($query->sql, 'update `salla_automation_runs` set `last_tap_chat_id`')) {
                $newer = false;
                \DB::table('salla_automation_runs')->update(['last_tap_chat_id' => PHP_INT_MAX]);
            }
        });
        (new HandleSallaButtonTap($this->tapChat(), $this->run->uuid, 0, 4))->handle();

        $this->assertFalse($newer);
        $this->assertSame([], $this->lines());
        $this->assertSame([], $this->replies());
        $this->assertNull($this->run->fresh()->outcome);
    }
}

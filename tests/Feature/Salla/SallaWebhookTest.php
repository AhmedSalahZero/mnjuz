<?php

namespace Tests\Feature\Salla;

use App\Jobs\ProcessSallaEvent;
use App\Models\SallaAutomationRun;
use App\Models\SallaWebhookEvent;
use Illuminate\Support\Facades\Queue;

/** باب الأحداث: مفتاح سري واحد في هيدر Authorization. */
class SallaWebhookTest extends SallaTestCase
{
    public function test_a_wrong_or_missing_or_empty_secret_is_refused(): void
    {
        $this->connect();
        $order = $this->order();
        $this->deliver('order.created', $order, [], 'wrong')->assertStatus(401);
        $this->deliver('order.created', $order, [], null)->assertStatus(401);

        // المفتاح غير مضبوط عندنا: هيدر فارغ لا يساويه.
        config(['services.salla.webhook_secret' => '']);
        $this->deliver('order.created', $order, [], '')->assertStatus(401);
        config(['services.salla.webhook_secret' => null]);
        $this->deliver('order.created', $order, [], null)->assertStatus(401);

        $this->assertSame(0, SallaWebhookEvent::count());
    }

    public function test_a_repeated_event_is_stored_once(): void
    {
        $this->connect();
        $this->rule('new_order');
        $this->deliverOrder('under_review')->assertOk();
        $this->deliverOrder('under_review')->assertOk();

        $this->assertSame(1, SallaWebhookEvent::count());
        $this->assertSame(1, SallaAutomationRun::count());
        $this->assertStringNotContainsString('سارة', (string) \DB::table('salla_webhook_events')->value('payload'));
    }

    public function test_an_event_of_an_unlinked_store_or_a_closed_addon_is_accepted_and_ignored(): void
    {
        $this->deliverOrder('under_review')->assertOk();
        $this->connect(['organization_id' => null]);
        $this->deliverOrder('under_review')->assertOk();
        \App\Models\SallaConnection::query()->update(['organization_id' => $this->organization->id]);
        $this->planAddons([]);
        $this->deliverOrder('under_review')->assertOk();

        $this->assertSame(0, SallaWebhookEvent::count());
    }

    public function test_broken_bodies_are_refused(): void
    {
        $send = fn (string $raw) => $this->call('POST', '/webhook/salla', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => self::SECRET], $raw);
        $send('{not json')->assertStatus(400);
        $send('{"event":"order.created"}')->assertStatus(400);
        $send(json_encode(['event' => 'order.created', 'merchant' => 1, 'data' => str_repeat('a', 1024 * 1024)]))->assertStatus(413);
        // حدث لا نستخدمه: مقبول.
        $this->connect();
        $this->deliver('product.updated', ['id' => 1])->assertOk();
        $this->assertSame(0, SallaWebhookEvent::count());
    }

    public function test_a_failed_event_is_tried_again_and_the_stuck_ones_are_sent_again(): void
    {
        $this->connect();
        Queue::fake();
        $this->deliverOrder('under_review')->assertOk();
        Queue::assertPushedOn('default', ProcessSallaEvent::class);
        $event = SallaWebhookEvent::sole();

        // العامل توقف وسط المعالجة.
        $event->update(['status' => 'processing']);
        $this->travel(11)->minutes();
        $this->artisan('salla:events')->assertSuccessful();
        $this->assertSame(['pending', 1], [$event->fresh()->status, $event->fresh()->attempts]);
        Queue::assertPushed(ProcessSallaEvent::class, 2);

        // محتوى الحدث بعد 7 أيام، والصف بعد 30.
        $this->travel(8)->days();
        $this->artisan('salla:events');
        $this->assertNull($event->fresh()->payload);
        $this->travel(23)->days();
        $this->artisan('salla:events');
        $this->assertSame(0, SallaWebhookEvent::count());
    }

    /** خطأ عندنا وقت المعالجة: يعاد، ثم يُكتب «فشل» ولا يضيع بصمت. */
    public function test_an_error_while_processing_is_retried_then_marked_failed(): void
    {
        $this->connect();
        Queue::fake();
        $this->deliverOrder('under_review');
        $event = SallaWebhookEvent::sole();
        $this->mock(\App\Services\Salla\SallaEvents::class)->shouldReceive('process')->andThrow(new \RuntimeException('db'));

        (new ProcessSallaEvent($event->id))->handle();
        $this->assertSame(['pending', 1], [$event->fresh()->status, $event->fresh()->attempts]);
        $this->assertNotNull($event->fresh()->next_attempt_at);
        for ($i = 0; $i < 5; $i++) {
            (new ProcessSallaEvent($event->id))->handle();
        }
        $this->assertSame(['failed', 6], [$event->fresh()->status, $event->fresh()->attempts]);
    }
}

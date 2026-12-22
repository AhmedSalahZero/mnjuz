<?php

namespace Tests\Feature\Channels;

use App\Events\NewChatEvent;
use App\Jobs\ProcessChannelMediaDownloadJob;
use App\Models\ChannelAccount;
use App\Models\Chat;
use App\Models\ChatLog;
use App\Models\ChatTicket;
use App\Models\Contact;
use App\Models\Setting;
use App\Services\Messaging\Channel;
use App\Services\Messaging\ContactResolver;
use App\Services\Messaging\InboundMessageRecorder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\ConversationCycle\ConversationCycleTestCase;

/**
 * اسم مرسل إنستغرام وماسنجر وصورته.
 *
 * ميتا لا تضع الاسم في الـ webhook، فيطلبه منجز من Graph عند أول رسالة
 * من جهة اتصال بلا اسم، ويحفظ نسخة من الصورة لأن رابط ميتا ينتهي بعد أيام.
 * كل اختبار يمرّ بالمسار الحقيقي: POST /webhook/channel/{channel} موقَّعاً.
 */
class MetaSenderProfileTest extends ConversationCycleTestCase
{
    private const META_SECRET = 'meta-app-secret';
    private const PAGE_TOKEN = 'secret-page-token';
    private const IG_ACCOUNT = '2020202020';
    private const IG_SENDER = 'IGSID-888';
    private const PAGE_ACCOUNT = '1010101010';
    private const PAGE_SENDER = 'PSID-777';
    private const PICTURE = 'https://scontent.cdninstagram.com/v/pic.jpg?oe=abc';

    private ChannelAccount $instagram;
    private ChannelAccount $messenger;

    /** @var array<int, array{level: string, message: string, context: array}> */
    private array $logs = [];

    /** ما تردّ به ميتا على طلب الملف، لكل معرّف مرسل. */
    private array $profiles = [];

    /** ما يردّ به خادم صور ميتا. */
    private mixed $picture = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.meta.app_secret' => self::META_SECRET]);
        Setting::updateOrCreate(['key' => 'storage_system'], ['value' => 'local']);
        Storage::fake('local');

        $this->instagram = $this->account(Channel::INSTAGRAM, self::IG_ACCOUNT);
        $this->messenger = $this->account(Channel::MESSENGER, self::PAGE_ACCOUNT);

        $this->profiles = [
            self::IG_SENDER => Http::response(['name' => 'Ahmed Ali', 'username' => 'ahmed.ali', 'profile_pic' => self::PICTURE, 'id' => self::IG_SENDER], 200),
            self::PAGE_SENDER => Http::response(['first_name' => 'Sara', 'last_name' => 'Hassan', 'profile_pic' => self::PICTURE, 'id' => self::PAGE_SENDER], 200),
        ];

        $this->picture = Http::response("\xFF\xD8\xFFjpeg-bytes", 200, ['Content-Type' => 'image/jpeg']);

        Http::fake([
            'graph.facebook.com/*' => function (HttpRequest $request) {
                foreach ($this->profiles as $sender => $response) {
                    if (str_contains($request->url(), '/' . $sender)) {
                        return value($response, $request);
                    }
                }

                return Http::response(['message_id' => 'm_out'], 200);
            },
            'scontent.cdninstagram.com/*' => fn () => value($this->picture),
        ]);

        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            $this->logs[] = ['level' => $event->level, 'message' => $event->message, 'context' => $event->context];
        });
    }

    public function test_a_new_instagram_sender_gets_a_name_and_a_stored_picture(): void
    {
        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'السلام عليكم')->assertOk();

        $contact = $this->contact(Channel::INSTAGRAM, self::IG_SENDER);
        $this->assertSame('Ahmed', $contact->first_name);
        $this->assertSame('Ali', $contact->last_name);
        $this->assertSame('ahmed.ali', json_decode($contact->metadata, true)['channel_username']);

        $this->assertNotNull($contact->avatar);
        $this->assertStringNotContainsString('cdninstagram', $contact->avatar);
        $this->assertStringStartsWith(rtrim(config('app.url'), '/') . '/media/public/', $contact->avatar);
        Storage::disk('local')->assertExists('public/' . basename($contact->avatar));

        // الطلب على v26، والتوكن في الترويسة لا في الرابط.
        $lookup = $this->profileRequests(self::IG_SENDER);
        $this->assertCount(1, $lookup);
        $this->assertStringStartsWith('https://graph.facebook.com/v26.0/' . self::IG_SENDER . '?', $lookup[0]->url());
        $this->assertStringContainsString('fields=name%2Cusername%2Cprofile_pic', $lookup[0]->url());
        $this->assertStringNotContainsString('access_token', $lookup[0]->url());
        $this->assertSame(['Bearer ' . self::PAGE_TOKEN], $lookup[0]->header('Authorization'));

        // والرسالة نفسها وصلت كالعادة.
        $this->assertSame(1, Chat::where('contact_id', $contact->id)->where('type', 'inbound')->count());
    }

    public function test_an_existing_contact_without_a_name_is_filled_on_its_next_message(): void
    {
        $contact = $this->existingContact(Channel::INSTAGRAM, self::IG_SENDER, null);

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'Order number is: 123456')->assertOk();

        $this->assertSame('Ahmed', $contact->fresh()->first_name);
        $this->assertNotNull($contact->fresh()->avatar);
    }

    public function test_a_name_set_by_staff_is_kept_and_meta_is_not_asked(): void
    {
        $contact = $this->existingContact(Channel::INSTAGRAM, self::IG_SENDER, 'عميل مهم');

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'مرحبا')->assertOk();

        $this->assertSame('عميل مهم', $contact->fresh()->first_name);
        $this->assertCount(0, $this->profileRequests(self::IG_SENDER));
    }

    public function test_a_refusal_is_logged_with_metas_error_and_not_retried_on_every_message(): void
    {
        $this->profiles[self::IG_SENDER] = Http::response([
            'error' => ['message' => '(#10) Application does not have permission for this action', 'type' => 'OAuthException', 'code' => 10],
        ], 400);

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'أول رسالة')->assertOk();
        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'تاني رسالة')->assertOk();

        $contact = $this->contact(Channel::INSTAGRAM, self::IG_SENDER);
        $this->assertEmpty($contact->first_name);
        $this->assertSame(2, Chat::where('contact_id', $contact->id)->where('type', 'inbound')->count());

        $this->assertCount(1, $this->profileRequests(self::IG_SENDER), 'one lookup per contact while the throttle lasts');

        $warning = collect($this->logs)->firstWhere('message', 'Meta profile fetch failed');
        $this->assertNotNull($warning, 'the refusal is logged');
        $this->assertSame('warning', $warning['level']);
        $this->assertSame(Channel::INSTAGRAM, $warning['context']['channel']);
        $this->assertSame($this->instagram->id, $warning['context']['account_id']);
        $this->assertSame(400, $warning['context']['status']);
        $this->assertSame(10, $warning['context']['code']);
        $this->assertStringContainsString('does not have permission', $warning['context']['error']);
    }

    public function test_after_reconnecting_the_next_message_asks_again_at_once(): void
    {
        $this->profiles[self::IG_SENDER] = Http::response(['error' => ['message' => 'denied', 'code' => 10]], 400);
        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'قبل إعادة الربط')->assertOk();

        // التاجر يعيد الربط بالصلاحية الجديدة: صف الحساب يتحدّث.
        $this->travel(2)->minutes();
        $this->instagram->forceFill(['credentials' => ['access_token' => self::PAGE_TOKEN, 'app_secret' => self::META_SECRET, 'page_id' => '42']])->save();
        $this->profiles[self::IG_SENDER] = Http::response(['name' => 'Ahmed Ali', 'username' => 'ahmed.ali'], 200);

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'بعد إعادة الربط')->assertOk();

        $this->assertCount(2, $this->profileRequests(self::IG_SENDER));
        $this->assertSame('Ahmed', $this->contact(Channel::INSTAGRAM, self::IG_SENDER)->first_name);
    }

    public function test_a_failed_picture_download_keeps_the_name_and_leaves_no_meta_link(): void
    {
        $this->picture = Http::response('gone', 404);

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'السلام عليكم')->assertOk();

        $contact = $this->contact(Channel::INSTAGRAM, self::IG_SENDER);
        $this->assertSame('Ahmed', $contact->first_name);
        $this->assertNull($contact->avatar);
    }

    public function test_a_picture_that_is_not_an_image_is_not_stored(): void
    {
        $this->picture = Http::response('<html>login</html>', 200, ['Content-Type' => 'text/html']);

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'السلام عليكم')->assertOk();

        $contact = $this->contact(Channel::INSTAGRAM, self::IG_SENDER);
        $this->assertSame('Ahmed', $contact->first_name);
        $this->assertNull($contact->avatar);
    }

    public function test_a_connection_failure_never_writes_the_page_token_to_the_log(): void
    {
        $this->profiles[self::IG_SENDER] = function (HttpRequest $request) {
            throw new ConnectionException('cURL error 28: Operation timed out for ' . $request->url());
        };

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'السلام عليكم')->assertOk();

        $this->assertNotNull(collect($this->logs)->firstWhere('message', 'Meta profile fetch failed'));
        $this->assertStringNotContainsString(self::PAGE_TOKEN, json_encode($this->logs));
        $this->assertStringNotContainsString('access_token=', json_encode($this->logs));
        $this->assertNotNull($this->contact(Channel::INSTAGRAM, self::IG_SENDER), 'the message is still recorded');
    }

    public function test_an_existing_metadata_field_survives_the_fill(): void
    {
        $contact = $this->existingContact(Channel::INSTAGRAM, self::IG_SENDER, null, ['source' => 'ad-campaign']);

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'مرحبا')->assertOk();

        $metadata = json_decode($contact->fresh()->metadata, true);
        $this->assertSame('ad-campaign', $metadata['source']);
        $this->assertSame('ahmed.ali', $metadata['channel_username']);
    }

    public function test_a_messenger_sender_gets_first_and_last_name(): void
    {
        $this->deliver(Channel::MESSENGER, self::PAGE_SENDER, 'عايز أحجز')->assertOk();

        $contact = $this->contact(Channel::MESSENGER, self::PAGE_SENDER);
        $this->assertSame('Sara', $contact->first_name);
        $this->assertSame('Hassan', $contact->last_name);
        $this->assertNotNull($contact->avatar);
        $this->assertStringStartsWith('https://graph.facebook.com/v26.0/' . self::PAGE_SENDER . '?', $this->profileRequests(self::PAGE_SENDER)[0]->url());
    }

    /** ماسنجر بلا موافقة Business Asset User Profile Access ترجع {}. */
    public function test_an_empty_messenger_profile_leaves_the_contact_nameless(): void
    {
        $this->profiles[self::PAGE_SENDER] = Http::response([], 200);

        $this->deliver(Channel::MESSENGER, self::PAGE_SENDER, 'عايز أحجز')->assertOk();

        $contact = $this->contact(Channel::MESSENGER, self::PAGE_SENDER);
        $this->assertEmpty($contact->first_name);
        $this->assertNull($contact->avatar);
    }

    public function test_a_messenger_user_without_a_profile_is_logged_and_recorded(): void
    {
        $this->profiles[self::PAGE_SENDER] = Http::response(['error' => ['message' => 'No profile available for this user.', 'code' => 2018218]], 400);

        $this->deliver(Channel::MESSENGER, self::PAGE_SENDER, 'عايز أحجز')->assertOk();

        $contact = $this->contact(Channel::MESSENGER, self::PAGE_SENDER);
        $this->assertEmpty($contact->first_name);
        $this->assertSame(2018218, collect($this->logs)->firstWhere('message', 'Meta profile fetch failed')['context']['code']);
    }

    public function test_a_telegram_sender_is_never_looked_up(): void
    {
        $this->telegramWebhook([
            'update_id' => 1001,
            'message' => [
                'message_id' => 1,
                'date' => time(),
                'chat' => ['id' => self::TELEGRAM_CHAT, 'type' => 'private'],
                'from' => ['id' => self::TELEGRAM_CHAT, 'first_name' => 'Mona'],
                'text' => 'السلام عليكم',
            ],
        ])->assertOk();

        $this->assertCount(0, Http::recorded(fn (HttpRequest $request) => str_contains($request->url(), 'graph.facebook.com')));
    }

    /**
     * الموظّف كتب أولاً من تطبيق إنستغرام. ميتا لا تعطي الاسم قبل أن يكتب
     * العميل، فلا نسألها عند الصدى، ونسألها عند أول رسالة منه.
     */
    public function test_a_customer_the_business_wrote_to_first_is_named_on_their_first_reply(): void
    {
        $this->profiles[self::IG_SENDER] = Http::response(['error' => ['message' => '(#230) User consent is required', 'code' => 230]], 403);
        $this->deliverEcho(self::IG_SENDER, 'أهلاً، شفنا تعليقك')->assertOk();

        $contact = $this->contact(Channel::INSTAGRAM, self::IG_SENDER);
        $this->assertNotNull($contact, 'the echo is recorded');
        $this->assertCount(0, $this->profileRequests(self::IG_SENDER), 'Meta is not asked for an echo');

        $this->profiles[self::IG_SENDER] = Http::response(['name' => 'Ahmed Ali', 'username' => 'ahmed.ali'], 200);
        $this->travel(5)->minutes();
        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'بكام؟')->assertOk();

        $this->assertSame('Ahmed', $contact->fresh()->first_name);
    }

    /** رسالتان متتاليتان يعالجهما عاملان: الثانية تصل والأولى تنتظر رد ميتا. */
    public function test_two_quick_messages_keep_their_order_while_meta_answers(): void
    {
        $delivered = false;
        $this->profiles[self::IG_SENDER] = function () use (&$delivered) {
            if (!$delivered) {
                $delivered = true;
                $this->travel(2)->seconds();
                $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'عايز أحجز بكرة')->assertOk();
            }

            return Http::response(['name' => 'Ahmed Ali', 'username' => 'ahmed.ali'], 200);
        };

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'السلام عليكم')->assertOk();

        $contact = $this->contact(Channel::INSTAGRAM, self::IG_SENDER);
        $thread = ChatLog::where('contact_id', $contact->id)->where('entity_type', 'chat')
            ->orderBy('created_at')->orderBy('id')->pluck('entity_id')
            ->map(fn ($id) => json_decode(Chat::find($id)->metadata, true)['text']['body'])->all();

        $this->assertSame(['السلام عليكم', 'عايز أحجز بكرة'], $thread);
        $this->assertSame('Ahmed', $contact->first_name);
    }

    /**
     * العامل سقط وهو ينتظر ميتا، والطابور أعاد المهمّة. لو سُجّلت الرسالة قبل
     * الانتظار لعدّتها الإعادة مكرّرة، وضاعت صورتها وتذكرتها.
     */
    public function test_a_photo_survives_a_worker_that_dies_while_waiting_for_meta(): void
    {
        Queue::fake([ProcessChannelMediaDownloadJob::class]);
        $photo = [
            'sender' => ['id' => self::IG_SENDER],
            'recipient' => ['id' => self::IG_ACCOUNT],
            'timestamp' => 1758600000123,
            'message' => ['mid' => 'm_photo', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://lookaside.fbsbx.com/x.jpg']]]],
        ];

        $this->useResolver(new class extends ContactResolver {
            public function fillProfileFromPlatform(ChannelAccount $account, Contact $contact): void
            {
                throw new \Error('worker killed');
            }
        });
        $this->postSigned(Channel::INSTAGRAM, $photo);

        $this->useResolver(new ContactResolver());
        $this->postSigned(Channel::INSTAGRAM, $photo)->assertOk();

        $contact = $this->contact(Channel::INSTAGRAM, self::IG_SENDER);
        $this->assertSame(1, Chat::where('contact_id', $contact->id)->count());
        Queue::assertPushed(ProcessChannelMediaDownloadJob::class, 1);
        $this->assertSame(1, ChatTicket::where('contact_id', $contact->id)->count());
        $this->assertSame('Ahmed', $contact->first_name);
    }

    public function test_the_live_event_of_the_first_message_carries_the_name(): void
    {
        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'السلام عليكم')->assertOk();

        $names = [];
        Event::assertDispatched(NewChatEvent::class, function (NewChatEvent $event) use (&$names) {
            $names[] = $event->broadcastWith()['chat'][0]['value']['contact_full_name'] ?? null;

            return true;
        });
        $this->assertSame(['Ahmed Ali'], array_values(array_unique($names)));
    }

    public function test_a_staff_edit_during_the_picture_download_is_kept(): void
    {
        $contact = $this->existingContact(Channel::INSTAGRAM, self::IG_SENDER, null, ['city' => 'جدة']);
        $this->picture = function () use ($contact) {
            Contact::whereKey($contact->id)->update([
                'first_name' => 'عميل مهم',
                'metadata' => json_encode(['city' => 'الرياض']),
            ]);

            return Http::response("\xFF\xD8\xFFjpeg-bytes", 200, ['Content-Type' => 'image/jpeg']);
        };

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'مرحبا')->assertOk();

        $this->assertSame('عميل مهم', $contact->fresh()->first_name);
        $this->assertEmpty($contact->fresh()->last_name);
        $this->assertSame('الرياض', json_decode($contact->fresh()->metadata, true)['city']);
    }

    public function test_a_short_meta_outage_is_retried_after_a_quarter_of_an_hour(): void
    {
        $this->profiles[self::IG_SENDER] = fn () => throw new ConnectionException('cURL error 28: timed out');
        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'الأولى')->assertOk();

        $this->profiles[self::IG_SENDER] = Http::response(['name' => 'Ahmed Ali'], 200);
        $this->travel(10)->minutes();
        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'بعد عشر دقائق')->assertOk();
        $this->assertEmpty($this->contact(Channel::INSTAGRAM, self::IG_SENDER)->first_name, 'still waiting');

        $this->travel(6)->minutes();
        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'بعد ست عشرة دقيقة')->assertOk();
        $this->assertSame('Ahmed', $this->contact(Channel::INSTAGRAM, self::IG_SENDER)->first_name);
    }

    public function test_a_failed_upload_keeps_the_name_and_saves_no_dead_link(): void
    {
        $this->failingDisk('s3', 'aws', fn () => false);

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'السلام عليكم')->assertOk();

        $contact = $this->contact(Channel::INSTAGRAM, self::IG_SENDER);
        $this->assertSame('Ahmed', $contact->first_name);
        $this->assertNull($contact->avatar);
    }

    public function test_an_error_while_storing_the_picture_keeps_the_name(): void
    {
        $this->failingDisk('s3', 'aws', fn () => throw new \RuntimeException('disk is not configured'));

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'السلام عليكم')->assertOk();

        $contact = $this->contact(Channel::INSTAGRAM, self::IG_SENDER);
        $this->assertSame('Ahmed', $contact->first_name);
        $this->assertNull($contact->avatar);
        $this->assertNotNull(collect($this->logs)->firstWhere('message', 'Contact picture was not saved'));
    }

    /** أي خطأ في حفظ الاسم لا يمنع تسجيل الرسالة ولا ظهورها للموظّف. */
    public function test_an_error_while_saving_the_name_does_not_hide_the_message(): void
    {
        Contact::updating(function (Contact $contact) {
            if ($contact->isDirty('first_name')) {
                throw new \RuntimeException('database is busy');
            }
        });

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'السلام عليكم')->assertOk();

        $this->assertSame(1, Chat::where('contact_id', $this->contact(Channel::INSTAGRAM, self::IG_SENDER)->id)->count());
        Event::assertDispatched(NewChatEvent::class);
        $this->assertNotNull(collect($this->logs)->firstWhere('message', 'Contact profile fill failed'));
    }

    public function test_an_answer_without_a_name_is_logged(): void
    {
        $this->profiles[self::PAGE_SENDER] = Http::response(['id' => self::PAGE_SENDER], 200);

        $this->deliver(Channel::MESSENGER, self::PAGE_SENDER, 'عايز أحجز')->assertOk();

        $warning = collect($this->logs)->firstWhere('message', 'Meta profile has no name');
        $this->assertNotNull($warning);
        $this->assertSame(Channel::MESSENGER, $warning['context']['channel']);
        $this->assertSame($this->messenger->id, $warning['context']['account_id']);
        $this->assertSame(['id'], $warning['context']['fields']);
    }

    public function test_a_token_repeated_in_metas_error_is_hidden_in_the_log(): void
    {
        $this->profiles[self::IG_SENDER] = Http::response(['error' => ['message' => 'Malformed access token ' . self::PAGE_TOKEN, 'code' => 190]], 400);

        $this->deliver(Channel::INSTAGRAM, self::IG_SENDER, 'السلام عليكم')->assertOk();

        $warning = collect($this->logs)->firstWhere('message', 'Meta profile fetch failed');
        $this->assertSame('Malformed access token ***', $warning['context']['error']);
        $this->assertStringNotContainsString(self::PAGE_TOKEN, json_encode($this->logs));
    }

    // ───────────────────── مساعدات ─────────────────────

    private function useResolver(ContactResolver $resolver): void
    {
        $this->app->instance(ContactResolver::class, $resolver);
        $this->app->forgetInstance(InboundMessageRecorder::class);
    }

    /** قرص تخزين يفشل عند الحفظ. */
    private function failingDisk(string $disk, string $setting, \Closure $put): void
    {
        Setting::updateOrCreate(['key' => 'storage_system'], ['value' => $setting]);
        $fake = \Mockery::mock(Storage::fake($disk))->makePartial();
        $fake->shouldReceive('put')->andReturnUsing($put);
        Storage::set($disk, $fake);
    }

    private function deliverEcho(string $customer, string $text): TestResponse
    {
        return $this->postSigned(Channel::INSTAGRAM, [
            'sender' => ['id' => self::IG_ACCOUNT],
            'recipient' => ['id' => $customer],
            'timestamp' => 1758600000123,
            'message' => ['mid' => 'm_echo_' . md5($text), 'text' => $text, 'is_echo' => true],
        ]);
    }

    private function account(string $channel, string $externalId): ChannelAccount
    {
        return ChannelAccount::create([
            'organization_id' => $this->organization->id,
            'channel' => $channel,
            'external_id' => $externalId,
            'name' => 'حساب ' . $channel,
            'credentials' => ['access_token' => self::PAGE_TOKEN, 'app_secret' => self::META_SECRET],
            'status' => ChannelAccount::STATUS_ACTIVE,
            'created_by' => $this->owner->id,
        ]);
    }

    private function existingContact(string $channel, string $sender, ?string $name, array $metadata = []): Contact
    {
        return Contact::create([
            'organization_id' => $this->organization->id,
            'channel' => $channel,
            'channel_identifier' => $sender,
            'channel_account_id' => $channel === Channel::INSTAGRAM ? $this->instagram->id : $this->messenger->id,
            'first_name' => $name,
            'metadata' => $metadata ? json_encode($metadata) : null,
            'created_by' => 0,
        ]);
    }

    private function contact(string $channel, string $sender): ?Contact
    {
        return Contact::where('organization_id', $this->organization->id)
            ->where('channel', $channel)
            ->where('channel_identifier', $sender)
            ->first();
    }

    /** @return array<int, HttpRequest> */
    private function profileRequests(string $sender): array
    {
        return Http::recorded(fn (HttpRequest $request) => $request->method() === 'GET'
            && str_contains($request->url(), 'graph.facebook.com/')
            && str_contains($request->url(), '/' . $sender . '?'))
            ->map(fn ($pair) => $pair[0])
            ->values()
            ->all();
    }

    private function deliver(string $channel, string $sender, string $text): TestResponse
    {
        return $this->postSigned($channel, [
            'sender' => ['id' => $sender],
            'recipient' => ['id' => $this->accountId($channel)],
            'timestamp' => 1758600000123,
            'message' => ['mid' => 'm_' . md5($text . microtime()), 'text' => $text],
        ]);
    }

    private function accountId(string $channel): string
    {
        return $channel === Channel::INSTAGRAM ? self::IG_ACCOUNT : self::PAGE_ACCOUNT;
    }

    private function postSigned(string $channel, array $item): TestResponse
    {
        $body = json_encode([
            'object' => $channel === Channel::MESSENGER ? 'page' : 'instagram',
            'entry' => [['id' => $this->accountId($channel), 'time' => 1758600000123, 'messaging' => [$item]]],
        ]);

        return $this->call('POST', '/webhook/channel/' . $channel, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $body, self::META_SECRET),
        ], $body);
    }
}

<?php

namespace Tests\Feature\ConversationCycle;

use App\Models\Addon;
use App\Models\Chat;
use App\Models\ChatLog;
use App\Models\ChatTicket;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\Team;
use App\Models\User;
use App\Services\AgentPerformanceService;
use App\Services\AgentPresence;
use App\Services\Chat\AgentsBusyNotice;
use App\Services\Messaging\Channel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * «كل الموظفين مشغولون»: محادثة جديدة (أو مغلقة عادت) تصلها رسالة التاجر
 * حين يكون عند كل موظف متصل N محادثة نشطة أو أكثر، أو لا يكون أحد متصلاً.
 *
 * المحادثة النشطة: تذكرة مفتوحة (الأحدث) مُسندة للموظف، كتب فيها العميل خلال
 * آخر 60 دقيقة. المحادثات المفتوحة القديمة لا تُحسب — التجّار لا يُغلقونها.
 *
 * كل اختبار يمرّ من المدخل الحقيقي: webhook واتساب وتيليجرام وwidget المحادثة
 * المباشرة، ثم ProcessTicketAssignmentJob، ثم SendTextMessageJob.
 */
class AgentsBusyNoticeTest extends ConversationCycleTestCase
{
    private const NOTICE = 'كل موظفينا مشغولون الآن، سنتواصل معك قريباً';

    private int $phone = 0;

    // ───────────────────── الافتراضي: كما كان ─────────────────────

    public function test_nothing_is_sent_while_the_option_is_off(): void
    {
        // لا أحد متصل: لو كانت الخاصية تعمل لأُرسلت.
        foreach (self::CHANNELS as $channel) {
            $this->customerWrites($channel, 'مرحبا');
        }

        foreach (self::CHANNELS as $channel) {
            $this->assertSame([], $this->deliveredTexts($channel), $channel);
            $this->assertSame([], $this->outbound($this->customer($channel)), $channel);
        }
    }

    // ───────────────────── متى تُرسل ─────────────────────

    /** @dataProvider channels */
    public function test_a_new_conversation_gets_the_notice_when_nobody_is_online(string $channel): void
    {
        $this->enableNotice();

        $this->customerWrites($channel, 'مرحبا');

        $this->assertSame([self::NOTICE], $this->deliveredTexts($channel));

        // تُحفظ رسالة صادرة عادية بلا موظف: هي ما يقرؤه الداشبورد والتطبيق.
        $contact = $this->customer($channel);
        $sent = $this->lastOutbound($contact);
        $this->assertNull($sent->user_id);
        $this->assertSame(self::NOTICE, self::bodyOf(json_decode($sent->metadata, true)));
        $this->assertTrue(
            ChatLog::where('contact_id', $contact->id)->where('entity_type', 'chat')->where('entity_id', $sent->id)->exists(),
            'the message is missing from the conversation timeline'
        );
        $this->assertNotEmpty($this->inboxBroadcasts($contact, 'outbound'), 'the inbox was not told about the message');
    }

    public function test_contact_fields_in_the_message_are_filled_in(): void
    {
        $this->enableNotice(['message' => 'أهلاً {first_name}، موظفونا مشغولون الآن']);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame(['أهلاً Maitha، موظفونا مشغولون الآن'], $this->deliveredTexts(Channel::WHATSAPP));
    }

    public function test_an_empty_message_sends_the_default_text(): void
    {
        $this->enableNotice(['message' => '   ']);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([AgentsBusyNotice::DEFAULT_MESSAGE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    public function test_every_online_employee_at_the_limit_means_busy(): void
    {
        $this->enableNotice(['max_open' => 2]);
        $first = $this->onlineAgent();
        $second = $this->onlineAgent();
        $this->activeConversations($first, 2);
        $this->activeConversations($second, 3);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    public function test_one_conversation_short_of_the_limit_is_not_busy(): void
    {
        $this->enableNotice(['max_open' => 2]);
        $first = $this->onlineAgent();
        $second = $this->onlineAgent();
        $this->activeConversations($first, 2);
        $this->activeConversations($second, 1);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    public function test_an_online_employee_with_no_active_conversation_means_no_notice(): void
    {
        $this->enableNotice();
        $this->onlineAgent();

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** نبضة خارج نافذة الحضور (90 ث) = غير متصل، فلا يُحسب متاحاً. */
    public function test_an_employee_whose_last_ping_is_too_old_counts_as_offline(): void
    {
        $this->enableNotice();
        $this->onlineAgent(AgentPresence::ONLINE_WINDOW_SECONDS + 5);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    // ───────────────────── ما يُحسب محادثةً نشطة ─────────────────────

    public function test_a_conversation_where_the_customer_wrote_over_an_hour_ago_does_not_count(): void
    {
        $this->enableNotice();
        $this->activeConversations($this->onlineAgent(), 5, AgentsBusyNotice::ACTIVE_WINDOW_MINUTES + 1);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    public function test_a_conversation_where_the_customer_wrote_within_the_hour_counts(): void
    {
        $this->enableNotice();
        $this->activeConversations($this->onlineAgent(), 1, AgentsBusyNotice::ACTIVE_WINDOW_MINUTES - 1);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    public function test_closed_and_older_tickets_do_not_count(): void
    {
        $this->enableNotice();
        $agent = $this->onlineAgent();
        $this->activeConversations($agent, 1, 5, ['status' => 'closed']);
        $this->activeConversations($agent, 1, 5, ['is_latest' => false]);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** موظف في منشأتين: انشغاله في الأخرى لا يجعله مشغولاً هنا. */
    public function test_conversations_in_another_organization_do_not_count(): void
    {
        $this->enableNotice();
        $agent = $this->onlineAgent();
        $other = $this->makeOrganization(User::factory()->create(['role' => 'user']));
        $this->activeConversations($agent, 3, 5, [], $other);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    public function test_conversations_of_deleted_contacts_do_not_count(): void
    {
        $this->enableNotice();
        $contacts = $this->activeConversations($this->onlineAgent(), 1);
        $contacts[0]->delete();

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** المحادثة الجديدة نفسها تُسند للموظف عند Auto — لا تُحسب عليه. */
    public function test_the_new_conversation_itself_is_not_counted(): void
    {
        $this->enableNotice();
        $this->settings(['tickets' => ['assignment_mode' => 'auto', 'auto_assignment' => true]]);
        // الإسناد التلقائي لا يقصر على المتصلين إلا مع «أداء الموظفين» في الباقة.
        $plan = Subscription::where('organization_id', $this->organization->id)->first()->plan;
        $plan->update(['metadata' => json_encode(array_merge(json_decode($plan->metadata, true), ['agent_performance' => true]))]);
        $agent = $this->onlineAgent();

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame($agent->id, (int) $this->latestTicket($this->customer(Channel::WHATSAPP))->assigned_to);
        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    // ───────────────────── من يُحسب موظفاً ─────────────────────

    public function test_an_offline_employee_does_not_make_the_team_available(): void
    {
        $this->enableNotice();
        $this->activeConversations($this->onlineAgent(), 1);
        $this->agent(); // متفرّغ لكنه غير متصل

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    public function test_suspended_and_removed_members_are_ignored_even_when_online(): void
    {
        $this->enableNotice();
        $this->activeConversations($this->onlineAgent(), 1);
        $this->ping($this->agent(['status' => 'suspended']));
        $removed = $this->agent();
        $this->ping($removed);
        Team::where('user_id', $removed->id)->where('organization_id', $this->organization->id)->first()->delete();

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** حضور لا يُسجَّل للمنشأة: كل الأعضاء النشطين متاحون، كما في الإسناد. */
    public function test_without_presence_tracking_every_active_member_counts_as_available(): void
    {
        config(['presence.all_plans' => false]);
        $this->enableNotice();

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        // صاحب المنشأة عضو نشط بلا محادثات نشطة.
        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    // ───────────────────── مرّة لكل محادثة ─────────────────────

    public function test_a_second_message_in_the_same_conversation_gets_nothing_more(): void
    {
        $this->enableNotice();

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->customerWrites(Channel::WHATSAPP, 'هل من أحد؟');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** منع التكرار لكل عميل وحده: عميل ثانٍ في الساعة نفسها تصله رسالته. */
    public function test_each_customer_gets_their_own_notice(): void
    {
        $this->enableNotice();

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->customerWrites(Channel::WEBCHAT, 'مرحبا');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WEBCHAT));
    }

    // ───────────────────── العميل الراجع (المحادثة ما زالت مفتوحة) ─────────────────────

    /** العميل يكمل كلامه خلال الساعة: ليست محادثة جديدة، فلا رسالة ثانية. */
    public function test_a_customer_still_talking_within_the_hour_gets_nothing_more(): void
    {
        $this->enableNotice();

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->travel(AgentsBusyNotice::SILENCE_MINUTES - 1)->minutes();
        $this->customerWrites(Channel::WHATSAPP, 'ما زلت أنتظر');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /**
     * التجّار لا يُغلقون المحادثات: عميل سكت أكثر من ساعة ثم عاد يبدأ كلاماً
     * جديداً وإن بقيت محادثته مفتوحة.
     */
    public function test_a_customer_back_after_more_than_an_hour_of_silence_gets_it_again(): void
    {
        $this->enableNotice();

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->travel(AgentsBusyNotice::SILENCE_MINUTES + 1)->minutes();
        $this->customerWrites(Channel::WHATSAPP, 'عندي طلب جديد');

        $this->assertSame('open', $this->latestTicket($this->customer(Channel::WHATSAPP))->status, 'the conversation was never closed');
        $this->assertSame([self::NOTICE, self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /**
     * عميلٌ وصلته حملة: صفحة المحادثات تفتح له تذكرة قبل أن يكتب
     * (ChatService::ensureChatTicketsExist). أوّل رسالة منه تبدأ كلاماً جديداً.
     *
     * رسالة الحملة تُحفظ باسم منشئها (WhatsappService::sendTemplateMessage)،
     * فهي ليست «موظفاً كتب»، ولو ردّ العميل بعدها بدقائق.
     */
    public function test_a_customer_replying_to_a_campaign_for_the_first_time_gets_it(): void
    {
        $this->enableNotice();
        $contact = $this->customer(Channel::WHATSAPP);
        $campaignChat = $this->chatAt($contact, 'outbound', now()->subMinutes(10), $this->owner->id);
        DB::table('campaign_logs')->insert([
            'campaign_id' => 1,
            'contact_id' => $contact->id,
            'chat_id' => $campaignChat->id,
            'status' => 'success',
            'created_at' => now()->subMinutes(10),
            'updated_at' => now()->subMinutes(10),
        ]);
        ChatTicket::withoutEvents(fn () => ChatTicket::create([
            'contact_id' => $contact->id, 'assigned_to' => null, 'status' => 'open', 'is_latest' => true, 'assigned_seen' => true,
        ]));

        $this->customerWrites(Channel::WHATSAPP, 'أريد العرض');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /**
     * محاولة حملة أُعيدت: رقمها القديم يبقى في campaign_log_retries وحده
     * وحالتها failed. رسالةٌ لم تصل العميل لا تجعله «في كلام مع موظف».
     */
    public function test_a_message_that_failed_to_reach_the_customer_does_not_break_the_silence(): void
    {
        $this->enableNotice();
        $agent = $this->onlineAgent();
        $this->activeConversations($agent, 1);
        $contact = $this->openConversationWrittenAt(now()->subDay(), $agent);
        $this->chatAt($contact, 'outbound', now()->subMinutes(10), $this->owner->id)->update(['status' => 'failed']);

        $this->customerWrites(Channel::WHATSAPP, 'أريد العرض');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** رسائل الـ flow ومفتاح الـ API تُحفظ بـ user_id = 0: لا موظف وراءها. */
    public function test_a_flow_or_api_message_does_not_break_the_silence(): void
    {
        $this->enableNotice();
        $agent = $this->onlineAgent();
        $this->activeConversations($agent, 1);
        $contact = $this->openConversationWrittenAt(now()->subDay(), $agent);
        $this->chatAt($contact, 'outbound', now()->subMinutes(10), 0);

        $this->customerWrites(Channel::WHATSAPP, 'متى يصل الطلب؟');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /**
     * التاجر ردّ من تطبيق واتساب للأعمال (coexistence): الرسالة تُحفظ بلا
     * user_id، لكن إنساناً كتبها. العميل يجيبه، فلا «كل الموظفين مشغولون».
     */
    public function test_a_reply_from_the_whatsapp_business_app_counts_as_an_employee(): void
    {
        $this->enableNotice();
        $agent = $this->onlineAgent();
        $this->activeConversations($agent, 1);
        $contact = $this->openConversationWrittenAt(now()->subDay(), $agent);

        $this->travel(-4)->minutes();
        $this->merchantWritesFromThePhoneApp('احجزلك؟');
        $this->travel(4)->minutes();
        $this->assertSame(1, Chat::where('contact_id', $contact->id)->where('type', 'outbound')->whereNull('user_id')->count(), 'the phone reply was recorded');

        $this->customerWrites(Channel::WHATSAPP, 'لا مايناسب 4');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /**
     * والرسالة الآلية (ردّ آلي، مساعد، رسالة الدوام، «مشغولون» نفسها) تُحفظ
     * بلا user_id وغير مقروءة: ليست موظفاً، فلا تكسر السكوت.
     */
    public function test_an_automatic_message_does_not_break_the_silence(): void
    {
        $this->enableNotice();
        $agent = $this->onlineAgent();
        $this->activeConversations($agent, 1);
        $contact = $this->openConversationWrittenAt(now()->subDay(), $agent);
        $automatic = $this->chatAt($contact, 'outbound', now()->subMinutes(10));
        $this->assertSame(0, (int) $automatic->fresh()->is_read, 'saved like every automatic message');

        $this->customerWrites(Channel::WHATSAPP, 'عندي سؤال');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** الحملة لا تُخفي موظفاً كتب للعميل نفسه في الساعة نفسها. */
    public function test_a_campaign_does_not_hide_an_employee_who_also_wrote(): void
    {
        $this->enableNotice();
        $agent = $this->onlineAgent();
        $this->activeConversations($agent, 1);
        $contact = $this->openConversationWrittenAt(now()->subDay(), $agent);
        $campaignChat = $this->chatAt($contact, 'outbound', now()->subMinutes(20), $this->owner->id);
        DB::table('campaign_logs')->insert([
            'campaign_id' => 1,
            'contact_id' => $contact->id,
            'chat_id' => $campaignChat->id,
            'status' => 'success',
            'created_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(20),
        ]);
        $this->chatAt($contact, 'outbound', now()->subMinutes(10), $agent->id);

        $this->customerWrites(Channel::WHATSAPP, 'تمام');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** رسالة موظف بلا حالة محفوظة ما زالت رسالة موظف. */
    public function test_an_employee_message_without_a_status_still_counts(): void
    {
        $this->enableNotice();
        $agent = $this->onlineAgent();
        $this->activeConversations($agent, 1);
        $contact = $this->openConversationWrittenAt(now()->subDay(), $agent);
        $this->chatAt($contact, 'outbound', now()->subMinutes(10), $agent->id)->forceFill(['status' => null])->save();

        $this->customerWrites(Channel::WHATSAPP, 'تمام');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /**
     * السكوت يعني لا العميل ولا موظف كتب خلال الساعة: عميلٌ يردّ على موظف
     * راسله قبل دقائق ليس «عميلاً جديداً»، ولو كان آخر ما كتبه هو أمس.
     */
    public function test_a_customer_answering_an_employee_who_just_wrote_gets_nothing(): void
    {
        $this->enableNotice();
        $agent = $this->onlineAgent();
        $this->activeConversations($agent, 1);
        $contact = $this->openConversationWrittenAt(now()->subDay(), $agent);
        $this->chatAt($contact, 'outbound', now()->subMinutes(10), $agent->id);

        $this->customerWrites(Channel::WHATSAPP, 'تمام، أرسل التفاصيل');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** وموظفٌ كتب قبل أكثر من ساعة لا يكسر السكوت. */
    public function test_an_employee_message_over_an_hour_old_does_not_break_the_silence(): void
    {
        $this->enableNotice();
        $agent = $this->onlineAgent();
        $this->activeConversations($agent, 1);
        $contact = $this->openConversationWrittenAt(now()->subDay(), $agent);
        $this->chatAt($contact, 'outbound', now()->subMinutes(AgentsBusyNotice::SILENCE_MINUTES + 1), $agent->id);

        $this->customerWrites(Channel::WHATSAPP, 'عدت');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /**
     * كتب العميل أول مرة ووجد موظفاً متفرّغاً (لا رسالة، ولا تُحجز الساعة)،
     * ثم انشغل الجميع وكتب ثانيةً بعد نصف ساعة: ما زال في كلامه، فلا رسالة.
     */
    public function test_a_customer_still_talking_gets_nothing_even_when_everyone_became_busy(): void
    {
        $this->enableNotice();
        $agent = $this->onlineAgent();

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP), 'an employee was free');

        $this->travel(30)->minutes();
        $this->ping($agent);
        $this->activeConversations($agent, 1);
        $this->customerWrites(Channel::WHATSAPP, 'هل من أحد؟');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** ما ليس كلام عميل لا يبدأ محادثة: تفاعل، تعديل، حذف، إشعار من واتساب. */
    public function test_a_reaction_or_a_system_message_gets_nothing(): void
    {
        $this->enableNotice();
        $contact = $this->openConversationWrittenAt(now()->subHours(2));

        $this->whatsappInbound(['type' => 'reaction', 'reaction' => ['message_id' => 'wamid.OUT-1', 'emoji' => '👍']]);
        $this->whatsappInbound(['type' => 'system', 'system' => ['body' => 'changed number', 'type' => 'user_changed_number']]);
        $this->whatsappInbound(['type' => 'revoke', 'revoke' => ['original_message_id' => 'wamid.IN-OLD']]);

        $this->assertSame(3, Chat::where('contact_id', $contact->id)->where('type', 'inbound')->where('created_at', '>=', now()->subMinute())->count(), 'the messages were recorded');
        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** تفاعلٌ على محادثة مغلقة يعيد فتحها (كما كان) بلا رسالة. */
    public function test_a_reaction_reopening_a_closed_conversation_gets_nothing(): void
    {
        $this->enableNotice();
        $contact = $this->openConversationWrittenAt(now()->subHours(2));
        $this->latestTicket($contact)->forceFill(['status' => 'closed'])->save();

        $this->whatsappInbound(['type' => 'reaction', 'reaction' => ['message_id' => 'wamid.OUT-1', 'emoji' => '❤️']]);

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** وتفاعلٌ قبل الكلام بدقيقتين لا يجعل العميل «في كلام»: سؤاله بعده يبدأ المحادثة. */
    public function test_a_reaction_shortly_before_does_not_count_as_talking(): void
    {
        $this->enableNotice();
        $this->openConversationWrittenAt(now()->subDay());

        $this->whatsappInbound(['type' => 'reaction', 'reaction' => ['message_id' => 'wamid.OUT-1', 'emoji' => '👍']]);
        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP), 'the reaction alone sends nothing');

        $this->travel(2)->minutes();
        $this->customerWrites(Channel::WHATSAPP, 'عندي سؤال');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /** ضغطة زرّ «طلب الموقع» في قالب: payload رمزٌ داخلي، والجواب طلب الموقع وحده. */
    public function test_a_location_request_button_tap_gets_only_the_location_request(): void
    {
        $this->enableNotice();
        $this->openConversationWrittenAt(now()->subHours(2));

        $this->whatsappInbound(['type' => 'button', 'button' => [
            'payload' => \App\Services\LocationRequest\TemplateLocationButton::PAYLOAD_PREFIX . Str::uuid(),
            'text' => 'أرسل موقعي',
        ]]);

        $this->assertNotContains(self::NOTICE, $this->deliveredTexts(Channel::WHATSAPP));
    }

    /**
     * رسالتان في اللحظة نفسها بعد سكوت (عاملان يعالجانهما معاً): الثانية
     * حُفظت قبل أن تسأل الأولى. السكوت يُقاس من الرسالة نفسها، فتصل الرسالة.
     */
    public function test_two_messages_arriving_together_after_a_silence_still_get_it(): void
    {
        $this->enableNotice();
        $contact = $this->openConversationWrittenAt(now()->subHours(3));

        $inserted = false;
        Chat::created(function (Chat $chat) use (&$inserted, $contact) {
            if ($inserted || $chat->type !== 'inbound' || (int) $chat->contact_id !== (int) $contact->id) {
                return;
            }
            $inserted = true;
            // العامل الآخر حفظ الرسالة الثانية للتوّ.
            $this->chatAt($contact, 'inbound', now());
        });

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertTrue($inserted);
        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /**
     * رسالة وصلتنا متأخرة (انقطاع عند المنصّة): السكوت بين رسالتي العميل
     * نفسيهما، لا بين سابقتها والآن. تيليجرام يحفظ وقت الإرسال نفسه.
     */
    public function test_a_late_delivered_message_is_measured_from_its_own_time(): void
    {
        $this->enableNotice();
        $this->customerWrites(Channel::TELEGRAM, 'مرحبا');
        $contact = $this->customer(Channel::TELEGRAM);
        Chat::where('contact_id', $contact->id)->update(['created_at' => now()->subMinutes(62)]);
        Cache::flush(); // منع التكرار ليس ما نختبره هنا

        // كُتبت قبل 5 دقائق (بعد 57 دقيقة من سابقتها) ووصلت الآن.
        $this->telegramWebhook([
            'update_id' => 990001,
            'message' => [
                'message_id' => 990001,
                'date' => now()->subMinutes(5)->timestamp,
                'chat' => ['id' => self::TELEGRAM_CHAT, 'type' => 'private'],
                'from' => ['id' => self::TELEGRAM_CHAT, 'is_bot' => false, 'first_name' => 'أحمد'],
                'text' => 'وصلت متأخرة',
            ],
        ]);

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::TELEGRAM), 'only the first message got it');
    }

    /** ورسالة متأخرة بعد سكوت حقيقي (أكثر من ساعة بين الرسالتين) تصلها الرسالة. */
    public function test_a_late_delivered_message_after_a_real_silence_still_gets_it(): void
    {
        $this->enableNotice();
        $this->customerWrites(Channel::TELEGRAM, 'مرحبا');
        $contact = $this->customer(Channel::TELEGRAM);
        Chat::where('contact_id', $contact->id)->update(['created_at' => now()->subMinutes(130)]);
        Cache::flush();

        // كُتبت قبل 5 دقائق (بعد 125 دقيقة من سابقتها) ووصلت الآن.
        $this->telegramWebhook([
            'update_id' => 990002,
            'message' => [
                'message_id' => 990002,
                'date' => now()->subMinutes(5)->timestamp,
                'chat' => ['id' => self::TELEGRAM_CHAT, 'type' => 'private'],
                'from' => ['id' => self::TELEGRAM_CHAT, 'is_bot' => false, 'first_name' => 'أحمد'],
                'text' => 'عدت',
            ],
        ]);

        $this->assertSame([self::NOTICE, self::NOTICE], $this->deliveredTexts(Channel::TELEGRAM));
    }

    /** المنشأة التي لم تفعّل الخاصية لا تدفع استعلاماً إضافياً على كل رسالة. */
    public function test_with_the_option_off_messages_in_open_conversations_cost_no_extra_check(): void
    {
        $calls = new \ArrayObject();
        $this->app->bind(AgentsBusyNotice::class, fn () => new class($calls) extends AgentsBusyNotice {
            public function __construct(private \ArrayObject $calls)
            {
            }

            public function customerReturnedAfterSilence(int $contactId, ?int $chatId = null): bool
            {
                $this->calls[] = $contactId;

                return parent::customerReturnedAfterSilence($contactId, $chatId);
            }
        });

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->travel(AgentsBusyNotice::SILENCE_MINUTES + 1)->minutes();
        $this->customerWrites(Channel::WHATSAPP, 'عدت');

        $this->assertSame([], $calls->getArrayCopy());

        // ومع الخاصية مفعّلة يُسأل السؤال فعلاً.
        $this->enableNotice();
        $this->customerWrites(Channel::WHATSAPP, 'وما زلت هنا');
        $this->assertCount(1, $calls->getArrayCopy());
    }

    /**
     * التفعيل من التطبيق يسري فوراً على العميل الراجع: وظيفة التذاكر تقرأ
     * إعدادات المنشأة من كاش مدّته 30 دقيقة.
     */
    public function test_turning_it_on_from_the_app_reaches_a_returning_customer_at_once(): void
    {
        // كتب العميل قبل ساعتين ومحادثته ما زالت مفتوحة.
        $contact = $this->customer(Channel::WHATSAPP);
        Chat::create([
            'organization_id' => $this->organization->id,
            'contact_id' => $contact->id,
            'type' => 'inbound',
            'metadata' => json_encode(['type' => 'text', 'text' => ['body' => 'مرحبا']]),
            'status' => 'delivered',
            'created_at' => now()->subHours(2),
        ]);
        ChatTicket::withoutEvents(fn () => ChatTicket::create([
            'contact_id' => $contact->id, 'assigned_to' => null, 'status' => 'open', 'is_latest' => true, 'assigned_seen' => true,
        ]));
        // إعدادات المنشأة كما خزّنتها وظيفة التذاكر قبل دقائق (30 دقيقة): الخاصية مطفأة.
        Cache::put("org_settings_{$this->organization->id}", json_decode($this->organization->fresh()->metadata), 1800);

        Addon::factory()->create(['name' => 'Mobile App', 'status' => 1, 'is_active' => 1]);
        $this->owner->forceFill(['current_mobile_organization_id' => $this->organization->id])->save();
        $this->actingAs($this->owner, 'sanctum')
            ->postJson('/api/v1/settings/busy-notice', ['active' => true, 'message' => self::NOTICE])
            ->assertOk();

        $this->customerWrites(Channel::WHATSAPP, 'عدت');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    /**
     * نصٌّ صار فارغاً على المحادثة المباشرة: لا يستهلك «مرّة في الساعة»، فإن
     * صحّح التاجر النص خلالها وعادت المحادثة وصلت الرسالة.
     */
    public function test_an_empty_text_does_not_use_up_the_hourly_limit(): void
    {
        $this->settings(['ratings' => ['active' => false]]);
        $this->enableNotice(['message' => '{last_name}']);

        $this->customerWrites(Channel::WEBCHAT, 'مرحبا');
        $this->assertSame([], $this->deliveredTexts(Channel::WEBCHAT));

        $this->enableNotice();
        $this->agentCloses($this->customer(Channel::WEBCHAT));
        $this->customerWrites(Channel::WEBCHAT, 'مرحبا مرة أخرى');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WEBCHAT));
    }

    /** نصٌّ كله حقلٌ فارغ عند هذا العميل: لا تُرسل رسالة فارغة. */
    public function test_a_message_that_ends_up_empty_is_not_sent(): void
    {
        $this->enableNotice(['message' => '{last_name}']);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
        $this->assertSame([], $this->outbound($this->customer(Channel::WHATSAPP)));
    }

    public function test_a_reopened_conversation_gets_it_again_but_not_twice_within_the_hour(): void
    {
        $this->enableNotice();
        // استبيان التقييم يُرسل عند الإغلاق؛ يُطفأ ليبقى ما يصل رسالتنا وحدها.
        $this->settings(['ratings' => ['active' => false]]);
        $contact = $this->customer(Channel::WHATSAPP);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->agentCloses($contact);
        $this->customerWrites(Channel::WHATSAPP, 'شكراً');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP), 'sent again within the hour');
        $this->assertSame('open', $this->latestTicket($contact)->status);

        $this->travel(AgentsBusyNotice::THROTTLE_MINUTES + 1)->minutes();
        $this->agentCloses($contact);
        $this->customerWrites(Channel::WHATSAPP, 'عندي طلب جديد');

        $this->assertSame([self::NOTICE, self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));
    }

    // ───────────────────── متى لا تُرسل ─────────────────────

    public function test_outside_working_hours_only_the_away_notice_is_sent(): void
    {
        $this->enableNotice();
        $this->outsideWorkingHours('نعتذر، خارج أوقات العمل');

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame(['نعتذر، خارج أوقات العمل'], $this->deliveredTexts(Channel::WHATSAPP));
    }

    public function test_nothing_is_sent_when_the_message_limit_is_reached(): void
    {
        $this->enableNotice();
        $plan = Subscription::where('organization_id', $this->organization->id)->first()->plan;
        $plan->update(['metadata' => json_encode(['message_limit' => 0])]);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
        $this->assertNotNull($this->latestTicket($this->customer(Channel::WHATSAPP)), 'the conversation itself still opens');
    }

    public function test_nothing_is_sent_when_ticketing_is_off(): void
    {
        $this->enableNotice();
        $this->settings(['tickets' => ['active' => false]]);

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $this->assertSame([], $this->deliveredTexts(Channel::WHATSAPP));
    }

    public function test_a_channel_without_automation_gets_nothing(): void
    {
        config(['messaging.automation_channels' => [Channel::WEBCHAT]]);
        $this->enableNotice();

        $this->customerWrites(Channel::TELEGRAM, 'مرحبا');
        $this->customerWrites(Channel::WEBCHAT, 'مرحبا');

        $this->assertSame([], $this->deliveredTexts(Channel::TELEGRAM));
        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WEBCHAT));
    }

    /**
     * قناة بلا أتمتة لا تستهلك «مرّة في الساعة»: إن فُتحت أتمتتها خلال
     * الساعة نفسها وعادت المحادثة، تصل الرسالة.
     */
    public function test_a_channel_without_automation_does_not_use_up_the_hourly_limit(): void
    {
        $this->enableNotice();
        $this->settings(['ratings' => ['active' => false]]);
        config(['messaging.automation_channels' => [Channel::WEBCHAT]]);

        $this->customerWrites(Channel::TELEGRAM, 'مرحبا');
        $this->assertSame([], $this->deliveredTexts(Channel::TELEGRAM));

        config(['messaging.automation_channels' => [Channel::WEBCHAT, Channel::TELEGRAM]]);
        $this->agentCloses($this->customer(Channel::TELEGRAM));
        $this->customerWrites(Channel::TELEGRAM, 'مرحبا مرة أخرى');

        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::TELEGRAM));
    }

    // ───────────────────── مع غيرها ─────────────────────

    public function test_an_auto_reply_and_the_notice_both_reach_the_customer(): void
    {
        $this->enableNotice();
        $this->autoReply('مرحبا', 'أهلاً بك في المتجر');

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $texts = $this->deliveredTexts(Channel::WHATSAPP);
        sort($texts);
        $expected = ['أهلاً بك في المتجر', self::NOTICE];
        sort($expected);
        $this->assertSame($expected, $texts);
    }

    /** تعثّر الرسالة لا يُفشل استقبال رسالة العميل ولا الردّ الآلي. */
    public function test_a_failure_in_the_notice_does_not_break_the_incoming_message(): void
    {
        $this->enableNotice();
        $this->autoReply('مرحبا', 'أهلاً بك في المتجر');
        $this->app->bind(AgentsBusyNotice::class, fn () => new class extends AgentsBusyNotice {
            public function handle(int $organizationId, int $contactId, ?int $chatId, bool $conversationOpened): void
            {
                throw new \RuntimeException('database went away');
            }
        });
        Log::spy();

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        $contact = $this->customer(Channel::WHATSAPP);
        $this->assertSame(1, Chat::where('contact_id', $contact->id)->where('type', 'inbound')->count());
        $this->assertSame(['أهلاً بك في المتجر'], $this->deliveredTexts(Channel::WHATSAPP));
        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context = []) => $message === 'Agents busy notice failed'
                && ($context['contact_id'] ?? null) === $contact->id)
            ->once();
    }

    /** التطبيق يقرأ المحادثة من sync v2: الرسالة فيه صادرةً بلا موظف. */
    public function test_the_mobile_app_sees_the_notice_in_the_conversation(): void
    {
        $this->enableNotice();
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');

        Addon::factory()->create(['name' => 'Mobile App', 'status' => 1, 'is_active' => 1]);
        $this->owner->forceFill(['current_mobile_organization_id' => $this->organization->id])->save();
        $this->actingAs($this->owner, 'sanctum');

        $conversation = collect($this->getJson('/api/v1/list-messages-from-uuid-to-end-v2')->assertOk()->json('data'))
            ->firstWhere('contact.contact_uuid', $this->customer(Channel::WHATSAPP)->uuid);
        $this->assertNotNull($conversation, 'the conversation is missing from the app sync');

        $notice = collect($conversation['messages'])
            ->first(fn (array $message) => $message['type'] === 'chat' && ($message['value']['type'] ?? null) === 'outbound');
        $this->assertNotNull($notice, 'the notice is missing from the app sync');
        $this->assertNull($notice['value']['user'] ?? null);
        $this->assertStringContainsString(self::NOTICE, json_encode($notice['value'], JSON_UNESCAPED_UNICODE));
    }

    // ───────────────────── تقرير «أداء الموظفين» ─────────────────────

    /**
     * رسالة «مشغولون» ليست رداً: زمن أول ردّ للموظف يُحسب من رسالة العميل
     * إلى ردّه هو. كانت أي رسالة صادرة تُنهي الانتظار فيختفي ردّه من التقرير.
     */
    public function test_the_notice_does_not_hide_the_employee_response_time(): void
    {
        $this->freezeSecond();
        $this->enableNotice();

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->assertSame([self::NOTICE], $this->deliveredTexts(Channel::WHATSAPP));

        $this->travel(10)->minutes();
        $this->agentReplies($this->customer(Channel::WHATSAPP), 'أهلاً، كيف أخدمك؟');

        $this->assertSame(600, $this->ownerFirstResponseSeconds());
    }

    /** باقي الرسائل الآلية كما كانت: الردّ الآلي يُنهي الانتظار. */
    public function test_an_auto_reply_still_ends_the_wait_as_before(): void
    {
        $this->freezeSecond();
        $this->autoReply('مرحبا', 'أهلاً بك في المتجر');

        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->travel(10)->minutes();
        $this->agentReplies($this->customer(Channel::WHATSAPP), 'أهلاً، كيف أخدمك؟');

        $this->assertNull($this->ownerFirstResponseSeconds());
    }

    /**
     * قراءة العلامة تقرأ metadata الرسائل الآلية: في نسخة الإنتاج رفعت تقرير
     * أكبر منشأة لشهر من 9 ثوانٍ إلى 13. فلا يدفعها إلا من فعّل الخاصية يوماً.
     */
    public function test_the_report_reads_the_marker_only_where_the_option_was_ever_set(): void
    {
        $reportSql = function (): string {
            $queries = [];
            DB::listen(function ($query) use (&$queries) {
                $queries[] = $query->sql;
            });
            (new AgentPerformanceService($this->organization->id))->metrics(now()->subDay(), now()->addMinute());

            return implode("\n", $queries);
        };

        $this->assertStringNotContainsString('is_busy_notice', $reportSql(), 'never enabled: the old query, untouched');

        $this->enableNotice(['active' => false]);
        $this->assertStringContainsString('is_busy_notice', $reportSql(), 'enabled once: old notices must still be skipped');
    }

    /** @dataProvider channels */
    public function test_the_saved_notice_carries_its_marker(string $channel): void
    {
        $this->enableNotice();

        $this->customerWrites($channel, 'مرحبا');

        $metadata = json_decode($this->lastOutbound($this->customer($channel))->metadata, true);
        $this->assertTrue($metadata[AgentsBusyNotice::METADATA_MARKER] ?? null);
        $this->assertSame(self::NOTICE, self::bodyOf($metadata), 'the message itself is unchanged');
    }

    // ───────────────────── مساعدات ─────────────────────

    private function ownerFirstResponseSeconds(): ?int
    {
        $rows = (new AgentPerformanceService($this->organization->id))->metrics(now()->subDay(), now()->addMinute())['agents'];

        return collect($rows)->firstWhere('user_id', $this->owner->id)['avg_first_response_seconds'];
    }

    /** @param array<string, mixed> $overrides */
    private function enableNotice(array $overrides = []): void
    {
        $this->settings(['tickets' => ['busy_notice' => array_merge([
            'active' => true,
            'message' => self::NOTICE,
            'max_open' => 1,
        ], $overrides)]]);
    }

    /** @param array<string, mixed> $team */
    private function agent(array $team = []): User
    {
        $user = User::factory()->create(['role' => 'user']);
        Team::factory()->create(array_merge([
            'user_id' => $user->id,
            'organization_id' => $this->organization->id,
            'role' => 'agent',
            'created_by' => $this->owner->id,
        ], $team));

        return $user;
    }

    private function onlineAgent(int $pingedSecondsAgo = 10): User
    {
        $user = $this->agent();
        $this->ping($user, $pingedSecondsAgo);

        return $user;
    }

    private function ping(User $user, int $secondsAgo = 10): void
    {
        $at = now()->subSeconds($secondsAgo);

        // نبضة جديدة من التبويب نفسه تُحدّث صفّه، كما يفعل AgentPresence::touch.
        DB::table('agent_presence_clients')->updateOrInsert(
            ['organization_id' => $this->organization->id, 'user_id' => $user->id, 'client_id' => 'tab-' . $user->id],
            ['platform' => AgentPresence::WEB, 'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at]
        );
    }

    /**
     * محادثات مسندة للموظف، كتب فيها العميل قبل $customerWroteMinutesAgo دقيقة.
     *
     * @param array<string, mixed> $ticket
     * @return array<int, Contact>
     */
    private function activeConversations(
        User $user,
        int $count,
        int $customerWroteMinutesAgo = 5,
        array $ticket = [],
        ?Organization $organization = null
    ): array {
        $contacts = [];

        for ($i = 0; $i < $count; $i++) {
            $contact = Contact::create([
                'uuid' => (string) Str::uuid(),
                'organization_id' => ($organization ?? $this->organization)->id,
                'first_name' => 'عميل',
                'phone' => '+9665' . str_pad((string) (10000000 + ++$this->phone), 8, '0', STR_PAD_LEFT),
                'created_by' => $this->owner->id,
            ]);
            $contact->forceFill(['last_inbound_chat_created_at' => now()->subMinutes($customerWroteMinutesAgo)])->save();

            ChatTicket::withoutEvents(fn () => ChatTicket::create(array_merge([
                'contact_id' => $contact->id,
                'assigned_to' => $user->id,
                'status' => 'open',
                'is_latest' => true,
                'assigned_seen' => true,
            ], $ticket)));

            $contacts[] = $contact;
        }

        return $contacts;
    }

    /** محادثة واتساب مفتوحة، آخر ما كتبه العميل فيها عند $at. */
    private function openConversationWrittenAt(\DateTimeInterface $at, ?User $assignee = null): Contact
    {
        $contact = $this->customer(Channel::WHATSAPP);
        $this->chatAt($contact, 'inbound', $at);
        $contact->forceFill(['last_inbound_chat_created_at' => $at])->save();
        ChatTicket::withoutEvents(fn () => ChatTicket::create([
            'contact_id' => $contact->id,
            'assigned_to' => $assignee?->id,
            'status' => 'open',
            'is_latest' => true,
            'assigned_seen' => true,
        ]));

        return $contact;
    }

    private function chatAt(Contact $contact, string $type, \DateTimeInterface $at, ?int $userId = null): Chat
    {
        return Chat::create([
            'organization_id' => $this->organization->id,
            'contact_id' => $contact->id,
            'type' => $type,
            'user_id' => $userId,
            'metadata' => json_encode(['type' => 'text', 'text' => ['body' => $type === 'inbound' ? 'سابقة' : 'من الموظف']]),
            'status' => 'delivered',
            'created_at' => $at,
        ]);
    }

    /** رسالة واتساب من العميل بأي نوع، عبر الـ webhook الحقيقي. */
    private function whatsappInbound(array $content): void
    {
        $this->postJson('/webhook/whatsapp/' . $this->identifier, [
            'object' => 'whatsapp_business_account',
            'entry' => [['id' => '123456', 'changes' => [['field' => 'messages', 'value' => [
                'contacts' => [['profile' => ['name' => 'ميثاء'], 'wa_id' => self::WHATSAPP_FROM]],
                'messages' => [['from' => self::WHATSAPP_FROM, 'id' => 'wamid.IN-' . Str::random(20), 'timestamp' => (string) now()->timestamp] + $content],
            ]]]]],
        ])->assertOk();
    }

    /** رسالة كتبها التاجر من تطبيق واتساب للأعمال، عبر webhook الصدى الحقيقي. */
    private function merchantWritesFromThePhoneApp(string $text): void
    {
        $this->postJson('/webhook/whatsapp/' . $this->identifier, [
            'object' => 'whatsapp_business_account',
            'entry' => [['id' => '123456', 'changes' => [['field' => 'smb_message_echoes', 'value' => [
                'messaging_product' => 'whatsapp',
                'message_echoes' => [[
                    'from' => '966511111111',
                    'to' => self::WHATSAPP_FROM,
                    'id' => 'wamid.ECHO-' . Str::random(20),
                    'timestamp' => (string) now()->timestamp,
                    'type' => 'text',
                    'text' => ['body' => $text],
                ]],
            ]]]]],
        ])->assertOk();
    }

    private function outsideWorkingHours(string $message): void
    {
        Addon::factory()->create(['name' => 'Working Hours', 'status' => 1, 'is_active' => 1]);
        $plan = Subscription::where('organization_id', $this->organization->id)->first()->plan;
        $planMetadata = json_decode($plan->metadata, true);
        $planMetadata['addons']['Working Hours'] = true;
        $plan->update(['metadata' => json_encode($planMetadata)]);

        // فترة لا تشمل اللحظة الحالية مهما كانت.
        $this->settings([
            'working_hours' => [['day' => (int) now()->addDays(2)->dayOfWeek, 'open' => '09:00', 'close' => '09:01']],
            'working_hours_outside_message' => $message,
        ]);
    }
}

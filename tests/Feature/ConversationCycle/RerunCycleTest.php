<?php

namespace Tests\Feature\ConversationCycle;

use App\Models\Team;
use App\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * «إعادة تشغيل المسار لجهة الاتصال» من الباب الحقيقي على كل قناة.
 *
 * سيناريو التاجر: الترحيب يسأل «كيف نخدمك؟»، فيختار العميل «خدمة العملاء»
 * فيُحوَّل إلى موظف ويتوقّف المسار. يكلّمه الموظف، ثم يعود العميل بعد أكثر
 * من 24 ساعة فيصله الترحيب من جديد. وفي اليوم نفسه لا يتكرّر.
 */
class RerunCycleTest extends ConversationCycleTestCase
{
    private const WELCOME = 'أهلاً! كيف نخدمك؟';
    private const MENU = 'هذه قائمتنا';

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agent = User::factory()->create(['role' => 'user', 'first_name' => 'أحمد', 'last_name' => 'الموظف']);
        Team::factory()->create([
            'user_id' => $this->agent->id,
            'organization_id' => $this->organization->id,
            'role' => 'agent',
            'status' => 'active',
            'created_by' => $this->owner->id,
        ]);

        // الترحيب كما يبنيه التاجر: أوّل رسالة، ويُعاد بعد 24 ساعة انقطاع.
        $this->makeFlow([
            $this->startNode('first_message', null, 1440),
            $this->buttonsNode('2', self::WELCOME, ['المبيعات', 'خدمة العملاء']),
            $this->textNode('3', 'قسم المبيعات'),
            $this->actionNode('5', 'assign_agent', ['user_ids' => [$this->agent->id]]),
            $this->textNode('6', 'تم تحويلك لخدمة العملاء'),
            $this->textNode('7', 'سيتواصل معك موظف قريباً'),
        ], [['1', '2'], ['2', '3', 'a'], ['2', '5', 'b'], ['5', '6', 'available'], ['5', '7', 'unavailable']], [
            'channels' => self::CHANNELS,
            'trigger_timeout' => 1440,
        ]);
    }

    private function welcomes(string $channel): int
    {
        return count(array_filter($this->deliveredTexts($channel), fn ($text) => $text === self::WELCOME));
    }

    #[DataProvider('channels')]
    public function test_after_a_handoff_the_welcome_returns_the_next_day(string $channel): void
    {
        $this->travelTo(now()->subHours(30));
        $this->customerWrites($channel, 'السلام عليكم');
        $this->customerPresses($channel, 'خدمة العملاء');

        $this->travel(10)->minutes();
        $this->agentReplies($this->customer($channel), 'أهلاً، أنا أحمد. كيف أساعدك؟');

        $this->travel(20)->minutes();
        $this->customerWrites($channel, 'شكراً لك');
        $this->assertSame(1, $this->welcomes($channel), 'في اليوم نفسه لا يعود الترحيب');
        $this->travelBack();

        $this->customerWrites($channel, 'مرحبا، عندي طلب جديد');

        $this->assertSame(2, $this->welcomes($channel), 'بعد أكثر من 24 ساعة يصله الترحيب من جديد');
        $this->assertSame(self::WELCOME, last($this->deliveredTexts($channel)));
    }

    /**
     * آخر ما استعمله العميل مسار الكلمة «القائمة» (بلا مدّة)، فبقيت جلسته
     * متوقّفة على آخر خطوة. عودته بعد يومين يجب أن تبدأ الترحيب لا أن تبتلعها
     * تلك الجلسة.
     */
    #[DataProvider('channels')]
    public function test_a_finished_keyword_flow_does_not_block_the_next_day_welcome(string $channel): void
    {
        $this->makeFlow(
            [$this->startNode('keywords', 'القائمة'), $this->textNode('2', self::MENU)],
            [['1', '2']],
            ['channels' => self::CHANNELS],
        );

        $this->travelTo(now()->subHours(50));
        $this->customerWrites($channel, 'السلام عليكم');
        $this->travel(1)->hours();
        $this->customerWrites($channel, 'القائمة');
        $this->assertSame(self::MENU, last($this->deliveredTexts($channel)));
        $this->travelBack();

        $this->customerWrites($channel, 'مرحبا');

        $this->assertSame(2, $this->welcomes($channel));
        $this->assertSame(self::WELCOME, last($this->deliveredTexts($channel)));
    }
}

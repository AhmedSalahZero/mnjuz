<?php

namespace App\Services\Subscription;

use App\Models\AutoReply;
use App\Models\Campaign;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\Subscription;
use App\Models\Team;
use App\Support\OrganizationTimezone;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * استهلاك حدود الباقة: الرسائل والحملات شهرياً، والباقي إجمالياً.
 *
 * الشهر يبدأ من تاريخ الدفع (subscriptions.start_date): كل فاتورة مدفوعة
 * (اشتراك، تجديد، ترقية) تكتبه وقت الدفع، فتبدأ دورة جديدة. والدورة تُحسب
 * بحساب valid_until نفسه (UTC، anchor + k شهراً بالفيضان كـ strtotime)، من
 * الـ anchor الأصلي كل مرّة: 31 يناير → 3 مارس → 31 مارس.
 *
 * ما يُعدّ في الشهر:
 * - الرسائل: صفوف chats المنشأة في الدورة، وارداً وصادراً وعلى كل قناة،
 *   **والمحذوف منها** (مسح المحادثة لا يُرجع الرصيد)، عدا المستورد
 *   (chat_import_id) فتاريخه قديم وليس استهلاك هذا الشهر. البريد لا صفوف
 *   له في chats فلا يُحسب.
 * - الحملات: ما أُنشئ في الدورة، والمحذوف منها محسوب كما كان.
 * - وفي الشهر الأول بعد دفعٍ والاشتراك ساري: ما حمله ذلك الدفع من الشهر
 *   الذي قطعه (carryOver).
 *
 * عدّ الرسائل يمرّ على رسائل الشهر كلّها ويُسأل مع كل رسالة واردة وكل فتح
 * محادثة، فيُخزَّن دقيقة. والمفتاح يحمل بداية الدورة: بدايتها الجديدة لا
 * تقرأ عدّ الدورة السابقة.
 */
final class PlanUsage
{
    public const MESSAGE_USAGE_TTL = 60;

    /** الحدود التي تتصفّر كل شهر. */
    public const MONTHLY = ['message_limit', 'campaign_limit'];

    /** ترتيب العرض ومفتاح كل حدّ في trial_limits. */
    public const FEATURES = [
        'message_limit' => 'messages',
        'campaign_limit' => 'campaigns',
        'contacts_limit' => 'contacts',
        'team_limit' => 'users',
        'canned_replies_limit' => 'automated_replies',
    ];

    /**
     * الدورة الحالية بتوقيت UTC.
     *
     * بحساب valid_until نفسه: createBillingInvoice يكتبه strtotime('+1 month')
     * بتوقيت UTC، وهو يفيض (31 يناير + شهر = 3 مارس). فالشهر هنا anchor + k
     * شهراً بالفيضان نفسه، فينتهي الشهر الأول للباقة الشهرية مع valid_until
     * بالضبط. لو انتهى قبله (28 فبراير) لبدأ شهرٌ برصيد كامل ثانٍ داخل الشهر
     * المدفوع نفسه.
     *
     * @return array{start: CarbonImmutable, end: CarbonImmutable}
     */
    public static function cycle(Subscription $subscription, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();

        // القيمة الخام لا الـ accessor: ذاك يحوّلها بمنشأة الجلسة. اشتراك بلا
        // start_date (اختبارات قديمة) يبدأ من إنشائه.
        $raw = $subscription->getRawOriginal('start_date') ?: $subscription->getRawOriginal('created_at');
        $anchor = $raw ? CarbonImmutable::parse($raw, 'UTC') : $now;

        $months = (int) $anchor->diffInMonths($now, false);
        $start = $anchor->addMonthsWithOverflow($months);

        // diffInMonths لا يعرف الفيضان: قد يزيد شهراً أو ينقصه، فيُصحَّح هنا.
        while ($start->greaterThan($now)) {
            $start = $anchor->addMonthsWithOverflow(--$months);
        }

        $end = $anchor->addMonthsWithOverflow($months + 1);

        while ($end->lessThanOrEqualTo($now)) {
            $start = $end;
            $end = $anchor->addMonthsWithOverflow(++$months + 1);
        }

        return ['start' => $start, 'end' => $end];
    }

    /**
     * الاستهلاك الحالي لحدّ معدود.
     *
     * @param  bool  $fresh  الرسائل من الجدول لا من العدّ المخزَّن (دقيقة): لقرارٍ
     *                       نادر يُطرح منه ما ينتظر الإرسال (CampaignMessageLimit)،
     *                       فما خرج في الدقيقة الأخيرة لا يسقط بين الاثنين.
     */
    public static function used(int $organizationId, string $feature, ?Subscription $subscription = null, bool $fresh = false): int
    {
        if (in_array($feature, self::MONTHLY, true)) {
            $subscription ??= Subscription::where('organization_id', $organizationId)->first();

            if (!$subscription) {
                return 0;
            }

            ['start' => $start, 'end' => $end] = self::cycle($subscription);

            $counted = match (true) {
                $feature !== 'message_limit' => self::campaignsIn($organizationId, $start, $end),
                $fresh => self::countMessages($organizationId, $start, $end),
                default => self::messagesIn($organizationId, $start, $end),
            };

            return $counted + self::carried($subscription, $start, $feature);
        }

        return match ($feature) {
            'contacts_limit' => Contact::where('organization_id', $organizationId)->whereNull('deleted_at')->count(),
            'team_limit' => Team::where('organization_id', $organizationId)->count(),
            'canned_replies_limit' => AutoReply::where('organization_id', $organizationId)->whereNull('deleted_at')->count(),
            default => 0,
        };
    }

    /**
     * ما يحمله دفعٌ والاشتراك ساري إلى الشهر الذي يبدؤه: ما استُهلك من الشهر
     * الجاري (ومعه ما حُمل إليه) فوق نصيب ما مضى منه، بحدّ الباقة قبل الدفع.
     *
     * المحمول = min(المستهلك، الحدّ) − الحدّ × (ما مضى ÷ طول الشهر). الدفع (ترقية، إعادة
     * شراء الباقة، تجديد مبكر) يكتب start_date جديداً فيبدأ شهراً جديداً، و:
     * - لو بدأ من صفر لكانت إعادة شراء الباقة في يومها الثالث بعد استهلاكها
     *   كلّها تكلّف عُشر سعرها (الباقي رصيدٌ مستردّ) وتُعيد الرصيد كاملاً.
     * - ولو حمل كل شيء لبدأ من يجدّد قبل نهاية شهره بيومين شهره الجديد
     *   ممتلئاً. نصيب الأيام هو ما دفع ثمنه، والزائد عليه وحده يُحمل.
     *
     * null حين لا اشتراك ساري: انتهى، أو تجربة (لها حدودها)، فالشهر الجديد
     * يبدأ من صفر كما كان. والباقة بلا حدّ لا نصيب يُتجاوز فيها: 0 بلا عدّ.
     * العدّ من الجدول مباشرة لا من العدّ المخزَّن (دقيقة)، وحتى لحظة الدفع:
     * ما بعدها في ثانيتها للشهر الجديد، فلا يُحسب مرّتين.
     *
     * @param  string  $newStart  start_date الذي سيكتبه الدفع ('Y-m-d H:i:s' UTC)، وهو لحظة الدفع
     * @param  int|null  $planInForce  الباقة التي كانت سارية إن كتبت البوّابة
     *                                 الجديدة قبل الدفع، وإلّا باقة الاشتراك الآن
     * @return array{anchor: string, messages: int, campaigns: int}|null
     */
    public static function carryOver(int $organizationId, string $newStart, ?int $planInForce = null): ?array
    {
        $subscription = Subscription::where('organization_id', $organizationId)->first();
        $paidAt = CarbonImmutable::parse($newStart, 'UTC');

        if (!$subscription
            || $subscription->getRawOriginal('status') === 'trial'
            || $subscription->hasEnded($paidAt)) {
            return null;
        }

        ['start' => $start, 'end' => $end] = self::cycle($subscription, $paidAt);
        $plan = \App\Models\SubscriptionPlan::find($planInForce ?? $subscription->plan_id);
        $length = $end->getTimestamp() - $start->getTimestamp();
        $elapsed = min($length, max(0, $paidAt->getTimestamp() - $start->getTimestamp()));

        // الحدّ أولاً ثم العدّ: الباقة بلا حدّ لا تعدّ شيئاً.
        $overShare = function (string $feature, \Closure $count) use ($plan, $subscription, $start, $length, $elapsed): int {
            $limit = \App\Services\SubscriptionService::planFeatureLimit($plan, $feature);

            if ($limit === null) {
                return 0;
            }

            // العدّ صادرٌ ووارد والمنع على الإرسال وحده، فرسائل العملاء بعد
            // بلوغ الحدّ تزيد عليه: ما فوق الحدّ لا يُحمل إلى شهرٍ مدفوع.
            $used = min($limit, $count() + self::carried($subscription, $start, $feature));

            // بالأعداد الصحيحة: floor(100 × 0.29) بالكسور تعطي 28 لا 29.
            return max(0, $used - intdiv($limit * $elapsed, $length));
        };

        return [
            'anchor' => $newStart,
            'messages' => $overShare('message_limit', fn () => self::countMessages($organizationId, $start, $paidAt)),
            'campaigns' => $overShare('campaign_limit', fn () => self::campaignsIn($organizationId, $start, $paidAt)),
        ];
    }

    /**
     * المحمول إلى هذه الدورة (0 إن لم يكن): للشهر الأول بعد الدفع الذي حمله
     * وحده، وما دام start_date هو ما كتبه ذلك الدفع. من كتب start_date غيره
     * (تجديد مجاني بعد الانتهاء، تعديل يدوي) بدأ شهراً لا يحمل شيئاً.
     */
    private static function carried(Subscription $subscription, CarbonImmutable $cycleStart, string $feature): int
    {
        $carried = json_decode((string) $subscription->getRawOriginal('carried_usage'), true);
        $anchor = $subscription->getRawOriginal('start_date');

        if (!is_array($carried)
            || !$anchor
            || ($carried['anchor'] ?? null) !== $anchor
            || !$cycleStart->equalTo(CarbonImmutable::parse($anchor, 'UTC'))) {
            return 0;
        }

        return max(0, (int) ($carried[$feature === 'message_limit' ? 'messages' : 'campaigns'] ?? 0));
    }

    /**
     * موعد تصفير الحدود الشهرية بتوقيت المنشأة.
     *
     * null بلا اشتراك، أو حين لا يبقى الاشتراك سارياً حتى التصفير: تجربة
     * قصيرة، أو اشتراك انتهى. لا يعود شيء في ذلك الموعد بلا تجديد، فلا يُوعد به.
     * الباقة الشهرية تنتهي مع التصفير بالضبط (cycle بحساب valid_until)، فلا
     * تُعدّ منتهية قبله.
     */
    public static function resetsAt(int $organizationId, ?Subscription $subscription = null): ?CarbonImmutable
    {
        $subscription ??= Subscription::where('organization_id', $organizationId)->first();

        if (!$subscription) {
            return null;
        }

        $end = self::cycle($subscription)['end'];
        // القيمة الخام (UTC) لا الـ accessor: ذاك يحوّلها بمنشأة الجلسة.
        // واشتراكٌ انتهى ينتهي قبل نهاية الدورة الجارية حتماً، فيدخل هنا.
        $validUntil = $subscription->getRawOriginal('valid_until');

        if ($validUntil && CarbonImmutable::parse($validUntil, 'UTC')->lessThan($end)) {
            return null;
        }

        return $end->setTimezone(OrganizationTimezone::for($organizationId));
    }

    /**
     * ما تعرضه صفحة الاستهلاك في الويب والتطبيق ولوحة الأدمن: لكل حدّ
     * المستهلك والحدّ والمتبقّي، والشهري منها بموعد تصفيره.
     *
     * limit = null يعني بلا حدّ (-1 في الباقة)، و0 حين لا اشتراك أو انتهى
     * (كما يقرؤه SubscriptionService::featureLimit). التواريخ ISO 8601 بتوقيت
     * المنشأة.
     *
     * @return array{plan: array<string, mixed>, cycle: ?array{start: string, end: string}, limits: list<array<string, mixed>>}
     */
    public static function summary(int $organizationId): array
    {
        $subscription = Subscription::with('plan')->where('organization_id', $organizationId)->first();
        $timezone = OrganizationTimezone::for($organizationId);
        $cycle = $subscription ? self::cycle($subscription) : null;
        $resetsAt = $subscription ? self::resetsAt($organizationId, $subscription)?->toIso8601String() : null;

        $limits = [];

        foreach (self::FEATURES as $feature => $key) {
            $limit = \App\Services\SubscriptionService::featureLimit($organizationId, $feature);
            $monthly = in_array($feature, self::MONTHLY, true);
            // يُعدّ حتى بلا حدّ: صفحة تُفتح عند الطلب، والعدّ بفهرس الشهر.
            $used = self::used($organizationId, $feature, $subscription);

            $limits[] = [
                'key' => $key,
                'period' => $monthly ? 'monthly' : 'total',
                'used' => $used,
                'limit' => $limit,
                'remaining' => $limit === null ? null : max(0, $limit - $used),
                'resets_at' => $monthly ? $resetsAt : null,
            ];
        }

        return [
            'plan' => [
                'name' => $subscription?->plan?->name,
                'status' => $subscription?->getRawOriginal('status'),
                'is_active' => \App\Services\SubscriptionService::isSubscriptionActive((string) $organizationId),
                'valid_until' => OrganizationTimezone::iso($subscription?->getRawOriginal('valid_until'), $timezone),
            ],
            'cycle' => $cycle ? [
                'start' => OrganizationTimezone::iso($cycle['start']->format('Y-m-d H:i:s'), $timezone),
                'end' => OrganizationTimezone::iso($cycle['end']->format('Y-m-d H:i:s'), $timezone),
            ] : null,
            'limits' => $limits,
        ];
    }

    public static function messageUsageKey(int $organizationId, CarbonInterface $cycleStart): string
    {
        return 'subscription_usage:message_limit:' . $organizationId . ':' . $cycleStart->getTimestamp();
    }

    private static function messagesIn(int $organizationId, CarbonImmutable $start, CarbonImmutable $end): int
    {
        return (int) Cache::remember(
            self::messageUsageKey($organizationId, $start),
            self::MESSAGE_USAGE_TTL,
            fn () => self::countMessages($organizationId, $start, $end)
        );
    }

    private static function countMessages(int $organizationId, CarbonImmutable $start, CarbonImmutable $end): int
    {
        return Chat::where('organization_id', $organizationId)
            ->where('created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $end->format('Y-m-d H:i:s'))
            ->whereNull('chat_import_id')
            ->count();
    }

    private static function campaignsIn(int $organizationId, CarbonImmutable $start, CarbonImmutable $end): int
    {
        return Campaign::where('organization_id', $organizationId)
            ->where('created_at', '>=', $start->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $end->format('Y-m-d H:i:s'))
            ->count();
    }
}

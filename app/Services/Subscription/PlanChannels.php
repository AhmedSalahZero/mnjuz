<?php

namespace App\Services\Subscription;

use App\Models\Addon;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\Messaging\Channel;
use App\Services\SubscriptionService;
use App\Services\WebChat\WebChatSettings;
use App\Support\RequestLookupCache;
use Illuminate\Http\JsonResponse;

/**
 * قنوات الباقة: لكل قناة زر في «لوحة الأدمن > الباقات».
 *
 * قناة مقفولة في باقة المنشأة:
 * - لا تُربط، ولا يخرج منها شيء (رد موظف، رد آلي، حملة، API).
 * - رسائل العملاء عليها تصل وتُحفظ وتُحسب من حد الشهر.
 * - فصلها مسموح دائماً.
 *
 * أين تُحفظ:
 * - في metadata.channels، والمفتاح الناقص يعني مفتوحة (باقة أقدم من الميزة).
 * - المحادثة المباشرة وحدها في metadata.addons['Web Chat'] كما كانت دائماً،
 *   والمفتاح الناقص فيها يعني مقفولة.
 *
 * المنشأة في تجربة سارية، أو بلا اشتراك سارٍ، أو بلا باقة: لا يُقفل هنا شيء.
 * فحوص الاشتراك هي التي ترد عليها برسالة التجديد.
 */
final class PlanChannels
{
    /** كود الرفض في ردود JSON وفي فشل الإرسال. */
    public const CODE = 'channel_not_in_plan';

    public const WEB_CHAT_ADDON = 'Web Chat';

    /** @return array<int, string> بترتيب الواجهة */
    public static function all(): array
    {
        return [...Channel::all(), Channel::EMAIL];
    }

    /** هل ترسل المنشأة على هذه القناة؟ القناة الفارغة هي واتساب (صفوف قديمة). */
    public static function allows(int $organizationId, ?string $channel): bool
    {
        $channel = $channel ?: Channel::DEFAULT;

        if ($organizationId <= 0 || !in_array($channel, self::all(), true)) {
            return true;
        }

        return self::allowedBy(SubscriptionService::subscriptionWithPlan($organizationId), $channel);
    }

    /** @param Subscription|null $subscription اشتراك المنشأة مع باقته */
    private static function allowedBy(?Subscription $subscription, string $channel): bool
    {
        // بلا اشتراك سارٍ: فحوص الاشتراك نفسها ترد برسالة التجديد.
        if (!$subscription || $subscription->hasEnded()) {
            return true;
        }

        // إضافة المحادثة المباشرة قد توقفها المنصة كلها، حتى في التجربة.
        if ($channel === Channel::WEBCHAT && !self::webChatOnPlatform()) {
            return false;
        }

        if ($subscription->status === 'trial') {
            return true;
        }

        if (!$subscription->plan) {
            return $channel !== Channel::WEBCHAT;
        }

        return self::openIn($subscription->plan, $channel);
    }

    /** قناة جهة الاتصال. الجهة لازم تكون محمّلة بعمودي organization_id و channel. */
    public static function allowsContact(Contact $contact): bool
    {
        return self::allows((int) $contact->organization_id, $contact->channel);
    }

    /** @return array<int, string> القنوات المقفولة على المنشأة الآن */
    public static function closedFor(int $organizationId): array
    {
        // الاشتراك يُقرأ مرة واحدة لكل القنوات: القوائم في مسارات الـ API بلا ذاكرة طلب.
        $subscription = $organizationId > 0 ? SubscriptionService::subscriptionWithPlan($organizationId) : null;

        return array_values(array_filter(self::all(), fn (string $channel) => !self::allowedBy($subscription, $channel)));
    }

    /** نص الرفض الذي يقرؤه التاجر وموظفوه. */
    public static function message(?string $channel): string
    {
        return __(':channel is not available in your plan. Upgrade your plan to use it.', [
            'channel' => __(Channel::label($channel ?: Channel::DEFAULT)),
        ]);
    }

    /** رد الويب 403 بنفس شكل رفض حد الرسائل. */
    public static function refusal(?string $channel): JsonResponse
    {
        return response()->json(['success' => false, 'message' => self::message($channel), 'code' => self::CODE], 403);
    }

    /** قيمة الزر المحفوظة في الباقة نفسها، بلا نظر إلى اشتراك. */
    public static function openIn(SubscriptionPlan $plan, string $channel): bool
    {
        $metadata = json_decode((string) $plan->metadata, true);
        $metadata = is_array($metadata) ? $metadata : [];

        if ($channel === Channel::WEBCHAT) {
            $addons = $metadata['addons'] ?? [];

            return is_array($addons) && ($addons[self::WEB_CHAT_ADDON] ?? false) === true;
        }

        $channels = $metadata['channels'] ?? [];

        return !is_array($channels) || (bool) ($channels[$channel] ?? true);
    }

    /**
     * صفوف القنوات لصفحات الأسعار.
     *
     * @return array<int, array{channel: string, label: string, available: bool}>
     */
    public static function pricing(SubscriptionPlan $plan): array
    {
        return array_map(fn (string $channel) => [
            'channel' => $channel,
            'label' => __(Channel::label($channel)),
            'available' => self::openIn($plan, $channel),
        ], self::offered());
    }

    /**
     * أزرار القنوات في نموذج الباقة. باقة جديدة تبدأ بكل القنوات مفتوحة.
     *
     * @return array<int, array{channel: string, label: string, open: bool, connected: int}>
     */
    public static function form(?SubscriptionPlan $plan): array
    {
        $connected = $plan ? self::connectedCounts($plan) : [];

        return array_map(fn (string $channel) => [
            'channel' => $channel,
            'label' => __(Channel::label($channel)),
            'open' => $plan === null || self::openIn($plan, $channel),
            'connected' => $connected[$channel] ?? 0,
        ], self::offered());
    }

    /**
     * يضع اختيارات النموذج في metadata الباقة. ما لم يُرسل يبقى كما هو محفوظ:
     * تاب أدمن مفتوح من قبل التحديث يحفظ بلا channels فلا يفتح ما أُقفل.
     *
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>|null  $input  channels من الطلب
     * @param  bool|null  $savedWebChat  قيمة المحادثة المباشرة قبل هذا الحفظ
     */
    public static function applyTo(array $metadata, ?array $input, ?bool $savedWebChat = null): array
    {
        $addons = is_array($metadata['addons'] ?? null) ? $metadata['addons'] : [];

        if (isset($input[Channel::WEBCHAT])) {
            $addons[self::WEB_CHAT_ADDON] = self::bool($input[Channel::WEBCHAT]);
        } elseif (!array_key_exists(self::WEB_CHAT_ADDON, $addons) && $savedWebChat !== null) {
            $addons[self::WEB_CHAT_ADDON] = $savedWebChat;
        }

        $metadata['addons'] = $addons;

        if ($input === null) {
            return $metadata;
        }

        $saved = is_array($metadata['channels'] ?? null) ? $metadata['channels'] : [];
        $metadata['channels'] = [];

        foreach (array_diff(self::all(), [Channel::WEBCHAT]) as $channel) {
            $metadata['channels'][$channel] = self::bool($input[$channel] ?? $saved[$channel] ?? true);
        }

        return $metadata;
    }

    /**
     * كم منشأة على الباقة تستخدم كل قناة الآن، للتنبيه قبل القفل.
     * منشأة التجربة لا تُعد: قفل الباقة لا يوقفها.
     *
     * @return array<string, int>
     */
    public static function connectedCounts(SubscriptionPlan $plan): array
    {
        $organizations = Subscription::query()
            ->where('plan_id', $plan->id)
            ->where('status', '!=', 'trial')
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>=', now()))
            ->select('organization_id');

        $counts = array_fill_keys(self::all(), 0);

        ChannelAccount::query()
            ->whereIn('organization_id', $organizations)
            ->whereIn('channel', array_diff(self::all(), [Channel::WHATSAPP]))
            ->active()
            ->get(['organization_id', 'channel', 'settings'])
            // النافذة الموقوفة من إعداداتها لا تستخدمها المنشأة.
            ->filter(fn (ChannelAccount $account) => $account->channel !== Channel::WEBCHAT || WebChatSettings::for($account)['enabled'])
            ->groupBy('channel')
            ->each(function ($accounts, $channel) use (&$counts) {
                $counts[$channel] = $accounts->unique('organization_id')->count();
            });

        // واتساب ليس صفاً في channel_accounts: مربوط حين يوجد التوكن ورقم الهاتف.
        $counts[Channel::WHATSAPP] = Organization::query()
            ->whereIn('id', $organizations)
            ->get(['id', 'metadata'])
            ->filter(function (Organization $organization) {
                $whatsapp = json_decode((string) $organization->metadata, true)['whatsapp'] ?? [];

                return !empty($whatsapp['access_token']) && !empty($whatsapp['phone_number_id']);
            })
            ->count();

        return $counts;
    }

    /** إضافة المحادثة المباشرة شغالة على المنصة كلها؟ */
    public static function webChatOnPlatform(): bool
    {
        // تُسأل مرة لكل باقة في صفحة الأسعار.
        return RequestLookupCache::remember('addon:platform:' . self::WEB_CHAT_ADDON, fn () => Addon::where('name', self::WEB_CHAT_ADDON)->where('status', 1)->where('is_active', 1)->exists());
    }

    /** @return array<int, string> القنوات التي تعرضها المنصة: بلا المحادثة المباشرة إن أُوقفت إضافتها */
    private static function offered(): array
    {
        return self::webChatOnPlatform() ? self::all() : array_values(array_diff(self::all(), [Channel::WEBCHAT]));
    }

    private static function bool(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}

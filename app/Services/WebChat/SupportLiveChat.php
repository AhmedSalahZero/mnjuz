<?php

namespace App\Services\WebChat;

use App\Http\Controllers\WebChat\WidgetController;
use App\Models\ChannelAccount;
use App\Models\Organization;
use App\Models\User;
use App\Models\WebChatVisitor;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * المحادثة المباشرة مع فريق الدعم من التطبيق.
 *
 * فريق الدعم يردّ من صندوق محادثات منشأة واحدة (waz.support_chat.organization_id)
 * على قناة Web Chat. التاجر لا يكتب اسمه ولا رقمه: صفحة موقّعة تفتح له
 * الـ widget زائراً معروفاً، اسمه «اسم المستخدم - اسم المنشأة».
 *
 * زائر واحد لكل مستخدم ومنشأة، وتوكنه لا يتغيّر بين الفتحات. لو تغيّر لخرج
 * الجهاز الآخر المفتوح عليه إلى نموذج «اكتب اسمك» زائراً مجهولاً.
 */
final class SupportLiveChat
{
    public const ROUTE = 'support.live-chat';
    public const PATH = '/support-chat';
    public const LINK_MINUTES = 2;
    private const META_KEY = 'support_chat';

    public function __construct(private readonly WebChatLeads $leads)
    {
    }

    /** widget فريق الدعم إن كان يستقبل الآن، وإلا null. بشروط ResolveWebChatWidget نفسها. */
    public function widget(): ?ChannelAccount
    {
        $organizationId = (int) config('waz.support_chat.organization_id');

        if ($organizationId <= 0) {
            return null;
        }

        $account = app(WebChatWidgetService::class)->forOrganization($organizationId);

        if (!$account
            || !$account->isActive()
            || !WebChatSettings::for($account)['enabled']
            || !WebChatWidgetService::moduleEnabled($organizationId)
            || !WebChatWidgetService::acceptsInbound($organizationId)
        ) {
            return null;
        }

        return $account;
    }

    public function link(User $user, int $organizationId): string
    {
        return URL::temporarySignedRoute(self::ROUTE, now()->addMinutes(self::LINK_MINUTES), [
            'user' => $user->id,
            'organization' => $organizationId,
            // SetApiLanguage يقرؤه: نصوص الصفحة بلغة التاجر في التطبيق.
            'lang' => self::language($user),
            // رابطان في الثانية نفسها (ضغطتان) يختلفان، فلا يُرفض الثاني كأنه استُعمل.
            'nonce' => Str::random(16),
        ]);
    }

    /** لغة التاجر في التطبيق. users.language قد يُحفظ بحروف كبيرة ("EN"). */
    private static function language(User $user): string
    {
        return strtolower((string) $user->language) === 'en' ? 'en' : 'ar';
    }

    /**
     * الرابط يُفتح مرّة واحدة. لو تسرّب (سجلّ، لقطة شاشة) لا يفتح به أحدٌ
     * محادثة التاجر بعده.
     */
    public function claim(string $signature): bool
    {
        return Cache::add('support_chat_link:' . hash('sha256', $signature), 1, now()->addMinutes(self::LINK_MINUTES + 1));
    }

    /**
     * ما تكتبه الصفحة في localStorage للـ widget (resources/widget/src/core/storage.ts).
     *
     * @return array{token: string, visitorId: string, name: string, channel: ?string}
     */
    public function open(ChannelAccount $account, User $user, Organization $organization): array
    {
        // قفل للمستخدم لا للمنشأة: كل منشآته تُحفظ في users.meta نفسها.
        $lock = Cache::lock("support_chat_open:{$user->id}", 10);

        return $lock->block(5, function () use ($account, $user, $organization) {
            $name = mb_substr(trim($user->first_name . ' ' . $user->last_name) . ' - ' . $organization->name, 0, 191);
            [$visitor, $token] = $this->existing($account, $user, $organization) ?? $this->create($account, $user, $organization, $name);

            if ($visitor->name !== $name) {
                $visitor->forceFill(['name' => $name])->saveQuietly();
            }

            return [
                'token' => $token,
                'visitorId' => (string) $visitor->uuid,
                'name' => $name,
                'channel' => WidgetController::channelFor($visitor),
            ];
        });
    }

    /** @return array{0: WebChatVisitor, 1: string}|null */
    private function existing(ChannelAccount $account, User $user, Organization $organization): ?array
    {
        $saved = $this->saved($user)[(string) $organization->id] ?? null;

        if (!is_array($saved) || !isset($saved['visitor'], $saved['token'])) {
            return null;
        }

        try {
            $token = Crypt::decryptString((string) $saved['token']);
        } catch (DecryptException) {
            return null;
        }

        $visitor = WebChatVisitor::findByToken($account, $token);

        // جهة الاتصال حُذفت: الزائر يبقى مربوطاً بها فلا يرى الردود
        // (ContactObserver يربط من لا جهة له فقط). نبدأ زائراً جديداً.
        if (!$visitor || $visitor->uuid !== $saved['visitor'] || !$visitor->contact()->exists()) {
            return null;
        }

        return [$visitor, $token];
    }

    /** @return array{0: WebChatVisitor, 1: string} */
    private function create(ChannelAccount $account, User $user, Organization $organization, string $name): array
    {
        $token = WebChatVisitor::newToken();
        $phone = $user->phone ? WebChatPhone::lenient((string) $user->phone, null) : null;

        $visitor = WebChatVisitor::create([
            'organization_id' => $account->organization_id,
            'channel_account_id' => $account->id,
            'token_hash' => WebChatVisitor::hashToken($token),
            'name' => $name,
            'phone' => $phone,
            'email' => $user->email ?: null,
            'locale' => $user->language ? strtolower((string) $user->language) : null,
            'first_page_url' => url(self::PATH),
            'last_page_url' => url(self::PATH),
            'last_seen_at' => now(),
        ]);

        // جهة الاتصال فوراً، كما بعد أسئلة البداية: يجدها الموظّف بالاسم.
        $this->leads->capture($account, $visitor, []);

        // users.meta نصّ لا يقرؤه غير هذا الصنف. نقرؤه من القاعدة لا من
        // النسخة المحمّلة، فلا نمحو منشأة أخرى كُتبت بعد تحميلها.
        $meta = $this->meta($user);
        $saved = is_array($meta[self::META_KEY] ?? null) ? $meta[self::META_KEY] : [];
        $saved[(string) $organization->id] = ['visitor' => (string) $visitor->uuid, 'token' => Crypt::encryptString($token)];
        $meta[self::META_KEY] = $saved;
        User::whereKey($user->id)->update(['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);

        return [$visitor->fresh(), $token];
    }

    /** @return array<string, mixed> */
    private function saved(User $user): array
    {
        $meta = $this->meta($user);

        return is_array($meta[self::META_KEY] ?? null) ? $meta[self::META_KEY] : [];
    }

    /** @return array<string, mixed> */
    private function meta(User $user): array
    {
        $meta = json_decode((string) User::whereKey($user->id)->value('meta'), true);

        return is_array($meta) ? $meta : [];
    }
}

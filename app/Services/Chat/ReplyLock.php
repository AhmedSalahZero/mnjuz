<?php

namespace App\Services\Chat;

use App\Events\ConversationReplyLockChanged;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * «منع ردّين في الوقت نفسه» (chat.reply_lock): من يكتب ردّاً في المحادثة الآن.
 *
 * طلبه تاجر واحد فيبقى مطفأً لمن لم يفعّله. حين يعمل: أوّل موظف يكتب يحجز
 * المحادثة TTL_SECONDS ثانية، وصفحته تجدّد الحجز كل PING_SECONDS ما دام
 * يكتب. يُفكّ بإرساله، أو بمسحه ما كتب أو مغادرته المحادثة، أو بانتهاء وقته
 * إن اختفى. والخادم يرفض إرسال غيره ما دام الحجز حيّاً (ReplyGuard).
 *
 * الحجز في الكاش لا في قاعدة البيانات: عمره ثوانٍ ويُكتب مع كل تجديد.
 * expires_at بالملّي ثانية داخل القيمة، فالصلاحية لا تتبع دقّة مخزن الكاش.
 * كل تغيير تحت قفل قصير (Cache::lock) لكي لا يحجز اثنان معاً — يشترط مخزن
 * كاش مشتركاً بين الخوادم (redis) إن كان للتطبيق أكثر من خادم.
 *
 * يُعلَن الحجز والفكّ (ConversationReplyLockChanged)، والتجديد مرّة كل
 * ANNOUNCE_GAP_SECONDS لا مع كل حرف. ولا يُعلن الانتهاء: الصفحات تُخفي
 * القفل بنفسها عند expires_at.
 */
class ReplyLock
{
    public const TTL_SECONDS = 15;
    public const PING_SECONDS = 5;
    public const ANNOUNCE_GAP_SECONDS = 10;

    /** ثوانٍ ينتظرها طلبٌ القفلَ الداخلي قبل أن يجيب بلا حجز (طلب آخر يحجز الآن). */
    private const MUTEX_WAIT_SECONDS = 2;

    /** @param array<string, mixed>|null $metadata */
    public static function enabledIn(?array $metadata): bool
    {
        $chat = is_array($metadata['chat'] ?? null) ? $metadata['chat'] : [];

        return ($chat['reply_lock'] ?? false) === true;
    }

    public static function enabledFor(?Organization $organization): bool
    {
        if (!$organization) {
            return false;
        }

        $metadata = $organization->metadata ? json_decode((string) $organization->metadata, true) : null;

        return self::enabledIn(is_array($metadata) ? $metadata : null);
    }

    /**
     * من يكتب الآن، أو null.
     *
     * @return array{user_id: int, name: string, expires_at: int}|null
     */
    public function holder(int $organizationId, int $contactId): ?array
    {
        $lock = $this->alive(Cache::get($this->key($organizationId, $contactId)), self::nowMs());

        return $lock ? self::visible($lock) : null;
    }

    /**
     * يحجز المحادثة لهذا الموظف أو يجدّد حجزه.
     *
     * @return array{acquired: bool, lock: array{user_id: int, name: string, expires_at: int}|null}
     *         acquired=false مع lock لغيره: زميل يكتب. ومع lock=null أو له: طلب آخر
     *         يحجز في اللحظة نفسها، فيعيد الصفحة المحاولة مع التجديد التالي.
     */
    public function touch(Contact $contact, User $user): array
    {
        $organizationId = (int) $contact->organization_id;
        $contactId = (int) $contact->id;
        $me = (int) $user->id;

        try {
            [$lock, $announce, $acquired] = Cache::lock($this->mutexKey($organizationId, $contactId), self::MUTEX_WAIT_SECONDS + 1)
                ->block(self::MUTEX_WAIT_SECONDS, function () use ($organizationId, $contactId, $me, $user) {
                    $now = self::nowMs();
                    $current = $this->alive(Cache::get($this->key($organizationId, $contactId)), $now);

                    if ($current && $current['user_id'] !== $me) {
                        return [$current, false, false];
                    }

                    $announce = !$current || $now - (int) ($current['announced_at'] ?? 0) >= self::ANNOUNCE_GAP_SECONDS * 1000;
                    $lock = [
                        'user_id' => $me,
                        'name' => self::nameOf($user),
                        'expires_at' => $now + self::TTL_SECONDS * 1000,
                        'announced_at' => $announce ? $now : (int) $current['announced_at'],
                        'at' => $now,
                    ];
                    // يبقى في المخزن أطول قليلاً من صلاحيته: الصلاحية من expires_at.
                    Cache::put($this->key($organizationId, $contactId), $lock, self::TTL_SECONDS + 2);

                    return [$lock, $announce, true];
                });
        } catch (LockTimeoutException) {
            $current = $this->holder($organizationId, $contactId);

            return ['acquired' => false, 'lock' => $current];
        }

        if ($announce) {
            ConversationReplyLockChanged::announce($contact, 'locked', $lock, (int) $lock['at']);
        }

        return ['acquired' => $acquired, 'lock' => self::visible($lock)];
    }

    /** يفكّ حجز هذا الموظف وحده. حجز غيره يبقى، ولا يُعلن فكٌّ لم يحدث. */
    public function release(Contact $contact, int $userId): bool
    {
        $organizationId = (int) $contact->organization_id;
        $contactId = (int) $contact->id;

        // بلا قفل داخلي حين لا حجز له: الإرسال الناجح يمرّ من هنا كل مرّة.
        if (($this->holder($organizationId, $contactId)['user_id'] ?? null) !== $userId) {
            return false;
        }

        try {
            $released = Cache::lock($this->mutexKey($organizationId, $contactId), self::MUTEX_WAIT_SECONDS + 1)
                ->block(self::MUTEX_WAIT_SECONDS, function () use ($organizationId, $contactId, $userId) {
                    $current = $this->alive(Cache::get($this->key($organizationId, $contactId)), self::nowMs());
                    if (!$current || $current['user_id'] !== $userId) {
                        return false;
                    }

                    Cache::forget($this->key($organizationId, $contactId));

                    return true;
                });
        } catch (LockTimeoutException) {
            // ينتهي وحده بعد TTL_SECONDS.
            return false;
        }

        if ($released) {
            ConversationReplyLockChanged::announce($contact, 'released', ['user_id' => $userId, 'name' => null, 'expires_at' => null], self::nowMs());
        }

        return $released;
    }

    /**
     * ما تعرفه الصفحة والتطبيق عند فتح المحادثة (reply_state).
     *
     * @return array{reply_lock_enabled: bool, reply_lock: array{user_id: int, name: string, expires_at: int}|null, reply_lock_ping_seconds: int, server_time: int}
     */
    public function state(Organization $organization, int $contactId): array
    {
        $enabled = self::enabledFor($organization);

        return [
            'reply_lock_enabled' => $enabled,
            'reply_lock' => $enabled ? $this->holder((int) $organization->id, $contactId) : null,
            'reply_lock_ping_seconds' => self::PING_SECONDS,
            'server_time' => self::nowMs(),
        ];
    }

    public static function nowMs(): int
    {
        return (int) now()->getTimestampMs();
    }

    private function key(int $organizationId, int $contactId): string
    {
        return "reply_lock:{$organizationId}:{$contactId}";
    }

    private function mutexKey(int $organizationId, int $contactId): string
    {
        return "reply_lock_mutex:{$organizationId}:{$contactId}";
    }

    /** @return array<string, mixed>|null الحجز إن كان حيّاً، بمعرّف صحيح. */
    private function alive(mixed $lock, int $now): ?array
    {
        if (!is_array($lock) || !isset($lock['user_id'], $lock['expires_at']) || (int) $lock['expires_at'] <= $now) {
            return null;
        }

        $lock['user_id'] = (int) $lock['user_id'];

        return $lock;
    }

    /** @return array{user_id: int, name: string, expires_at: int} */
    private static function visible(array $lock): array
    {
        return [
            'user_id' => (int) $lock['user_id'],
            'name' => (string) ($lock['name'] ?? ''),
            'expires_at' => (int) $lock['expires_at'],
        ];
    }

    private static function nameOf(User $user): string
    {
        return trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
    }
}

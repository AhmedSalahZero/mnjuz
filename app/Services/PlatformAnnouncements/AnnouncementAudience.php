<?php

namespace App\Services\PlatformAnnouncements;

use App\Models\PlatformAnnouncement;
use App\Support\OrganizationRole;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * جمهور رسالة جماعية: منشأة في كل صفّ، ومالكها إن وُجد.
 *
 * المصدر الواحد للعدّ قبل الإرسال (reach) ولصفوف الإرسال نفسه (rows)، فلا
 * يختلف ما يراه الأدمن عمّا يُرسل.
 *
 * - المنشأة: غير محذوفة وغير محظورة، حتى في الاختيار اليدوي.
 * - المالك: صفّ teams بدور owner، ومستخدمه قائم ودوره user. لا
 *   organizations.created_by: المنشأة التي ينشئها الأدمن تحمل رقمه هناك.
 *   مالكان للمنشأة نفسها (بيانات قديمة) يُؤخذ أصغرهما رقماً، فيبقى صفّ واحد.
 * - الإشعار: رمز جهاز ومالكه داخلٌ التطبيق الآن (current_mobile_organization_id)،
 *   كإشعارات المحادثات. الخروج من التطبيق لا يحذف الرمز، وقد يدخل غيره بالجهاز.
 * - الاشتراك: valid_until الخام (UTC) مقابل الآن، وبلا valid_until لا ينتهي —
 *   قاعدة Subscription::hasEnded(). لا الـ accessor: نصٌّ بتوقيت المنشأة.
 *   والفحص بـ EXISTS لا JOIN: organization_id في subscriptions ليس فريداً.
 */
class AnnouncementAudience
{
    /**
     * @param  array{type?: string, plan_ids?: array<int, int>, organization_ids?: array<int, int>}  $audience
     */
    public function rows(array $audience): Builder
    {
        $owners = DB::table('teams as t')
            ->join('users as ou', 'ou.id', '=', 't.user_id')
            ->where('t.role', OrganizationRole::OWNER)
            ->whereNull('t.deleted_at')
            ->whereNull('ou.deleted_at')
            ->where('ou.role', 'user')
            ->groupBy('t.organization_id')
            ->select('t.organization_id', DB::raw('MIN(ou.id) as user_id'));

        $devices = DB::table('device_tokens')
            ->where('model_type', 'User')
            ->select('model_id')
            ->distinct();

        $query = DB::table('organizations as o')
            ->leftJoinSub($owners, 'ow', 'ow.organization_id', '=', 'o.id')
            ->leftJoin('users as u', 'u.id', '=', 'ow.user_id')
            ->leftJoinSub($devices, 'dt', 'dt.model_id', '=', 'u.id')
            ->whereNull('o.deleted_at')
            ->where(fn (Builder $banned) => $banned->whereNull('o.is_banned')->orWhere('o.is_banned', false))
            ->select([
                'o.id as organization_id',
                'u.id as user_id',
                DB::raw("COALESCE(u.email, '') as email"),
                DB::raw('(dt.model_id IS NOT NULL AND u.current_mobile_organization_id IS NOT NULL) as has_device'),
            ]);

        return $this->filter($query, $audience);
    }

    /**
     * كم منشأة في الجمهور، وكم مالكاً تصله القناة، ومن يُتخطّى ولماذا.
     * المالك لعدّة منشآت مالكٌ واحد (رسالة واحدة)، ومنشآته صفوف.
     *
     * @return array{organizations: int, reachable_organizations: int, reachable_owners: int, skipped: array<string, int>}
     */
    public function reach(array $audience, string $channel): array
    {
        $counts = DB::query()->fromSub($this->rows($audience), 'r')
            ->selectRaw('COUNT(*) as organizations')
            ->selectRaw('COUNT(user_id) as owned')
            ->selectRaw('COUNT(DISTINCT user_id) as owners')
            ->selectRaw("COUNT(CASE WHEN user_id IS NOT NULL AND email <> '' THEN 1 END) as email_organizations")
            ->selectRaw("COUNT(DISTINCT CASE WHEN email <> '' THEN user_id END) as email_owners")
            ->selectRaw('COUNT(CASE WHEN user_id IS NOT NULL AND has_device = 1 THEN 1 END) as device_organizations')
            ->selectRaw('COUNT(DISTINCT CASE WHEN has_device = 1 THEN user_id END) as device_owners')
            ->first();

        $organizations = (int) $counts->organizations;
        $owned = (int) $counts->owned;
        $skipped = ['no_owner' => $organizations - $owned];

        [$reachableOrganizations, $reachableOwners] = match ($channel) {
            PlatformAnnouncement::CHANNEL_EMAIL => [(int) $counts->email_organizations, (int) $counts->email_owners],
            PlatformAnnouncement::CHANNEL_PUSH => [(int) $counts->device_organizations, (int) $counts->device_owners],
            default => [$owned, (int) $counts->owners],
        };

        if ($channel === PlatformAnnouncement::CHANNEL_EMAIL) {
            $skipped['no_email'] = $owned - $reachableOrganizations;
        } elseif ($channel === PlatformAnnouncement::CHANNEL_PUSH) {
            $skipped['no_device'] = $owned - $reachableOrganizations;
        }

        return [
            'organizations' => $organizations,
            'reachable_organizations' => $reachableOrganizations,
            'reachable_owners' => $reachableOwners,
            'skipped' => $skipped,
        ];
    }

    private function filter(Builder $query, array $audience): Builder
    {
        $now = now();
        $running = fn (Builder $subscription) => $subscription
            ->whereNull('s.valid_until')
            ->orWhere('s.valid_until', '>=', $now);
        $hasSubscription = fn (callable $condition) => fn (Builder $exists) => $exists
            ->selectRaw('1')
            ->from('subscriptions as s')
            ->whereColumn('s.organization_id', 'o.id')
            ->where($condition);

        return match ($audience['type'] ?? null) {
            'all' => $query,
            'active' => $query->whereExists($hasSubscription($running)),
            'trial' => $query->whereExists($hasSubscription(fn (Builder $s) => $s->where('s.status', 'trial')->where($running))),
            // عكس «نشطة» تماماً: بلا صفّ اشتراك يُحوَّل التاجر إلى الفوترة أيضاً.
            'expired' => $query->whereNotExists($hasSubscription($running)),
            // «المشتركون في باقة كذا»: اشتراكهم فيها سارٍ الآن (قرار المالك).
            'plans' => $query->whereExists($hasSubscription(fn (Builder $s) => $s->whereIn('s.plan_id', $audience['plan_ids'] ?? [])->where($running))),
            'custom' => $query->whereIn('o.id', $audience['organization_ids'] ?? []),
            default => $query->whereRaw('1 = 0'),
        };
    }
}

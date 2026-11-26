<?php

namespace App\Services\PlatformAnnouncements;

use App\Jobs\DispatchPlatformAnnouncementJob;
use App\Models\Organization;
use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementRecipient;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الرسائل الجماعية من جهة الأدمن: جاهزية القنوات، وتحويل ما يختاره في
 * النموذج إلى جمهور، والحفظ والإطلاق، والسجلّ والتفاصيل.
 */
class PlatformAnnouncementService
{
    public function __construct(private AnnouncementAudience $audience)
    {
    }

    /** @return array{in_app: bool, email: bool, push: bool} */
    public function channelReadiness(): array
    {
        return [
            PlatformAnnouncement::CHANNEL_IN_APP => true,
            PlatformAnnouncement::CHANNEL_EMAIL => self::smtpActive(),
            PlatformAnnouncement::CHANNEL_PUSH => self::pushConfigured(),
        ];
    }

    public function channelReady(string $channel): bool
    {
        return $this->channelReadiness()[$channel] ?? false;
    }

    /** الإعداد نفسه الذي يفحصه App\Helpers\Email قبل كل بريد. */
    public static function smtpActive(): bool
    {
        return (string) Setting::where('key', 'smtp_email_active')->value('value') === '1';
    }

    /**
     * ما يحتاجه FcmNotification ليرسل: ملف حساب الخدمة ومعرّف المشروع.
     * لا isConfigured(): ذاك يطلب رمز OAuth من Google عند كل فحص.
     */
    public static function pushConfigured(): bool
    {
        $credentials = (string) config('services.firebase.credentials');

        return $credentials !== '' && is_readable($credentials) && filled(config('services.firebase.project_id'));
    }

    /**
     * ما اختاره الأدمن (uuids) جمهوراً يُحفظ ويُرسل إليه (أرقام). أسماء الباقات
     * تُحفظ معه للسجلّ.
     *
     * @param  array{audience: string, plan_uuids?: array<int, string>, organization_uuids?: array<int, string>}  $input
     * @return array{type: string, plan_ids: array<int, int>, plan_names: array<int, string>, organization_ids: array<int, int>}
     */
    public function resolveAudience(array $input): array
    {
        $plans = $input['audience'] === 'plans'
            ? SubscriptionPlan::whereIn('uuid', $input['plan_uuids'] ?? [])->orderBy('id')->get(['id', 'name'])
            : collect();
        $organizationIds = $input['audience'] === 'custom'
            ? $this->organizationIdsInOrder($input['organization_uuids'] ?? [])
            : [];

        return [
            'type' => $input['audience'],
            'plan_ids' => $plans->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'plan_names' => $plans->pluck('name')->all(),
            'organization_ids' => $organizationIds,
        ];
    }

    /** @return array<int, int> */
    private function organizationIdsInOrder(array $uuids): array
    {
        $ids = Organization::whereIn('uuid', $uuids)->pluck('id', 'uuid');

        return collect($uuids)->map(fn ($uuid) => $ids[$uuid] ?? null)->filter()->map(fn ($id) => (int) $id)->values()->all();
    }

    /** @return array{channel: string, channel_ready: bool, organizations: int, reachable_organizations: int, reachable_owners: int, skipped: array<string, int>} */
    public function preview(string $channel, array $audience): array
    {
        return ['channel' => $channel, 'channel_ready' => $this->channelReady($channel)]
            + $this->audience->reach($audience, $channel);
    }

    /**
     * يحفظ الرسالة ويطلق توزيعها. الطلب نفسه مرّتين (ضغطتان، أو إعادة إرسال
     * النموذج) يُرجع الرسالة الأولى ولا يرسل ثانية: المفتاح الفريد على
     * request_key يرفض الثانية، متتاليةً كانت أو في اللحظة نفسها.
     *
     * إن سقط الإطلاق (الطابور غير متاح) تُحذف الرسالة ويظهر الخطأ: لا تبقى
     * «بانتظار الإرسال» بلا مهمّة، ويعيد الأدمن الإرسال من جديد.
     *
     * بلا معاملة حول الحفظ: طابور sync يتجاهل afterCommit، فتعمل المهمّة
     * داخل المعاملة قبل أن يُرى الصفّ.
     */
    public function create(array $validated, array $audience, User $admin): PlatformAnnouncement
    {
        try {
            $announcement = PlatformAnnouncement::create([
                'channel' => $validated['channel'],
                'title' => $validated['title'],
                'body' => $validated['body'],
                'audience' => $audience,
                'status' => PlatformAnnouncement::STATUS_QUEUED,
                'request_key' => $validated['request_key'],
                'created_by' => $admin->id,
            ]);
        } catch (QueryException $exception) {
            $existing = PlatformAnnouncement::where('request_key', $validated['request_key'])->first();
            if (!$existing || ($exception->errorInfo[0] ?? null) !== '23000') {
                throw $exception;
            }

            return $this->resubmitted($existing, $validated, $audience);
        }

        try {
            Bus::dispatch(new DispatchPlatformAnnouncementJob($announcement->id));
        } catch (\Throwable $exception) {
            $announcement->delete();

            throw $exception;
        }

        return $announcement;
    }

    /**
     * المفتاح نفسه وصل ثانيةً.
     *
     * - بمحتوى آخر: «السابق» في المتصفّح أعاد النموذج بمفتاحه القديم وكُتبت
     *   رسالة أخرى. تُرفض بسبب ظاهر؛ إرجاع الأولى كان يُسقط الثانية في صمت.
     * - بالمحتوى نفسه: ضغطة ثانية، فتعود الأولى كما هي (أُطلقت معها).
     */
    private function resubmitted(PlatformAnnouncement $existing, array $validated, array $audience): PlatformAnnouncement
    {
        $sameAudience = fn (array $stored) => [$stored['type'] ?? null, $stored['plan_ids'] ?? [], $stored['organization_ids'] ?? []]
            === [$audience['type'], $audience['plan_ids'], $audience['organization_ids']];

        if ($existing->channel !== $validated['channel']
            || $existing->title !== $validated['title']
            || $existing->body !== $validated['body']
            || !$sameAudience($existing->audience ?? [])) {
            throw ValidationException::withMessages([
                'request_key' => __('This form was already sent. Reload the page to write a new message.'),
            ]);
        }

        return $existing;
    }

    public function history(): LengthAwarePaginator
    {
        return PlatformAnnouncement::query()
            ->with('creator:id,first_name,last_name')
            ->withCount([
                'recipients as total_count',
                'recipients as pending_count' => fn ($q) => $q->whereIn('status', [PlatformAnnouncementRecipient::STATUS_PENDING, PlatformAnnouncementRecipient::STATUS_SENDING]),
                'recipients as sent_count' => fn ($q) => $q->whereIn('status', [PlatformAnnouncementRecipient::STATUS_SENT, PlatformAnnouncementRecipient::STATUS_READ]),
                'recipients as read_count' => fn ($q) => $q->where('status', PlatformAnnouncementRecipient::STATUS_READ),
                'recipients as failed_count' => fn ($q) => $q->where('status', PlatformAnnouncementRecipient::STATUS_FAILED),
                'recipients as skipped_count' => fn ($q) => $q->where('status', PlatformAnnouncementRecipient::STATUS_SKIPPED),
            ])
            ->latest('id')
            ->paginate(10);
    }

    /**
     * عدد صفوف الرسالة لكل حالة، باستعلام واحد. «قيد الإرسال» تضمّ المحجوز.
     *
     * @return array{total: int, pending: int, sent: int, read: int, failed: int, skipped: int}
     */
    public function counts(PlatformAnnouncement $announcement): array
    {
        $byStatus = PlatformAnnouncementRecipient::where('announcement_id', $announcement->id)
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) as total')
            ->pluck('total', 'status');

        return [
            'total' => (int) $byStatus->sum(),
            'pending' => (int) (($byStatus[PlatformAnnouncementRecipient::STATUS_PENDING] ?? 0) + ($byStatus[PlatformAnnouncementRecipient::STATUS_SENDING] ?? 0)),
            'sent' => (int) ($byStatus[PlatformAnnouncementRecipient::STATUS_SENT] ?? 0),
            'read' => (int) ($byStatus[PlatformAnnouncementRecipient::STATUS_READ] ?? 0),
            'failed' => (int) ($byStatus[PlatformAnnouncementRecipient::STATUS_FAILED] ?? 0),
            'skipped' => (int) ($byStatus[PlatformAnnouncementRecipient::STATUS_SKIPPED] ?? 0),
        ];
    }

    /** فلاتر التفاصيل لكل قناة: النافذة تُقرأ، والبريد والإشعار يُرسلان. */
    public static function statusFilters(string $channel): array
    {
        return $channel === PlatformAnnouncement::CHANNEL_IN_APP
            ? ['unread', 'read', 'skipped']
            : ['sent', 'pending', 'failed', 'skipped'];
    }

    public function recipients(PlatformAnnouncement $announcement, ?string $search, ?string $status): LengthAwarePaginator
    {
        $statuses = match ($status) {
            'unread' => [PlatformAnnouncementRecipient::STATUS_SENT],
            'pending' => [PlatformAnnouncementRecipient::STATUS_PENDING, PlatformAnnouncementRecipient::STATUS_SENDING],
            'sent' => [PlatformAnnouncementRecipient::STATUS_SENT],
            'read', 'failed', 'skipped' => [$status],
            default => null,
        };
        $search = trim((string) $search);

        return PlatformAnnouncementRecipient::query()
            ->where('announcement_id', $announcement->id)
            ->when($statuses !== null && in_array($status, self::statusFilters($announcement->channel), true), fn ($q) => $q->whereIn('status', $statuses))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
                $q->where(function ($match) use ($like) {
                    $match->whereHas('organization', fn ($o) => $o->where('name', 'like', $like))
                        ->orWhereHas('user', fn ($u) => $u->where('email', 'like', $like)
                            ->orWhere(DB::raw("CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, ''))"), 'like', $like));
                });
            })
            ->with(['organization:id,uuid,name', 'user:id,first_name,last_name,email'])
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString();
    }

    /**
     * البحث عن منشأة للاختيار اليدوي: بالاسم أو ببريد المالك أو اسمه.
     * المحظورة تظهر معطّلة: لا تصلها رسالة.
     *
     * @return array{data: array<int, array>, current_page: int, last_page: int, total: int}
     */
    public function searchOrganizations(?string $search, int $page = 1): array
    {
        $search = trim((string) $search);
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';

        $paginator = Organization::query()
            ->select(['id', 'uuid', 'name', 'is_banned'])
            ->when($search !== '', fn ($q) => $q->where(function ($match) use ($like) {
                $match->where('name', 'like', $like)
                    ->orWhereHas('owner.user', fn ($u) => $u->where('email', 'like', $like)
                        ->orWhere(DB::raw("CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, ''))"), 'like', $like));
            }))
            ->with([
                'owner' => fn ($q) => $q->select(['id', 'organization_id', 'user_id', 'role'])->whereNull('deleted_at'),
                'owner.user:id,first_name,last_name,email',
                'subscription' => fn ($q) => $q->select(['id', 'organization_id', 'plan_id', 'status', 'valid_until']),
                'subscription.plan:id,name',
            ])
            ->orderBy('name')
            ->paginate(20, ['*'], 'page', max(1, $page));

        return [
            'data' => collect($paginator->items())->map(function (Organization $organization) {
                $subscription = $organization->subscription;
                $user = $organization->owner?->user;

                return [
                    'uuid' => $organization->uuid,
                    'name' => $organization->name,
                    'owner_name' => $user ? trim($user->first_name . ' ' . $user->last_name) : null,
                    'owner_email' => $user?->email,
                    'plan_name' => $subscription?->plan?->name,
                    'subscription_state' => match (true) {
                        $subscription === null || $subscription->hasEnded() => 'expired',
                        $subscription->status === 'trial' => 'trial',
                        default => 'active',
                    },
                    'selectable' => !$organization->is_banned,
                ];
            })->values()->all(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total' => $paginator->total(),
        ];
    }
}

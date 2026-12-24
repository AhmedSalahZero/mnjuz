<?php

namespace App\Services;

use App\Models\ActivityLog;
use Illuminate\Support\Facades\Log;

/**
 * كتالوج أحداث نشاط المنظمة ونقطة كتابتها الوحيدة.
 *
 * الأحداث معرَّفة صراحةً لا ملتقطة تلقائياً من Eloquent: الملتقَط تلقائياً
 * يُخرج «chats.created id=3279289» وهو صحيح تقنياً بلا معنى للعميل، بينما
 * المعرَّف يُخرج «أحمد أرسل رسالة إلى نورة» وهو ما يُقرأ ويُصدَّر ويُبحث فيه.
 *
 * الكتابة لا تُفشل العملية الأصلية أبداً: تسجيلُ أن موظفاً حذف عميلاً أقلّ
 * أهميةً من نجاح الحذف نفسه، فأي خطأ هنا يُبتلع ويُكتب في سجلّ الأخطاء.
 */
class ActivityLogger
{
    // الحساب والجلسة
    public const LOGIN = 'login';
    public const LOGOUT = 'logout';
    public const ORGANIZATION_SWITCHED = 'organization_switched';

    // جهات الاتصال
    public const CONTACT_CREATED = 'contact_created';
    public const CONTACT_UPDATED = 'contact_updated';
    public const CONTACT_DELETED = 'contact_deleted';
    public const CONTACT_BLOCKED = 'contact_blocked';
    public const CONTACT_UNBLOCKED = 'contact_unblocked';
    public const CONTACT_IMPORTED = 'contact_imported';

    // المحادثات
    public const MESSAGE_SENT = 'message_sent';
    public const TEMPLATE_SENT = 'template_sent';
    public const MEDIA_SENT = 'media_sent';
    public const CHAT_DELETED = 'chat_deleted';
    public const CHAT_IMPORT_STARTED = 'chat_import_started';
    public const CHAT_IMPORT_COMPLETED = 'chat_import_completed';
    public const CHAT_IMPORT_FAILED = 'chat_import_failed';
    public const CHAT_IMPORT_ROLLED_BACK = 'chat_import_rolled_back';

    // التذاكر
    public const TICKET_ASSIGNED = 'ticket_assigned';
    public const TICKET_CLOSED = 'ticket_closed';
    public const TICKET_REOPENED = 'ticket_reopened';

    // الفريق
    public const TEAM_MEMBER_INVITED = 'team_member_invited';
    public const TEAM_MEMBER_REMOVED = 'team_member_removed';
    public const TEAM_MEMBER_ROLE_CHANGED = 'team_member_role_changed';
    public const TEAM_MEMBER_RESTORED = 'team_member_restored';

    // الحملات والقوالب
    public const CAMPAIGN_CREATED = 'campaign_created';
    public const CAMPAIGN_DELETED = 'campaign_deleted';
    public const TEMPLATE_CREATED = 'template_created';
    public const TEMPLATE_DELETED = 'template_deleted';

    // الإعدادات والمجموعات
    public const SETTINGS_UPDATED = 'settings_updated';
    public const CONTACT_GROUP_CREATED = 'contact_group_created';
    public const CONTACT_GROUP_UPDATED = 'contact_group_updated';
    public const CONTACT_GROUP_DELETED = 'contact_group_deleted';
    public const AUTO_REPLY_UPDATED = 'auto_reply_updated';
    public const SHORTCUT_CREATED = 'shortcut_created';
    public const SHORTCUT_DELETED = 'shortcut_deleted';

    // تقييمات العملاء
    public const RATING_RECEIVED = 'rating_received';
    public const RATING_DELETED = 'rating_deleted';

    // لامورا
    public const LUMORA_CONNECTED = 'lumora_connected';
    public const LUMORA_DISCONNECTED = 'lumora_disconnected';
    public const LUMORA_FILE_OPENED = 'lumora_file_opened';
    public const LUMORA_BOOKING_CREATED = 'lumora_booking_created';
    public const LUMORA_BOOKING_RESCHEDULED = 'lumora_booking_rescheduled';
    public const LUMORA_BOOKING_CANCELLED = 'lumora_booking_cancelled';
    public const LUMORA_CLIENT_CREATED = 'lumora_client_created';

    // سلة
    public const SALLA_CONNECTED = 'salla_connected';
    public const SALLA_DISCONNECTED = 'salla_disconnected';

    /** أيام الاحتفاظ قبل الحذف — تُعرض للمستخدم في الصفحة. */
    public const RETENTION_DAYS = 7;

    /**
     * ذاكرة الطلب الواحد لحالة الميزة لكل منشأة.
     *
     * isSubscriptionFeatureEnabled يستعلم قاعدة البيانات في كل نداء، والتسجيل
     * يقع على مسارات ساخنة — كل رسالة تُرسل — فبدون هذا الحفظ نضيف استعلاماً
     * لكل فعل. الحفظ داخل الطلب فقط، فتغيير الباقة يسري على الطلب التالي.
     *
     * @var array<int, bool>
     */
    private static array $featureCache = [];

    /** هل ميزة سجلّ النشاط مفعّلة في باقة المنشأة؟ */
    public static function featureEnabled($organizationId): bool
    {
        $id = (int) $organizationId;
        if ($id === 0) {
            return false;
        }

        return self::$featureCache[$id] ??= SubscriptionService::isSubscriptionFeatureEnabled((string) $id, 'activity_log');
    }

    /**
     * وصفٌ عربي لكل حدث. %s موضع اسم الشيء (عميل، عضو، حملة…).
     * الجملة مبنية للمعلوم بلا اسم الفاعل — الاسم يُعرض في عموده الخاص.
     *
     * @return array<string, string>
     */
    public static function catalog(): array
    {
        return [
            self::LOGIN => 'سجّل دخوله',
            self::LOGOUT => 'سجّل خروجه',
            self::ORGANIZATION_SWITCHED => 'انتقل إلى نشاط تجاري آخر',

            self::CONTACT_CREATED => 'أضاف العميل «%s»',
            self::CONTACT_UPDATED => 'عدّل بيانات العميل «%s»',
            self::CONTACT_DELETED => 'حذف العميل «%s»',
            self::CONTACT_BLOCKED => 'حظر العميل «%s»',
            self::CONTACT_UNBLOCKED => 'رفع الحظر عن العميل «%s»',
            self::CONTACT_IMPORTED => 'استورد جهات اتصال',

            self::MESSAGE_SENT => 'أرسل رسالة إلى «%s»',
            self::TEMPLATE_SENT => 'أرسل قالباً إلى «%s»',
            self::MEDIA_SENT => 'أرسل ملفاً إلى «%s»',
            self::CHAT_DELETED => 'حذف محادثة «%s»',
            self::CHAT_IMPORT_STARTED => 'بدأ استيراد محادثات من الملف «%s»',
            self::CHAT_IMPORT_COMPLETED => 'اكتمل استيراد محادثات الملف «%s»',
            self::CHAT_IMPORT_FAILED => 'فشل استيراد محادثات الملف «%s»',
            self::CHAT_IMPORT_ROLLED_BACK => 'تراجع عن استيراد محادثات الملف «%s»',

            self::TICKET_ASSIGNED => 'أسند تذكرة «%s»',
            self::TICKET_CLOSED => 'أغلق تذكرة «%s»',
            self::TICKET_REOPENED => 'أعاد فتح تذكرة «%s»',

            self::TEAM_MEMBER_INVITED => 'دعا العضو «%s» للفريق',
            self::TEAM_MEMBER_REMOVED => 'أزال العضو «%s» من الفريق',
            self::TEAM_MEMBER_ROLE_CHANGED => 'غيّر دور العضو «%s»',
            self::TEAM_MEMBER_RESTORED => 'استعاد العضو «%s»',

            self::CAMPAIGN_CREATED => 'أنشأ حملة «%s»',
            self::CAMPAIGN_DELETED => 'حذف حملة «%s»',
            self::TEMPLATE_CREATED => 'أنشأ قالب «%s»',
            self::TEMPLATE_DELETED => 'حذف قالب «%s»',

            self::LUMORA_CONNECTED => 'ربط لامورا',
            self::LUMORA_DISCONNECTED => 'فصل لامورا',
            self::LUMORA_FILE_OPENED => 'فتح ملف العميل «%s» من لامورا',
            self::LUMORA_BOOKING_CREATED => 'حجز موعداً للعميل «%s» في لامورا',
            self::LUMORA_BOOKING_RESCHEDULED => 'غيّر موعد حجز للعميل «%s» في لامورا',
            self::LUMORA_BOOKING_CANCELLED => 'ألغى حجزاً للعميل «%s» في لامورا',
            self::LUMORA_CLIENT_CREATED => 'أضاف «%s» إلى عملاء لامورا',

            self::SALLA_CONNECTED => 'ربط متجر سلة',
            self::SALLA_DISCONNECTED => 'فصل متجر سلة',

            self::SETTINGS_UPDATED => 'عدّل إعدادات النشاط التجاري',
            self::CONTACT_GROUP_CREATED => 'أنشأ مجموعة «%s»',
            self::CONTACT_GROUP_UPDATED => 'عدّل مجموعة «%s»',
            self::CONTACT_GROUP_DELETED => 'حذف مجموعة «%s»',
            self::AUTO_REPLY_UPDATED => 'عدّل الردود التلقائية',
            self::SHORTCUT_CREATED => 'أنشأ اختصار «%s»',
            self::SHORTCUT_DELETED => 'حذف اختصار «%s»',

            self::RATING_RECEIVED => 'قيّم العميل «%s» الخدمة',
            self::RATING_DELETED => 'حذف تقييم العميل «%s»',
        ];
    }

    /** تجميع الأحداث لمرشِّح الصفحة. */
    public static function groups(): array
    {
        return [
            'account' => [self::LOGIN, self::LOGOUT, self::ORGANIZATION_SWITCHED],
            'contacts' => [self::CONTACT_CREATED, self::CONTACT_UPDATED, self::CONTACT_DELETED,
                self::CONTACT_BLOCKED, self::CONTACT_UNBLOCKED, self::CONTACT_IMPORTED,
                self::LUMORA_FILE_OPENED, self::LUMORA_BOOKING_CREATED, self::LUMORA_BOOKING_RESCHEDULED,
                self::LUMORA_BOOKING_CANCELLED, self::LUMORA_CLIENT_CREATED],
            'chats' => [self::MESSAGE_SENT, self::TEMPLATE_SENT, self::MEDIA_SENT, self::CHAT_DELETED,
                self::CHAT_IMPORT_STARTED, self::CHAT_IMPORT_COMPLETED, self::CHAT_IMPORT_FAILED, self::CHAT_IMPORT_ROLLED_BACK],
            'tickets' => [self::TICKET_ASSIGNED, self::TICKET_CLOSED, self::TICKET_REOPENED],
            'team' => [self::TEAM_MEMBER_INVITED, self::TEAM_MEMBER_REMOVED, self::TEAM_MEMBER_ROLE_CHANGED,
                self::TEAM_MEMBER_RESTORED],
            'campaigns' => [self::CAMPAIGN_CREATED, self::CAMPAIGN_DELETED, self::TEMPLATE_CREATED, self::TEMPLATE_DELETED],
            'settings' => [self::SETTINGS_UPDATED, self::CONTACT_GROUP_CREATED, self::CONTACT_GROUP_UPDATED, self::CONTACT_GROUP_DELETED,
                self::AUTO_REPLY_UPDATED, self::SHORTCUT_CREATED, self::SHORTCUT_DELETED,
                self::LUMORA_CONNECTED, self::LUMORA_DISCONNECTED, self::SALLA_CONNECTED, self::SALLA_DISCONNECTED],
            'ratings' => [self::RATING_RECEIVED, self::RATING_DELETED],
        ];
    }

    /** الجملة المقروءة لصفّ سجلّ. */
    public static function describe(string $event, ?string $subjectLabel = null): string
    {
        $template = self::catalog()[$event] ?? $event;

        if (!str_contains($template, '%s')) {
            return $template;
        }

        return sprintf($template, $subjectLabel !== null && $subjectLabel !== '' ? $subjectLabel : '—');
    }

    /**
     * تسجيل حدث. المنظمة والمستخدم يُستنتجان من الجلسة إن لم يُمرّرا، لأن
     * أغلب نقاط الاستدعاء داخل طلب مُصادَق عليه.
     */
    public static function log(
        string $event,
        ?string $subjectLabel = null,
        ?string $subjectType = null,
        $subjectId = null,
        array $properties = [],
        ?int $organizationId = null,
        ?int $userId = null,
        ?string $userName = null
    ): void {
        try {
            $organizationId = $organizationId ?? self::currentOrganizationId();
            if (!$organizationId || !self::featureEnabled($organizationId)) {
                return;
            }

            $user = auth()->user();
            $userId = $userId ?? ($user?->id);
            if ($userName === null && $user) {
                $userName = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: $user->email;
            }

            $request = request();

            ActivityLog::create([
                'organization_id' => $organizationId,
                'user_id' => $userId,
                'user_name' => $userName ? mb_substr($userName, 0, 191) : null,
                'event' => $event,
                'subject_type' => $subjectType,
                'subject_id' => is_numeric($subjectId) ? (int) $subjectId : null,
                'subject_label' => $subjectLabel !== null ? mb_substr($subjectLabel, 0, 191) : null,
                'properties' => $properties ?: null,
                'ip' => $request?->ip(),
                'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // التسجيل خدمةٌ للعملية لا شرطٌ لها.
            Log::warning('ActivityLogger failed', ['event' => $event, 'error' => $e->getMessage()]);
        }
    }

    /**
     * المنظمة الحالية: الويب من الجلسة، والتطبيق من عمود المستخدم.
     */
    private static function currentOrganizationId(): ?int
    {
        $sessionOrg = null;
        try {
            $sessionOrg = session()->get('current_organization');
        } catch (\Throwable $e) {
            $sessionOrg = null;
        }

        if ($sessionOrg) {
            return (int) $sessionOrg;
        }

        $user = auth()->user();

        return $user?->current_mobile_organization_id ? (int) $user->current_mobile_organization_id : null;
    }
}

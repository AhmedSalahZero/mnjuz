<?php

namespace App\Services;

use App\Events\ContactUpdated;
use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\Contact;
use App\Services\Email\EmailCampaignSender;
use App\Services\Messaging\Channel;
use App\Services\Messaging\ChannelOutboundSender;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * الانسحاب من الرسائل التسويقية: من يُعلَّم، ومتى يُحترم.
 *
 * العلامة contacts.marketing_opted_out_at يكتبها إجراء «Remove from Group» في
 * المسارات (ويُلغيها «Resubscribe to marketing») والتاجر من صفحة جهة الاتصال.
 * كانت تُكتب على صفٍّ واحد وتُقرأ عند إنشاء سجلّات الحملة وحده، فبقيت ثغرات
 * تُوصل الحملة إلى من طلب إيقافها:
 *
 *  - صفوف أخرى للرقم نفسه (صيغ قديمة «966…» و«+966 5…») تبقى في مجموعاتها.
 *  - جهة اتصال تُحذف ثم تعود برسالة جديدة: صفٌّ جديد بلا علامة.
 *  - سجلّات حملة أُنشئت قبل الانسحاب: الإرسال، وإعادة المحاولة، و«إعادة إرسال
 *    الفاشل» لا تنظر في العلامة.
 *
 * هذه الخدمة نقطة واحدة لكل ذلك، فلا تتباعد القواعد بين المسارات.
 */
class MarketingOptOut
{
    /** رمز الفشل على سجلّ الحملة الذي أُغلق بلا إرسال. نصّ لا رقم: لا يُخلط بأكواد Meta. */
    public const FAILURE_CODE = 'marketing_opted_out';

    public const FAILURE_MESSAGE = 'This contact opted out of marketing messages.';

    /** سبب المحاولة في campaign_message_attempts، بجوار «Contact missing or deleted». */
    public const ATTEMPT_REASON = 'Contact opted out of marketing';

    /** ما يقرؤه التاجر في سجلّ الحملة (WhatsappErrorExplainer / whatsappErrors.js). */
    public const EXPLANATION = 'The contact opted out of marketing, so this campaign was not sent to them.';

    /** أقلّ من هذا ليس رقم مشترك: لا يُعدّ صفّان «الشخص نفسه» برقم ناقص. */
    private const MIN_DIGITS = 8;

    /**
     * أرقام الهاتف في SQL، بسلسلة REPLACE نفسها في Contact::scopeSearchTerm و
     * ContactsImport::findExistingContact. لا REGEXP_REPLACE: لا يستعمله شيء
     * في المشروع، ويحتاج MySQL 8.
     */
    private const DIGITS_SQL = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";

    // ───────────────────── الكتابة ─────────────────────

    /**
     * يعلّم الشخص منسحباً: هذا الصفّ وكل صفّ حيّ للرقم نفسه في المنشأة.
     *
     * $leaveGroups للمسار وحده: «Remove from Group» يُخرجه من كل المجموعات.
     * التاجر من صفحة جهة الاتصال يعلّم فقط، فالتراجع لا يخسر عضوياته.
     *
     * الإزالة والعلامة في معاملة واحدة: فشلُ العلامة كان يترك جهة الاتصال
     * خارج مجموعاتها وغير معلَّمة، فتصلها حملة «الكل» بلا أثر.
     *
     * @return array<int, int> معرّفات الصفوف المعنيّة
     */
    public function optOut(Contact $contact, bool $leaveGroups = false): array
    {
        $newlyMarked = [];

        $ids = DB::transaction(function () use ($contact, $leaveGroups, &$newlyMarked) {
            $ids = $this->sameNumberIds($contact);
            $newlyMarked = DB::table('contacts')->whereIn('id', $ids)->whereNull('marketing_opted_out_at')->pluck('id')->all();

            // الشخص انسحب يوم طلب أوّل مرّة: التاريخ الأقدم بين صفوفه يُعمَّم،
            // وصفٌّ معلَّم أصلاً يبقى على تاريخه (الذي يُحتجّ به عند المراجعة).
            $earliest = DB::table('contacts')->whereIn('id', $ids)->min('marketing_opted_out_at');
            $at = $earliest !== null ? (string) $earliest : Carbon::now()->format('Y-m-d H:i:s');

            if ($leaveGroups) {
                $this->leaveOrganizationGroups((int) $contact->organization_id, $ids);
            }

            $this->markOptedOut($ids, $at);

            // من القاعدة لا من الذاكرة: الكائن قد يكون قديماً، وصفٌّ معلَّم أصلاً يبقى على تاريخه.
            $current = DB::table('contacts')->where('id', $contact->id)->value('marketing_opted_out_at') ?? $at;
            $contact->forceFill(['marketing_opted_out_at' => (string) $current])->syncOriginalAttribute('marketing_opted_out_at');

            return $ids;
        }, 3);

        $this->announceChanged($newlyMarked);

        return $ids;
    }

    /**
     * يُعلن الشاشات المفتوحة بكل صفّ تغيّرت علامته فعلاً، والصفوف التوأم معه.
     *
     * @param  array<int, int|string>  $contactIds
     */
    private function announceChanged(array $contactIds): void
    {
        if ($contactIds === []) {
            return;
        }

        Contact::whereIn('id', $contactIds)->get()->each(
            fn (Contact $row) => ContactUpdated::announce($row, ['marketing_opted_out'], ContactUpdated::VIA_MARKETING)
        );
    }

    /**
     * يُعيد الشخص إلى الرسائل التسويقية: صفوفه كلّها، والمحذوف منها أيضاً —
     * وإلّا ورث الصفّ الجديد علامةَ المحذوف حين يعود العميل برسالة.
     *
     * لا UPDATE إن لم يكن منسحباً: Contact بلا timestamps، والكتابة الفارغة
     * ضجيجٌ في كل مرور على العقدة.
     *
     * @return array<int, string> معرّف الصفّ ← تاريخ انسحابه الذي مُسح
     */
    public function resubscribe(Contact $contact): array
    {
        $digits = self::phoneDigits($this->rawPhone($contact));

        $rows = DB::table('contacts')
            ->where('organization_id', $contact->organization_id)
            ->whereNotNull('marketing_opted_out_at')
            ->where(function ($query) use ($contact, $digits) {
                $query->where('id', $contact->id);
                if ($digits !== null) {
                    $query->orWhereRaw(self::DIGITS_SQL . ' IN (?, ?)', [$digits, '00' . $digits]);
                }
            })
            ->pluck('marketing_opted_out_at', 'id');

        if ($rows->isNotEmpty()) {
            DB::table('contacts')->whereIn('id', $rows->keys()->all())->update(['marketing_opted_out_at' => null]);
        }

        $contact->forceFill(['marketing_opted_out_at' => null])->syncOriginalAttribute('marketing_opted_out_at');

        $this->announceChanged($rows->keys()->all());

        return $rows->map(fn ($at) => (string) $at)->all();
    }

    /** نقطة تُستبدل في الاختبار وحده: فشلٌ بعد إزالة المجموعات يجب أن يُرجعها. */
    protected function leaveOrganizationGroups(int $organizationId, array $contactIds): void
    {
        // جدول الربط لا يحمل organization_id، فالحصر يجري عبر المجموعات نفسها.
        $groupIds = DB::table('contact_groups')
            ->where('organization_id', $organizationId)
            ->whereNull('deleted_at')
            ->pluck('id');

        if ($groupIds->isEmpty()) {
            return;
        }

        DB::table('contact_contact_group')
            ->whereIn('contact_id', $contactIds)
            ->whereIn('contact_group_id', $groupIds->all())
            ->delete();
    }

    protected function markOptedOut(array $contactIds, string $at): void
    {
        DB::table('contacts')
            ->whereIn('id', $contactIds)
            ->whereNull('marketing_opted_out_at')
            ->update(['marketing_opted_out_at' => $at]);
    }

    // ───────────────────── الصفوف الجديدة ─────────────────────

    /**
     * تاريخ انسحاب الرقم إن سبق أن انسحب في المنشأة، ولو كان صفّه محذوفاً.
     *
     * يمرّ به كل إنشاء لجهة اتصال (ContactObserver)، فاستعلامٌ واحد على مدى
     * فهرس الانسحاب (organization_id, marketing_opted_out_at): المنسحبون قلّة
     * والإنشاء بالآلاف في الاستيراد.
     */
    public function inheritedOptOutAt(int $organizationId, ?string $phone): ?string
    {
        $digits = self::phoneDigits($phone);
        if ($digits === null || $organizationId <= 0) {
            return null;
        }

        $at = DB::table('contacts')
            ->where('organization_id', $organizationId)
            ->whereNotNull('marketing_opted_out_at')
            ->whereRaw(self::DIGITS_SQL . ' IN (?, ?)', [$digits, '00' . $digits])
            ->min('marketing_opted_out_at');

        return $at !== null ? (string) $at : null;
    }

    /**
     * أرقام المنشأة المنسحبة (بما فيها المحذوفة) ← أقدم تاريخ، لإدراجٍ بالجملة
     * لا يمرّ بالمراقب (ChatImport\ContactResolver).
     *
     * @return array<string, string>
     */
    public function optedOutNumbers(int $organizationId): array
    {
        $numbers = [];

        DB::table('contacts')
            ->where('organization_id', $organizationId)
            ->whereNotNull('marketing_opted_out_at')
            ->whereNotNull('phone')
            ->get(['phone', 'marketing_opted_out_at'])
            ->each(function ($row) use (&$numbers) {
                $digits = self::phoneDigits($row->phone);
                $at = (string) $row->marketing_opted_out_at;
                if ($digits !== null && (!isset($numbers[$digits]) || $at < $numbers[$digits])) {
                    $numbers[$digits] = $at;
                }
            });

        return $numbers;
    }

    /** الأرقام وحدها، و«00» الدولية كـ«+»؛ null لما لا يصلح هويةً لشخص. */
    public static function phoneDigits(?string $phone): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $phone);

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return strlen($digits) >= self::MIN_DIGITS ? $digits : null;
    }

    /**
     * صفوف الشخص في منشأته: هذا الصفّ وكل صفّ حيّ رقمه بالأرقام نفسها.
     *
     * فحصٌ داخل فهرس (organization_id, phone) لمنشأة واحدة، يجري عند الانسحاب
     * وحده (ضغطة عميل أو زرّ تاجر) لا عند كل إرسال.
     *
     * @return array<int, int>
     */
    public function sameNumberIds(Contact $contact): array
    {
        $digits = self::phoneDigits($this->rawPhone($contact));

        if ($digits === null) {
            return [(int) $contact->id];
        }

        $ids = DB::table('contacts')
            ->where('organization_id', $contact->organization_id)
            ->whereNull('deleted_at')
            ->whereRaw(self::DIGITS_SQL . ' IN (?, ?)', [$digits, '00' . $digits])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique(array_merge([(int) $contact->id], $ids)));
    }

    /** الرقم المحفوظ لا المعروض: encryptPhoneNumber يُخفي الرقم في الذاكرة للموظّف. */
    private function rawPhone(Contact $contact): ?string
    {
        return $contact->getRawOriginal('phone') ?? $contact->getAttribute('phone');
    }

    // ───────────────────── الحملات ─────────────────────

    /**
     * هل يُمنع إرسال هذه الحملة إلى هذا الصفّ الآن؟
     *
     * علامة الصفّ نفسه، وللبريد أيضاً أيّ صفّ حيّ بالعنوان نفسه — قاعدة جمهور
     * البريد في CampaignAudienceService::emailQuery: السجلّ على أقدم صفّ
     * للعنوان، والانسحاب قد يكون على صفٍّ آخر له (تيليجرام مثلاً).
     *
     * التوائم برقمها لا تُفحص هنا: تُعلَّم لحظة الانسحاب (optOut)، وفحصها عند
     * كل رسالة يعني مسحاً لكل رسالة في حملة بعشرات الآلاف.
     */
    public function blocksCampaignSend(?Contact $contact, ?Campaign $campaign): bool
    {
        if ($contact === null) {
            return false;
        }

        if ($contact->marketing_opted_out_at !== null) {
            return true;
        }

        if ($campaign === null || $campaign->channel !== Channel::EMAIL) {
            return false;
        }

        $email = mb_strtolower(trim((string) $contact->email));
        if ($email === '') {
            return false;
        }

        return DB::table('contacts')
            ->where('organization_id', $campaign->organization_id)
            ->whereNull('deleted_at')
            ->whereNotNull('marketing_opted_out_at')
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->exists();
    }

    /** metadata السجلّ المُغلق: شكل ردّ ChannelOutboundSender::failure بلا success. */
    public static function failureMetadata(): string
    {
        $response = ChannelOutboundSender::failure(self::FAILURE_MESSAGE, self::FAILURE_CODE);
        unset($response->success);

        return json_encode($response);
    }

    public static function isOptOutFailure(?string $metadata): bool
    {
        return EmailCampaignSender::failureCode($metadata) === self::FAILURE_CODE;
    }

    /**
     * سجلٌّ فاشل «حسمه» الانسحاب: لا إعادة له. رمزنا على السجلّ، أو صفّه
     * معلَّم (فشلَ لسببٍ آخر ثم انسحب صاحبه).
     *
     * توأم SQL هو whereNotClosedByOptOut: إن اختلفا بقيت حملةٌ «جارية» تنتظر
     * إعادةً لن تُجدول أبداً.
     */
    public static function closedByOptOut(CampaignLog $log): bool
    {
        if (self::isOptOutFailure($log->getRawOriginal('metadata'))) {
            return true;
        }

        return $log->contact?->marketing_opted_out_at !== null;
    }

    /** @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $logs على campaign_logs */
    public static function whereNotClosedByOptOut($logs)
    {
        return $logs
            ->where(fn ($query) => $query->whereNull('campaign_logs.metadata')
                ->orWhere('campaign_logs.metadata', 'not like', '%"code":"' . self::FAILURE_CODE . '"%'))
            ->whereNotExists(fn ($optedOut) => $optedOut->selectRaw('1')
                ->from('contacts')
                ->whereColumn('contacts.id', 'campaign_logs.contact_id')
                ->whereNotNull('contacts.marketing_opted_out_at'));
    }

    /** إعادة إرسال البريد: لا عنوان انسحب أيّ صفّ حيّ له. */
    public static function whereAddressNotOptedOut($logs, int $organizationId)
    {
        return $logs->whereNotExists(fn ($row) => $row->selectRaw('1')
            ->from('contacts as c')
            ->whereColumn('c.id', 'campaign_logs.contact_id')
            ->whereExists(fn ($optedOut) => $optedOut->selectRaw('1')
                ->from('contacts as o')
                ->where('o.organization_id', $organizationId)
                ->whereNull('o.deleted_at')
                ->whereNotNull('o.marketing_opted_out_at')
                ->whereRaw('LOWER(TRIM(o.email)) = LOWER(TRIM(c.email))')));
    }

    /**
     * حالة الانسحاب للتطبيق (القائمة والتفاصيل وردّ التعديل). القيمة في
     * القاعدة UTC بلا منطقة، فتُرسل ISO 8601 صريحة.
     *
     * @return array{marketing_opted_out: bool, marketing_opted_out_at_iso: ?string}
     */
    public static function payload(Contact $contact): array
    {
        $raw = $contact->getRawOriginal('marketing_opted_out_at') ?? $contact->getAttribute('marketing_opted_out_at');

        return [
            'marketing_opted_out' => $raw !== null,
            'marketing_opted_out_at_iso' => $raw !== null ? Carbon::parse((string) $raw, 'UTC')->toIso8601String() : null,
        ];
    }
}

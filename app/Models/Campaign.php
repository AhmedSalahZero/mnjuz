<?php

namespace App\Models;

use App\Helpers\DateTimeHelper;
use App\Http\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Campaign extends Model {
    use HasFactory;
    use HasUuid;

    protected $guarded = [];
    public $timestamps = false;

    /** جمهور المجموعة: contact_group_id، و0 = كل جهات الاتصال (القيمة القديمة). */
    public const AUDIENCE_GROUP = 'group';

    /** جمهور «جهات اتصال محددة»: قائمة campaign_contacts. */
    public const AUDIENCE_CONTACTS = 'contacts';

    /** @var list<string> */
    public const AUDIENCES = [self::AUDIENCE_GROUP, self::AUDIENCE_CONTACTS];

    /**
     * contact_group_id لحملة «جهات اتصال محددة».
     *
     * لا 0 ولا NULL: كلاهما «كل المنشأة» عند من يقرأ العمود بالطريقة القديمة
     * (CampaignAudienceService بلا قائمة، SendCampaignJob، عامل طابور لم يُعَد
     * تشغيله بعد النشر). -1 لا يطابق مجموعة، فالقارئ القديم لا يجد أحداً.
     */
    public const NO_CONTACT_GROUP = -1;

    /** كما في Contact و Chat: القيمة الافتراضية تظهر على الكائن فوراً. */
    protected $attributes = [
        'channel' => \App\Services\Messaging\Channel::DEFAULT,
    ];

    /**
     * وقت الإنشاء يُكتب هنا بتوقيت UTC كبقيّة ما يكتبه PHP ($timestamps معطّل).
     * كان يُترك لافتراضي القاعدة فيُكتب بتوقيت خادمها، وحدّ الحملات الشهري
     * يقارنه ببداية الشهر من تاريخ الدفع.
     */
    protected static function booted(): void
    {
        static::creating(function (Campaign $campaign) {
            if (!array_key_exists('created_at', $campaign->getAttributes())) {
                $campaign->setAttribute('created_at', now()->format('Y-m-d H:i:s'));
            }
        });
    }

    /**
     * حملة قالب (واتساب) أم حملة رسالة حرّة (بقيّة القنوات)؟
     *
     * نسأل عن القناة لا عن وجود template_id: الحملة القديمة قد تحمل قالباً
     * محذوفاً، والسؤال عن القناة يُجيب دائماً.
     */
    public function isTemplateCampaign(): bool
    {
        return ($this->channel ?? \App\Services\Messaging\Channel::DEFAULT)
            === \App\Services\Messaging\Channel::WHATSAPP;
    }

    /**
     * الرسالة الحرّة: {"text": "...", "media": {"url", "type", "name"}|null}
     *
     * @return array{text: string, media: ?array}
     */
    public function messagePayload(): array
    {
        $decoded = $this->message_payload ? json_decode($this->message_payload, true) : null;

        if (!is_array($decoded)) {
            return ['text' => '', 'media' => null];
        }

        return [
            'text' => (string) ($decoded['text'] ?? ''),
            'media' => is_array($decoded['media'] ?? null) ? $decoded['media'] : null,
        ];
    }

    /**
     * قيمة من حمولة الرسالة غير النصّ والمرفق: موضوع البريد، القالب المحفوظ
     * الذي أُنشئت منه ({uuid, name})، لغة التذييل. messagePayload() تبقى
     * بشكلها كما هي — مُرسِلات القنوات تعتمد عليه.
     */
    public function payloadValue(string $key, mixed $default = null): mixed
    {
        $decoded = $this->message_payload ? json_decode($this->message_payload, true) : null;

        return is_array($decoded) && array_key_exists($key, $decoded) ? $decoded[$key] : $default;
    }

    public function channelAccount()
    {
        return $this->belongsTo(ChannelAccount::class, 'channel_account_id', 'id');
    }

    public function getCreatedAtAttribute($value)
    {
        return DateTimeHelper::convertToOrganizationTimezone($value)->toDateTimeString();
    }

    public function getDeletedAtAttribute($value)
    {
        if ($value === null) {
            return null;
        }

        return DateTimeHelper::convertToOrganizationTimezone($value)->toDateTimeString();
    }

    public function getScheduledAtAttribute($value)
    {
        return DateTimeHelper::convertToOrganizationTimezone($value)->toDateTimeString();
    }

    public function organization(): BelongsTo {
        return $this->belongsTo(Organization::class, 'organization_id', 'id');
    }

    public function template(): BelongsTo {
        return $this->belongsTo(Template::class, 'template_id', 'id');
    }

    public function contactGroup(): BelongsTo {
        return $this->belongsTo(ContactGroup::class, 'contact_group_id', 'id');
    }

    public function campaignLogs(): HasMany {
        return $this->hasMany(CampaignLog::class, 'campaign_id', 'id');
    }

    /** من اختارهم التاجر في حملة «جهات اتصال محددة». */
    public function selectedContacts(): BelongsToMany {
        return $this->belongsToMany(Contact::class, 'campaign_contacts', 'campaign_id', 'contact_id');
    }

    public function targetsSelectedContacts(): bool
    {
        return $this->audience === self::AUDIENCE_CONTACTS;
    }

    /**
     * قائمة الجمهور كما يسألها CampaignAudienceService: null لحملة المجموعة،
     * ومعرّفات المختارين لحملة المحددة — والقائمة الفارغة تعني لا أحد.
     *
     * @return list<int>|null
     */
    public function recipientContactIds(): ?array
    {
        if (!$this->targetsSelectedContacts()) {
            return null;
        }

        return DB::table('campaign_contacts')
            ->where('campaign_id', $this->id)
            ->pluck('contact_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** عدد المختارين؛ صفر لحملة المجموعة. */
    public function selectedContactsCount(): int
    {
        if (!$this->targetsSelectedContacts()) {
            return 0;
        }

        return DB::table('campaign_contacts')->where('campaign_id', $this->id)->count();
    }

    public function contactsCount(){
        return $this->campaignLogs->count();
    }

    public function contactGroupCount(){
        return $this->contactGroup ? $this->contactGroup->contacts->count() : 0;
    }

    public function sentCount(){
        return $this->campaignLogs()
            ->where('status', 'success')
            ->whereHas('chat', function ($query) {
                $query->whereIn('status', ['accepted', 'sent', 'delivered', 'read']);
            })
            ->count();
    }

    public function deliveryCount(){
        return $this->campaignLogs()
            ->where('status', 'success')
            ->whereHas('chat', function ($query) {
                $query->whereIn('status', ['delivered', 'read']);
            })
            ->count();
    }

    public function failedCount(){
        $failedToSendCount = $this->campaignLogs()->where('status', 'failed')->count();

        $chatFailedCount = $this->campaignLogs()
            ->where('status', 'success')
            ->whereHas('chat', function ($query) {
                $query->where('status', 'failed');
            })
            ->count();

        return $failedToSendCount + $chatFailedCount;
    }

    public function readCount(){
        return $this->campaignLogs()
            ->where('status', 'success')
            ->whereHas('chat', function ($query) {
                $query->where('status', 'read');
            })
            ->count();
    }

    public function getCounts(){
        // البريد بلا صفوف chats: النتيجة على السجلّ نفسه، والتسليم والقراءة
        // لا يُتتبّعان (صفر). الأعمدة نفسها ليقرأها كل عارضٍ كما هو.
        if (($this->channel ?? \App\Services\Messaging\Channel::DEFAULT) === \App\Services\Messaging\Channel::EMAIL) {
            return $this->campaignLogs()
                ->selectRaw('
                    COUNT(*) as total_message_count,
                    SUM(CASE WHEN campaign_logs.status = "success" THEN 1 ELSE 0 END) as total_sent_count,
                    0 as total_delivered_count,
                    SUM(CASE WHEN campaign_logs.status = "failed" THEN 1 ELSE 0 END) as total_failed_count,
                    0 as total_read_count
                ')
                ->where('campaign_logs.campaign_id', $this->id)
                ->first();
        }

        return $this->campaignLogs()
            ->selectRaw('
                COUNT(*) as total_message_count,
                SUM(CASE WHEN campaign_logs.status = "success" AND chat.status IN ("accepted", "sent", "delivered", "read") THEN 1 ELSE 0 END) as total_sent_count,
                SUM(CASE WHEN campaign_logs.status = "success" AND chat.status IN ("delivered", "read") THEN 1 ELSE 0 END) as total_delivered_count,
                SUM(CASE WHEN campaign_logs.status = "failed" THEN 1 ELSE 0 END) + 
                    SUM(CASE WHEN campaign_logs.status = "success" AND chat.status = "failed" THEN 1 ELSE 0 END) as total_failed_count,
                SUM(CASE WHEN campaign_logs.status = "success" AND chat.status = "read" THEN 1 ELSE 0 END) as total_read_count
            ')
            ->leftJoin('chats as chat', 'chat.id', '=', 'campaign_logs.chat_id')
            ->where('campaign_logs.campaign_id', $this->id)
            ->first();
    }
}

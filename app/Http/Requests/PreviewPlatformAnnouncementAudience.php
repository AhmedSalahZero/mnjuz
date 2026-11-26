<?php

namespace App\Http\Requests;

use App\Models\Organization;
use App\Models\PlatformAnnouncement;
use App\Models\SubscriptionPlan;
use App\Support\CampaignContactSelection;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * القناة والجمهور في الرسالة الجماعية: يُتحقّق منهما للعدّ قبل الإرسال
 * وللإرسال نفسه (StorePlatformAnnouncement يرث القواعد).
 *
 * القوائم تُقبل مصفوفةً أو نصّ JSON لمصفوفة، كقائمة جهات الحملة.
 */
class PreviewPlatformAnnouncementAudience extends FormRequest
{
    /** سقف الاختيار اليدوي، كحدّ «جهات اتصال محددة» في الحملات. */
    public const MAX_ORGANIZATIONS = 5000;

    public function authorize(): bool
    {
        // المسار خلف auth:admin و admin.developer.
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['plan_uuids', 'organization_uuids'] as $field) {
            if ($this->has($field)) {
                $this->merge([$field => CampaignContactSelection::normalize($this->input($field))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'channel' => ['required', 'string', Rule::in(PlatformAnnouncement::CHANNELS)],
            'audience' => ['required', 'string', Rule::in(PlatformAnnouncement::AUDIENCES)],
            'plan_uuids' => ['exclude_unless:audience,plans', 'required', 'array', 'min:1', $this->existing(SubscriptionPlan::class, __('Some of the selected plans were not found.'))],
            'organization_uuids' => ['exclude_unless:audience,custom', 'required', 'array', 'min:1', 'max:' . self::MAX_ORGANIZATIONS, $this->existing(Organization::class, __('Some of the selected organizations were not found.'))],
        ];
    }

    /**
     * كل عنصر في القائمة uuid لصفّ قائم. قاعدة واحدة للقائمة كلها: قاعدة لكل
     * عنصر تعني استعلاماً لكل عنصر، والقائمة قد تبلغ الآلاف.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     */
    private function existing(string $model, string $message): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($model, $message) {
            if (!is_array($value)) {
                return;
            }

            $uuids = array_values(array_unique(array_filter($value, 'is_string')));
            $query = $model::whereIn('uuid', $uuids);
            if ($model === SubscriptionPlan::class) {
                $query->where('status', '!=', 'deleted');
            }

            if (count($uuids) !== count($value) || $query->count() !== count($uuids)) {
                $fail($message);
            }
        };
    }

    /** الجمهور كما يُحفظ ويُرسل إليه. */
    public function audience(): array
    {
        return app(\App\Services\PlatformAnnouncements\PlatformAnnouncementService::class)->resolveAudience($this->validated());
    }
}

<?php

namespace App\Http\Requests;

use App\Models\PlatformAnnouncement;
use App\Services\PlatformAnnouncements\AnnouncementAudience;
use App\Services\PlatformAnnouncements\PlatformAnnouncementService;
use Illuminate\Validation\Validator;

/**
 * إرسال الرسالة الجماعية: عنوان ونصّ فقط، بحدود القناة المختارة.
 *
 * يُرفض قبل الحفظ: قناة غير مُعدّة على الخادم (بريد بلا SMTP، إشعار بلا
 * Firebase)، وجمهور لا يصل أحداً منه على تلك القناة.
 */
class StorePlatformAnnouncement extends PreviewPlatformAnnouncementAudience
{
    public function rules(): array
    {
        $limits = PlatformAnnouncement::LIMITS[$this->input('channel')] ?? PlatformAnnouncement::LIMITS[PlatformAnnouncement::CHANNEL_IN_APP];

        return parent::rules() + [
            // سطر جديد في العنوان يصير ترويسة إضافية في البريد.
            'title' => ['required', 'string', 'max:' . $limits['title'], 'not_regex:/[\r\n]/'],
            'body' => ['required', 'string', 'max:' . $limits['body']],
            'request_key' => ['required', 'uuid'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $channel = (string) $this->input('channel');
            if (!app(PlatformAnnouncementService::class)->channelReady($channel)) {
                $validator->errors()->add('channel', $channel === PlatformAnnouncement::CHANNEL_EMAIL
                    ? __('Email is not set up. Turn on SMTP in the settings first.')
                    : __('Push notifications are not set up on the server.'));

                return;
            }

            $reach = app(AnnouncementAudience::class)->reach($this->audience(), $channel);
            if ($reach['reachable_owners'] === 0) {
                $validator->errors()->add('audience', __('Nobody in this audience can receive this message on the chosen channel.'));
            }
        });
    }
}

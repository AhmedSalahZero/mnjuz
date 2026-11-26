<?php

namespace App\Services\ChatImport;

use App\Services\SubscriptionService;
use Illuminate\Support\Facades\DB;

/**
 * هل تتّسع باقة المنشأة لما سيُضيفه الاستيراد؟
 *
 * جهات الاتصال حدٌّ إجمالي: بلوغه يمنع الإضافة فقط، فيُسمح بالوصول إليه لا
 * بتجاوزه. والرسائل حدٌّ شهري لا يُحسب منه المستورد (تاريخه قديم)، فالسقف
 * على الملف نفسه: لا يتجاوز رسائل الشهر.
 */
final class ChatImportLimits
{
    /** @return string|null رسالة الرفض، أو null إن اتّسعت الباقة. */
    public static function check(int $organizationId, int $newContacts, int $newMessages): ?string
    {
        if (!SubscriptionService::isSubscriptionActive((string) $organizationId)) {
            return __('Your subscription is not active. Renew it to import conversations.');
        }

        $contactLimit = SubscriptionService::featureLimit($organizationId, 'contacts_limit');
        if ($contactLimit !== null && $newContacts > 0) {
            $current = DB::table('contacts')->where('organization_id', $organizationId)->whereNull('deleted_at')->count();

            if ($current + $newContacts > $contactLimit) {
                return __('This file would create :new new contacts, but your plan allows only :available more (limit :limit). Upgrade your plan or import a smaller file.', [
                    'new' => number_format($newContacts),
                    'available' => number_format(max(0, $contactLimit - $current)),
                    'limit' => number_format($contactLimit),
                ]);
            }
        }

        // حدّ الرسائل شهري، والمستورد تاريخٌ قديم لا يُحسب من الشهر (PlanUsage).
        // فلا يستهلك رصيد الشهر ولا يُقاس به؛ لكن الملف الواحد لا يتجاوز
        // حدّ الشهر، وإلا صار الاستيراد بلا سقف.
        $messageLimit = SubscriptionService::featureLimit($organizationId, 'message_limit');
        if ($messageLimit !== null && $newMessages > $messageLimit) {
            return __("This file has :new new messages, but your plan's monthly message limit is :limit. Import a smaller file or upgrade your plan.", [
                'new' => number_format($newMessages),
                'limit' => number_format($messageLimit),
            ]);
        }

        return null;
    }
}

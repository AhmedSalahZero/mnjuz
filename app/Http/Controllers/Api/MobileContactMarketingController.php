<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\MobileApi;
use App\Http\Controllers\Controller;
use App\Services\ActivityLogger;
use App\Services\ContactService;
use App\Services\MarketingOptOut;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * تطبيق الجوال: إلغاء الاشتراك في العروض لجهة اتصال، أو إعادته.
 *
 *   PUT /api/v1/contacts/{uuid|id}/marketing   {"opted_out": true|false}
 *
 * كزرّ صفحة جهة الاتصال في الويب (ContactController::marketing): العلامة وحدها
 * لصفوف الرقم كلّها، والمجموعات كما هي. انظر MOBILE_CONTACT_MARKETING.md.
 */
class MobileContactMarketingController extends Controller
{
    use MobileApi;

    public function update(Request $request, string $contact): JsonResponse
    {
        $organizationId = $this->organizationId($request);
        $lang = getApiLang();

        $found = (new ContactService($organizationId))->findInOrganizationByIdOrUuid($contact);
        if (!$found) {
            return $this->fail(404, __('Contact not found', [], $lang));
        }

        // حارس تعديل جهة الاتصال نفسه في التطبيق (ApiController::updateContact).
        if (!SubscriptionService::isSubscriptionActive((string) $organizationId)) {
            return $this->fail(403, __('Please renew or subscribe to a plan to continue!', [], $lang));
        }

        $validator = Validator::make($request->all(), ['opted_out' => 'required|boolean']);
        if ($validator->fails()) {
            return $this->fail(422, $validator->errors()->first(), $validator->errors()->toArray());
        }

        $optOut = $request->boolean('opted_out');
        $service = app(MarketingOptOut::class);
        $affected = $optOut ? count($service->optOut($found)) : count($service->resubscribe($found));

        // المنشأة صراحةً: مسارات التطبيق بلا جلسة يُستنتج منها.
        ActivityLogger::log(
            ActivityLogger::CONTACT_UPDATED,
            trim(($found->first_name ?? '') . ' ' . ($found->last_name ?? '')) ?: $found->phone,
            'contact',
            $found->id,
            ['marketing_opted_out' => $optOut, 'source' => 'mobile'],
            $organizationId
        );

        return $this->ok(array_merge(
            ['uuid' => (string) $found->uuid],
            MarketingOptOut::payload($found),
            ['affected_contacts' => $affected]
        ), __('Request processed successfully', [], $lang));
    }
}

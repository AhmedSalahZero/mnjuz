<?php

namespace App\Services\Lumora;

use App\Models\Template;

/**
 * القوالب التي تصلح لقاعدة لامورا: معتمدة، ومتغيّراتها في المتن وحده.
 *
 * القاعدة لا تملك ملفاً لرأس صورة أو فيديو، ولا قيمة لزر رابط متغيّر أو
 * كوبون، فهذه القوالب لا تُعرض ولا تُقبل.
 */
final class LumoraTemplateRules
{
    /** @return array{variables: int, buttons: list<array{index: int, text: string}>}|null null = لا يصلح. */
    public static function shape(Template $template): ?array
    {
        if ($template->status !== 'APPROVED' || $template->trashed()) {
            return null;
        }

        $metadata = json_decode((string) $template->getRawOriginal('metadata'), true);
        if (!is_array($metadata) || !empty($metadata['parameter_format']) && strtoupper((string) $metadata['parameter_format']) === 'NAMED') {
            return null;
        }

        $variables = 0;
        $buttons = [];
        $locationText = \App\Services\LocationRequest\TemplateLocationButton::decode($template->location_request ?? null)['text'] ?? null;

        foreach ((array) ($metadata['components'] ?? []) as $component) {
            $type = strtoupper((string) ($component['type'] ?? ''));

            if ($type === 'HEADER') {
                $format = strtoupper((string) ($component['format'] ?? 'TEXT'));
                if ($format !== 'TEXT' || str_contains((string) ($component['text'] ?? ''), '{{')) {
                    return null;
                }
            } elseif ($type === 'BODY') {
                preg_match_all('/\{\{\s*(\d+)\s*\}\}/', (string) ($component['text'] ?? ''), $m);
                $variables = $m[1] === [] ? 0 : max(array_map('intval', $m[1]));
            } elseif ($type === 'BUTTONS') {
                foreach (array_values((array) ($component['buttons'] ?? [])) as $index => $button) {
                    $kind = strtoupper((string) ($button['type'] ?? ''));
                    if ($kind === 'COPY_CODE' || $kind === 'OTP' || ($kind === 'URL' && str_contains((string) ($button['url'] ?? ''), '{{'))) {
                        return null;
                    }
                    // زر «طلب الموقع» له payload خاص به عند الإرسال.
                    if ($kind === 'QUICK_REPLY' && trim((string) ($button['text'] ?? '')) !== $locationText) {
                        $buttons[] = ['index' => $index, 'text' => (string) ($button['text'] ?? '')];
                    }
                }
            } elseif ($type === 'CAROUSEL') {
                return null;
            }
        }

        return ['variables' => $variables, 'buttons' => $buttons];
    }
}

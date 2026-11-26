<?php

namespace App\Support;

/**
 * قائمة «جهات اتصال محددة» كما تصل في طلب إنشاء الحملة (contact_uuids).
 *
 * شكلان مقبولان:
 *  - نصّ JSON لمصفوفة: ما يرسله الويب دائماً، والتطبيق في multipart. الطلب
 *    multipart (ملف الترويسة) يقطع PHP فيه ما بعد max_input_vars (1000)
 *    بلا خطأ، فلو أُرسلت القائمة حقولاً لحُفظت الحملة لبعض المختارين.
 *  - مصفوفة: من طلب JSON.
 *
 * ما سواهما يُترك كما هو ليرفضه التحقّق برسالته.
 */
final class CampaignContactSelection
{
    public static function normalize(mixed $value): mixed
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);

            if (!is_array($decoded) || !array_is_list($decoded)) {
                return $value;
            }

            $value = $decoded;
        }

        if (!is_array($value)) {
            return $value;
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                return $value;
            }
        }

        $uuids = array_filter(array_map('trim', $value), fn (string $uuid) => $uuid !== '');

        return array_values(array_unique($uuids));
    }
}

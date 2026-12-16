<?php

namespace Modules\FlowBuilder\Support;

/**
 * الكلمات المفتاحية التي تشغّل مساراً.
 *
 * كانت تُخزَّن كما كتبها المستخدم وتُطابَق بـ FIND_IN_SET، وهي تقسم على «,»
 * فقط ولا تقصّ الفراغات: «hi, hello» تُطابق hi وحدها لأن العنصر الثاني
 * « hello»، و«مرحبا، عرض» عنصرٌ واحد لأن الفاصلة العربية ليست فاصلاً، وكل
 * سطرٍ في الحقل لا يُطابَق. وعلامة الترقيم في الرسالة («hi!») تُفشل المطابقة.
 */
final class KeywordMatcher
{
    /** @return string[] الكلمات منظّفة: بلا فراغات حولها، بأحرف صغيرة، بلا تكرار. */
    public static function split(?string $keywords): array
    {
        $parts = preg_split('/[,،\r\n]+/u', (string) $keywords) ?: [];
        $clean = [];

        foreach ($parts as $part) {
            $part = self::normalizeText($part);

            if ($part !== '' && !in_array($part, $clean, true)) {
                $clean[] = $part;
            }
        }

        return $clean;
    }

    /** الصيغة المخزّنة: a,b — أو null إن لم تبقَ كلمة. */
    public static function normalize(?string $keywords): ?string
    {
        $list = self::split($keywords);

        return $list === [] ? null : implode(',', $list);
    }

    /**
     * الرسالة كلها كلمةٌ مفتاحية، أو تحوي إحداها كلمةً أو عبارةً كاملة.
     */
    /** الرسالة كلها كلمة من الكلمات، لا جملة تحويها. */
    public static function matchesWhole(string $message, ?string $keywords): bool
    {
        $text = self::fold(self::normalizeText($message));

        return $text !== '' && collect(self::split($keywords))->contains(fn ($keyword) => self::fold($keyword) === $text);
    }

    public static function matches(string $message, ?string $keywords): bool
    {
        $text = self::fold(self::normalizeText($message));

        if ($text === '') {
            return false;
        }

        $padded = ' ' . $text . ' ';

        foreach (self::split($keywords) as $keyword) {
            $keyword = self::fold($keyword);

            // كلمةٌ من تشكيل وحده تصير فارغة: لا تُطابق كل رسالة.
            if ($keyword === '') {
                continue;
            }

            if ($keyword === $text || str_contains($padded, ' ' . $keyword . ' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * الحرف العربي لا هيئة كتابته، عند المطابقة وحدها.
     *
     * مسار الإيقاف في المنشأة 92 كلمته «ايقاف تلقي الأعلانات»، وزرّ القالب
     * «إيقاف تلقي الإعلانات»: مئات الضغطات لم تُشغّله، فلم يُعلَّم أحد منسحباً.
     * الهمزات على الألف، والتاء المربوطة، والألف المقصورة، والياء الفارسية،
     * والتشكيل والتطويل — يكتبها كلٌّ على هواه ولوحة مفاتيحه.
     *
     * split() وnormalize() لا تمرّان به: التاجر يرى كلمته كما كتبها.
     */
    private static function fold(string $text): string
    {
        // التشكيل (فتحة… سكون، والمدّة والهمزة فوق/تحت الحرف) والألف الخنجرية والتطويل.
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text) ?? $text;

        $text = strtr($text, [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي', 'ی' => 'ي',
        ]);

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /** أحرف صغيرة، وعلامات الترقيم فراغات (الرموز كالإيموجي تبقى: قد تكون هي الكلمة). */
    private static function normalizeText(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/\p{P}+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }
}

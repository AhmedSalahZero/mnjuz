<?php

namespace Tests\Unit\FlowBuilder;

use Modules\FlowBuilder\Support\KeywordMatcher;
use PHPUnit\Framework\TestCase;

/**
 * الكلمة المفتاحية تُطابَق بحروفها العربية لا بهيئة كتابتها.
 *
 * العطل من الإنتاج (المنشأة 92): مسار الإيقاف كلمته «ايقاف تلقي الأعلانات»،
 * وقوالب الحملات زرّها «إيقاف تلقي الإعلانات». مئات الضغطات لم تُشغّل المسار،
 * فلم يُنزع أحد من مجموعاته ولم يُعلَّم منسحباً، ووصلته الحملة التالية.
 *
 * التوحيد عند المطابقة وحدها: التخزين (normalize) يُبقي ما كتبه التاجر.
 */
class KeywordMatcherArabicFoldingTest extends TestCase
{
    /** النصّ كما وصل من الإنتاج، والكلمة كما كتبها التاجر. */
    public function test_the_production_stop_phrase_matches(): void
    {
        $this->assertTrue(KeywordMatcher::matches('إيقاف تلقي الإعلانات', 'ايقاف تلقي الأعلانات'));
        $this->assertTrue(KeywordMatcher::matches('ايقاف تلقي الاعلانات', 'إيقاف تلقي الإعلانات'));
    }

    public function test_alef_madda_and_wasla_fold_to_alef(): void
    {
        $this->assertTrue(KeywordMatcher::matches('آخر العروض', 'اخر العروض'));
        $this->assertTrue(KeywordMatcher::matches('ٱلغاء', 'الغاء'));
    }

    public function test_taa_marbuta_matches_haa(): void
    {
        $this->assertTrue(KeywordMatcher::matches('ايقاف الرسائل التسويقيه', 'ايقاف الرسائل التسويقية'));
    }

    public function test_alef_maqsura_and_farsi_yeh_match_yaa(): void
    {
        $this->assertTrue(KeywordMatcher::matches('الغاء الاشتراك نهائى', 'الغاء الاشتراك نهائي'));
        $this->assertTrue(KeywordMatcher::matches('غیر مهتم', 'غير مهتم'));
    }

    public function test_tashkeel_and_tatweel_are_ignored(): void
    {
        $this->assertTrue(KeywordMatcher::matches('إِيقَافُ العُرُوض', 'ايقاف العروض'));
        $this->assertTrue(KeywordMatcher::matches('ايقـــاف العروض', 'ايقاف العروض'));
    }

    // ---------------------------------------- ما يجب ألّا يتغيّر

    /** التوحيد لا يُرخي المطابقة إلى أجزاء الكلمات. */
    public function test_whole_word_matching_is_kept(): void
    {
        $this->assertFalse(KeywordMatcher::matches('ايقافات العروض', 'إيقاف'));
        $this->assertFalse(KeywordMatcher::matches('مرحبا', 'إيقاف'));
    }

    /** كلمة من تشكيل وحده تصير فارغة، ولا تُطابق كل رسالة. */
    public function test_a_keyword_of_only_marks_never_matches(): void
    {
        $this->assertFalse(KeywordMatcher::matches('أي رسالة', 'ـــ'));
        $this->assertFalse(KeywordMatcher::matches('أي رسالة', 'َُ'));
    }

    /** التاجر يرى كلمته كما كتبها: الحفظ لا يمسّ الهمزات ولا التاء المربوطة. */
    public function test_storage_keeps_the_merchants_spelling(): void
    {
        $this->assertSame('إيقاف تلقي الإعلانات,رسالة', KeywordMatcher::normalize('إيقاف تلقي الإعلانات، رسالة'));
        $this->assertSame(['إيقاف', 'نهائى'], KeywordMatcher::split('إيقاف, نهائى'));
    }
}

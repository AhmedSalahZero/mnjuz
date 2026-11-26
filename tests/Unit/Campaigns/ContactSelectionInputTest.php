<?php

namespace Tests\Unit\Campaigns;

use App\Support\CampaignContactSelection;
use PHPUnit\Framework\TestCase;

/**
 * قائمة «جهات اتصال محددة» كما تصل في الطلب.
 *
 * الويب يرسلها نصّ JSON واحداً: الطلب يصير multipart حين يُرفع ملف
 * الترويسة، وفيه يقطع PHP ما بعد max_input_vars (1000) بلا خطأ — فتُحفظ
 * حملةٌ لجزء من المختارين. والتطبيق قد يرسلها مصفوفة في JSON. الشكلان
 * يصيران مصفوفة واحدة بلا تكرار، وما سواهما يبقى كما هو ليرفضه التحقّق.
 */
class ContactSelectionInputTest extends TestCase
{
    public function test_a_json_string_becomes_a_list(): void
    {
        $this->assertSame(['a-1', 'b-2'], CampaignContactSelection::normalize('["a-1","b-2"]'));
    }

    public function test_an_array_is_trimmed_deduplicated_and_reindexed(): void
    {
        $this->assertSame(
            ['a-1', 'b-2'],
            CampaignContactSelection::normalize([' a-1 ', 'b-2', 'a-1', '', '  '])
        );
    }

    public function test_duplicates_inside_a_json_string_are_removed(): void
    {
        $this->assertSame(['a-1'], CampaignContactSelection::normalize('["a-1","a-1"]'));
    }

    public function test_an_empty_json_list_stays_an_empty_list(): void
    {
        $this->assertSame([], CampaignContactSelection::normalize('[]'));
    }

    /** نصّ ليس JSON مصفوفةٍ يبقى كما هو، فتردّه قاعدة array برسالة مفهومة. */
    public function test_anything_that_is_not_a_list_is_left_for_validation(): void
    {
        $this->assertSame('not json', CampaignContactSelection::normalize('not json'));
        $this->assertSame('"a-1"', CampaignContactSelection::normalize('"a-1"'));
        $this->assertSame('5', CampaignContactSelection::normalize('5'));
        $this->assertNull(CampaignContactSelection::normalize(null));
    }

    /** عنصر غير نصّي لا يُحوَّل نصّاً بصمت — تردّه قاعدة contact_uuids.*. */
    public function test_a_list_with_non_text_items_is_left_for_validation(): void
    {
        $input = ['a-1', ['nested'], 'b-2'];

        $this->assertSame($input, CampaignContactSelection::normalize($input));
    }
}

<?php

namespace Tests\Feature\PlatformAnnouncements;

use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * الجدولان بفهارسهما المسمّاة (الاسم التلقائي يتجاوز 64 حرفاً في MySQL)،
 * وكل نصّ في صفحات الرسائل الجماعية مترجم.
 */
class SchemaAndTranslationsTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private const ADMIN_FILES = [
        'resources/js/Pages/Admin/PlatformAnnouncement/Index.vue',
        'resources/js/Pages/Admin/PlatformAnnouncement/Create.vue',
        'resources/js/Pages/Admin/PlatformAnnouncement/Show.vue',
        'resources/js/Pages/Admin/PlatformAnnouncement/labels.js',
        'resources/js/Components/PlatformAnnouncementOrganizationPicker.vue',
    ];

    /** النافذة يراها كل مالك، بأي لغة اختارها. */
    private const OWNER_FILES = [
        'resources/js/Components/PlatformAnnouncementModal.vue',
    ];

    public function test_both_tables_exist_with_their_named_indexes(): void
    {
        $this->assertTrue(Schema::hasColumns('platform_announcements', [
            'id', 'uuid', 'channel', 'title', 'body', 'audience', 'status', 'request_key',
            'created_by', 'started_at', 'sent_at', 'last_error', 'created_at', 'updated_at',
        ]));
        $this->assertFalse(Schema::hasColumn('platform_announcements', 'image_path'));
        $this->assertTrue(Schema::hasColumns('platform_announcement_recipients', [
            'id', 'announcement_id', 'organization_id', 'user_id', 'status', 'sent_at', 'read_at',
            'error', 'skip_reason', 'created_at', 'updated_at',
        ]));

        $indexes = collect(\DB::select('SHOW INDEX FROM platform_announcement_recipients'))->pluck('Key_name')->unique()->values()->all();
        foreach (['par_announcement_org_unique', 'par_user_read_index', 'par_announcement_status_index', 'par_announcement_user_index'] as $index) {
            $this->assertContains($index, $indexes);
        }
    }

    /** @return array<int, string> */
    private function keys(array $files): array
    {
        $keys = [];
        foreach ($files as $file) {
            $source = file_get_contents(base_path($file));
            // $t('…') في القوالب، و t('…') من useI18n في الشيفرة.
            preg_match_all("/(?<![\\w.])\\\$?t\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", $source, $single);
            preg_match_all('/(?<![\w.])\$?t\(\s*"((?:[^"\\\\]|\\\\.)*)"/', $source, $double);
            foreach (array_merge($single[1], $double[1]) as $key) {
                $keys[] = stripcslashes($key);
            }
        }

        return array_values(array_unique($keys));
    }

    public function test_every_admin_string_is_translated_in_arabic_and_english(): void
    {
        $keys = $this->keys(self::ADMIN_FILES);
        $this->assertNotEmpty($keys);

        foreach (['ar', 'en'] as $language) {
            $translations = json_decode(file_get_contents(base_path("lang/{$language}.json")), true);
            $missing = array_values(array_diff($keys, array_keys($translations)));
            $this->assertSame([], $missing, "{$language}.json is missing keys");
        }
    }

    public function test_every_popup_string_is_translated_in_every_language(): void
    {
        $keys = $this->keys(self::OWNER_FILES);
        $this->assertNotEmpty($keys);

        foreach (['ar', 'en', 'es', 'fr', 'sw', 'tr'] as $language) {
            $translations = json_decode(file_get_contents(base_path("lang/{$language}.json")), true);
            $missing = array_values(array_diff($keys, array_keys($translations)));
            $this->assertSame([], $missing, "{$language}.json is missing keys");
        }
    }

    /** البريد يُرسل بلغة المالك، وأيّ لغة يختارها. */
    public function test_the_email_footer_is_translated(): void
    {
        foreach (['ar', 'en', 'es', 'fr', 'sw', 'tr'] as $language) {
            $translations = json_decode(file_get_contents(base_path("lang/{$language}.json")), true);
            $this->assertArrayHasKey('You received this message because you own an organization on :app.', $translations, $language);
        }
    }
}

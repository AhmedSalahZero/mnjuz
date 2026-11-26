<?php

namespace Tests\Feature\Subscription;

use PHPUnit\Framework\TestCase;

/**
 * نصوص الحدود الشهرية وصفحة الاستهلاك مترجمة في ملفات اللغة السبعة،
 * ومتغيّراتها (:date، {count}…) باقية في كل ترجمة.
 */
class UsageTranslationTest extends TestCase
{
    private const LANGUAGES = ['ar', 'default_en', 'en', 'es', 'fr', 'sw', 'tr'];

    /** نصوص الخادم (__()) ونصوص الواجهة ($t()) الجديدة. */
    private const KEYS = [
        "You have reached this month's message limit. Sending resumes on :date, or upgrade your plan.",
        "You have reached this month's message limit. Upgrade your plan to keep sending.",
        'This campaign goes to :count contacts, but only :remaining messages are left this month.',
        'This campaign goes to :count contacts, but the plan allows :limit messages a month.',
        'Resending goes to :count contacts, but only :remaining messages are left this month.',
        'This campaign goes to :count contacts, but only :remaining messages are left this month after the campaigns already waiting to be sent.',
        'This campaign goes to :count contacts, but only :remaining messages are left in the month it is scheduled for, after the campaigns already scheduled in it.',
        'Resending goes to :count contacts, but only :remaining messages are left this month after the campaigns already waiting to be sent.',
        'Paying before a paid subscription ends starts a new month, and what you used beyond the days already passed carries into it.',
        "This month's message limit was reached before this message was sent. Resend the failed messages after the limit resets or after upgrading the plan.",
        'This email is built with elements such as images and buttons. Send its design to edit it, or edit it on the web.',
        "This file has :new new messages, but your plan's monthly message limit is :limit. Import a smaller file or upgrade your plan.",
        'Plan usage',
        'This month: {start} to {end}',
        'The subscription is not active, so nothing can be used until it is renewed.',
        'Remaining: {count}',
        'Resets on {date}',
        'Messages and campaigns start again every month from the payment date. Contacts, team members and automated replies are totals.',
        "This month's message limit is reached",
        "Sending resumes when your plan's month renews, or when you upgrade it. Customer messages keep arriving.",
        '/ month',
        'Monthly campaign limit',
        'Monthly message limit',
        'Monthly',
        'Total',
        'Unlimited',
        'Messages',
        'Campaigns',
        'Contacts',
        'Team members',
        'Automated replies',
    ];

    public function test_every_key_is_translated_in_every_language(): void
    {
        foreach (self::LANGUAGES as $language) {
            $translations = json_decode((string) file_get_contents(__DIR__ . '/../../../lang/' . $language . '.json'), true);
            $this->assertIsArray($translations, $language);

            foreach (self::KEYS as $key) {
                $this->assertArrayHasKey($key, $translations, "{$language}: {$key}");
                $this->assertNotSame('', trim((string) $translations[$key]), "{$language}: {$key}");

                preg_match_all('/:[a-z_]+|\{[a-z_]+\}/', $key, $placeholders);
                foreach ($placeholders[0] as $placeholder) {
                    $this->assertStringContainsString($placeholder, $translations[$key], "{$language}: {$key}");
                }
            }
        }
    }

    /**
     * شريط الحدّ في المحادثة لا يعِد بتصفيرٍ في الشهر التالي: اشتراك ينتهي
     * قبله (تجربة قصيرة) لا يعود بلا تجديد، كما يقول ردّ الخادم.
     */
    public function test_the_inbox_banner_promises_no_reset_date(): void
    {
        // الأول وعدٌ بالشهر التالي، والثاني «تتجدّد باقتك لشهر» يربك صاحب الباقة السنوية.
        $old = [
            'Sending stops until the limit resets at the start of your next month, or until you upgrade your plan. Customer messages keep arriving.',
            'Sending resumes when your plan renews for a new month, or when you upgrade it. Customer messages keep arriving.',
        ];
        $banner = (string) file_get_contents(__DIR__ . '/../../../resources/js/Components/ChatComponents/ChatForm.vue');

        $this->assertStringContainsString("\$t(\"Sending resumes when your plan's month renews, or when you upgrade it. Customer messages keep arriving.\")", $banner);

        foreach ($old as $key) {
            $this->assertStringNotContainsString($key, $banner);

            foreach (self::LANGUAGES as $language) {
                $translations = json_decode((string) file_get_contents(__DIR__ . '/../../../lang/' . $language . '.json'), true);
                $this->assertArrayNotHasKey($key, $translations, $language);
            }
        }
    }

    /** العربية مترجمة فعلاً، لا منسوخة بالإنجليزية. */
    public function test_arabic_is_actually_translated(): void
    {
        $arabic = json_decode((string) file_get_contents(__DIR__ . '/../../../lang/ar.json'), true);

        foreach (self::KEYS as $key) {
            $this->assertNotSame($key, $arabic[$key], $key);
        }
    }
}

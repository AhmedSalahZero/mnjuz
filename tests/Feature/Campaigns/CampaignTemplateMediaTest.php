<?php

namespace Tests\Feature\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignMediaHistory;
use App\Models\ChatMedia;
use App\Models\Organization;
use App\Models\Template;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakesTemplateMedia;

/**
 * ملف ترويسة القالب في الحملة.
 *
 * شكوى العميل: رفع صورة في القالب، وصفحة الحملة تطلبها منه من جديد في كل
 * حملة. الملف الآن اختيار جاهز (selection = template): الخادم ينسخه من
 * Meta إلى تخزيننا ويرسل نسختنا.
 */
class CampaignTemplateMediaTest extends CampaignTestCase
{
    use FakesTemplateMedia;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->fakeTemplateCdn();
    }

    private function mediaTemplate(string $format, ?string $handle, ?Organization $organization = null): Template
    {
        return $this->mediaHeaderTemplate(($organization ?? $this->organization)->id, $this->owner->id, $format, $handle);
    }

    private function submit(Template $template, string $format, array $parameter = [], array $overrides = [])
    {
        return $this->createFromWeb(array_replace([
            'name' => 'عرض الجمعة',
            'template' => (string) $template->uuid,
            'contacts' => (string) $this->group([$this->contact], 'g' . random_int(1, 999999))->uuid,
            'skip_schedule' => true,
            'header' => ['format' => $format, 'parameters' => [array_replace([
                'type' => $format, 'selection' => 'template', 'value' => null, 'url' => null,
            ], $parameter)]],
            'body' => ['text' => 'عرض الجمعة', 'parameters' => []],
            'footer' => ['text' => null],
            'buttons' => [],
        ], $overrides));
    }

    private const REFUSAL = 'The template file could not be used. Upload a file or choose a previously used one.';

    private function assertRefused($response, string $message = self::REFUSAL): void
    {
        $response->assertStatus(422)->assertJsonValidationErrors('header.parameters.0.value');
        $this->assertSame([$message], $response->json('errors')['header.parameters.0.value']);
        $this->assertSame(0, Campaign::count());
        $this->assertSame(0, ChatMedia::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], $this->temporaryDownloads());
    }

    /** @return array<string, array{0: string, 1: string, 2: string, 3: string}> */
    public static function formats(): array
    {
        return [
            'image' => ['IMAGE', 'sale.jpg', 'jpg', 'image'],
            'video' => ['VIDEO', 'sale.mp4', 'mp4', 'video'],
            'document' => ['DOCUMENT', 'sale.pdf', 'pdf', 'document'],
        ];
    }

    /** @dataProvider formats */
    public function test_the_template_file_is_copied_and_sent_to_the_customer(string $format, string $file, string $bytes, string $type): void
    {
        $this->cdn[$file] = [200, $this->{$bytes}()];
        $template = $this->mediaTemplate($format, $this->cdnUrl($file));

        $this->submit($template, $format)->assertRedirect();

        $metadata = json_decode(Campaign::sole()->metadata, true);
        $parameter = $metadata['header']['parameters'][0];
        $this->assertSame($format, $metadata['header']['format']);
        $this->assertSame($format, $parameter['type']);
        $this->assertSame('template', $parameter['selection']);
        $this->assertStringContainsString('/media/public/', $parameter['value']);

        $media = ChatMedia::sole();
        $this->assertSame($media->id, $metadata['media']);
        $this->assertSame($parameter['value'], $media->path);
        $this->assertSame("friday_offer.{$bytes}", $media->name);

        $stored = Storage::disk('local')->allFiles();
        $this->assertCount(1, $stored);
        $this->assertStringEndsWith($stored[0], $parameter['value']);
        $this->assertSame($this->cdn[$file][1], Storage::disk('local')->get($stored[0]));
        $this->assertSame([], $this->temporaryDownloads());
        $this->assertSame(0, CampaignMediaHistory::count(), 'ملف القالب صفّ ثابت في القائمة فلا يتكرّر فيها');

        $this->schedulerMinute();
        $this->dispatcherTick();

        $sent = $this->templatesSent();
        $this->assertCount(1, $sent);
        $this->assertSame(
            [['type' => 'header', 'parameters' => [['type' => $type, $type => ['link' => $parameter['value']]]]]],
            $sent[0]['template']['components']
        );
    }

    public function test_an_expired_link_is_renewed_from_meta_once(): void
    {
        $this->cdn['old.jpg'] = [403, 'URL signature expired'];
        $this->cdn['new.jpg'] = [200, $this->jpg()];
        $template = $this->mediaTemplate('IMAGE', $this->cdnUrl('old.jpg'));
        $this->refreshedComponents = $this->headerComponents('IMAGE', $this->cdnUrl('new.jpg', 'b'));

        $this->submit($template, 'IMAGE')->assertRedirect();

        $this->assertCount(2, $this->downloads);
        $this->assertCount(1, $this->refreshes);
        $this->assertSame(1, Campaign::count());
    }

    public function test_an_expired_link_that_meta_does_not_renew_is_refused(): void
    {
        $this->cdn['old.jpg'] = [403, 'URL signature expired'];

        $this->assertRefused($this->submit($this->mediaTemplate('IMAGE', $this->cdnUrl('old.jpg')), 'IMAGE'));
        $this->assertCount(1, $this->refreshes);
    }

    /** الرابط المجدَّد يفشل أيضاً: محاولة واحدة لا حلقة. */
    public function test_a_renewed_link_that_still_fails_is_refused(): void
    {
        $this->cdn['old.jpg'] = [403, ''];
        $this->refreshedComponents = $this->headerComponents('IMAGE', $this->cdnUrl('old.jpg', 'b'));

        $this->assertRefused($this->submit($this->mediaTemplate('IMAGE', $this->cdnUrl('old.jpg')), 'IMAGE'));
        $this->assertCount(2, $this->downloads);
    }

    /** @return array<string, array{0: ?string}> */
    public static function unusableHandles(): array
    {
        return [
            'no example' => [null],
            'upload handle' => ['4::aW1hZ2UvcG5n'],
            'another host' => ['https://evil.test/a.jpg'],
            'a host that only ends alike' => ['https://evilwhatsapp.net/a.jpg'],
            'the host as a user' => ['https://scontent.whatsapp.net@evil.test/a.jpg'],
            'internal address' => ['https://169.254.169.254/latest/meta-data'],
            'plain http' => ['http://scontent.whatsapp.net/v/a.jpg'],
        ];
    }

    /** @dataProvider unusableHandles */
    public function test_a_template_without_a_usable_file_is_refused_without_a_download(?string $handle): void
    {
        $this->assertRefused($this->submit($this->mediaTemplate('IMAGE', $handle), 'IMAGE'));
        $this->assertSame([], $this->downloads);
    }

    public function test_a_redirect_is_not_followed(): void
    {
        $this->cdn['moved.jpg'] = [302, '', ['Location' => 'https://evil.test/a.jpg']];

        $this->assertRefused($this->submit($this->mediaTemplate('IMAGE', $this->cdnUrl('moved.jpg')), 'IMAGE'));
        $this->assertSame([], array_filter($this->downloads, fn ($url) => str_contains($url, 'evil.test')));
    }

    public function test_a_file_of_another_type_is_refused(): void
    {
        $this->cdn['page.jpg'] = [200, '<html><body>login</body></html>'];

        $this->assertRefused($this->submit($this->mediaTemplate('IMAGE', $this->cdnUrl('page.jpg')), 'IMAGE'));
    }

    public function test_an_empty_file_is_refused(): void
    {
        $this->cdn['empty.pdf'] = [200, ''];

        $this->assertRefused($this->submit($this->mediaTemplate('DOCUMENT', $this->cdnUrl('empty.pdf')), 'DOCUMENT'));
    }

    public function test_a_file_over_the_upload_limit_is_refused(): void
    {
        $this->cdn['big.jpg'] = [200, str_pad($this->jpg(), 5 * 1024 * 1024 + 1024, "\0")];

        $this->assertRefused(
            $this->submit($this->mediaTemplate('IMAGE', $this->cdnUrl('big.jpg')), 'IMAGE'),
            'The template image is 5.1 MB. WhatsApp sends images up to 5 MB. Upload a smaller image or choose a previously used one.'
        );
    }

    /**
     * ما حدث في الإنتاج (منشأة 214): Meta تعلن الحجم في Content-Length،
     * فيتوقّف التنزيل قبل الجسم. الرسالة تقول الحجم بدل الرسالة العامة.
     */
    public function test_a_large_template_video_says_its_size_before_downloading_it(): void
    {
        $this->cdn['big.mp4'] = [200, $this->mp4(), ['Content-Length' => '19288252']];

        $this->assertRefused(
            $this->submit($this->mediaTemplate('VIDEO', $this->cdnUrl('big.mp4')), 'VIDEO'),
            'The template video is 18.4 MB. WhatsApp sends videos up to 16 MB. Upload a smaller video or choose a previously used one.'
        );
        $this->assertSame([], $this->refreshes);
    }

    /** الرابط انتهى، وMeta جدّدته، والملف بالرابط الجديد فوق الحدّ: رسالة الحجم. */
    public function test_a_renewed_link_to_a_large_file_says_its_size(): void
    {
        $this->cdn['old.mp4'] = [403, ''];
        $this->cdn['new.mp4'] = [200, $this->mp4(), ['Content-Length' => '19288252']];
        $this->refreshedComponents = $this->headerComponents('VIDEO', $this->cdnUrl('new.mp4'));

        $this->assertRefused(
            $this->submit($this->mediaTemplate('VIDEO', $this->cdnUrl('old.mp4')), 'VIDEO'),
            'The template video is 18.4 MB. WhatsApp sends videos up to 16 MB. Upload a smaller video or choose a previously used one.'
        );
        $this->assertCount(1, $this->refreshes);
        $this->assertSame([$this->cdnUrl('old.mp4'), $this->cdnUrl('new.mp4')], $this->downloads);
    }

    public function test_a_large_template_document_says_its_size(): void
    {
        $this->cdn['big.pdf'] = [200, $this->pdf(), ['Content-Length' => (string) (100 * 1024 * 1024 + 1)]];

        $this->assertRefused(
            $this->submit($this->mediaTemplate('DOCUMENT', $this->cdnUrl('big.pdf')), 'DOCUMENT'),
            'The template document is 100.1 MB. WhatsApp sends documents up to 100 MB. Upload a smaller document or choose a previously used one.'
        );
    }

    public function test_the_size_refusal_is_in_the_merchants_language(): void
    {
        app()->setLocale('ar');

        $this->assertSame(
            'حجم فيديو القالب 18.4 ميغابايت، والحد الأقصى في واتساب 16 ميغابايت. ارفع فيديو أصغر أو اختر ملفاً مستخدماً سابقاً.',
            __('The template video is :size MB. WhatsApp sends videos up to :max MB. Upload a smaller video or choose a previously used one.', ['size' => '18.4', 'max' => '16'])
        );
    }

    public function test_a_format_that_is_not_the_templates_is_refused(): void
    {
        $this->cdn['sale.jpg'] = [200, $this->jpg()];

        $this->assertRefused($this->submit($this->mediaTemplate('IMAGE', $this->cdnUrl('sale.jpg')), 'VIDEO'));
        $this->assertSame([], $this->downloads);
    }

    public function test_another_organizations_template_is_refused_without_a_download(): void
    {
        $this->cdn['sale.jpg'] = [200, $this->jpg()];
        $foreign = $this->mediaTemplate('IMAGE', $this->cdnUrl('sale.jpg'), Organization::factory()->create(['created_by' => $this->owner->id]));

        $this->submit($foreign, 'IMAGE')->assertStatus(422)->assertJsonValidationErrors('template');

        $this->assertSame([], $this->downloads);
        $this->assertSame(0, Campaign::count());
    }

    /** الرابط من القالب وحده: ما يرسله المتصفح مع الاختيار لا يُقرأ. */
    public function test_a_link_sent_by_the_browser_is_ignored(): void
    {
        $this->cdn['sale.jpg'] = [200, $this->jpg()];

        $this->submit($this->mediaTemplate('IMAGE', $this->cdnUrl('sale.jpg')), 'IMAGE', [
            'type' => 'VIDEO',
            'value' => 'https://evil.test/a.jpg',
            'url' => 'https://evil.test/a.jpg',
        ])->assertRedirect();

        $this->assertSame([$this->cdnUrl('sale.jpg')], $this->downloads);
        $campaign = Campaign::sole()->metadata;
        $this->assertStringNotContainsString('evil.test', $campaign);
        $this->assertSame('IMAGE', json_decode($campaign, true)['header']['parameters'][0]['type']);
    }

    public function test_the_refusal_is_in_the_merchants_language(): void
    {
        app()->setLocale('ar');

        $this->assertSame('تعذّر استخدام ملف القالب. ارفع ملفاً أو اختر ملفاً مستخدماً سابقاً.', __(self::REFUSAL));
    }

    // ───────────────────── النسخة تُستعمل من جديد ─────────────────────

    public function test_a_second_campaign_reuses_the_copy(): void
    {
        $this->cdn['sale.jpg'] = [200, $this->jpg()];
        $template = $this->mediaTemplate('IMAGE', $this->cdnUrl('sale.jpg'));

        $this->submit($template, 'IMAGE')->assertRedirect();
        // المزامنة اليومية تجدّد توقيع الرابط والملف نفسه.
        $template->update(['metadata' => json_encode(['components' => $this->headerComponents('IMAGE', $this->cdnUrl('sale.jpg', 'renewed'))])]);
        $this->submit($template, 'IMAGE')->assertRedirect();

        $this->assertCount(1, $this->downloads);
        $this->assertSame(1, ChatMedia::count());
        $values = Campaign::pluck('metadata')->map(fn ($metadata) => json_decode($metadata, true)['header']['parameters'][0]['value']);
        $this->assertCount(2, $values);
        $this->assertCount(1, $values->unique());
    }

    public function test_a_changed_template_file_is_copied_again(): void
    {
        $this->cdn['sale.jpg'] = [200, $this->jpg()];
        $this->cdn['newer.jpg'] = [200, $this->jpg(80)];
        $template = $this->mediaTemplate('IMAGE', $this->cdnUrl('sale.jpg'));

        $this->submit($template, 'IMAGE')->assertRedirect();
        $template->update(['metadata' => json_encode(['components' => $this->headerComponents('IMAGE', $this->cdnUrl('newer.jpg'))])]);
        $this->submit($template, 'IMAGE')->assertRedirect();

        $this->assertCount(2, $this->downloads);
        $last = json_decode(Campaign::latest('id')->first()->metadata, true)['header']['parameters'][0]['value'];
        $this->assertSame(ChatMedia::latest('id')->first()->path, $last);
        $this->assertSame(2, ChatMedia::count());
    }

    public function test_two_templates_do_not_share_a_copy(): void
    {
        $this->cdn['sale.jpg'] = [200, $this->jpg()];

        $this->submit($this->mediaTemplate('IMAGE', $this->cdnUrl('sale.jpg')), 'IMAGE')->assertRedirect();
        $this->submit($this->mediaTemplate('IMAGE', $this->cdnUrl('sale.jpg')), 'IMAGE')->assertRedirect();

        $this->assertSame(2, ChatMedia::count());
    }

    // ───────────────────── ما كان يبقى كما كان ─────────────────────

    /** صفحة فُتحت قبل النشر ترسل default بلا قيمة. */
    public function test_an_old_page_without_a_choice_is_still_refused(): void
    {
        $this->cdn['sale.jpg'] = [200, $this->jpg()];

        $this->assertRefused($this->submit($this->mediaTemplate('IMAGE', $this->cdnUrl('sale.jpg')), 'IMAGE', ['selection' => 'default']), 'Choose a header image: upload a new one or pick a previously used file.');
        $this->assertSame([], $this->downloads);
    }

    public function test_an_upload_and_a_previous_file_work_as_before(): void
    {
        $template = $this->mediaTemplate('IMAGE', $this->cdnUrl('sale.jpg'));

        $this->submit($template, 'IMAGE', ['selection' => 'upload', 'value' => UploadedFile::fake()->image('mine.jpg')])->assertRedirect();
        $history = CampaignMediaHistory::sole();
        $this->assertSame('mine.jpg', $history->name);

        $this->submit($template, 'IMAGE', ['selection' => 'history', 'value' => (string) $history->uuid])->assertRedirect();

        $last = json_decode(Campaign::latest('id')->first()->metadata, true)['header']['parameters'][0];
        $this->assertSame($history->path, $last['value']);
        $this->assertSame([], $this->downloads);
    }

    // ───────────────────── ما تقرؤه الصفحة ─────────────────────

    public function test_the_template_details_say_which_file_is_ready(): void
    {
        $url = $this->cdnUrl('sale.jpg');
        $asOwner = fn () => $this->actingAs($this->owner)->withSession(['current_organization' => $this->organization->id]);

        $asOwner()->getJson('/templates/' . $this->mediaTemplate('IMAGE', $url)->uuid)
            ->assertOk()->assertJsonPath('template_media_url', $url);
        $asOwner()->getJson('/templates/' . $this->mediaTemplate('IMAGE', '4::aW1h')->uuid)
            ->assertOk()->assertJsonPath('template_media_url', null);
        $asOwner()->getJson('/templates/' . $this->mediaTemplate('TEXT', $url)->uuid)
            ->assertOk()->assertJsonPath('template_media_url', null);
    }

    /** ملف وصل سليماً من Meta ورفضته قواعدنا: الرابط لم ينتهِ، فلا تجديد. */
    public function test_a_file_that_fails_our_rules_does_not_ask_meta_again(): void
    {
        $this->cdn['page.jpg'] = [200, '<html><body>login</body></html>'];

        $this->assertRefused($this->submit($this->mediaTemplate('IMAGE', $this->cdnUrl('page.jpg')), 'IMAGE'));

        $this->assertSame([], $this->refreshes);
        $this->assertCount(1, $this->downloads);
    }

    public function test_a_new_storage_system_gets_its_own_copy(): void
    {
        $this->cdn['sale.jpg'] = [200, $this->jpg()];
        $template = $this->mediaTemplate('IMAGE', $this->cdnUrl('sale.jpg'));

        $this->submit($template, 'IMAGE')->assertRedirect();
        Storage::fake('s3');
        \App\Models\Setting::where('key', 'storage_system')->update(['value' => 'aws']);
        $this->submit($template, 'IMAGE')->assertRedirect();

        $this->assertCount(2, $this->downloads);
        $this->assertSame(['local', 'amazon'], ChatMedia::orderBy('id')->pluck('location')->all());
        $this->assertCount(1, Storage::disk('s3')->allFiles());
    }
}

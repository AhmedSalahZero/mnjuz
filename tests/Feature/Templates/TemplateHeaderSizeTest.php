<?php

namespace Tests\Feature\Templates;

use App\Models\Template;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Carousel\CarouselTestCase;

/**
 * حجم ملف ترويسة القالب عند إنشائه وتعديله.
 *
 * Meta تقبل ملف المثال بأي حجم، ثم ترفض إرسال الفيديو فوق 16 MB والصورة
 * فوق 5 MB. فالتاجر كان ينشئ قالباً لا يُرسل أبداً. الآن يُرفض الملف
 * الكبير قبل أي طلب إلى Meta، برسالة فيها حجمه والحدّ.
 */
class TemplateHeaderSizeTest extends CarouselTestCase
{
    private function input(string $format, ?UploadedFile $file): array
    {
        return [
            'name' => 'friday_offer',
            'language' => 'ar',
            'category' => 'MARKETING',
            'header' => ['format' => $format, 'text' => null, 'example' => $file],
            'body' => ['text' => 'عرض الجمعة'],
            'footer' => ['text' => null],
            'buttons' => [],
        ];
    }

    private function create(array $input)
    {
        return $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->post('/templates/create', $input, ['Accept' => 'application/json']);
    }

    private function update(Template $template, array $input)
    {
        return $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->post('/templates/' . $template->uuid, $input, ['Accept' => 'application/json']);
    }

    private function file(string $format, int $kilobytes): UploadedFile
    {
        return match ($format) {
            'IMAGE' => UploadedFile::fake()->create('offer.jpg', $kilobytes, 'image/jpeg'),
            'VIDEO' => UploadedFile::fake()->create('offer.mp4', $kilobytes, 'video/mp4'),
            default => UploadedFile::fake()->create('offer.pdf', $kilobytes, 'application/pdf'),
        };
    }

    private function existingTemplate(): Template
    {
        return Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '555',
            'name' => 'friday_offer',
            'language' => 'ar',
            'category' => 'MARKETING',
            'status' => 'APPROVED',
            'metadata' => json_encode(['components' => [
                ['type' => 'HEADER', 'format' => 'VIDEO', 'example' => ['header_handle' => ['https://scontent.whatsapp.net/v/a.mp4']]],
                ['type' => 'BODY', 'text' => 'عرض الجمعة'],
            ]]),
            'created_by' => $this->owner->id,
        ]);
    }

    private function assertNothingReachedMeta(): void
    {
        $this->assertSame([], $this->graphCalls('/1/uploads'));
        $this->assertSame([], $this->graphCalls('/3/message_templates'));
        $this->assertSame([], $this->graphCalls('/555'));
    }

    /** @return array<string, array{0: string, 1: int, 2: string}> */
    public static function oversized(): array
    {
        return [
            'video' => ['VIDEO', 16385, 'The video is 16.1 MB. WhatsApp sends videos up to 16 MB. Choose a smaller file.'],
            'image' => ['IMAGE', 5121, 'The image is 5.1 MB. WhatsApp sends images up to 5 MB. Choose a smaller file.'],
            'document' => ['DOCUMENT', 102401, 'The file is 100.1 MB. WhatsApp sends documents up to 100 MB. Choose a smaller file.'],
        ];
    }

    /** @dataProvider oversized */
    public function test_a_file_over_the_limit_never_reaches_meta(string $format, int $kilobytes, string $message): void
    {
        $this->create($this->input($format, $this->file($format, $kilobytes)))
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', $message);

        $this->assertNothingReachedMeta();
        $this->assertSame(0, Template::count());
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function atTheLimit(): array
    {
        return [
            'video' => ['VIDEO', 16384],
            'image' => ['IMAGE', 5120],
        ];
    }

    /** @dataProvider atTheLimit */
    public function test_a_file_at_the_limit_is_sent_to_meta_as_before(string $format, int $kilobytes): void
    {
        $this->create($this->input($format, $this->file($format, $kilobytes)));

        $this->assertCount(1, $this->graphCalls('/1/uploads'));
        $this->assertCount(1, $this->graphCalls('/3/message_templates'));
    }

    public function test_a_text_header_is_not_checked(): void
    {
        $input = $this->input('TEXT', null);
        $input['header']['text'] = 'عرض';

        $this->create($input);

        $this->assertCount(1, $this->graphCalls('/3/message_templates'));
    }

    public function test_an_edit_with_a_large_video_never_reaches_meta(): void
    {
        $template = $this->existingTemplate();

        $this->update($template, $this->input('VIDEO', $this->file('VIDEO', 18837)))
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'The video is 18.4 MB. WhatsApp sends videos up to 16 MB. Choose a smaller file.');

        $this->assertNothingReachedMeta();
    }

    public function test_an_edit_without_a_new_file_works_as_before(): void
    {
        $template = $this->existingTemplate();
        Http::fake(['graph.facebook.com/*' => Http::response([
            'id' => '555', 'name' => 'friday_offer', 'status' => 'PENDING', 'category' => 'MARKETING', 'language' => 'ar',
            'components' => [['type' => 'BODY', 'text' => 'عرض الجمعة']],
        ])]);

        $this->update($template, $this->input('VIDEO', null))->assertJsonPath('success', true);

        $this->assertSame([], $this->graphCalls('/1/uploads'));
        $this->assertCount(1, $this->graphCalls('/555'));
    }

    public function test_the_message_is_in_the_merchants_language(): void
    {
        app()->setLocale('ar');

        $this->assertSame(
            'حجم الفيديو 18.4 ميغابايت، والحد الأقصى في واتساب 16 ميغابايت. اختر ملفاً أصغر.',
            __('The video is :size MB. WhatsApp sends videos up to :max MB. Choose a smaller file.', ['size' => '18.4', 'max' => '16'])
        );
    }
}

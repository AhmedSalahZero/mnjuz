<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Template;
use App\Services\Carousel\CarouselMediaStorer;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * ملف ترويسة القالب (صورة أو فيديو أو مستند) جاهزاً للإرسال.
 *
 * التاجر رفعه وهو ينشئ القالب، والملف عند Meta ورابطه في metadata القالب.
 * الرابط موقَّع وينتهي بعد نحو ثلاثين يوماً، فلا يُرسَل هو: ننسخ الملف إلى
 * تخزيننا ونرسل نسختنا، كأي ملف يرفعه التاجر.
 */
class TemplateHeaderMedia
{
    /** قيمة selection التي تعني «ملف القالب نفسه». */
    public const SELECTION = 'template';

    public const FORMATS = ['IMAGE', 'VIDEO', 'DOCUMENT'];

    /** حدّ ملف ترويسة الوسائط بالكيلوبايت، بحسب نوعها. */
    private const MAX_KILOBYTES = ['IMAGE' => 5120, 'VIDEO' => 16384, 'DOCUMENT' => 102400];

    /** خوادم وسائط Meta. ما عداها لا يُطلب من خادمنا. */
    private const HOSTS = ['.whatsapp.net', '.fbcdn.net'];

    private const TIMEOUT_SECONDS = 60;

    private const COPY_CACHE_DAYS = 90;

    /** حالة ردّ Meta على آخر تحميل، أو null إن لم يصل ردّ. */
    private ?int $sourceStatus = null;

    /** حجم ملف القالب بالبايت حين رُفض لأنه فوق الحدّ، وإلا null. */
    private ?int $tooLargeBytes = null;

    public function __construct(
        private CarouselMediaStorer $storer,
        private TemplateSyncService $sync,
    ) {
    }

    /** قواعد ملف ترويسة الوسائط، مرفوعاً كان أو منسوخاً من القالب. */
    public static function fileRules(string $format): string
    {
        $type = 'file|mimes:pdf,txt,ppt,doc,xls,docx,pptx,xlsx';

        if ($format === 'IMAGE') {
            $type = 'image|mimes:png,jpg,jpeg';
        } elseif ($format === 'VIDEO') {
            $type = 'file|mimes:mp4';
        }

        return "required|{$type}|max:" . self::MAX_KILOBYTES[$format];
    }

    /** حدّ واتساب لإرسال ملف من هذا النوع، بالكيلوبايت. */
    public static function maxKilobytes(string $format): int
    {
        return self::MAX_KILOBYTES[$format];
    }

    /**
     * الحجم بالميجابايت لرسائل التاجر: يُقرَّب لأعلى إلى رقم عشري واحد كي لا
     * يظهر ملف فوق الحدّ بحجم الحدّ نفسه (5 MB وبايت ⇐ 5.1 لا 5.0).
     */
    public static function sizeInMegabytes(int $bytes): string
    {
        $tenths = (int) ceil($bytes * 10 / (1024 * 1024));

        return $tenths % 10 === 0 ? (string) intdiv($tenths, 10) : number_format($tenths / 10, 1, '.', '');
    }

    /** رابط ملف الترويسة عند Meta، أو null إن لم يكن للقالب ملف يُنسخ. */
    public static function sourceUrl(Template $template): ?string
    {
        $header = $template->component('HEADER');

        if (!in_array($header['format'] ?? null, self::FORMATS, true)) {
            return null;
        }

        $handle = $header['example']['header_handle'][0] ?? null;

        // القالب الجديد يحمل معرّف رفع («4::…») لا رابطاً حتى تُحدّثه Meta.
        if (!is_string($handle) || strtolower((string) parse_url($handle, PHP_URL_SCHEME)) !== 'https') {
            return null;
        }

        $host = strtolower((string) parse_url($handle, PHP_URL_HOST));

        foreach (self::HOSTS as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return $handle;
            }
        }

        return null;
    }

    /**
     * نسختنا من ملف ترويسة القالب: تُنسخ أول مرّة وتُستعمل بعدها كما هي.
     *
     * @return array{url: string, chat_media_id: int}
     *
     * @throws ValidationException حين لا يُستعمل الملف، برسالة تدلّ على البديل
     */
    public function copyFor(Template $template, string $format, int $organizationId, ?int $userId): array
    {
        if ((int) $template->organization_id !== $organizationId
            || ($template->component('HEADER')['format'] ?? null) !== $format) {
            throw $this->refusal();
        }

        $this->sourceStatus = null;
        $this->tooLargeBytes = null;
        $copy = $this->copy($template, $format, $organizationId, $userId);

        // رابط انتهى (Meta ردّت بغير 200): تُجدّده Meta، ومحاولة واحدة بعدها.
        // ملف وصل ورفضته قواعدنا لا يُصلحه التجديد.
        $linkFailed = $this->sourceStatus !== null && $this->sourceStatus !== 200;

        if ($copy === null && $linkFailed && $this->sync->refreshOne($template)) {
            $copy = ($template->component('HEADER')['format'] ?? null) === $format
                ? $this->copy($template, $format, $organizationId, $userId)
                : null;
        }

        if ($copy === null && $this->tooLargeBytes !== null) {
            throw $this->sizeRefusal($format, $this->tooLargeBytes);
        }

        return $copy ?? throw $this->refusal();
    }

    /** @return array{url: string, chat_media_id: int}|null */
    private function copy(Template $template, string $format, int $organizationId, ?int $userId): ?array
    {
        $url = self::sourceUrl($template);

        if ($url === null) {
            return null;
        }

        $cacheKey = $this->cacheKey($template, $url);
        $cached = Cache::get($cacheKey);

        if (is_array($cached) && !empty($cached['url']) && !empty($cached['chat_media_id'])) {
            return $cached;
        }

        $path = tempnam(sys_get_temp_dir(), 'template-media-');

        try {
            $file = $this->download($url, $path, $format, (string) $template->name);

            if ($file === null) {
                return null;
            }

            $stored = $this->storer->store($file, $organizationId, $userId, $format, false);
            $copy = ['url' => $stored['url'], 'chat_media_id' => $stored['chat_media_id']];
            Cache::put($cacheKey, $copy, now()->addDays(self::COPY_CACHE_DAYS));

            return $copy;
        } catch (Throwable $e) {
            Log::warning('Template header media could not be copied', [
                'template_id' => $template->id,
                'organization_id' => $organizationId,
                'error' => strtok($e->getMessage(), '?'),
            ]);

            return null;
        } finally {
            @unlink($path);
        }
    }

    /**
     * التوقيع يتغيّر كل يوم واسم الملف ثابت ما لم يتغيّر الملف، فالمفتاح
     * بالاسم. ونوع التخزين فيه كي لا تبقى نسخة على تخزين تُرك.
     */
    private function cacheKey(Template $template, string $url): string
    {
        return implode(':', [
            'template-header-media',
            $template->id,
            sha1((string) parse_url($url, PHP_URL_PATH)),
            (string) Setting::where('key', 'storage_system')->value('value'),
        ]);
    }

    /** ملف مطابق لقواعد الرفع نفسها، أو null. */
    private function download(string $url, string $path, string $format, string $name): ?UploadedFile
    {
        $maxBytes = self::MAX_KILOBYTES[$format] * 1024;

        $response = Http::withoutRedirecting()
            ->connectTimeout(10)
            ->timeout(self::TIMEOUT_SECONDS)
            ->withOptions([
                'sink' => $path,
                'on_headers' => function ($response) use ($maxBytes) {
                    $length = (int) $response->getHeaderLine('Content-Length');

                    if ($length > $maxBytes) {
                        $this->tooLargeBytes = $length;
                        throw new \RuntimeException('Template header media is larger than the upload limit');
                    }
                },
            ])
            ->get($url);

        clearstatcache(true, $path);
        $this->sourceStatus = $response->status();

        $size = (int) @filesize($path);

        if ($response->status() !== 200 || $size === 0) {
            return null;
        }

        if ($size > $maxBytes) {
            $this->tooLargeBytes = $size;

            return null;
        }

        $extension = (new File($path))->guessExtension() ?: 'bin';
        $file = new UploadedFile($path, $name . '.' . $extension, null, null, true);

        $valid = Validator::make(['file' => $file], ['file' => self::fileRules($format)])->passes();

        return $valid ? $file : null;
    }

    private function sizeRefusal(string $format, int $bytes): ValidationException
    {
        $messages = [
            'IMAGE' => 'The template image is :size MB. WhatsApp sends images up to :max MB. Upload a smaller image or choose a previously used one.',
            'VIDEO' => 'The template video is :size MB. WhatsApp sends videos up to :max MB. Upload a smaller video or choose a previously used one.',
            'DOCUMENT' => 'The template document is :size MB. WhatsApp sends documents up to :max MB. Upload a smaller document or choose a previously used one.',
        ];

        return ValidationException::withMessages([
            'header.parameters.0.value' => __($messages[$format], [
                'size' => self::sizeInMegabytes($bytes),
                'max' => intdiv(self::MAX_KILOBYTES[$format], 1024),
            ]),
        ]);
    }

    private function refusal(): ValidationException
    {
        return ValidationException::withMessages([
            'header.parameters.0.value' => __('The template file could not be used. Upload a file or choose a previously used one.'),
        ]);
    }
}

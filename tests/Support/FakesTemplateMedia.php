<?php

namespace Tests\Support;

use App\Models\Template;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/**
 * CDN واتساب وGraph وهميّان لملف ترويسة القالب.
 *
 * $cdn: اسم الملف ⇐ [الحالة، المحتوى، الترويسات]. وما ليس فيه 404.
 * $refreshedComponents: ما تعيده Meta حين يُسأل عن القالب، أو null لفشلها.
 */
trait FakesTemplateMedia
{
    /** @var array<string, array{0: int, 1: string, 2?: array<string, string>}> */
    protected array $cdn = [];
    protected ?array $refreshedComponents = null;
    /** @var array<int, string> */
    protected array $downloads = [];
    /** @var array<int, string> */
    protected array $refreshes = [];

    protected function fakeTemplateCdn(): void
    {
        Http::preventStrayRequests();
        Http::fake(function ($request, array $options) {
            $url = $request->url();

            if (str_contains($url, 'graph.facebook.com')) {
                $this->refreshes[] = $url;

                return $this->refreshedComponents === null
                    ? Http::response(['error' => ['message' => 'expired token']], 401)
                    : Http::response(['id' => '555', 'name' => 'x', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => $this->refreshedComponents]);
            }

            $this->downloads[] = $url;
            $file = $this->cdn[basename((string) parse_url($url, PHP_URL_PATH))] ?? [404, ''];

            // Guzzle ينادي on_headers قبل الجسم، وخطؤه يُغلَّف ويوقف الطلب.
            // الـ fake في Laravel لا يناديه، فننادي هنا كما يفعل MockHandler.
            if (isset($options['on_headers'])) {
                $headers = new \GuzzleHttp\Psr7\Response($file[0], $file[2] ?? []);

                try {
                    $options['on_headers']($headers);
                } catch (\Throwable $e) {
                    throw new \GuzzleHttp\Exception\RequestException('An error was encountered during the on_headers event', $request->toPsrRequest(), $headers, $e);
                }
            }

            return Http::response($file[1], $file[0], $file[2] ?? []);
        });
    }

    protected function cdnUrl(string $file, string $signature = 'a'): string
    {
        return "https://scontent.whatsapp.net/v/t61.29466-34/{$file}?oe={$signature}";
    }

    protected function jpg(int $width = 40): string
    {
        // الملف الوهمي يُحذف مع كائنه، فيبقى الكائن حيّاً حتى يُقرأ.
        $image = UploadedFile::fake()->image('a.jpg', $width, 40);

        return (string) file_get_contents($image->getRealPath());
    }

    protected function mp4(): string
    {
        return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 64);
    }

    protected function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
    }

    protected function headerComponents(string $format, ?string $handle): array
    {
        $header = ['type' => 'HEADER', 'format' => $format];

        if ($handle !== null) {
            $header['example'] = ['header_handle' => [$handle]];
        }

        return [$header, ['type' => 'BODY', 'text' => 'عرض الجمعة']];
    }

    protected function mediaHeaderTemplate(int $organizationId, int $userId, string $format, ?string $handle, string $name = 'friday_offer'): Template
    {
        return Template::create([
            'organization_id' => $organizationId,
            'meta_id' => (string) random_int(100000, 999999),
            'name' => $name,
            'language' => 'ar',
            'category' => 'MARKETING',
            'status' => 'APPROVED',
            'metadata' => json_encode(['name' => $name, 'components' => $this->headerComponents($format, $handle)]),
            'created_by' => $userId,
        ])->fresh();
    }

    /** @return array<int, string> ملفات التنزيل المؤقّتة الباقية على القرص. */
    protected function temporaryDownloads(): array
    {
        return glob(sys_get_temp_dir() . '/template-media-*') ?: [];
    }
}

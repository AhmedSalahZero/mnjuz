<?php

namespace App\Services\LocationRequest;

use App\Services\WhatsappService;
use App\Support\JsonText;

/**
 * زرّ «طلب الموقع» في قالب واتساب.
 *
 * Meta لا تقبل رسالة طلب الموقع (location_request_message) داخل قالب: هي
 * رسالة محادثة تُرسل داخل نافذة الـ 24 ساعة وحدها. فالزرّ يصل Meta
 * QUICK_REPLY عادياً، ونحمّله عند الإرسال payload محجوزاً. حين يضغطه العميل
 * تعود الضغطة رسالةً تحمل الـ payload — وهي نفسها تفتح النافذة — فنُرسل له
 * طلب الموقع فوراً بنصّ القالب.
 *
 * نصّ الزرّ ونصّ رسالة الطلب في templates.location_request لا في metadata:
 * المزامنة مع Meta تكتب metadata من جديد.
 *
 * دوالّ نقيّة بلا قاعدة بيانات: القراءة والحفظ عند المستدعي.
 */
final class TemplateLocationButton
{
    public const PAYLOAD_PREFIX = 'mnjz:location_request:';

    /** حدّ نصّ زرّ QUICK_REPLY عند Meta. */
    public const LABEL_MAX = 25;

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * زرّ الموقع من أزرار نموذج القالب.
     *
     * الزرّ معلَّم بـ location_request (يصل نصّاً في multipart: "true"/"1")
     * ونصّ الطلب في location_body. والمصادقة تتجاهل الأزرار كلّها كما تفعل
     * createTemplate، فلا نحفظ لها شيئاً.
     *
     * @return array{config: ?array{text: string, body: string}, error: ?string, params: array<string, int>}
     *         الخطأ مفتاح ترجمة إنجليزي، ومعاملاته في params.
     */
    public static function fromRequestButtons(mixed $buttons, ?string $category): array
    {
        $none = ['config' => null, 'error' => null, 'params' => []];

        if (!is_array($buttons) || strtoupper((string) $category) === 'AUTHENTICATION') {
            return $none;
        }

        $flagged = array_values(array_filter($buttons, fn ($button) => is_array($button) && self::isFlagged($button)));

        if ($flagged === []) {
            return $none;
        }

        if (count($flagged) > 1) {
            return self::refuse('Only one location request button is allowed.');
        }

        $button = $flagged[0];

        if (strtoupper((string) ($button['type'] ?? '')) !== 'QUICK_REPLY') {
            return self::refuse('The location request button must be a quick reply.');
        }

        $text = trim((string) ($button['text'] ?? ''));
        $body = trim((string) ($button['location_body'] ?? ''));

        if ($text === '') {
            return self::refuse('The location request button text is required.');
        }

        if (mb_strlen($text) > self::LABEL_MAX) {
            return self::refuse('The location request button text may not be greater than :max characters.', ['max' => self::LABEL_MAX]);
        }

        if ($body === '') {
            return self::refuse('The location request message is required.');
        }

        if (mb_strlen($body) > WhatsappService::LOCATION_REQUEST_MAX_BODY) {
            return self::refuse('The location request message may not be greater than :max characters.', ['max' => WhatsappService::LOCATION_REQUEST_MAX_BODY]);
        }

        // الزرّ يُعرف عند الإرسال بنصّه بين أزرار القالب، فنصٌّ مكرّر يجعله
        // غير قابل للتمييز.
        foreach ($buttons as $other) {
            if (!is_array($other) || $other === $button || self::isFlagged($other)) {
                continue;
            }

            if (strtoupper((string) ($other['type'] ?? '')) === 'QUICK_REPLY'
                && mb_strtolower(trim((string) ($other['text'] ?? ''))) === mb_strtolower($text)) {
                return self::refuse('The location request button text must differ from the other quick reply buttons.');
            }
        }

        return ['config' => ['text' => $text, 'body' => $body], 'error' => null, 'params' => []];
    }

    public static function isFlagged(array $button): bool
    {
        return filter_var($button['location_request'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    public static function encode(?array $config): ?string
    {
        if ($config === null) {
            return null;
        }

        return JsonText::encode(['text' => (string) $config['text'], 'body' => (string) $config['body']]);
    }

    /** @return array{text: string, body: string}|null */
    public static function decode(mixed $raw): ?array
    {
        $value = is_string($raw) ? json_decode($raw, true) : $raw;

        if (!is_array($value)) {
            return null;
        }

        $text = trim((string) ($value['text'] ?? ''));

        if ($text === '') {
            return null;
        }

        return ['text' => $text, 'body' => (string) ($value['body'] ?? '')];
    }

    /**
     * فهرس زرّ الموقع بين أزرار القالب كما عند Meta.
     *
     * بالنصّ لا بالموضع: createTemplate تقدّم أزرار QUICK_REPLY على غيرها،
     * وMeta قد تُرجع ترتيبها هي. وزرّ رابطٍ بالنصّ نفسه لا يُحتسب — payload
     * على فهرس زرّ رابط يُرفض الإرسال كلّه.
     */
    public static function buttonIndex(mixed $metadata, string $label): ?int
    {
        $metadata = self::toArray($metadata);
        $label = trim($label);

        if ($metadata === null || $label === '') {
            return null;
        }

        foreach ($metadata['components'] ?? [] as $component) {
            if (!is_array($component) || strtoupper((string) ($component['type'] ?? '')) !== 'BUTTONS') {
                continue;
            }

            foreach (array_values($component['buttons'] ?? []) as $index => $button) {
                if (is_array($button)
                    && strtoupper((string) ($button['type'] ?? '')) === 'QUICK_REPLY'
                    && trim((string) ($button['text'] ?? '')) === $label) {
                    return $index;
                }
            }
        }

        return null;
    }

    public static function payload(string $templateUuid): string
    {
        return self::PAYLOAD_PREFIX . $templateUuid;
    }

    public static function templateUuidFromPayload(mixed $payload): ?string
    {
        if (!is_string($payload) || !str_starts_with($payload, self::PAYLOAD_PREFIX)) {
            return null;
        }

        $uuid = substr($payload, strlen(self::PAYLOAD_PREFIX));

        return preg_match(self::UUID_PATTERN, $uuid) === 1 ? $uuid : null;
    }

    public static function isReservedPayload(mixed $payload): bool
    {
        return self::templateUuidFromPayload($payload) !== null;
    }

    /**
     * حقن payload الزرّ في حمولة الإرسال، مكان أيّ مكوّن للفهرس نفسه.
     *
     * نموذج الحملة القديم يطلب payload لكل QUICK_REPLY، وقيمته الفارغة كانت
     * تصل رقم جوال العميل. هنا يُستبدل بما نعرفه.
     */
    public static function inject(array $content, int $index, string $templateUuid): array
    {
        $components = array_values(array_filter(
            is_array($content['components'] ?? null) ? $content['components'] : [],
            fn ($component) => !(is_array($component)
                && strtolower((string) ($component['type'] ?? '')) === 'button'
                && is_numeric($component['index'] ?? null)
                && (int) $component['index'] === $index)
        ));

        $components[] = [
            'type' => 'button',
            'sub_type' => 'quick_reply',
            'index' => $index,
            'parameters' => [['type' => 'payload', 'payload' => self::payload($templateUuid)]],
        ];

        $content['components'] = $components;

        return $content;
    }

    /** حمولة القالب مصفوفةً أيّاً كان شكلها، أو null إن لم تكن حمولة. */
    public static function normalizeContent(mixed $content): ?array
    {
        return self::toArray($content);
    }

    private static function toArray(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_object($value)) {
            $decoded = json_decode(json_encode($value), true);

            return is_array($decoded) ? $decoded : null;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    private static function refuse(string $error, array $params = []): array
    {
        return ['config' => null, 'error' => $error, 'params' => $params];
    }
}

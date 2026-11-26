<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * القيم الديناميكية لمتغيّرات قالب واتساب: ما يُملأ من بيانات جهة الاتصال
 * لكلّ عميل حين يُرسَل القالب.
 *
 * المعرّف هو ما يُحفظ في الحملة (value)، وفي auth_template_parameters،
 * ويرسله تطبيق الجوال كما هو:
 *  - الحقول الأساسية بأسمائها القديمة («first name»…). لا تتغيّر: حملات
 *    محفوظة ونسخ قديمة من التطبيق تعتمد عليها.
 *  - حقول المنشأة المخصّصة «field:<اسم الحقل>». الاسم هو مفتاح القيمة في
 *    contacts.metadata (نموذج جهة الاتصال والاستيراد يكتبان به)، فالقيمة
 *    تُقرأ بلا استعلام. والبادئة تمنع أن يختلط حقلٌ اسمه «email» بالبريد.
 *
 * مصدرٌ واحد لمن يبني القالب لـ Meta (TemplateTrait) ولمن يبني نسخته في
 * المحادثة (WhatsappService): كانا نسختين، فما يُضاف لإحداهما يُنسى في
 * الأخرى ويختلف ما يراه الموظف عمّا وصل العميل.
 */
final class TemplateDynamicFields
{
    /** المعرّف ⇐ مفتاح ترجمة عنوانه. */
    public const BUILT_IN = [
        'first name' => 'Contact first name',
        'last name' => 'Contact last name',
        'name' => 'Contact full name',
        'phone' => 'Contact phone',
        'email' => 'Contact email',
    ];

    public const PREFIX = 'field:';

    /**
     * ما يُرسل مكان حقلٍ مخصّص لا قيمة له عند العميل. Meta ترفض المتغيّر
     * الفارغ، والحقول الأساسية تأخذ رقم الجوال بديلاً — ولا معنى للجوال مكان
     * «عدد الطلبات» (قرار المالك).
     */
    public const EMPTY_VALUE = '-';

    public static function customId(string $name): string
    {
        return self::PREFIX . $name;
    }

    /**
     * حقول المنشأة بترتيب الإعدادات، بالاستعلام نفسه لقائمة متغيّرات الرسائل
     * (ContactPlaceholderService::optionsForOrganization).
     *
     * @return list<array{id: string, label: string}>
     */
    public static function customFields(int $organizationId): array
    {
        return DB::table('contact_fields')
            ->where('organization_id', $organizationId)
            ->whereNull('deleted_at')
            ->orderBy('position')
            ->orderBy('id')
            ->pluck('name')
            ->map(fn ($name) => (string) $name)
            ->filter(fn (string $name) => trim($name) !== '')
            ->map(fn (string $name) => ['id' => self::customId($name), 'label' => $name])
            ->values()
            ->all();
    }

    /**
     * القائمة كاملة: الأساسية بلغة الطلب، ثم حقول المنشأة.
     *
     * @return list<array{id: string, label: string}>
     */
    public static function options(int $organizationId): array
    {
        $builtIn = [];

        foreach (self::BUILT_IN as $id => $labelKey) {
            $builtIn[] = ['id' => $id, 'label' => __($labelKey)];
        }

        return array_merge($builtIn, self::customFields($organizationId));
    }

    /** @return list<string> */
    public static function knownIds(int $organizationId): array
    {
        return array_merge(
            array_keys(self::BUILT_IN),
            array_column(self::customFields($organizationId), 'id')
        );
    }

    /**
     * قيمة المعرّف لجهة الاتصال.
     *
     * الأساسية كما كانت في getParameters تماماً: القيمة الخام وقد تكون null،
     * والمُستدعي يقرّر البديل. الحقل المخصّص لا يرجع فارغاً أبداً (EMPTY_VALUE)،
     * والمعرّف المجهول null كما كان.
     */
    public static function resolve(object $contact, string $id): ?string
    {
        if (array_key_exists($id, self::BUILT_IN)) {
            return self::builtIn($contact, $id);
        }

        $name = self::customName($id);

        if ($name === null) {
            return null;
        }

        $metadata = self::metadata($contact);
        $value = array_key_exists($name, $metadata)
            ? self::singleLine(ContactPlaceholderService::stringify($metadata[$name]))
            : '';

        return $value !== '' ? $value : self::EMPTY_VALUE;
    }

    private static function builtIn(object $contact, string $id): ?string
    {
        return match ($id) {
            'first name' => $contact->first_name ?? null,
            'last name' => $contact->last_name ?? null,
            'name' => ($contact->first_name ?? null) . ' ' . ($contact->last_name ?? null),
            'email' => $contact->email ?? null,
            'phone' => $contact->phone ?? null,
        };
    }

    private static function customName(string $id): ?string
    {
        if (!str_starts_with($id, self::PREFIX)) {
            return null;
        }

        $name = substr($id, strlen(self::PREFIX));

        return trim($name) !== '' ? $name : null;
    }

    /**
     * contacts.metadata نصّ JSON في النموذج (بلا cast)، وقد يصل مفكوكاً، أو
     * لا يصل أصلاً في كائنات بُنيت يدوياً.
     *
     * @return array<string, mixed>
     */
    private static function metadata(object $contact): array
    {
        $metadata = $contact->metadata ?? null;

        if (is_string($metadata)) {
            $metadata = $metadata !== '' ? json_decode($metadata, true) : null;
        }

        if (is_object($metadata)) {
            $metadata = json_decode((string) json_encode($metadata), true);
        }

        return is_array($metadata) ? $metadata : [];
    }

    /**
     * Meta ترفض متغيّراً فيه سطر جديد أو tab أو أكثر من أربع مسافات متتالية
     * (132018) فتفشل الرسالة، وحقل «نصّ طويل» يُكتب بأسطر.
     */
    private static function singleLine(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}

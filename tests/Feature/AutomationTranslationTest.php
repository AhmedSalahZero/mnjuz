<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * صفحة الأتمتة كلها مترجمة بكل لغات المنصّة.
 *
 * التبويبات الثلاثة: الردود الأساسية، والمسارات (Flow Builder)، ومساعد الرد
 * بالذكاء الاصطناعي، ومعها ما ترسمه المكوّنات المشتركة فيها.
 *
 * FlowBuilderTranslationTest يحرس نصوص قوالب Flow Builder وملف العربية وحده.
 * فاتته ثلاثة أشياء:
 *   - السمات (placeholder وtitle وalt وname المعروض عنواناً).
 *   - النصوص في السكربت (عناوين محسوبة وخيارات القوائم).
 *   - بقية اللغات: 223 مفتاحاً من مفاتيح هذه الصفحات لم تكن في es/fr/sw/tr/default_en،
 *     فيراها المستخدم بالإنجليزية.
 */
class AutomationTranslationTest extends TestCase
{
    private const LANGUAGES = ['ar', 'en', 'default_en', 'es', 'fr', 'sw', 'tr'];

    /** اللغات التي يجب أن تختلف قيمتها عن المفتاح الإنجليزي. */
    private const TRANSLATED_LANGUAGES = ['ar', 'es', 'fr', 'sw', 'tr'];

    /**
     * ما يبقى كما هو في كل لغة: أسماء علم وتقنيات وأمثلة.
     * أيّ إضافة هنا قرارٌ يُراجع، لا مخرجٌ لإسكات الفحص.
     */
    private const SAME_IN_EVERY_LANGUAGE = [
        'Webhook', 'Webhook:', 'WhatsApp', 'Telegram', 'Lumora', 'API', 'URL', 'SMTP', 'TLS', 'SSL', 'POST', 'GET', 'PUT', 'PATCH', 'DELETE',
    ];

    /**
     * ما يتطابق في لغةٍ بعينها مع الإنجليزية لأنه الكلمة نفسها فيها.
     *
     * @var array<string, list<string>>
     */
    private const SAME_BY_LANGUAGE = [
        'es' => ['ID', 'Audio', 'Error'],
        'fr' => ['Image', 'Document', 'Section', 'ID', 'Description', 'Audio', 'Minutes', 'minutes', 'Action', 'Actions', 'Configuration', 'Messages', 'Source', 'Services'],
        'sw' => ['Video'],
        'tr' => ['Video', 'Model'],
        'ar' => [],
    ];

    /** مفاتيح تُمرَّر متغيّراً إلى $t/trans، فلا يراها المسح الحرفي. */
    private const DYNAMIC_KEYS = [
        // View.vue: عنوان الخطوة في قائمة أخطاء الحفظ
        'Start', 'Text', 'Media', 'Buttons', 'List', 'Action', 'Step',
        // FlowsTable.vue: حالة المسار
        'active', 'inactive',
        // AutoReplyTable.vue: معيار المطابقة ونوع الرد
        'Exact match', 'Contains', 'Image', 'Audio', 'Template', 'Location request',
        // DocumentTable.vue: حالة المستند
        'Pending', 'Complete',
    ];

    /** @return list<string> */
    private function frontendFiles(): array
    {
        $files = [];

        foreach (['modules/FlowBuilder/Pages', 'modules/IntelliReply/Pages', 'resources/js/Pages/User/Automation'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir)));
            foreach ($it as $file) {
                if (in_array($file->getExtension(), ['vue', 'js', 'ts'], true) && !str_contains($file->getPathname(), '/ui/')) {
                    $files[] = $file->getPathname();
                }
            }
        }

        foreach ([
            'resources/js/Components/Tables/AutoReplyTable.vue',
            'resources/js/Components/Tables/DocumentTable.vue',
            'resources/js/Components/DocumentUploadModal.vue',
            'resources/js/Components/FormSelect.vue',
            'resources/js/Components/FormSelectCombo.vue',
            'resources/js/Components/AlertModal.vue',
            'resources/js/Components/Pagination.vue',
            'resources/js/Components/FormInput.vue',
        ] as $file) {
            $files[] = base_path($file);
        }

        sort($files);

        return $files;
    }

    /** @return list<string> */
    private function backendFiles(): array
    {
        $files = array_merge(
            glob(base_path('modules/FlowBuilder/{Controllers,Services,Validators}/*.php'), GLOB_BRACE),
            glob(base_path('modules/IntelliReply/Controllers/*.php')),
            [
                base_path('app/Http/Controllers/User/CannedReplyController.php'),
                base_path('app/Http/Requests/StoreAutoReply.php'),
            ],
        );
        sort($files);

        return $files;
    }

    private function relative(string $path): string
    {
        return str_replace(base_path() . '/', '', $path);
    }

    /** القالب وحده، بلا ما بين {{ }}. */
    private function template(string $source): ?string
    {
        $start = strpos($source, '<template');
        if ($start === false) {
            return null;
        }

        $template = substr($source, $start, strrpos($source, '</template>') - $start);

        return preg_replace('/\{\{.*?\}\}/s', '', $template);
    }

    /** السكربت وحده، بلا التعليقات. */
    private function script(string $path, string $source): string
    {
        if (str_ends_with($path, '.vue')) {
            preg_match_all('/<script[^>]*>(.*?)<\/script>/s', $source, $m);
            $source = implode("\n", $m[1]);
        }

        $source = preg_replace('#/\*.*?\*/#s', '', $source);

        return preg_replace('#(^|[^:])//.*$#m', '$1', $source);
    }

    private function latin(string $text): bool
    {
        $text = preg_replace('/\{[\w.:]+\}/', '', $text);

        return (bool) preg_match('/[A-Za-z]{3,}/', $text);
    }

    // ───────────────────── لا نصّ خارج الترجمة ─────────────────────

    public function test_no_visible_text_escapes_translation(): void
    {
        $leftovers = [];

        foreach ($this->frontendFiles() as $path) {
            $template = $this->template(file_get_contents($path));
            if ($template === null) {
                continue;
            }

            // نصّ بين وسمين. الأقواس الزاوية في التعبيرات حُذفت مع {{ }}.
            preg_match_all('/>([^<>]+)</s', $template, $matches);

            foreach ($matches[1] as $text) {
                $text = trim(preg_replace('/\s+/', ' ', $text));

                if ($this->latin($text)) {
                    $leftovers[] = $this->relative($path) . ': ' . mb_substr($text, 0, 70);
                }
            }
        }

        $this->assertSame([], $leftovers, "نصوص ظاهرة بلا ترجمة:\n" . implode("\n", $leftovers));
    }

    /**
     * السمات التي يقرؤها المستخدم: placeholder وtitle وalt وaria-label وlabel،
     * والعنوان الذي تعرضه مكوّنات Form* من name.
     */
    public function test_no_readable_attribute_escapes_translation(): void
    {
        $leftovers = [];

        foreach ($this->frontendFiles() as $path) {
            $template = $this->template(file_get_contents($path));
            if ($template === null) {
                continue;
            }

            $found = [];

            // سمة ثابتة: placeholder="Enter text"
            preg_match_all('/\s(placeholder|title|alt|aria-label|label)="([^"]*)"/', $template, $m, PREG_SET_ORDER);
            foreach ($m as [, $attr, $value]) {
                $found[] = [$attr, $value];
            }

            // نصّ حرفي مربوط: :placeholder="'Select Type'"
            preg_match_all("/\s:(placeholder|title|alt|aria-label|label|name)=\"'([^']*)'\"/", $template, $m, PREG_SET_ORDER);
            foreach ($m as [, $attr, $value]) {
                $found[] = [$attr, $value];
            }

            // name على مكوّنات Form*: يُعرض عنواناً للحقل.
            preg_match_all('/<Form\w+\b[^>]*?\sname="([^"]*)"/s', $template, $m, PREG_SET_ORDER);
            foreach ($m as [, $value]) {
                $found[] = ['name', $value];
            }

            foreach ($found as [$attr, $value]) {
                if ($this->latin($value) && !$this->isExampleValue($value)) {
                    $leftovers[] = $this->relative($path) . ": {$attr}=\"{$value}\"";
                }
            }
        }

        $this->assertSame([], $leftovers, "سمات مقروءة بلا ترجمة:\n" . implode("\n", $leftovers));
    }

    /** مثال تقني لا يُترجم: بريد أو نطاق أو منفذ أو رابط. */
    private function isExampleValue(string $value): bool
    {
        // بريد، نطاق، منفذ، رابط، أو صيغة لون (#RRGGBB).
        return (bool) preg_match('/^([\w.+-]+@[\w.-]+|[\w-]+(\.[\w-]+)+|\d+|https?:\/\/\S+|#[A-Z]{6})$/', trim($value));
    }

    /**
     * نصوص السكربت التي تصل للمستخدم: خصائص label/title/placeholder في
     * القوائم، وما تُرجعه الدوال عنواناً أو وصفاً (نصّاً أو template literal).
     */
    public function test_no_script_text_escapes_translation(): void
    {
        $leftovers = [];

        foreach ($this->frontendFiles() as $path) {
            // ملفات .js/.ts هنا منطقٌ خالص (flowEdges، flowNodes، flowRerun): معرّفات لا نصوص.
            if (!str_ends_with($path, '.vue')) {
                continue;
            }

            $script = $this->script($path, file_get_contents($path));

            preg_match_all("/\b(label|title|placeholder|description|message)\s*:\s*'([^']*)'/", $script, $m, PREG_SET_ORDER);
            foreach ($m as [, $prop, $value]) {
                if ($this->latin($value) && !$this->isIdentifier($value)) {
                    $leftovers[] = $this->relative($path) . ": {$prop}: '{$value}'";
                }
            }

            preg_match_all("/\breturn\s+'([^']*)'/", $script, $m);
            foreach ($m[1] as $value) {
                if ($this->latin($value) && !$this->isIdentifier($value)) {
                    $leftovers[] = $this->relative($path) . ": return '{$value}'";
                }
            }

            preg_match_all('/\breturn\s+`([^`]*)`/', $script, $m);
            foreach ($m[1] as $value) {
                if ($this->latin(preg_replace('/\$\{[^}]*\}/', '', $value))) {
                    $leftovers[] = $this->relative($path) . ': return `' . $value . '`';
                }
            }
        }

        $this->assertSame([], $leftovers, "نصوص في السكربت بلا ترجمة:\n" . implode("\n", $leftovers));
    }

    /** معرّف داخلي (نوع، صنف CSS، قيمة)، لا نصّ: بلا مسافات وبحروف صغيرة. */
    private function isIdentifier(string $value): bool
    {
        return (bool) preg_match('/^[a-z0-9_\-:.\/ ]+$/', $value) && !str_contains(trim($value), ' ')
            || (bool) preg_match('/^([a-z0-9-]+:?[a-z0-9\-\[\]\/.]*\s?)+$/', $value) && str_contains($value, '-');
    }

    // ───────────────────── كل مفتاح في كل لغة ─────────────────────

    /** @return array<string, list<string>> المفتاح ← الملفات التي تستعمله */
    private function usedKeys(): array
    {
        $keys = [];
        $add = function (string $key, string $where) use (&$keys) {
            $keys[$key][] = $where;
        };

        foreach ($this->frontendFiles() as $path) {
            $source = file_get_contents($path);
            preg_match_all("/(?:\\\$t|\\btrans)\(\s*'((?:[^'\\\\]|\\\\.)+)'\s*[,)]/", $source, $single);
            preg_match_all('/(?:\$t|\btrans)\(\s*"((?:[^"\\\\]|\\\\.)+)"\s*[,)]/', $source, $double);

            foreach ($single[1] as $key) {
                $add(str_replace("\\'", "'", $key), $this->relative($path));
            }
            foreach ($double[1] as $key) {
                $add(stripcslashes($key), $this->relative($path));
            }
        }

        foreach ($this->backendFiles() as $path) {
            preg_match_all("/\b__\(\s*'((?:[^'\\\\]|\\\\.)+)'\s*[,)]/", file_get_contents($path), $m);
            foreach ($m[1] as $key) {
                $add(str_replace("\\'", "'", $key), $this->relative($path));
            }
        }

        foreach (self::DYNAMIC_KEYS as $key) {
            $add($key, 'dynamic');
        }

        // متغيّرات الرد الأساسي (Basic Create/Edit): $t(item.label)
        foreach (config('formats.placeholders', []) as $placeholder) {
            $add($placeholder['label'], 'config/formats.php');
        }

        return $keys;
    }

    public function test_every_used_key_exists_in_every_language(): void
    {
        $missing = [];

        foreach (self::LANGUAGES as $language) {
            $translations = $this->translations($language);

            foreach ($this->usedKeys() as $key => $where) {
                if (!array_key_exists($key, $translations)) {
                    $missing[$language][] = $key;
                }
            }
        }

        $summary = array_map(fn ($keys) => count($keys) . ': ' . implode(' | ', array_slice($keys, 0, 25)), $missing);

        $this->assertSame([], $missing, "مفاتيح ناقصة:\n" . print_r($summary, true));
    }

    public function test_every_used_key_is_actually_translated(): void
    {
        $untranslated = [];

        foreach (self::TRANSLATED_LANGUAGES as $language) {
            $translations = $this->translations($language);
            $same = array_merge(self::SAME_IN_EVERY_LANGUAGE, self::SAME_BY_LANGUAGE[$language] ?? []);

            foreach (array_keys($this->usedKeys()) as $key) {
                $value = $translations[$key] ?? null;

                if ($value === null || in_array($key, $same, true)) {
                    continue; // الناقص يحرسه الاختبار السابق
                }

                $isCopy = $value === $key;
                $noArabic = $language === 'ar' && !preg_match('/\p{Arabic}/u', $value);

                if ($isCopy || $noArabic) {
                    $untranslated[$language][] = $key;
                }
            }
        }

        $summary = array_map(fn ($keys) => count($keys) . ': ' . implode(' | ', array_slice($keys, 0, 25)), $untranslated);

        $this->assertSame([], $untranslated, "قيم ما زالت إنجليزية:\n" . print_r($summary, true));
    }

    /** المتغيّرات ({name}، :id) في الترجمة هي نفسها في المفتاح، وإلا اختفت القيمة. */
    public function test_translations_keep_their_placeholders(): void
    {
        $broken = [];

        foreach (self::LANGUAGES as $language) {
            $translations = $this->translations($language);

            foreach (array_keys($this->usedKeys()) as $key) {
                if (!isset($translations[$key])) {
                    continue;
                }

                preg_match_all('/\{\w+\}|:[a-z_]+\b/', $key, $expected);
                preg_match_all('/\{\w+\}|:[a-z_]+\b/', $translations[$key], $actual);

                $want = $expected[0];
                $got = $actual[0];
                sort($want);
                sort($got);

                if ($want !== $got) {
                    $broken[] = "{$language}: {$key}";
                }
            }
        }

        $this->assertSame([], $broken, "متغيّرات ضاعت في الترجمة:\n" . implode("\n", $broken));
    }

    /** مفتاح مكرّر في ملف JSON: يفوز الأخير بصمت ويضيع الأوّل. */
    public function test_no_language_file_repeats_a_key(): void
    {
        $repeated = [];

        foreach (self::LANGUAGES as $language) {
            $raw = file_get_contents(base_path("lang/{$language}.json"));
            preg_match_all('/^\s*"((?:[^"\\\\]|\\\\.)*)"\s*:/m', $raw, $m);

            foreach (array_count_values($m[1]) as $key => $count) {
                if ($count > 1) {
                    $repeated[] = "{$language}: {$key} ×{$count}";
                }
            }
        }

        $this->assertSame([], $repeated, "مفاتيح مكرّرة:\n" . implode("\n", $repeated));
    }

    /** @return array<string, string> */
    private function translations(string $language): array
    {
        static $cache = [];

        return $cache[$language] ??= json_decode(file_get_contents(base_path("lang/{$language}.json")), true, 512, JSON_THROW_ON_ERROR);
    }
}

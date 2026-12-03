<?php

namespace Tests\Feature;

use App\Models\Addon;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Team;
use App\Models\User;
use FilesystemIterator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * رسائل الـ validation بالعربية.
 *
 * Laravel يقرأ lang/{locale}/validation.php، ولم يكن للعربية ملف، فكانت كل
 * رسالة تعود إلى الإنجليزية: «The first name field is required.» وسط واجهة
 * عربية، على الويب والجوال والـ widget. والصيغة «حقل :attribute …» لأن
 * الرسالة تُكتب مرة لكل الحقول، فلا تخطئ في التذكير والتأنيث.
 *
 * العربية وحدها (قرار المالك): fr/es/sw/tr تبقى على الإنجليزية.
 */
class ArabicValidationMessagesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * حقول عليها rules لا يكتبها المستخدم: يرسلها التطبيق أو الـ widget أو
     * المثبّت، فلا تظهر رسالتها لأحد. كل حقل جديد يُسمّى بالعربية في
     * validation.attributes أو يُذكر هنا مع سببه.
     */
    private const INTERNAL = [
        // معرّفات ومفاتيح يرسلها التطبيق نفسه.
        'uuid', 'uuids', 'uuids.*', 'ids', 'ids.*', 'excluded', 'excluded.*', 'orderedIds', 'orderedIds.*',
        'contact_uuid', 'contact_id', 'chat_id', 'user_id', 'template_uuid', 'message_uuid', 'msg_uuid',
        'temp_message_id', 'client_message_id', 'reply.message_id', 'reply.option_id', 'items.*.id',
        'shortcuts.*.id', 'organization_id', 'external_id', 'new_role', 'transfer_to_plan', 'plan_id',
        'waz_company_id', 'waz_contact_id', 'verification_token',
        // ترقيم الصفحات والبحث والترتيب والتحديد.
        'page', 'per_page', 'limit', 'after', 'before', 'seq', 'search', 'select_all', 'items.*.sort_order',
        // الرفع المجزّأ.
        'upload_id', 'chunk', 'index', 'total', 'file_size', 'file_type', 'file_name',
        // يرسلها الـ widget أو صفحة الدفع دون أن يكتبها أحد.
        'elapsed_ms', 'website', 'referrer', 'page_url', 'locale', 'context', 'context.faqs', 'context.faqs.*',
        'context.menu', 'context.not_found', 'answers', 'countries', 'countries.*', 'redirect_json', 'journey',
        // مصفوفات حاوية: الخطأ يظهر على حقولها الداخلية.
        'campaigns', 'notifications', 'support', 'carousel', 'design', 'design.blocks.*', 'design.blocks.*.props',
        'design.settings', 'metadata', 'data', 'credentials', 'auth_template_parameters', 'items', 'list',
        // مفاتيح بالاسم نفسه ليست حقول نموذج (وصف قناة/كتلة، ردود JSON).
        'kind', 'errors', 'template',
        // المثبّت يعمل قبل اختيار اللغة.
        'dbname', 'dbuser',
        // مفاتيح تقنية تُرسل كما هي.
        'broadcast_provider', 'publish', 'form_key', 'confirm_overlap', 'remove_image', 'remove_media', 'use_organization_location',
        'message_types', 'created_at', 'model', 'ai_assistant',
    ];

    // ───────────────────── الملف نفسه ─────────────────────

    public function test_every_rule_message_has_an_arabic_translation(): void
    {
        $missing = [];

        foreach ($this->englishLines() as $key => $english) {
            $arabic = Lang::get("validation.{$key}", [], 'ar', false);

            if (!is_string($arabic) || $arabic === "validation.{$key}") {
                $missing[] = "{$key}: لا ترجمة";
                continue;
            }
            if (!preg_match('/\p{Arabic}/u', $arabic)) {
                $missing[] = "{$key}: ليست عربية «{$arabic}»";
                continue;
            }
            foreach ($this->placeholders($english) as $placeholder) {
                if (!str_contains($arabic, $placeholder)) {
                    $missing[] = "{$key}: ينقصها {$placeholder}";
                }
            }
        }

        $this->assertSame([], $missing, implode("\n", $missing));
    }

    public function test_the_arabic_file_has_no_key_that_english_does_not_know(): void
    {
        $arabic = Arr::dot((array) Lang::get('validation', [], 'ar', false));
        $known = $this->englishLines();

        $extra = array_values(array_filter(
            array_keys($arabic),
            fn ($key) => !$this->isNamesSection($key) && !array_key_exists($key, $known),
        ));

        $this->assertSame([], $extra, 'مفتاح مكتوب خطأً لا يقرؤه Laravel أبداً');
    }

    public function test_every_validated_field_has_an_arabic_name(): void
    {
        $names = (array) Lang::get('validation.attributes', [], 'ar', false);
        $missing = [];

        foreach ($this->validatedFields() as $field => $file) {
            if (in_array($field, self::INTERNAL, true)) {
                continue;
            }
            $name = $names[$field] ?? null;
            if (!is_string($name) || !preg_match('/\p{Arabic}/u', $name)) {
                $missing[] = "{$field} ({$file})";
            }
        }

        $this->assertSame([], $missing, "حقول بلا اسم عربي — سمّها في lang/ar/validation.php أو أضفها إلى INTERNAL:\n" . implode("\n", $missing));
    }

    /**
     * الرسائل المخصّصة: كل نصّ بـ __() موجود في ar.json، ولا قاعدة تُرجع
     * نصّاً إنجليزياً ثابتاً لا يمرّ بالترجمة أصلاً.
     */
    public function test_custom_validation_messages_are_translated(): void
    {
        $arabic = json_decode(file_get_contents(base_path('lang/ar.json')), true);
        $rules = implode('|', array_map('preg_quote', $this->ruleNames()));
        $literal = "'((?:[^'\\\\]|\\\\.)*)'";

        $translated = [
            // 'field.rule' => __('…') في مصفوفات الرسائل (messages()، Validator::make).
            "/['\"][A-Za-z0-9_.*]+\\.(?:{$rules})['\"]\\s*=>\\s*(?:[^\\n]*?\\?\\s*)?__\\(\\s*{$literal}/",
            "/\\\$fail\\(\\s*__\\(\\s*{$literal}/",
            "/errors\\(\\)->add\\([^,]+,\\s*__\\(\\s*{$literal}/",
        ];
        $raw = [
            "/\\\$fail\\(\\s*'/",
            "/errors\\(\\)->add\\([^,]+,\\s*'/",
            "/['\"][A-Za-z0-9_.*]+\\.(?:{$rules})['\"]\\s*=>\\s*'[A-Z]/",
        ];

        $missing = [];
        $hardcoded = [];

        foreach ($this->phpFiles() as $path => $source) {
            $patterns = $translated;
            $rawPatterns = $raw;
            if (str_starts_with($path, 'app/Rules/')) {
                $patterns[] = "/__\\(\\s*{$literal}/";
                $rawPatterns[] = "/function message\\(\\)[^}]*return\\s+'/";
            }

            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $source, $matches);
                foreach ($matches[1] as $key) {
                    $key = str_replace("\\'", "'", $key);
                    if (str_starts_with($key, 'verification.')) {
                        continue; // lang/ar/verification.php
                    }
                    if (!isset($arabic[$key]) || !preg_match('/\p{Arabic}/u', $arabic[$key])) {
                        $missing[] = "{$path}: {$key}";
                    }
                }
            }

            foreach ($rawPatterns as $pattern) {
                if (preg_match($pattern, $source)) {
                    $hardcoded[] = "{$path}: {$pattern}";
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)), "ناقصة في ar.json:\n" . implode("\n", array_unique($missing)));
        $this->assertSame([], $hardcoded, "نصّ إنجليزي ثابت بلا __():\n" . implode("\n", $hardcoded));
    }

    public function test_the_json_summary_keys_are_translated(): void
    {
        $this->assertSame('(وخطأ آخر)', Lang::get('(and :count more error)', ['count' => 1], 'ar'));
        $this->assertSame('(وأخطاء أخرى عددها 2)', Lang::get('(and :count more errors)', ['count' => 2], 'ar'));
    }

    // ───────────────────── الصياغة ─────────────────────

    public function test_nested_fields_get_their_arabic_name_not_the_raw_path(): void
    {
        app()->setLocale('ar');

        $message = Validator::make(
            ['carousel' => ['cards' => [['body' => ['text' => str_repeat('أ', 161)]]]]],
            ['carousel.cards.*.body.text' => ['max:160']],
        )->errors()->first('carousel.cards.0.body.text');

        $this->assertSame('يجب ألا يزيد عدد أحرف حقل نص البطاقة على 160.', $message);
    }

    public function test_dates_and_conditional_values_are_shown_in_arabic(): void
    {
        app()->setLocale('ar');

        $this->assertSame(
            'يجب أن يكون حقل وقت البداية تاريخاً بعد الآن.',
            Validator::make(['start' => now()->subDay()->toDateTimeString()], ['start' => 'required|date|after:now'])->errors()->first('start'),
        );

        // StoreProfileAddress: القيمة bool من واجهة Inertia.
        $this->assertSame(
            'حقل مجموعة جهات الاتصال التي فشل الإرسال إليها مطلوب عندما تكون قيمة نقل جهات الاتصال التي فشل الإرسال إليها «مفعّل».',
            Validator::make(
                ['move_failed_contacts_to_group' => true, 'failed_campaign_group' => null],
                ['failed_campaign_group' => 'required_if:move_failed_contacts_to_group,true|nullable'],
            )->errors()->first('failed_campaign_group'),
        );

        // StoreProfileTfa: رمز التطبيق مطلوب عند تفعيل التحقق بخطوتين.
        $this->assertSame(
            'حقل رمز التحقق مطلوب عندما تكون قيمة الحالة «مفعّل».',
            Validator::make(['status' => 1, 'token' => null], ['token' => 'required_if:status,1'])->errors()->first('token'),
        );
    }

    /** WebChatSettingsForm: السؤال المربوط بحقل جهة اتصال يحتاج الحقل. */
    public function test_a_question_linked_to_a_contact_field_explains_what_is_missing(): void
    {
        app()->setLocale('ar');

        $message = Validator::make(
            ['prechat' => ['questions' => [['target' => 'field', 'field' => null]]]],
            ['prechat.questions.*.field' => ['nullable', 'required_if:prechat.questions.*.target,field']],
        )->errors()->first('prechat.questions.0.field');

        $this->assertSame('اختر حقل جهة الاتصال الذي يُحفظ فيه الجواب.', $message);
    }

    // ───────────────────── الويب ─────────────────────

    public function test_an_arabic_user_sees_arabic_errors_on_the_contact_form(): void
    {
        $this->actAsMerchant('ar');

        $this->from('/contacts')->post('/contacts', $this->invalidContact())
            ->assertRedirect('/contacts')
            ->assertSessionHasErrors([
                'first_name' => 'حقل الاسم الأول مطلوب.',
                'last_name' => 'يجب ألا يزيد عدد أحرف حقل اسم العائلة على 255.',
                'email' => 'يجب أن يكون حقل البريد الإلكتروني عنوان بريد إلكتروني صالحاً.',
                'phone' => 'يجب أن يحتوي حقل رقم الهاتف على رقم هاتف صالح.',
            ]);

        // الواجهة تعرض errors من props كما هي (FormInput): العربية تصلها.
        $this->get('/contacts')->assertInertia(fn ($page) => $page
            ->where('errors.first_name', 'حقل الاسم الأول مطلوب.')
            ->where('errors.email', 'يجب أن يكون حقل البريد الإلكتروني عنوان بريد إلكتروني صالحاً.'));
    }

    public function test_an_english_user_keeps_the_english_messages(): void
    {
        $this->actAsMerchant('en');

        $this->from('/contacts')->post('/contacts', $this->invalidContact())
            ->assertSessionHasErrors([
                'first_name' => 'The first name field is required.',
                'last_name' => 'The last name field must not be greater than 255 characters.',
                'email' => 'The email field must be a valid email address.',
                'phone' => 'The phone field must be a valid phone number.',
            ]);
    }

    /** لغات بلا ملف (قرار المالك: العربية وحدها) تبقى على الإنجليزية كما كانت. */
    public function test_other_languages_still_fall_back_to_english(): void
    {
        $this->actAsMerchant('fr');

        $this->from('/contacts')->post('/contacts', ['first_name' => '', 'phone' => '+966501234567'])
            ->assertSessionHasErrors(['first_name' => 'The first name field is required.']);
    }

    /** ردّ JSON: message = أول خطأ + عدد الباقي، وكلّه عربي. */
    public function test_the_json_summary_message_is_arabic(): void
    {
        $this->actAsMerchant('ar');

        $this->postJson('/contacts', ['first_name' => '', 'phone' => '+966501234567', 'email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'حقل الاسم الأول مطلوب. (وخطأ آخر)');

        $this->postJson('/contacts', ['first_name' => '', 'last_name' => str_repeat('a', 256), 'phone' => '+966501234567', 'email' => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'حقل الاسم الأول مطلوب. (وأخطاء أخرى عددها 2)');
    }

    /** الرسالة المخصّصة تبقى أولى من العامة: LoginRequest تكتب «البريد الإلكتروني مطلوب.». */
    public function test_a_custom_message_still_wins_over_the_generic_one(): void
    {
        $this->withSession(['locale' => 'ar'])
            ->from('/login')
            ->post('/login', ['email' => '', 'password' => ''])
            ->assertSessionHasErrors([
                'email' => 'البريد الإلكتروني مطلوب.',
                'password' => 'كلمة المرور مطلوبة.',
            ]);
    }

    // ───────────────────── أدوات ─────────────────────

    private function invalidContact(): array
    {
        return [
            'first_name' => '',
            'last_name' => str_repeat('a', 256),
            'phone' => 'abc',
            'email' => 'not-an-email',
        ];
    }

    private function actAsMerchant(string $language): void
    {
        $user = User::factory()->create(['role' => 'user', 'language' => $language]);
        $organization = Organization::factory()->create(['created_by' => $user->id]);
        Team::factory()->create([
            'user_id' => $user->id,
            'organization_id' => $organization->id,
            'role' => 'owner',
            'created_by' => $user->id,
        ]);
        Addon::factory()->create(['name' => 'Google Authenticator']);

        $plan = SubscriptionPlan::create([
            'name' => 'Test Plan',
            'price' => 0,
            'period' => 'monthly',
            'metadata' => json_encode(['contacts_limit' => -1]),
        ]);
        Subscription::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $organization->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'valid_until' => now()->addYear(),
        ]);

        session(['current_organization' => $organization->id]);
        $this->actingAs($user);
    }

    /**
     * أسطر الإنجليزية كما يدمجها Laravel (vendor ثم lang/en)، بمفاتيح منقّطة
     * («between.string»)، بلا custom/attributes/values.
     *
     * @return array<string, string>
     */
    private function englishLines(): array
    {
        return array_filter(
            Arr::dot((array) Lang::get('validation', [], 'en')),
            fn ($key) => !$this->isNamesSection($key),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private function isNamesSection(string $key): bool
    {
        return Str::startsWith($key, ['custom', 'attributes', 'values']);
    }

    /** @return array<int, string> */
    private function placeholders(string $line): array
    {
        preg_match_all('/:[a-z_]+/', $line, $matches);

        return array_values(array_unique($matches[0]));
    }

    /** @return array<int, string> */
    private function ruleNames(): array
    {
        return array_values(array_unique(array_map(
            fn ($key) => explode('.', $key)[0],
            array_keys($this->englishLines()),
        )));
    }

    /**
     * كل مفتاح حقل عليه rules في app/ وmodules/: قيمته نصّ يبدأ باسم قاعدة
     * («required|max:5») أو مصفوفة أوّلها قاعدة أو Rule:: أو new.
     *
     * @return array<string, string> الحقل => أول ملف ظهر فيه
     */
    private function validatedFields(): array
    {
        $rules = array_merge($this->ruleNames(), ['sometimes', 'nullable', 'bail', 'exclude', 'exclude_if', 'exclude_unless', 'exclude_with', 'exclude_without']);
        $ruleAlt = implode('|', array_map('preg_quote', $rules));
        $value = "(?:'(?:{$ruleAlt})[:|']|\\[\\s*(?:'(?:{$ruleAlt})[:|']|(?:\\\\?Illuminate\\\\Validation\\\\)?Rule::|new ))";
        $fields = [];

        foreach ($this->phpFiles() as $path => $source) {
            if (!preg_match('/validate\(|Validator::make|function \w*[rR]ules\(/', $source)) {
                continue;
            }

            // مفاتيح الرسائل المخصّصة ('name.required' => __('…')) لا تطابق:
            // قيمتها جملة لا قاعدة.
            preg_match_all("/['\"]([A-Za-z][A-Za-z0-9_.*]*)['\"]\\s*=>\\s*{$value}/", $source, $matches);
            foreach ($matches[1] as $field) {
                $fields[$field] ??= $path;
            }
        }

        ksort($fields);

        return $fields;
    }

    /** @return array<string, string> المسار النسبي => المحتوى */
    private function phpFiles(): array
    {
        $files = [];

        foreach (['app', 'modules'] as $directory) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($directory), FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->getExtension() === 'php') {
                    $files[Str::after($file->getPathname(), base_path() . '/')] = file_get_contents($file->getPathname());
                }
            }
        }

        ksort($files);

        return $files;
    }
}

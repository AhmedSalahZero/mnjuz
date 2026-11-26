/**
 * حقول جهة الاتصال المخصّصة في قائمة «ديناميكي» بنموذج القالب.
 *
 * التاجر أضاف «عدد الطلبات» لجهات الاتصال ولم يجده حين يرسل قالباً: القائمة
 * كانت الحقول الخمسة الأساسية مكتوبة في CampaignForm.vue. الخادم يرسل حقول
 * المنشأة (contactFieldOptions: [{id: 'field:<الاسم>', label}]) فتُلحق بها.
 *
 * منطق الدمج يُختبر بلا متصفّح، ثم ربطه في النموذج والصفحات الثلاث.
 */
import { readFileSync } from 'node:fs'
import { withContactFields } from '../../resources/js/Composables/templateDynamicFields.js'

const read = (path) => readFileSync(new URL(path, import.meta.url), 'utf8')

let checks = 0
const fail = []
const ok = (condition, msg) => {
    checks++
    if (!condition) fail.push(msg)
}
const is = (actual, expected, msg) => {
    checks++
    const a = JSON.stringify(actual)
    const e = JSON.stringify(expected)
    if (a !== e) fail.push(`${msg} — توقّعنا ${e} ووجدنا ${a}`)
}

// ───────────── الدمج ─────────────

const builtIn = [
    { value: 'first name', label: 'الاسم الأول لجهة الاتصال' },
    { value: 'phone', label: 'هاتف جهة الاتصال' },
]

is(
    withContactFields(builtIn, [
        { id: 'field:المدينة', label: 'المدينة' },
        { id: 'field:عدد الطلبات', label: 'عدد الطلبات' },
    ]),
    [
        ...builtIn,
        { value: 'field:المدينة', label: 'المدينة' },
        { value: 'field:عدد الطلبات', label: 'عدد الطلبات' },
    ],
    'الأساسية أولاً ثم حقول المنشأة بترتيبها، وid يصير value'
)

// صفحة لا ترسل القائمة (ChatTemplateForm) أو قائمة فارغة: الأساسية وحدها.
is(withContactFields(builtIn, undefined), builtIn, 'بلا قائمة')
is(withContactFields(builtIn, null), builtIn, 'قائمة null')
is(withContactFields(builtIn, []), builtIn, 'قائمة فارغة')

// عنصر بلا id نصّي لا يصير خياراً يُحفظ فارغاً، وبلا label يُعرض بمعرّفه.
is(
    withContactFields(builtIn, [{ id: '', label: 'فارغ' }, { label: 'بلا id' }, null, { id: 'field:رمز' }]),
    [...builtIn, { value: 'field:رمز', label: 'رمز' }],
    'عناصر ناقصة'
)

// لا تُعدَّل القائمة الأساسية.
const original = JSON.stringify(builtIn)
withContactFields(builtIn, [{ id: 'field:س', label: 'س' }])
is(JSON.stringify(builtIn), original, 'القائمة الأساسية كما هي')

// ───────────── الربط في النموذج ─────────────

const form = read('../../resources/js/Components/CampaignForm.vue')

ok(/contactFieldOptions:\s*\{\s*type:\s*Array,\s*default:\s*\(\)\s*=>\s*\[\]/.test(form), 'CampaignForm لا يعلن contactFieldOptions بقيمة افتراضية []')
ok(/const dynamicFieldOptions = computed\(\(\) => withContactFields\(dynamicOptions\.value, props\.contactFieldOptions\)\)/.test(form), 'dynamicFieldOptions لا يدمج props.contactFieldOptions')
ok(!/:options="dynamicOptions"/.test(form), 'قائمة ديناميكية ما زالت على dynamicOptions وحدها')
is((form.match(/:options="dynamicFieldOptions"/g) || []).length, 3, 'الترويسة والمتن والأزرار على dynamicFieldOptions')
ok(/:dynamic-options="dynamicFieldOptions"/.test(form), 'بطاقات الـ carousel لا تأخذ dynamicFieldOptions')

// خطأ المتغيّر في موضعه: التحقّق يفحص كل متغيّر ديناميكي لا الأول وحده.
ok(/:error="form\.errors\['header\.parameters\.' \+ index \+ '\.value'\]" :options="dynamicFieldOptions"/.test(form.replace(/\s+/g, ' ')), 'خطأ قائمة الترويسة ليس بموضعها')
ok(/:error="form\.errors\['body\.parameters\.' \+ index \+ '\.value'\]" :options="dynamicFieldOptions"/.test(form.replace(/\s+/g, ' ')), 'خطأ قائمة المتن ليس بموضعها')

// ───────────── الصفحات ─────────────

for (const [page, prop] of [
    ['../../resources/js/Pages/User/Campaign/Create.vue', 'contactFieldOptions'],
    ['../../resources/js/Pages/User/Chat/Index.vue', 'props.contactFieldOptions'],
    ['../../resources/js/Pages/User/Settings/General.vue', 'props.contactFieldOptions'],
]) {
    const source = read(page)
    ok(source.includes(`:contactFieldOptions="${prop} || []"`), `${page} لا يمرّر contactFieldOptions إلى CampaignForm`)
}

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}

console.log(`OK — ${checks} فحصاً`)

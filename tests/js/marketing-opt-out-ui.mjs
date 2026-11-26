/**
 * واجهة الانسحاب من التسويق: صفحة جهة الاتصال ومنشئ المسارات.
 *
 * - صفحة جهة الاتصال تعرض «ألغت الاشتراك في العروض» وتاريخه، وزرّاً يُلغي
 *   الاشتراك أو يُعيده (PUT /contacts/{uuid}/marketing).
 * - عنصر القائمة في منشئ المسارات كان «إزالة من مجموعة» بالمفرد، فيظنّ التاجر
 *   أن عليه عقدة لكل مجموعة — وهو أصل الطلب. وعقدة جديدة كانت تُحفظ بـ
 *   group_id فارغ لا يقرؤه أحد.
 */
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'
import { optOutDate } from '../../resources/js/Composables/marketingOptOut.js'

const root = new URL('../../', import.meta.url)
const read = (path) => readFileSync(new URL(path, root), 'utf8')

let checks = 0
const fail = []
const ok = (cond, msg) => {
    checks++
    if (!cond) fail.push(msg)
}
const is = (actual, expected, msg) => ok(actual === expected, `${msg} — توقّعنا "${expected}" ووجدنا "${actual}"`)

const compile = (path) => {
    const source = read(path)
    const { descriptor, errors } = parse(source, { filename: path })
    ok(errors.length === 0, `${path}: خطأ في التحليل — ${errors.map((e) => e.message).join('؛ ')}`)
    const template = compileTemplate({ source: descriptor.template?.content ?? '', filename: path, id: path, compilerOptions: { prefixIdentifiers: true } })
    ok(template.errors.length === 0, `${path}: خطأ في ترجمة القالب — ${template.errors.map((e) => e.message ?? e).join('؛ ')}`)
    if (descriptor.scriptSetup) compileScript(descriptor, { id: path })

    return { source, html: descriptor.template?.content ?? '', script: descriptor.scriptSetup?.content ?? '' }
}

const ar = JSON.parse(read('lang/ar.json'))
const en = JSON.parse(read('lang/en.json'))
const KEYS = [
    'Opt out of marketing and leave all groups',
    'Opt out of marketing',
    'Stop sending campaigns to this contact? Their groups stay as they are.',
    'Send campaigns to this contact again? Do this only if the customer asked for it.',
    'The contact will no longer receive campaigns.',
    'The contact will receive campaigns again.',
    'This contact opted out of marketing messages.',
    'The contact opted out of marketing, so this campaign was not sent to them.',
    'Opted out of marketing',
    'Resubscribe to marketing',
]
for (const key of KEYS) {
    ok(typeof ar[key] === 'string' && ar[key] !== '' && ar[key] !== key, `ar.json: «${key}» بلا ترجمة`)
    ok(typeof en[key] === 'string' && en[key] !== '', `en.json: «${key}» ناقص`)
}
ok(!/قم ب/.test(KEYS.map((key) => ar[key] ?? '').join(' ')), 'لا «قم بـ» في النصوص الجديدة')

// ------------------------------------------------ منشئ المسارات

const view = read('modules/FlowBuilder/Pages/User/View.vue')
const palette = view.slice(view.indexOf("'action-remove-from-group'"), view.indexOf("'action-remove-from-group'") + 1200)
ok(palette.includes("$t('Opt out of marketing and leave all groups')"), 'عنصر القائمة ما زال بالاسم القديم')
ok(!palette.includes("$t('Remove from Group')"), 'عنصر القائمة يقول «إزالة من مجموعة» بالمفرد')

const node = compile('modules/FlowBuilder/Pages/User/Components/vue-flow/nodes/actions/RemoveFromGroup-node.vue')
ok(node.script.includes("trans('Opt out of marketing and leave all groups')"), 'عنوان البطاقة لا يطابق عنصر القائمة')

const canvas = read('modules/FlowBuilder/Pages/User/Components/main-canvas.vue')
const defaults = canvas.slice(canvas.indexOf('const getDefaultConfig'), canvas.indexOf('const getDefaultConfig') + 600)
ok(defaults.includes("case 'add_to_group':"), 'add_to_group فقد إعداده الافتراضي')
ok(!defaults.includes("case 'remove_from_group':"), 'عقدة الإزالة الجديدة ما زالت تُحفظ بـ group_id')

// ------------------------------------------------ صفحة جهة الاتصال

const status = compile('resources/js/Components/ContactMarketingStatus.vue')
ok(/router\.put\(\s*`\/contacts\/\$\{[^}]+\}\/marketing`/.test(status.script), 'الزرّ لا يرسل إلى /contacts/{uuid}/marketing')
ok(status.script.includes('opted_out'), 'الطلب بلا opted_out')
ok(status.script.includes('preserveScroll'), 'الصفحة تقفز إلى أعلاها بعد الضغط')
ok(status.html.includes("$t('Opted out of marketing')"), 'لا شارة «ألغت الاشتراك في العروض»')
ok(status.html.includes("$t('Resubscribe to marketing')"), 'لا زرّ إعادة الاشتراك')
ok(status.html.includes("$t('Opt out of marketing')"), 'لا زرّ إلغاء الاشتراك')
ok(status.script.includes("'Stop sending campaigns to this contact? Their groups stay as they are.'"), 'الإلغاء بلا تأكيد')
ok(status.script.includes("'Send campaigns to this contact again? Do this only if the customer asked for it.'"), 'الإعادة بلا تأكيد')
ok(/:disabled="[^"]*processing/.test(status.html), 'الزرّ يقبل ضغطاً ثانياً أثناء الإرسال')

const page = compile('resources/js/Pages/User/Contact/Index.vue')
ok(/import ContactMarketingStatus from '@\/Components\/ContactMarketingStatus\.vue'/.test(page.script), 'الصفحة لا تستورد المكوّن')
ok(/<ContactMarketingStatus[\s\S]*?v-if="!editContact"[\s\S]*?:contact="contact"/.test(page.html), 'الصفحة لا تعرض الحالة لجهة الاتصال المعروضة')

// ------------------------------------------------ التاريخ

// الخادم يرسل UTC بلا منطقة ('Y-m-d H:i:s'): 21:30 UTC هو 00:30 من اليوم التالي في الرياض.
is(optOutDate('2026-11-20 21:30:00', 'en', 'Asia/Riyadh'), 'Nov 21, 2026', 'التاريخ الخام يُقرأ UTC')
is(optOutDate('2026-11-20T21:30:00+00:00', 'en', 'Asia/Riyadh'), 'Nov 21, 2026', 'صيغة ISO تُقرأ كما هي')
is(optOutDate('2026-11-20 21:30:00', 'en', 'UTC'), 'Nov 20, 2026', 'بتوقيت UTC')
ok(/٢٠٢٦|2026/.test(optOutDate('2026-11-20 21:30:00', 'ar', 'UTC')), 'العربية تُنسَّق')
is(optOutDate(null), '', 'بلا تاريخ')
is(optOutDate('ليس تاريخاً'), '', 'نصّ تالف')

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}

console.log(`OK — ${checks} فحصاً`)

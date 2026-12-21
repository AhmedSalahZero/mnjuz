/**
 * رسالة النظام (flash) بعد تحميل كامل للصفحة.
 *
 * الرجوع من فيسبوك بعد ربط إنستغرام يحمّل الصفحة من جديد، فتكون الرسالة موجودة
 * من البداية ولا «تتغيّر». المراقب القديم كان ينتظر التغيّر، فلا يرى التاجر
 * سبب فشل الربط (21 ديسمبر).
 */
import { readFileSync } from 'node:fs'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    if (actual !== expected) fail.push(`${msg} — توقّعنا "${expected}" ووجدنا "${actual}"`)
}

const load = async (navigationType, tag) => {
    globalThis.performance = { getEntriesByType: () => [{ type: navigationType }] }
    globalThis.window = new EventTarget()
    globalThis.document = new EventTarget()
    return import(`../../resources/js/Composables/flashMessage.js?${tag}`)
}
const visit = () => document.dispatchEvent(new Event('inertia:start'))
const status = (message) => ({ type: 'error', message })

// الرجوع من المنصّة: تحميل كامل والرسالة في الصفحة من البداية.
let { takeFlashMessage } = await load('navigate', 'navigate')
const first = status('لا يوجد حساب')
is(takeFlashMessage(first), 'لا يوجد حساب', 'الرسالة تظهر بعد تحميل كامل')
is(takeFlashMessage(first), null, 'والقالب يُبنى من جديد مع كل صفحة فلا تتكرّر الرسالة نفسها')
is(takeFlashMessage(status('لا يوجد حساب')), 'لا يوجد حساب', 'محاولة ثانية بنفس النص رسالة جديدة')
is(takeFlashMessage(null), null, 'صفحة بلا رسالة')
is(takeFlashMessage(undefined), null, 'ولا خطأ إن غابت')

// زرّ الرجوع يعيد الصفحة المحفوظة برسالتها القديمة.
window.dispatchEvent(new Event('popstate'))
is(takeFlashMessage(status('قديمة')), null, 'الرجوع داخل النظام لا يعيد رسالة قديمة')
is(takeFlashMessage(status('قديمة')), null, 'ولو سُلّمت الصفحة المحفوظة مرّتين')
visit()
is(takeFlashMessage(status('جديدة')), 'جديدة', 'والرسالة التالية تظهر')

;({ takeFlashMessage } = await load('back_forward', 'back'))
is(takeFlashMessage(status('قديمة')), null, 'الرجوع من موقع آخر لا يعيد رسالة قديمة')
// Inertia يسلّم الصفحة من المستند ثم من history.state: كائنان مختلفان.
is(takeFlashMessage(status('قديمة')), null, 'ولا في التسليم الثاني من history.state')
visit()
is(takeFlashMessage(status('جديدة')), 'جديدة', 'والرسالة التالية تظهر بعده')

;({ takeFlashMessage } = await load('reload', 'reload'))
is(takeFlashMessage(status('بعد التحديث')), 'بعد التحديث', 'إعادة التحميل تأتي من الخادم فتظهر رسالتها')

// القالب يفحص الرسالة عند فتح الصفحة، لا عند تغيّرها فقط.
const layout = readFileSync(new URL('../../resources/js/Pages/User/Layout/App.vue', import.meta.url), 'utf8')
const block = layout.match(/watch\(\s*\(\) => usePage\(\)\.props\.flash,[\s\S]*?\n\)/)?.[0] ?? ''
is(block.includes('takeFlashMessage('), true, 'القالب يستعمل takeFlashMessage')
is(/immediate:\s*true/.test(block), true, 'والمراقب يعمل عند فتح الصفحة')

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}
console.log(`OK ${checks}`)

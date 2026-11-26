/**
 * زرّ «طلب الموقع» في محرّر القوالب ونموذج الحملة.
 *
 * الزرّ يصل Meta QUICK_REPLY عادياً، وما يميّزه عندنا عَلَمٌ على الزرّ في
 * النموذج ونصّ رسالة الطلب، ثم عمود location_request على القالب. هنا نحرس
 * المنطق النقيّ: الإضافة، والحدود، والتعرّف على الزرّ بعد التحميل.
 */
import {
    LOCATION_BODY_MAX,
    LOCATION_LABEL_MAX,
    canAddLocationButton,
    isLocationButton,
    locationButtonErrors,
    locationButtonIndex,
    markLocationButton,
    newLocationButton,
    parseLocationConfig,
} from '../../resources/js/Composables/templateLocationButton.js'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    const a = JSON.stringify(actual)
    const e = JSON.stringify(expected)
    if (a !== e) fail.push(`${msg} — توقّعنا ${e} ووجدنا ${a}`)
}

// ------------------------------------- الحدود

is(LOCATION_LABEL_MAX, 25, 'حدّ نصّ الزرّ كحدّ QUICK_REPLY عند Meta')
is(LOCATION_BODY_MAX, 1024, 'حدّ نصّ الطلب كحدّ Meta')

// ------------------------------------- الإنشاء

is(newLocationButton('مشاركة الموقع', 'شاركنا موقعك'), {
    type: 'QUICK_REPLY',
    text: 'مشاركة الموقع',
    location_request: true,
    location_body: 'شاركنا موقعك',
}, 'زرّ جديد QUICK_REPLY معلَّم')

// ------------------------------------- التعرّف على العَلَم

is(isLocationButton({ location_request: true }), true, 'true')
is(isLocationButton({ location_request: 'true' }), true, 'نصّ multipart')
is(isLocationButton({ location_request: '1' }), true, 'نصّ Inertia')
is(isLocationButton({ location_request: 1 }), true, 'رقم')
is(isLocationButton({ location_request: '0' }), false, '"0" ليست صحيحة هنا')
is(isLocationButton({ location_request: 'false' }), false, '"false"')
is(isLocationButton({ type: 'QUICK_REPLY' }), false, 'زرّ عادي')
is(isLocationButton(null), false, 'null')

// ------------------------------------- متى يُتاح الزرّ

const qr = (text) => ({ type: 'QUICK_REPLY', text })
is(canAddLocationButton([], { category: 'MARKETING', isCarousel: false }), true, 'قالب تسويقي فارغ')
is(canAddLocationButton([qr('نعم')], { category: 'UTILITY', isCarousel: false }), true, 'قالب خدمي')
is(canAddLocationButton([], { category: 'AUTHENTICATION', isCarousel: false }), false, 'المصادقة لا')
is(canAddLocationButton([], { category: 'MARKETING', isCarousel: true }), false, 'الـ carousel لا')
is(canAddLocationButton([newLocationButton('a', 'b')], { category: 'MARKETING', isCarousel: false }), false, 'زرّ واحد فقط')
is(canAddLocationButton([qr('1'), qr('2'), qr('3'), qr('4'), qr('5'), qr('6')], { category: 'MARKETING', isCarousel: false }), false, 'حدّ الستّة QUICK_REPLY يشمله')
is(canAddLocationButton(Array.from({ length: 10 }, () => ({ type: 'URL' })), { category: 'MARKETING', isCarousel: false }), false, 'عشرة أزرار حدّ Meta')
is(canAddLocationButton(null, { category: 'MARKETING' }), true, 'أزرار null (قالب بلا أزرار)')

// ------------------------------------- أخطاء النموذج

is(locationButtonErrors(newLocationButton('مشاركة الموقع', 'شاركنا موقعك'), []), [], 'سليم')
is(locationButtonErrors(newLocationButton('  ', 'x'), []), ['label_required'], 'نصّ الزرّ فارغ')
is(locationButtonErrors(newLocationButton('ب'.repeat(26), 'x'), []), ['label_too_long'], 'نصّ الزرّ طويل')
is(locationButtonErrors(newLocationButton('ب'.repeat(25), 'م'.repeat(1024)), []), [], 'الحدّان بالضبط')
is(locationButtonErrors(newLocationButton('a', ' '), []), ['body_required'], 'نصّ الطلب فارغ')
is(locationButtonErrors(newLocationButton('a', 'م'.repeat(1025)), []), ['body_too_long'], 'نصّ الطلب طويل')
const twin = newLocationButton('Share', 'x')
is(locationButtonErrors(twin, [qr('share'), twin]), ['label_duplicate'], 'نصّ مكرّر مع زرّ آخر')
is(locationButtonErrors({ type: 'QUICK_REPLY', text: 'x' }, []), [], 'زرّ عادي بلا أخطاء موقع')

// ------------------------------------- عمود القالب

is(parseLocationConfig('{"text":"مشاركة الموقع","body":"شاركنا"}'), { text: 'مشاركة الموقع', body: 'شاركنا' }, 'نصّ JSON')
is(parseLocationConfig({ text: 'a', body: 'b' }), { text: 'a', body: 'b' }, 'كائن جاهز')
is(parseLocationConfig(null), null, 'null')
is(parseLocationConfig('nope'), null, 'تالف')
is(parseLocationConfig('{"text":""}'), null, 'بلا نصّ')

// ------------------------------------- التعرّف بعد التحميل (التعديل والحملة)

const metaButtons = [qr('نعم'), qr('مشاركة الموقع'), { type: 'URL', text: 'المتجر', url: 'https://x' }]
const raw = '{"text":"مشاركة الموقع","body":"شاركنا"}'

is(locationButtonIndex(metaButtons, raw), 1, 'الفهرس بحسب ترتيب Meta')
is(locationButtonIndex([{ type: 'URL', text: 'مشاركة الموقع' }], raw), -1, 'زرّ رابط بالنصّ نفسه لا يُحتسب')
is(locationButtonIndex(metaButtons, null), -1, 'قالب بلا الزرّ')
is(locationButtonIndex(null, raw), -1, 'بلا أزرار')

const marked = markLocationButton(metaButtons, raw)
is(marked[1], { type: 'QUICK_REPLY', text: 'مشاركة الموقع', location_request: true, location_body: 'شاركنا' }, 'زرّ الموقع معلَّم بنصّه')
is(marked[0], qr('نعم'), 'الأزرار الأخرى كما هي')
is(metaButtons[1].location_request, undefined, 'لا يُعدَّل المصدر')
is(markLocationButton(null, raw), [], 'قالب بلا أزرار ⇐ مصفوفة لا null')
is(markLocationButton(metaButtons, null), metaButtons, 'بلا عمود ⇐ كما هي')

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}

console.log(`template-location-button: ${checks} checks passed`)

/** منطق لامورا في الواجهة: ماذا يفهم الموظف من كل رد، وبأي توقيت. */
import { readFileSync } from 'node:fs'
import {
    bookingError, bookingMessages, bookingState, branchTime, employeesFor, needsNewKey, plainDay, readError, readState, servicesLabel, shiftDay, showsLumora,
} from '../../resources/js/Composables/lumora.js'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    if (JSON.stringify(actual) !== JSON.stringify(expected)) fail.push(`${msg} — توقّعنا ${JSON.stringify(expected)} ووجدنا ${JSON.stringify(actual)}`)
}
const http = (status, data) => ({ response: { status, data } })

// اشتراك منتهٍ: صفحة HTML بـ 200 ليست ملف عميل، وليست حجزاً.
is(readState('<html></html>').state, 'down', 'HTML عند القراءة = غير متاح')
is(readState(null).state, 'down', 'رد فارغ = غير متاح')
is(bookingState('<html></html>').state, 'unknown', 'HTML عند الحجز = نتيجة غير معروفة')
is(bookingState({ state: 'down' }).state, 'down', 'لامورا متوقفة قبل الإرسال: لم يُرسل شيء')
is(bookingState({ state: 'booked', booking: {} }).state, 'booked', 'حجز ناجح')

// خطأ الحجز: ما لم يكن رفضاً واضحاً فهو غير معروف.
is(bookingError({ message: 'Network Error' }).state, 'unknown', 'انقطاع الشبكة')
is(bookingError(http(500)).state, 'unknown', 'خطأ خادم')
is(bookingError(http(504)).state, 'unknown', 'مهلة nginx')
is(bookingError(http(422, { errors: { start_at: ['x'] } })), { state: 'invalid', errors: { start_at: ['x'] } }, 'تحقق')
is(bookingError(http(403)).state, 'forbidden', 'محادثة غير مسندة')
is(bookingError(http(429)).state, 'busy', 'حدّ الطلبات عندنا')
is(readError(http(404)).state, 'gone', 'الإضافة أُقفلت')
is(readError({}).state, 'down', 'بلا رد')

is(['slot_taken', 'refused'].every(needsNewKey), true, 'رفض قاطع = مفتاح جديد')
is(['unknown', 'sending', 'attempt_open', 'overlap', 'busy', 'booked'].some(needsNewKey), false, 'غيره يُبقي المفتاح: الإعادة لا تحجز مرّتين')

// موظف جهازه بتوقيت القاهرة وفرع الرياض: الوقت المعروض وقت الفرع.
const night = branchTime('2026-12-03T22:30:00+03:00', 'Asia/Riyadh', 'en', { dateStyle: 'short', timeStyle: 'short' })
is(/10:30/.test(night) && /12\/3/.test(night), true, `وقت الفرع قرب منتصف الليل (${night})`)
is(branchTime('2026-12-03T21:30:00Z', 'Asia/Riyadh', 'en', { dateStyle: 'short' }), '12/4/26', 'UTC بعد التحويل يوم الفرع')
is(branchTime(null, 'Asia/Riyadh'), '—', 'بلا وقت')
is(/2026/.test(branchTime('2026-12-03T12:00:00Z', 'Asia/Riyadh', 'ar')), true, 'ميلادي بأرقام لاتينية')
is(plainDay('2026-12-03', 'en', { day: 'numeric', month: 'short' }), 'Dec 3', 'يوم بلا وقت لا ينتقل')
is(plainDay(null), '—', 'بلا تاريخ ميلاد')
is(shiftDay('2026-12-28', 7), '2027-01-04', 'أسبوع عبر السنة')

is(servicesLabel(['صبغة', 'قص', 'تسريح']), 'صبغة +2', 'كما في التصميم')
is(servicesLabel([]), '—', 'بلا خدمات')

const services = [{ id: 'a', employee_ids: ['1', '2'] }, { id: 'b', employee_ids: ['1'] }]
const staff = [{ id: '1' }, { id: '2' }]
is(employeesFor(staff, services, ['a', 'b']).map((e) => e.id), ['1'], 'من يقدّم الخدمتين معاً')
is(employeesFor(staff, services, ['a']).length, 2, 'خدمة واحدة')

const contact = { channel: 'whatsapp', last_inbound_chat_created_at: '2026-12-01' }
is(showsLumora({ connected: true }, contact), true, 'واتساب ورسالة واردة')
is(showsLumora({ connected: false }, contact), false, 'بلا ربط')
is(showsLumora(null, contact), false, 'بلا prop')
is(showsLumora({ connected: true }, { ...contact, channel: 'telegram' }), false, 'تيليجرام')
is(showsLumora({ connected: true }, { ...contact, last_inbound_chat_created_at: null }), false, 'لم يراسلنا')

// كل نص في الواجهة مترجم.
const ar = JSON.parse(readFileSync(new URL('../../lang/ar.json', import.meta.url), 'utf8'))
// رفض لا نعرف سببه: جملة يفهمها الموظف، لا كود لامورا الخام.
is(bookingMessages.refused, 'Lumora refused some of the booking details. Check them and try again.', 'رفض بلا سبب معروف')
for (const key of Object.values(bookingMessages)) is(key in ar, true, `رسالة الحجز «${key}» غير مترجمة`)
for (const file of ['resources/js/Components/Lumora/LumoraModal.vue', 'resources/js/Components/Lumora/LumoraFile.vue', 'resources/js/Components/Lumora/LumoraBooking.vue', 'resources/js/Pages/User/Settings/Lumora.vue', 'modules/Lumora/Pages/User/Index.vue']) {
    const source = readFileSync(new URL(`../../${file}`, import.meta.url), 'utf8')
    for (const [, key] of source.matchAll(/(?:\$t|\bt)\('([^']+)'/g)) is(key in ar, true, `${file}: «${key}» غير مترجم`)
}

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}
console.log(`OK ${checks}`)

/** منطق لامورا في الواجهة: ماذا يفهم الموظف من كل رد، وبأي توقيت. */
import { readFileSync } from 'node:fs'
import {
    bookingError, bookingMessages, bookingState, branchTime, changeMessages, employeesFor, needsNewKey, plainDay, readError, readState, servicesLabel, shiftDay, showsLumora,
} from '../../resources/js/Composables/lumora.js'
import { AUDIENCE_LUMORA, audienceSummary, choicesFor, cleanFilters, emptyFilters, hasFilter, lumoraRequestFields, statusLabels as audienceStatuses } from '../../resources/js/Composables/lumoraAudience.js'
import { guideEventLabels, guideRows, guideScopes, guideTable } from '../../resources/js/Composables/lumoraGuide.js'
import { bookingLabels, delayMinutes, delayParts, delayText, delayTexts, ruleEvents, runReasons, runStatuses } from '../../resources/js/Composables/lumoraRules.js'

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
const staff = [{ id: '1', service_ids: ['a', 'b'] }, { id: '2', service_ids: ['a'] }]
is(employeesFor(staff, services, ['a', 'b']).map((e) => e.id), ['1'], 'من يقدّم الخدمتين معاً')
is(employeesFor(staff, services, ['a']).length, 2, 'خدمة واحدة')
// كما تعرض لامورا مواعيدها (2026-12-16): موظف بلا خدمات مربوطة، وخدمة بلا موظف مربوط.
is(employeesFor([...staff, { id: '3', service_ids: [] }], services, ['b']).map((e) => e.id), ['1', '3'], 'موظف بلا خدمات مربوطة')
is(employeesFor([...staff, { id: '3', service_ids: [] }], [...services, { id: 'c', employee_ids: [] }], ['c']).map((e) => e.id), ['3'], 'خدمة بلا موظف مربوط: من لا خدمات له وحده')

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
for (const key of Object.values(changeMessages)) is(key in ar, true, `رسالة التغيير «${key}» غير مترجمة`)
// الإلغاء والتغيير: كل حالة يرجعها الخادم لها نص، لا «غير متاح» العامة.
for (const state of ['changed', 'booking_not_found', 'not_changeable', 'unknown', 'slot_taken', 'change_in_progress']) is(state in changeMessages, true, `حالة «${state}» بلا نص`)
// القواعد: المدة تُحفظ بالدقائق وتُعرض بأكبر وحدة.
is(delayParts(120), { amount: 2, unit: 'hours' }, 'ساعتان')
is(delayParts(1440 * 3), { amount: 3, unit: 'days' }, 'ثلاثة أيام')
is(delayParts(90), { amount: 90, unit: 'minutes' }, '90 دقيقة')
is(delayParts(0), { amount: 0, unit: 'minutes' }, 'فوراً')
is(delayMinutes({ amount: 2, unit: 'hours' }), 120, 'ساعتان بالدقائق')
is(delayMinutes({ amount: -3, unit: 'days' }), 0, 'سالب = فوراً')
is(delayText(0), 'Right away', 'نص فوراً')
// كل سبب يكتبه الخادم له نص (LumoraAutomations و LumoraMirror و LumoraAutomationController).
for (const reason of ['booking_changed', 'rule_off', 'too_late', 'subscription_ended', 'addon_off', 'not_connected', 'whatsapp_not_connected', 'message_limit',
    'template_unavailable', 'no_phone', 'contact_deleted', 'contact_other_channel', 'contacts_limit', 'opted_out', 'send_failed', 'unknown', 'error', 'branch_removed', 'connection_changed']) {
    is(reason in runReasons, true, `سبب «${reason}» بلا نص`)
}
for (const key of [...Object.values(ruleEvents), ...Object.values(runReasons), ...Object.values(bookingLabels), ...Object.values(runStatuses).map((s) => s[0]), ...Object.values(delayTexts)]) {
    is(key in ar, true, `نص القواعد «${key}» غير مترجم`)
}
// جمهور الحملة: الفارغ لا يُرسل، والحملة تُحفظ «جهات محددة».
is(AUDIENCE_LUMORA, 'lumora', 'قيمة الخيار')
is(cleanFilters(emptyFilters()), {}, 'بلا مرشّحات')
is(hasFilter(emptyFilters()), false, 'لا مرشّح')
is(hasFilter({ ...emptyFilters(), branch_ids: ['b'] }), false, 'الفرع وحده ليس مرشّحاً')
is(cleanFilters({ ...emptyFilters(), tag_ids: ['vip'], last_visit_days: '' }), { tag_ids: ['vip'] }, 'الأيام الفارغة لا تُرسل')
is(cleanFilters({ ...emptyFilters(), last_visit_days: 60, booking_status: 'no_show', booking_from: '2026-11-01', booking_to: '2026-11-30' }),
    { last_visit_days: 60, booking_status: 'no_show', booking_from: '2026-11-01', booking_to: '2026-11-30' }, 'الزيارة والحالة')
is(cleanFilters({ ...emptyFilters(), booking_from: '2026-11-01' }), {}, 'تاريخ بلا حالة لا يُرسل')
is(lumoraRequestFields({ ...emptyFilters(), tag_ids: ['vip'] }), { audience: 'contacts', contacts: null, contact_uuids: null, lumora_audience: '{"tag_ids":["vip"]}' }, 'حقول الطلب')
const twoBranches = [{ id: 'b1', tags: [{ id: 't1', name: 'VIP' }] }, { id: 'b2', tags: [{ id: 't1', name: 'VIP' }, { id: 't2', name: 'جديدة' }] }]
is(choicesFor(twoBranches, [], 'tags').map((t) => t.id), ['t1', 't2'], 'وسوم كل الفروع بلا تكرار')
is(choicesFor(twoBranches, ['b1'], 'tags').map((t) => t.id), ['t1'], 'وسوم الفرع المختار')
is(audienceSummary({ tag_ids: ['a', 'b'], last_visit_days: 30 }), [['Tags: {count}', { count: 2 }], ['Last visit more than {days} days ago', { days: 30 }]], 'ملخص المرشّحات')
is(audienceSummary(null), [], 'حملة عادية')
for (const [key] of audienceSummary({ branch_ids: ['b'], tag_ids: ['t'], group_ids: ['g'], segment_ids: ['s'], last_visit_days: 1, booking_status: 'no_show' })) is(key in ar, true, `ملخص «${key}» غير مترجم`)
for (const key of Object.values(audienceStatuses)) is(key in ar, true, `حالة «${key}» غير مترجمة`)
for (const file of ['resources/js/Components/CampaignLumoraAudience.vue', 'resources/js/Pages/User/Settings/LumoraAutomations.vue', 'resources/js/Components/Lumora/LumoraModal.vue', 'resources/js/Components/Lumora/LumoraFile.vue', 'resources/js/Components/Lumora/LumoraBooking.vue',
    'resources/js/Components/Lumora/LumoraCancel.vue', 'resources/js/Components/Lumora/LumoraNewClient.vue', 'resources/js/Pages/User/Settings/Lumora.vue', 'modules/Lumora/Pages/User/Index.vue', 'resources/js/Components/Lumora/LumoraSetupGuide.vue']) {
    const source = readFileSync(new URL(`../../${file}`, import.meta.url), 'utf8')
    for (const [, key] of source.matchAll(/(?:\$t|\bt)\('([^']+)'/g)) is(key in ar, true, `${file}: «${key}» غير مترجم`)
}

// الإلغاء بعد رفض: المفتاح يتجدد، فسبب آخر لا يصطدم بالمفتاح القديم (idempotency_key_reused).
const cancelSource = readFileSync(new URL('../../resources/js/Components/Lumora/LumoraCancel.vue', import.meta.url), 'utf8')
is(/if \(needsNewKey\(answer\.state\)\) formKey = newRequestKey\(\)/.test(cancelSource), true, 'نموذج الإلغاء يجدد مفتاحه بعد الرفض')

// حجز بأكثر من موظف: الزر مخفي، وسطر يقول إن موعده يتغيّر من لامورا.
const fileSource = readFileSync(new URL('../../resources/js/Components/Lumora/LumoraFile.vue', import.meta.url), 'utf8')
is(/v-else-if="booking\.reschedule_note === 'multi_employee'"[^>]*>\{\{ \$t\('This booking has more than one employee\. Change its time in Lumora\.'\) \}\}/.test(fileSource), true, 'سطر الحجز بأكثر من موظف')
is(/booking\.can_reschedule \|\| booking\.reschedule_note \|\| booking\.can_cancel/.test(fileSource), true, 'عمود الإجراءات يظهر للسطر')

// دليل الربط: كل صلاحية نطلبها لها قسم ومربّع في شاشة لامورا، وكل حدث له اسمه هناك.
const scopesSource = readFileSync(new URL('../../app/Services/Lumora/LumoraScopes.php', import.meta.url), 'utf8')
const phpScopes = [...new Set([...scopesSource.matchAll(/'([a-z_]+:[a-z_]+)'/g)].map((m) => m[1]))]
is(phpScopes.length > 10, true, 'قراءة صلاحيات LumoraScopes.php')
for (const scope of phpScopes) is(Array.isArray(guideScopes[scope]) && guideScopes[scope].length === 2, true, `الصلاحية «${scope}» بلا سطر في الدليل`)
const settingsSource = readFileSync(new URL('../../app/Http/Controllers/User/LumoraSettingsController.php', import.meta.url), 'utf8')
const phpEvents = [...settingsSource.match(/WEBHOOK_EVENTS = \[([^\]]+)\]/)[1].matchAll(/'([a-z_.]+)'/g)].map((m) => m[1])
is(phpEvents.length, 6, 'قراءة أحداث الوجهة')
for (const event of phpEvents) is(typeof guideEventLabels[event], 'string', `الحدث «${event}» بلا اسم في الدليل`)
for (const [section, box] of Object.values(guideScopes)) { is(section in ar, true, `القسم «${section}» غير مترجم`); is(box in ar, true, `المربع «${box}» غير مترجم`) }
for (const label of Object.values(guideEventLabels)) is(label in ar, true, `الحدث «${label}» غير مترجم`)
// الأسماء العربية كما تظهر في شاشة لامورا (صورة 5 ديسمبر).
is(['Available times', 'Cancellation reasons', 'Client health file'].map((k) => ar[k]), ['الأوقات المتاحة', 'أسباب الإلغاء', 'الملف الصحي للعملاء'], 'أسماء الأقسام كما في لامورا')
is(Object.values(guideEventLabels).map((k) => ar[k]), ['إنشاء حجز', 'تعديل حجز', 'تغير حالة حجز', 'حذف حجز', 'ظهور عميل جديد في فرع', 'تعديل بيانات عميل'], 'أسماء الأحداث كما في لامورا')

// الصفوف: صلاحيات القسم الواحد في سطر واحد، بترتيب أول ظهور.
const rows = guideRows({ basic: ['branches:read', 'clients:read', 'bookings:read'], write: ['bookings:update', 'bookings:cancel', 'cancellation_reasons:read', 'clients:create'] })
is(rows, [
    { group: 'basic', items: [{ section: 'Branches', boxes: ['View'] }, { section: 'Clients', boxes: ['View'] }, { section: 'Bookings', boxes: ['View'] }] },
    { group: 'write', items: [{ section: 'Bookings', boxes: ['Edit', 'Cancel'] }, { section: 'Cancellation reasons', boxes: ['View'] }, { section: 'Clients', boxes: ['Create'] }] },
], 'صفوف الدليل')
is(guideRows({ basic: ['unknown:read'] }), [{ group: 'basic', items: [] }], 'صلاحية بلا سطر لا تكسر الدليل')
// الجدول: كل الصلاحيات اللازمة في سطر واحد لكل قسم، والاختيارية وحدها.
is(guideTable({ basic: ['branches:read', 'bookings:read'], booking: ['bookings:create'], write: ['bookings:update', 'bookings:cancel'], optional: ['client_tags:read'] }), [
    { group: 'needed', items: [{ section: 'Branches', boxes: ['View'] }, { section: 'Bookings', boxes: ['View', 'Create', 'Edit', 'Cancel'] }] },
    { group: 'optional', items: [{ section: 'Client tags', boxes: ['View'] }] },
], 'جدول الدليل: قسم الحجوزات في سطر واحد')
is(guideTable({ basic: ['branches:read'] }), [{ group: 'needed', items: [{ section: 'Branches', boxes: ['View'] }] }], 'مجموعة فارغة لا تظهر')
const guideSource = readFileSync(new URL('../../resources/js/Components/Lumora/LumoraSetupGuide.vue', import.meta.url), 'utf8')
is(/<button type="button"[^>]*@click="emit\('close'\)"[^>]*>\s*\{\{ \$t\('Close'\) \}\}/.test(guideSource), true, 'زر إغلاق يصل إليه لوحة المفاتيح')
const lastEventLine = [...guideSource.matchAll(/\$t\('([^']*None yet[^']*)'\)/g)].map((m) => m[1])
is(lastEventLine.length === 1 && (ar[lastEventLine[0]] ?? '').includes('سر التوقيع'), true, 'سطر «لا شيء بعد» يذكر سر التوقيع')

// صفحة الربط: زر «!» يفتح الدليل.
const settingsPage = readFileSync(new URL('../../resources/js/Pages/User/Settings/Lumora.vue', import.meta.url), 'utf8')
is(/<LumoraSetupGuide[^>]*:scopes="scopes"[^>]*:events="webhookEvents"/.test(settingsPage), true, 'الصفحة تمرّر الصلاحيات والأحداث للدليل')
is(/@click="showGuide = true"[^>]*:aria-label="\$t\('How to connect, step by step'\)"/.test(settingsPage), true, 'زر الدليل')

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}
console.log(`OK ${checks}`)

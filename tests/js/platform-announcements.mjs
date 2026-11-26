/**
 * الرسائل الجماعية في الواجهة: حدود كل قناة، وحقول الجمهور، وما يُعرض في
 * التفاصيل لكل قناة، ومتى يُسمح بالإرسال.
 */
import {
    audienceRequestFields,
    canSubmit,
    columnsFor,
    isSelected,
    limitsFor,
    newRequestKey,
    removeOrganization,
    skippedReasons,
    statusFilters,
    toggleOrganization,
} from '../../resources/js/Composables/platformAnnouncements.js'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    const a = JSON.stringify(actual)
    const e = JSON.stringify(expected)
    if (a !== e) fail.push(`${msg} — توقّعنا ${e} ووجدنا ${a}`)
}

// حدود القناة: الإشعار أقصر.
is(limitsFor('in_app'), { title: 150, body: 5000 }, 'حدود النافذة')
is(limitsFor('email'), { title: 150, body: 5000 }, 'حدود البريد')
is(limitsFor('push'), { title: 100, body: 500 }, 'حدود الإشعار')

// حقول الجمهور: كل نوع يرسل ما يخصّه فقط.
const orgs = [{ uuid: 'o1', name: 'A' }, { uuid: 'o2', name: 'B' }]
is(audienceRequestFields('all', ['p1'], orgs), { audience: 'all', plan_uuids: [], organization_uuids: [] }, 'الكل بلا قوائم')
is(audienceRequestFields('plans', ['p1', 'p2'], orgs), { audience: 'plans', plan_uuids: ['p1', 'p2'], organization_uuids: [] }, 'الباقات')
is(audienceRequestFields('custom', ['p1'], orgs), { audience: 'custom', plan_uuids: [], organization_uuids: ['o1', 'o2'] }, 'اختيار يدوي')
is(audienceRequestFields('expired', [], []), { audience: 'expired', plan_uuids: [], organization_uuids: [] }, 'المنتهية')

// أسباب التخطّي المعروضة قبل الإرسال.
is(skippedReasons('in_app'), ['no_owner'], 'النافذة')
is(skippedReasons('email'), ['no_owner', 'no_email'], 'البريد')
is(skippedReasons('push'), ['no_owner', 'no_device'], 'الإشعار')

// فلاتر وأعمدة التفاصيل: لكل قناة ما يخصّها.
is(statusFilters('in_app'), ['unread', 'read', 'skipped'], 'فلاتر النافذة')
is(statusFilters('email'), ['sent', 'pending', 'failed', 'skipped'], 'فلاتر البريد')
is(statusFilters('push'), ['sent', 'pending', 'failed', 'skipped'], 'فلاتر الإشعار')
is(columnsFor('in_app'), ['organization', 'owner', 'read', 'read_at'], 'أعمدة النافذة')
is(columnsFor('email'), ['organization', 'owner', 'email', 'status', 'sent_at', 'reason'], 'أعمدة البريد')
is(columnsFor('push'), ['organization', 'owner', 'status', 'sent_at', 'reason'], 'أعمدة الإشعار')

// متى يُسمح بالإرسال.
const ready = {
    channel: 'in_app', channelReady: true, title: 'T', body: 'B', audience: 'all',
    planUuids: [], organizations: [], preview: { reachable_owners: 3 }, processing: false,
}
is(canSubmit(ready), true, 'كل شيء جاهز')
is(canSubmit({ ...ready, channelReady: false }), false, 'القناة غير مُعدّة')
is(canSubmit({ ...ready, title: '   ' }), false, 'بلا عنوان')
is(canSubmit({ ...ready, body: '' }), false, 'بلا نصّ')
is(canSubmit({ ...ready, title: 'T\nX' }), false, 'سطر في العنوان')
is(canSubmit({ ...ready, channel: 'push', body: 'x'.repeat(501) }), false, 'نصّ الإشعار طويل')
is(canSubmit({ ...ready, channel: 'push', body: 'x'.repeat(500) }), true, 'نصّ الإشعار على الحدّ')
is(canSubmit({ ...ready, audience: 'plans', planUuids: [] }), false, 'باقات بلا اختيار')
is(canSubmit({ ...ready, audience: 'custom', organizations: [] }), false, 'اختيار يدوي فارغ')
is(canSubmit({ ...ready, preview: { reachable_owners: 0 } }), false, 'لا أحد يصله')
is(canSubmit({ ...ready, preview: null }), false, 'العدد لم يُحسب بعد')
is(canSubmit({ ...ready, processing: true }), false, 'إرسال جارٍ')

// اختيار المنشآت: المحظورة لا تُختار، والإلغاء متاح دائماً.
const picked = toggleOrganization([], { uuid: 'o1', name: 'A', owner_name: 'X', selectable: true })
is(picked, [{ uuid: 'o1', name: 'A' }], 'اختيار منشأة')
is(isSelected(picked, 'o1'), true, 'مختارة')
is(toggleOrganization(picked, { uuid: 'o1', name: 'A' }), [], 'إلغاء الاختيار')
is(toggleOrganization([], { uuid: 'o9', name: 'Banned', selectable: false }), [], 'المحظورة لا تُختار')
is(removeOrganization([{ uuid: 'o1', name: 'A' }, { uuid: 'o2', name: 'B' }], 'o1'), [{ uuid: 'o2', name: 'B' }], 'حذف من المختارة')

// مفتاح الإرسال: uuid v4 جديد في كل فتح للنموذج، مع crypto.randomUUID وبدونه.
const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
const first = newRequestKey()
is(UUID_V4.test(first), true, 'uuid v4 صالح')
is(first === newRequestKey(), false, 'مفتاح جديد في كل مرّة')
const fallback = newRequestKey({ getRandomValues: (bytes) => globalThis.crypto.getRandomValues(bytes) })
is(UUID_V4.test(fallback), true, 'بلا randomUUID (صفحة http)')

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}

console.log(`platform-announcements: ${checks} checks passed`)

/** منطق لامورا في الواجهة، بلا مكوّنات: يُختبر بـ node. */

/**
 * رد بلا state ليس ردّنا: الاشتراك المنتهي مثلاً يحوّل إلى صفحة الفوترة،
 * وaxios يتبع التحويل فيستلم HTML بـ 200.
 */
export function readState(data) {
    return data && typeof data === 'object' && typeof data.state === 'string' ? data : { state: 'down' }
}

/** خطأ axios في القراءة. */
export function readError(error) {
    const status = error?.response?.status
    if (status === 403) return { state: 'forbidden' }
    if (status === 404) return { state: 'gone' }
    if (status === 429) return { state: 'busy' }

    return { state: 'down' }
}

/**
 * خطأ axios عند الحجز.
 *
 * رفض واضح قبل الإرسال: 403 و404 و419 و422 و429 (من خادمنا، قبل أن نصل إلى لامورا).
 * غير ذلك لا نعرف هل حُجز.
 */
export function bookingError(error) {
    const status = error?.response?.status
    if (status === 422) return { state: 'invalid', errors: error.response.data?.errors ?? {} }
    if ([403, 404, 419, 429].includes(status)) return { state: status === 429 ? 'busy' : 'forbidden' }

    return { state: 'unknown' }
}

/** رد الحجز: أي رد ليس بشكلنا = نتيجة غير معروفة، لا «غير متاح». */
export function bookingState(data) {
    const read = readState(data)

    return read.state === 'down' && data?.state !== 'down' ? { state: 'unknown' } : read
}

/** بعد هذه الحالات يلزم مفتاح جديد: المحاولة السابقة انتهت برفض. */
export const needsNewKey = (state) => ['slot_taken', 'refused', 'closed'].includes(state)

/** الوقت بتوقيت الفرع، لا بتوقيت جهاز الموظف. */
export function branchTime(iso, timezone, locale = 'ar', options = { dateStyle: 'medium', timeStyle: 'short' }) {
    const date = new Date(iso ?? '')
    if (!iso || Number.isNaN(date.getTime())) return '—'
    // أرقام لاتينية وتقويم ميلادي: «ar-SA» وحدها تعطي الهجري.
    return new Intl.DateTimeFormat(`${locale}-u-nu-latn-ca-gregory`, { timeZone: timezone || 'Asia/Riyadh', ...options }).format(date)
}

/** وقت بتوقيت من يقرأ (آخر مزامنة، آخر حدث) بلغة الواجهة وأرقام لاتينية. */
export function localTime(iso, locale = 'ar') {
    const date = new Date(iso ?? '')
    if (!iso || Number.isNaN(date.getTime())) return ''
    return new Intl.DateTimeFormat(`${locale}-u-nu-latn-ca-gregory`, { dateStyle: 'medium', timeStyle: 'short' }).format(date)
}

/** يوم بلا وقت (2026-12-03): لا تنقله المناطق الزمنية يوماً. */
export function plainDay(day, locale = 'ar', options = { day: 'numeric', month: 'long', year: 'numeric' }) {
    return /^\d{4}-\d{2}-\d{2}$/.test(day ?? '') ? branchTime(`${day}T12:00:00Z`, 'UTC', locale, options) : '—'
}

export function shiftDay(day, count) {
    const date = new Date(`${day}T12:00:00Z`)
    date.setUTCDate(date.getUTCDate() + count)

    return date.toISOString().slice(0, 10)
}

/** «قص شعر +2» كما في التصميم. */
export function servicesLabel(services) {
    const list = services ?? []
    if (list.length === 0) return '—'

    return list.length === 1 ? list[0] : `${list[0]} +${list.length - 1}`
}

/** من يقدّم كل الخدمات المختارة. */
export function employeesFor(employees, services, chosen) {
    const picked = services.filter((service) => chosen.includes(service.id))

    // كـ LumoraBooking::ableEmployees: المربوط بالخدمات كلها، أو من لا خدمات مربوطة له.
    return employees.filter((employee) => (employee.service_ids || []).length === 0
        || picked.every((service) => (service.employee_ids || []).includes(employee.id)))
}

/** الزرّ: واتساب، ربط موجود، والعميل راسلنا. الخادم يفحص ذلك كله من جديد. */
export function showsLumora(lumora, contact) {
    return Boolean(lumora?.connected)
        && (contact?.channel || 'whatsapp') === 'whatsapp'
        && Boolean(contact?.last_inbound_chat_created_at)
}

/** نص كل حالة حجز يراها الموظف (مفاتيح ترجمة). */
export const bookingMessages = {
    slot_taken: 'The time is no longer available. Choose another time.',
    refused: 'Lumora refused some of the booking details. Check them and try again.',
    not_found: 'This number is not registered in Lumora yet. Add the customer in Lumora, then manage the file from here.',
    ambiguous: 'More than one Lumora customer has this number. Review them in Lumora.',
    fields_blocked: 'This branch has a required field that can only be filled in Lumora. Book from Lumora.',
    missing_scope: 'The Lumora app does not have the needed permission.',
    reconnect: 'The Lumora connection needs to be renewed by the owner or a manager in Plugins.',
    lumora_plan: 'The Lumora plan does not include the API.',
    branch_unavailable: 'The branch is not available to the Lumora app now.',
    busy: 'Lumora is busy. Try again in a minute.',
    forbidden: 'You are not allowed to access this conversation.',
    no_message: 'The Lumora file opens after the customer sends a first message.',
    unknown: 'We do not know whether the last booking went through. Check it before booking again.',
    sending: 'The booking is still being sent. Try again in a minute.',
    attempt_open: 'We do not know whether the last booking went through. Check it before booking again.',
}

/** نص حالات تغيير الموعد والإلغاء وإضافة العميل (مفاتيح ترجمة). */
export const changeMessages = {
    slot_taken: 'The time is no longer available. Choose another time.',
    changed: 'The booking was changed in Lumora meanwhile. Review it and try again.',
    booking_not_found: 'This booking was not found for this customer.',
    not_changeable: 'This booking can no longer be changed.',
    unknown: 'We do not know whether the change went through. Review the booking in the customer file.',
    refused: 'Lumora refused the change.',
    change_in_progress: 'Someone else is changing this booking now. Try again in a minute.',
}

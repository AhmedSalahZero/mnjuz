/**
 * نافذة الرد على القناة.
 *
 * بعد آخر رسالة واردة من العميل تُغلَق الردود الحرّة بعد مدّة القناة (24 ساعة
 * في واتساب، 48 في تيك توك)، فيُعرض للموظّف الوقتُ المتبقّي. وتيليجرام والمحادثة
 * المباشرة بلا نافذة. المدّة يرسلها الخادم في messaging_window_hours.
 *
 * الحساب هنا دالّة نقيّة عمداً كي يُختبر بلا واجهة، ولأن ChatForm (يقرّر هل
 * يُسمح بالإرسال) وعدّاد الترويسة (يعرض المتبقّي) يجب أن يتّفقا دائماً — فمصدرهما واحد.
 */

export const WINDOW_HOURS = 24
const HOUR_MS = 60 * 60 * 1000
export const WINDOW_MS = WINDOW_HOURS * HOUR_MS
const WARNING_MS = 6 * HOUR_MS
const CRITICAL_MS = HOUR_MS

/**
 * مدّة نافذة القناة بالساعات كما يرسلها الخادم (messaging_window_hours).
 * null قناة بلا نافذة. وغياب المفتاح أو أيّ قيمة ليست عدداً صحيحاً موجباً
 * تبقى 24، كما كانت الواجهة تحسب لكل القنوات.
 */
export const windowHoursOf = (contact) => {
    const hours = contact?.messaging_window_hours

    if (hours === null) return null

    return Number.isInteger(hours) && hours > 0 ? hours : WINDOW_HOURS
}

/** هل للقناة نافذة رد أصلاً؟ */
export const hasMessagingWindow = (contact) => windowHoursOf(contact) !== null

/**
 * الخادم يُرجع أحياناً «2026-01-01 10:00:00» بلا منطقة زمنية، وهو UTC —
 * وبلا تطبيعٍ يفسّره المتصفّح بتوقيت الجهاز فيُزاح العدّاد ساعاتٍ.
 */
export const parseUtcDate = (value) => {
    if (!value) return null
    if (value instanceof Date) return value
    const normalized = typeof value === 'string' && !value.endsWith('Z') && !value.includes('+')
        ? value.replace(' ', 'T') + 'Z'
        : value
    const parsed = new Date(normalized)

    return Number.isNaN(parsed.getTime()) ? null : parsed
}

/** آخر رسالة واردة من العميل كما تصل في بيانات المحادثة. */
export const lastInboundOf = (contact) =>
    contact?.last_inbound_chat_created_at_iso
    ?? contact?.last_inbound_chat?.created_at_iso
    ?? contact?.last_inbound_chat?.created_at
    ?? null

/**
 * الوقت المتبقّي من النافذة.
 *
 * @param {string|Date|null} lastInbound وقت آخر رسالة واردة (UTC)
 * @param {number} nowMs اللحظة الحالية — تُمرَّر كي يبقى الحساب قابلاً للاختبار
 * @param {number} windowHours مدّة نافذة القناة (windowHoursOf)
 * @returns {{open: boolean, remainingMs: number, hours: number, minutes: number, fraction: number, level: 'ok'|'warning'|'critical'|'closed'}}
 */
export function windowRemaining(lastInbound, nowMs = Date.now(), windowHours = WINDOW_HOURS) {
    const closed = { open: false, remainingMs: 0, hours: 0, minutes: 0, fraction: 0, level: 'closed' }
    const last = parseUtcDate(lastInbound)

    if (!last) return closed

    // ساعة جهاز متقدّمة عن الخادم تجعل الرسالة «في المستقبل» فيزيد المتبقّي
    // على مدّة النافذة؛ لا نعرض أكثر من النافذة كاملة.
    const windowMs = windowHours * HOUR_MS
    const elapsed = Math.max(0, nowMs - last.getTime())
    const remainingMs = Math.min(windowMs, windowMs - elapsed)

    if (remainingMs <= 0) return closed

    // ceil: النافذة المفتوحة لا تعرض «0 دقيقة» أبداً، فهي مفتوحة فعلاً.
    const totalMinutes = Math.ceil(remainingMs / 60000)

    return {
        open: true,
        remainingMs,
        hours: Math.floor(totalMinutes / 60),
        minutes: totalMinutes % 60,
        fraction: remainingMs / windowMs,
        level: remainingMs <= CRITICAL_MS ? 'critical' : remainingMs <= WARNING_MS ? 'warning' : 'ok',
    }
}

/**
 * هل النافذة مفتوحة؟ قناة بلا نافذة مفتوحة دائماً. وإلا يُفضَّل وقت آخر رسالة
 * واردة بمدّة القناة، وإلا فالعلم القادم من الخادم.
 */
export function isWindowOpen(contact, nowMs = Date.now()) {
    const hours = windowHoursOf(contact)

    // تيليجرام والمحادثة المباشرة: الخادم يقبل الرد مهما مضى من وقت.
    if (hours === null) return true

    const last = lastInboundOf(contact)

    if (last && parseUtcDate(last)) {
        return windowRemaining(last, nowMs, hours).open
    }

    if (typeof contact?.is_messaging_window_open === 'boolean') {
        return contact.is_messaging_window_open
    }

    return false
}

/**
 * عنوان النافذة المغلقة وسببها، كما يعرضهما عدّاد الترويسة ولافتة حقل الكتابة.
 *
 * العنوان بمدّة القناة (بـ 24 هو نصّ «24-hour window closed» القديم نفسه في كل
 * اللغات). وقناة القوالب (واتساب) تبقى بسببها كما كان: «لا يسمح إلا بالقوالب»؛
 * وغيرها لا قوالب فيها، فالسبب مدّة قناتها وأن الرد يعود حين يكتب العميل.
 *
 * @param {Function} t دالّة الترجمة ($t أو useTrans)
 * @param {number} windowHours مدّة نافذة القناة
 * @param {boolean} canUseTemplates channel_capabilities.templates
 */
export const closedWindowText = (t, windowHours, canUseTemplates) => ({
    title: t('{hours}-hour window closed', { hours: windowHours }),
    reason: canUseTemplates
        ? t('The customer has not messaged in over 24 hours. WhatsApp only allows template messages until they reply.')
        : t('The customer has not messaged in over {hours} hours. You can reply once they message you again.', { hours: windowHours }),
})

/**
 * تاريخ الانسحاب من التسويق كما يُعرض في صفحة جهة الاتصال.
 *
 * الخادم يرسل contacts.marketing_opted_out_at كما هو في القاعدة: 'Y-m-d H:i:s'
 * بتوقيت UTC بلا منطقة. new Date() يقرأ هذه الصيغة بتوقيت المتصفّح، فيُزاح
 * التاريخ يوماً لمن انسحب قرب منتصف الليل. نقرؤها UTC صراحةً.
 *
 * @param {string|null|undefined} raw
 * @param {string} [locale]
 * @param {string} [timeZone] توقيت العرض؛ الافتراضي توقيت المتصفّح
 * @returns {string} '' لما لا يُقرأ
 */
export function optOutDate(raw, locale = 'ar', timeZone = undefined) {
    if (typeof raw !== 'string' || raw.trim() === '') {
        return ''
    }

    const value = raw.trim()
    const iso = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/.test(value)
        ? value.replace(' ', 'T') + 'Z'
        : value
    const date = new Date(iso)

    if (Number.isNaN(date.getTime())) {
        return ''
    }

    try {
        return new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeZone }).format(date)
    } catch {
        return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeZone }).format(date)
    }
}

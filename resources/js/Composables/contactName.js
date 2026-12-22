/**
 * اسم عميل إنستغرام أو ماسنجر يُجلب بعد وصول رسالته، فالمحادثة المعروضة قد
 * تكون بلا اسم والرسالة تحمله. لا نغيّر اسماً موجوداً.
 *
 * @param {?{id?: number|string, full_name?: ?string}} contact صفّ القائمة أو المحادثة المفتوحة (يُعدَّل في مكانه)
 * @param {?{contact_id?: number|string, contact_full_name?: ?string}} message الرسالة الواصلة
 */
export function fillMissingName(contact, message) {
    if (!contact || !message?.contact_full_name) return
    if (Number(contact.id) !== Number(message.contact_id)) return
    if (String(contact.full_name ?? '').trim() !== '') return

    contact.full_name = message.contact_full_name
}

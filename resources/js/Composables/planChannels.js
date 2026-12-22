/**
 * القنوات في الباقة. منطق خالص بلا Vue ليُختبر في node.
 *
 * الصفوف تأتي من الخادم (PlanChannels::form):
 * { channel, label, open, connected } — connected عدد المنشآت التي تستخدمها.
 */

/** قيم الأزرار كما هي محفوظة. */
export const planChannelValues = (rows = []) => Object.fromEntries(rows.map((row) => [row.channel, Boolean(row.open)]))

/** قنوات كانت مفتوحة وتُقفل الآن وفيها منشآت تستخدمها: تحتاج تأكيداً قبل الحفظ. */
export const channelsInUseBeingClosed = (rows = [], values = {}) => rows
    .filter((row) => row.open && !values[row.channel] && row.connected > 0)

/** هل قناة هذه المحادثة خارج الباقة؟ الجهة بلا قناة هي واتساب. */
export const contactChannelClosed = (contact, closedChannels = []) => Boolean(contact)
    && (closedChannels ?? []).includes(contact.channel || 'whatsapp')

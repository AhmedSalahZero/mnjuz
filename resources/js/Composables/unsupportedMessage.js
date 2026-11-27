/**
 * ما يراه الموظّف حين لا يُرسل واتساب محتوى الرسالة (رمز 131051).
 *
 * الفقاعة كانت تعرض نصّ Meta الإنجليزي كما هو («Message type is currently
 * not supported»)، فيظنّ الموظّف أن النظام أضاع ما أرسله العميل. والمحتوى لم
 * يصل أصلاً ولا سبيل إليه، فالجملة تقول ما حدث وما العمل.
 *
 * والقنوات الأخرى (Telegram، TikTok، ماسنجر) تكتب errors[0] بعنوان وحده بلا
 * error_data ولا code، فكانت قراءة error_data.details ترمي وتُرسم الفقاعة
 * فارغة. لا ذكر لواتساب فيها: تأخذ النصّ العام لكل نوع لا يُعرض.
 *
 * القيم مفاتيح ترجمة لا نصوصاً معروضة: الواجهة تمرّرها على $t.
 */
export const WHATSAPP_REJECTED_INBOUND = 'WhatsApp rejected the format of this customer message. Ask the customer to resend it or send a screenshot.'

/** الصادر من تطبيق واتساب للأعمال (التعايش): ليس من العميل، ولا شيء يُطلب منه. */
export const WHATSAPP_REJECTED_OUTBOUND = 'WhatsApp did not deliver the content of this message.'

export const UNSUPPORTED_ON_OTHER_CHANNEL = 'This message type cannot be displayed here.'

/** صفّ قديم بلا قناة هو صفّ واتساب — القيمة الافتراضية للعمود. */
export const isWhatsappChannel = (channel) => channel == null || channel === 'whatsapp'

/**
 * النصّ ورمز الخطأ لفقاعة رسالة غير مدعومة.
 *
 * @param {object} meta الميتاداتا مفكوكة
 * @param {string|null|undefined} channel قناة الرسالة
 * @param {string} direction inbound | outbound
 * @returns {{text: string, code: (number|string|null)}}
 */
export function unsupportedNotice(meta, channel, direction) {
    const firstError = Array.isArray(meta?.errors) ? meta.errors[0] : null
    const code = firstError?.code ?? null

    if (!isWhatsappChannel(channel)) {
        return { text: UNSUPPORTED_ON_OTHER_CHANNEL, code }
    }

    return {
        text: direction === 'outbound' ? WHATSAPP_REJECTED_OUTBOUND : WHATSAPP_REJECTED_INBOUND,
        code,
    }
}

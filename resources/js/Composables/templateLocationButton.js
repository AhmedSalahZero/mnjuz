/**
 * زرّ «طلب الموقع» في محرّر القوالب ونموذج الحملة.
 *
 * Meta لا تقبل طلب الموقع داخل القالب، فالزرّ يصلها QUICK_REPLY عادياً.
 * ما يميّزه عندنا عَلَمٌ على الزرّ في النموذج (location_request) ونصّ رسالة
 * الطلب (location_body)، ثمّ عمود location_request على القالب بعد الحفظ:
 * {"text": نصّ الزرّ, "body": نصّ الرسالة}. وحين يضغطه العميل يُرسل النظام
 * طلب الموقع بالنصّ المحفوظ.
 */

/** حدّ نصّ زرّ QUICK_REPLY عند Meta. */
export const LOCATION_LABEL_MAX = 25

/** حدّ متن رسالة طلب الموقع عند Meta. */
export const LOCATION_BODY_MAX = 1024

/** حدود Meta للأزرار: ستّة QUICK_REPLY، وعشرة أزرار في القالب كلّه. */
const QUICK_REPLY_MAX = 6
const BUTTONS_MAX = 10

export function newLocationButton(label = '', body = '') {
    return {
        type: 'QUICK_REPLY',
        text: label,
        location_request: true,
        location_body: body,
    }
}

/**
 * العَلَم يعود نصّاً في multipart ("true") أو من Inertia ("1"). و"0" صحيحة
 * في JS، فلا نقرؤه بالقيمة المنطقية المجرّدة.
 */
export function isLocationButton(button) {
    const flag = button?.location_request

    return flag === true || flag === 1 || flag === 'true' || flag === '1'
}

export function canAddLocationButton(buttons, { category, isCarousel } = {}) {
    if (category === 'AUTHENTICATION' || isCarousel) {
        return false
    }

    const list = Array.isArray(buttons) ? buttons : []

    if (list.some(isLocationButton) || list.length >= BUTTONS_MAX) {
        return false
    }

    return list.filter((button) => button?.type === 'QUICK_REPLY').length < QUICK_REPLY_MAX
}

/**
 * أخطاء زرّ الموقع بمفاتيح ثابتة تُترجم في الصفحة. القواعد نفسها في
 * TemplateLocationButton::fromRequestButtons على الخادم.
 */
export function locationButtonErrors(button, buttons = []) {
    if (!isLocationButton(button)) {
        return []
    }

    const errors = []
    const label = String(button.text ?? '').trim()
    const body = String(button.location_body ?? '').trim()

    if (label === '') {
        errors.push('label_required')
    } else if ([...label].length > LOCATION_LABEL_MAX) {
        errors.push('label_too_long')
    } else {
        const duplicate = (Array.isArray(buttons) ? buttons : []).some((other) => other !== button
            && !isLocationButton(other)
            && other?.type === 'QUICK_REPLY'
            && String(other.text ?? '').trim().toLowerCase() === label.toLowerCase())

        if (duplicate) {
            errors.push('label_duplicate')
        }
    }

    if (body === '') {
        errors.push('body_required')
    } else if ([...body].length > LOCATION_BODY_MAX) {
        errors.push('body_too_long')
    }

    return errors
}

/** عمود location_request على القالب: نصّ JSON أو كائن، أو null. */
export function parseLocationConfig(raw) {
    let value = raw

    if (typeof raw === 'string') {
        try {
            value = JSON.parse(raw)
        } catch {
            return null
        }
    }

    if (!value || typeof value !== 'object') {
        return null
    }

    const text = String(value.text ?? '').trim()

    return text === '' ? null : { text, body: String(value.body ?? '') }
}

/**
 * فهرس زرّ الموقع بين أزرار القالب كما عند Meta، أو -1. بالنصّ لا بالموضع،
 * وQUICK_REPLY وحده — كما يبحث الخادم.
 */
export function locationButtonIndex(metaButtons, raw) {
    const config = parseLocationConfig(raw)

    if (!config || !Array.isArray(metaButtons)) {
        return -1
    }

    return metaButtons.findIndex((button) => button?.type === 'QUICK_REPLY'
        && String(button.text ?? '').trim() === config.text)
}

/**
 * أزرار القالب للتعديل وزرّ الموقع معلَّم فيها بنصّ رسالته. نسخ جديدة لا
 * تعديل للمصدر، ومصفوفة دائماً (قالب بلا أزرار كان يُعطي null فيسقط
 * buttons.push في صفحة التعديل).
 */
export function markLocationButton(metaButtons, raw) {
    if (!Array.isArray(metaButtons)) {
        return []
    }

    const index = locationButtonIndex(metaButtons, raw)

    if (index === -1) {
        return metaButtons
    }

    const config = parseLocationConfig(raw)

    return metaButtons.map((button, i) => (i === index
        ? { ...button, location_request: true, location_body: config.body }
        : button))
}

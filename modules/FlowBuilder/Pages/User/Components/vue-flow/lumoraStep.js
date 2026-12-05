/**
 * خطوة لامورا في محرّر المسارات: ما يُحفظ في config وما يُعرض على العقدة.
 *
 * منفصل عن المكوّن ليُختبر بلا متصفح (tests/js/flow-editor.mjs).
 */

export const LUMORA_MODES = ['book', 'reschedule', 'cancel', 'list']
export const LUMORA_MAX_SERVICES = 10

/** مفاتيح الترجمة لكل نوع. */
export const lumoraModeLabels = {
    book: 'Book an appointment',
    reschedule: 'Change an appointment',
    cancel: 'Cancel an appointment',
    list: 'Show upcoming bookings',
}

export function emptyLumoraConfig(branches = []) {
    return {
        mode: 'book',
        branch_id: branches.length === 1 ? String(branches[0].id) : '',
        service_ids: [],
        choose_employee: false,
        intro: '',
        language: '',
    }
}

/** ما يُحفظ فعلاً: الخدمات للحجز وحده، ولا قيم غريبة. */
export function cleanLumoraConfig(form) {
    const mode = LUMORA_MODES.includes(form.mode) ? form.mode : 'book'
    const isBooking = mode === 'book'

    return {
        mode,
        branch_id: String(form.branch_id || ''),
        service_ids: isBooking ? [...new Set((form.service_ids || []).map(String))].slice(0, LUMORA_MAX_SERVICES) : [],
        choose_employee: isBooking && Boolean(form.choose_employee),
        intro: String(form.intro || '').slice(0, 500),
        language: ['ar', 'en'].includes(form.language) ? form.language : '',
    }
}

/**
 * سطور التنبيه على العقدة.
 *
 * @param {object|null} lumora page.props.lumora: الفروع وما ينقص الربط، أو null بلا ربط.
 */
export function lumoraWarnings(config, lumora) {
    if (!lumora) {
        return ['Lumora is not connected, so this step sends the customer to Failed.']
    }

    const warnings = []
    if (!lumora.branches.some((branch) => String(branch.id) === String(config.branch_id))) {
        warnings.push('Choose the Lumora branch.')
    }
    if (config.mode === 'book' && !(config.service_ids || []).length) {
        warnings.push('Choose 1 to {max} services for the booking.')
    }
    if ((lumora.missing || []).includes(config.mode)) {
        warnings.push('The Lumora connection lacks the permissions for this step. Update the permissions in the Lumora settings.')
    }

    return warnings
}

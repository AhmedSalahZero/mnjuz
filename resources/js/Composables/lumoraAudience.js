/**
 * «عملاء لامورا» في نموذج الحملة: المرشّحات وما يُرسل للخادم.
 *
 * منطق خالص ليُختبر في node (tests/js/lumora.mjs).
 */

export const AUDIENCE_LUMORA = 'lumora'

export const emptyFilters = () => ({
    branch_ids: [], tag_ids: [], group_ids: [], segment_ids: [],
    last_visit_days: null, booking_status: '', booking_from: '', booking_to: '',
})

/** بلا الفارغ: الخادم يرفض «بلا مرشّح». */
export function cleanFilters(filters) {
    const out = {}
    for (const key of ['branch_ids', 'tag_ids', 'group_ids', 'segment_ids']) {
        if (Array.isArray(filters[key]) && filters[key].length) out[key] = [...filters[key]]
    }
    const days = Number(filters.last_visit_days)
    if (Number.isInteger(days) && days > 0) out.last_visit_days = days
    if (filters.booking_status) {
        out.booking_status = filters.booking_status
        out.booking_from = filters.booking_from || ''
        out.booking_to = filters.booking_to || ''
    }
    return out
}

export const hasFilter = (filters) => Object.keys(cleanFilters(filters)).some((key) => key !== 'branch_ids')

/** الحملة تُحفظ «جهات محددة»، والمرشّحات نصّ JSON (الطلب قد يصير multipart). */
export const lumoraRequestFields = (filters) => ({
    audience: 'contacts', contacts: null, contact_uuids: null, lumora_audience: JSON.stringify(cleanFilters(filters)),
})

/** وسوم ومجموعات وشرائح الفروع المختارة (أو كلها)، بلا تكرار. */
export function choicesFor(branches, selectedIds, key) {
    const chosen = selectedIds.length ? branches.filter((b) => selectedIds.includes(b.id)) : branches
    const seen = new Map()
    for (const branch of chosen) {
        for (const item of branch[key] ?? []) if (!seen.has(item.id)) seen.set(item.id, item)
    }
    return [...seen.values()]
}

export const statusLabels = {
    pending: 'Awaiting confirmation',
    confirmed: 'Confirmed',
    completed: 'Completed',
    cancelled: 'Cancelled',
    no_show: 'Did not come',
}

/** سطور ملخّص المرشّحات المحفوظة مع الحملة: [مفتاح ترجمة، معاملات]. */
export function audienceSummary(saved, translate = (text) => text) {
    if (!saved) return []
    const lines = []
    const count = (key, text) => { if (saved[key]?.length) lines.push([text, { count: saved[key].length }]) }
    count('branch_ids', 'Branches: {count}')
    count('tag_ids', 'Tags: {count}')
    count('group_ids', 'Groups: {count}')
    count('segment_ids', 'Segments: {count}')
    if (saved.last_visit_days) lines.push(['Last visit more than {days} days ago', { days: saved.last_visit_days }])
    if (saved.booking_status) lines.push(['Booking {status} from {from} to {to}', { status: translate(statusLabels[saved.booking_status] ?? saved.booking_status), from: saved.booking_from, to: saved.booking_to }])
    return lines
}

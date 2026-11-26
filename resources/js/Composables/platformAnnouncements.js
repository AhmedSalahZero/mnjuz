/**
 * الرسائل الجماعية من الأدمن إلى ملّاك المنشآت.
 *
 * منطق خالص ليُختبر في node (tests/js/platform-announcements.mjs): حدود كل
 * قناة، وحقول الجمهور في الطلب، وما تعرضه التفاصيل لكل قناة، ومتى يُسمح
 * بالإرسال. الحدود نفسها في PlatformAnnouncement::LIMITS على الخادم.
 */

export const CHANNELS = ['in_app', 'email', 'push']
export const AUDIENCES = ['all', 'plans', 'active', 'trial', 'expired', 'custom']

const LIMITS = {
    in_app: { title: 150, body: 5000 },
    email: { title: 150, body: 5000 },
    push: { title: 100, body: 500 },
}

export const limitsFor = (channel) => ({ ...(LIMITS[channel] ?? LIMITS.in_app) })

/** كل نوع جمهور يرسل قائمته وحدها؛ الباقي فارغ فلا يتحقّق منه الخادم. */
export const audienceRequestFields = (audience, planUuids, organizations) => ({
    audience,
    plan_uuids: audience === 'plans' ? [...(planUuids ?? [])] : [],
    organization_uuids: audience === 'custom' ? (organizations ?? []).map((organization) => organization.uuid) : [],
})

/** أسباب التخطّي التي يعدّها الخادم قبل الإرسال لكل قناة. */
export const skippedReasons = (channel) => {
    if (channel === 'email') return ['no_owner', 'no_email']
    if (channel === 'push') return ['no_owner', 'no_device']

    return ['no_owner']
}

/** فلاتر التفاصيل: النافذة تُقرأ، والبريد والإشعار يُرسلان. مثل statusFilters على الخادم. */
export const statusFilters = (channel) => (channel === 'in_app'
    ? ['unread', 'read', 'skipped']
    : ['sent', 'pending', 'failed', 'skipped'])

export const columnsFor = (channel) => {
    if (channel === 'in_app') return ['organization', 'owner', 'read', 'read_at']
    if (channel === 'email') return ['organization', 'owner', 'email', 'status', 'sent_at', 'reason']

    return ['organization', 'owner', 'status', 'sent_at', 'reason']
}

const filled = (value) => typeof value === 'string' && value.trim() !== ''

/** الإرسال متاح حين يكتمل النموذج، ويُعرف العدد، ويصل أحداً. */
export const canSubmit = ({ channel, channelReady, title, body, audience, planUuids, organizations, preview, processing }) => {
    if (processing || !channelReady || !CHANNELS.includes(channel) || !AUDIENCES.includes(audience)) return false
    if (!filled(title) || !filled(body) || /[\r\n]/.test(title)) return false

    const limits = limitsFor(channel)
    if (title.length > limits.title || body.length > limits.body) return false
    if (audience === 'plans' && !(planUuids ?? []).length) return false
    if (audience === 'custom' && !(organizations ?? []).length) return false

    return Boolean(preview) && Number(preview.reachable_owners) > 0
}

/**
 * مفتاح الإرسال: جديد في كل فتح للنموذج. «السابق» في المتصفّح يعيد الصفحة من
 * سجلّه بلا طلب للخادم، فمفتاحٌ من الخادم كان يُستعاد ويُرفض به نموذج جديد.
 * randomUUID في السياقات الآمنة فقط (https، localhost)؛ وإلا من getRandomValues.
 */
export const newRequestKey = (cryptoImpl = globalThis.crypto) => {
    if (typeof cryptoImpl?.randomUUID === 'function') {
        return cryptoImpl.randomUUID()
    }

    const bytes = new Uint8Array(16)
    cryptoImpl.getRandomValues(bytes)
    bytes[6] = (bytes[6] & 0x0f) | 0x40
    bytes[8] = (bytes[8] & 0x3f) | 0x80
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}

export const isSelected = (selected, uuid) => selected.some((organization) => organization.uuid === uuid)

/** ضغطة على منشأة: تُختار أو يُلغى اختيارها. المحظورة لا تُختار، والإلغاء متاح دائماً. */
export const toggleOrganization = (selected, organization) => {
    if (isSelected(selected, organization.uuid)) {
        return removeOrganization(selected, organization.uuid)
    }
    if (organization.selectable === false) {
        return selected
    }

    return [...selected, { uuid: organization.uuid, name: organization.name ?? '' }]
}

export const removeOrganization = (selected, uuid) => selected.filter((organization) => organization.uuid !== uuid)

/** تاريخ ISO من الخادم بتوقيت المتصفّح ولغته. */
export const formatDateTime = (iso, locale) => {
    if (!iso) return ''
    const date = new Date(iso)
    if (Number.isNaN(date.getTime())) return ''

    return date.toLocaleString(locale || undefined, { dateStyle: 'medium', timeStyle: 'short' })
}

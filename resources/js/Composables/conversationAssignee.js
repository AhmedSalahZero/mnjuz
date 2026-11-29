/**
 * من يحمل المحادثة: اسمه على صفّها في القائمة، وتطبيق حدث
 * ConversationAssigneeChanged على القائمة ورأس المحادثة المفتوحة.
 *
 * دوالّ نقيّة بلا Vue (tests/js/conversation-assignee.mjs). الصفوف كائنات
 * القائمة نفسها: تُعدَّل في مكانها كما يفعل updateSidePanel في Chat/Index.vue.
 */

/** أعضاء الفريق (prop chatTeam.members) مفهرسين بالرقم. */
export function teamMemberMap(members) {
    const map = {}
    for (const member of Array.isArray(members) ? members : []) {
        if (member && member.id != null) map[Number(member.id)] = member
    }
    return map
}

function assigneeId(value) {
    if (value === null || value === undefined || value === '') return null
    const id = Number(value)
    return Number.isFinite(id) && id > 0 ? id : null
}

/**
 * ما يُكتب على الصفّ: الاسم الأول، و«أنت» لمحادثاتي، ولا شيء لغير المسندة أو
 * لاسمٍ لا نعرفه (صفّ بلا اسم خيرٌ من رقم لا يعني أحداً).
 *
 * @returns {{label: string, title: string, mine: boolean, active: boolean} | null}
 */
export function assigneeChip(assignedTo, members, currentUserId, youLabel) {
    const id = assigneeId(assignedTo)
    if (id === null) return null

    const member = members?.[id]
    if (id === Number(currentUserId)) {
        return { label: youLabel, title: member?.full_name || youLabel, mine: true, active: true }
    }
    if (!member) return null

    const label = member.first_name || member.full_name
    if (!label) return null

    return { label, title: member.full_name || label, mine: false, active: member.active !== false }
}

// إسنادٌ لم يفعله الموظف بنفسه: يظهر عنده «جديدة» حتى يفتحها، كما يكتبه الخادم
// (assigned_seen = false في assignToUserThroughTicket والإسناد التلقائي).
const ASSIGNED_BY_SOMEONE_ELSE = ['manual', 'handoff', 'auto', 'reopen']

/**
 * يطبّق الحدث على الحالة ويُرجع ما تغيّر.
 *
 * state: { rows: Array, ticket: ?object, openContactId: ?number, members: object, lastAt: object }
 * ctx:   { currentUserId, seesAll: boolean, statusFilter: string }
 *
 * - الأحدث يفوز: حدثٌ وقتُه (at) أقدم مما طُبّق على المحادثة نفسها يُترك.
 * - موظف لا يرى إلا ما أُسند إليه: تُزال من قائمته المحادثة التي ذهبت لغيره.
 * - فلتر «غير مسندة»: تخرج منه المحادثة لحظة إسنادها.
 * - صفّ غير محمّل لا يُضاف: لا نعرف عنه إلا رقمه.
 *
 * @returns {{applied: boolean, removed: boolean, ticket: ?object}}
 */
export function applyAssigneeChange(state, event, ctx) {
    const skipped = { applied: false, removed: false, ticket: null }
    if (!event || typeof event !== 'object') return skipped

    const contactId = Number(event.contact_id)
    if (!Number.isFinite(contactId) || contactId <= 0 || !('assigned_to' in event)) return skipped

    const at = Number(event.at)
    if (Number.isFinite(at) && at > 0) {
        const last = state.lastAt[contactId]
        if (last !== undefined && at < last) return skipped
        state.lastAt[contactId] = at
    }

    const assignedTo = assigneeId(event.assigned_to)
    const me = Number(ctx.currentUserId)

    if (assignedTo !== null && !state.members[assignedTo] && event.assigned_to_name) {
        state.members[assignedTo] = {
            id: assignedTo,
            first_name: event.assigned_to_first_name || event.assigned_to_name,
            last_name: '',
            full_name: event.assigned_to_name,
            active: true,
        }
    }

    const index = state.rows.findIndex((row) => Number(row?.id) === contactId)
    let removed = false

    const lostByRestrictedAgent = !ctx.seesAll && assignedTo !== me
    const leftUnassignedFilter = ctx.statusFilter === 'unassigned' && assignedTo !== null

    if (index !== -1) {
        if (lostByRestrictedAgent || leftUnassignedFilter) {
            state.rows.splice(index, 1)
            removed = true
        } else {
            const row = state.rows[index]
            row.ticket_assigned_to = assignedTo
            row.ticket_assigned_seen = !(assignedTo === me
                && ASSIGNED_BY_SOMEONE_ELSE.includes(event.via)
                && Number(state.openContactId) !== contactId)
        }
    }

    let ticket = null
    if (Number(state.openContactId) === contactId) {
        const member = assignedTo !== null ? state.members[assignedTo] : null
        ticket = {
            ...(state.ticket ?? {}),
            assigned_to: assignedTo,
            user: assignedTo === null ? null : {
                id: assignedTo,
                first_name: event.assigned_to_first_name ?? member?.first_name ?? '',
                full_name: event.assigned_to_name ?? member?.full_name ?? '',
            },
        }
    }

    return { applied: true, removed, ticket }
}

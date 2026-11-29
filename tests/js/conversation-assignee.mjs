/**
 * اسم الموظف على صفّ المحادثة، وتطبيق حدث ConversationAssigneeChanged على
 * القائمة ورأس المحادثة (resources/js/Composables/conversationAssignee.js).
 *
 * دوالّ نقيّة بلا Vue: node tests/js/conversation-assignee.mjs
 */
import { applyAssigneeChange, assigneeChip, teamMemberMap } from '../../resources/js/Composables/conversationAssignee.js'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    const a = JSON.stringify(actual)
    const e = JSON.stringify(expected)
    if (a !== e) fail.push(`${msg}\n     expected ${e}\n     got      ${a}`)
}

const ME = 1
const members = teamMemberMap([
    { id: 1, first_name: 'أحمد', last_name: 'سالم', full_name: 'أحمد سالم', active: true },
    { id: 2, first_name: 'سارة', last_name: 'علي', full_name: 'سارة علي', active: true },
    { id: 3, first_name: 'منى', last_name: 'كمال', full_name: 'منى كمال', active: false },
    { id: 4, first_name: '', last_name: '', full_name: '', active: true },
])

// ── الشارة ──
is(assigneeChip(null, members, ME, 'You'), null, 'unassigned: no chip')
is(assigneeChip(undefined, members, ME, 'You'), null, 'missing field: no chip')
is(assigneeChip(0, members, ME, 'You'), null, 'zero id: no chip')
is(assigneeChip(2, members, ME, 'You'), { label: 'سارة', title: 'سارة علي', mine: false, active: true }, 'a colleague: first name, full name as title')
is(assigneeChip('2', members, ME, 'You'), { label: 'سارة', title: 'سارة علي', mine: false, active: true }, 'id as a string')
is(assigneeChip(1, members, ME, 'You'), { label: 'You', title: 'أحمد سالم', mine: true, active: true }, 'mine: «You»')
is(assigneeChip(3, members, ME, 'You'), { label: 'منى', title: 'منى كمال', mine: false, active: false }, 'a removed member keeps her name, marked inactive')
is(assigneeChip(99, members, ME, 'You'), null, 'unknown id: no chip')
is(assigneeChip(4, members, ME, 'You'), null, 'a member without a name: no chip')
is(Object.keys(teamMemberMap(null)), [], 'no members prop: empty map')

// ── تطبيق الحدث ──
const row = (id, assigned, extra = {}) => ({ id, uuid: 'u' + id, ticket_assigned_to: assigned, ticket_assigned_seen: true, ...extra })
const state = (rows, extra = {}) => ({ rows, ticket: null, openContactId: null, members: { ...members }, lastAt: {}, ...extra })
const ctx = (extra = {}) => ({ currentUserId: ME, seesAll: true, statusFilter: 'all', ...extra })
const event = (contactId, assignedTo, extra = {}) => ({
    contact_id: contactId,
    contact_uuid: 'u' + contactId,
    assigned_to: assignedTo,
    assigned_to_name: assignedTo === 2 ? 'سارة علي' : assignedTo === 1 ? 'أحمد سالم' : null,
    assigned_to_first_name: assignedTo === 2 ? 'سارة' : assignedTo === 1 ? 'أحمد' : null,
    previous_assigned_to: null,
    via: 'manual',
    at: 1000,
    ...extra,
})

let s = state([row(10, null), row(11, null)])
let r = applyAssigneeChange(s, event(10, 2), ctx())
is([r.applied, r.removed, s.rows[0].ticket_assigned_to, s.rows[1].ticket_assigned_to], [true, false, 2, null], 'the matching row gets the new assignee, others untouched')

s = state([row(10, 2)])
r = applyAssigneeChange(s, event(10, null, { previous_assigned_to: 2 }), ctx())
is(s.rows[0].ticket_assigned_to, null, 'unassigning clears the chip')

// الأحدث يفوز: حدث وصل متأخراً بوقتٍ أقدم لا يُطبَّق.
s = state([row(10, null)])
applyAssigneeChange(s, event(10, 2, { at: 2000 }), ctx())
r = applyAssigneeChange(s, event(10, 1, { at: 1500 }), ctx())
is([r.applied, s.rows[0].ticket_assigned_to], [false, 2], 'an older event arriving late is ignored')
r = applyAssigneeChange(s, event(10, 1, { at: 2500 }), ctx())
is([r.applied, s.rows[0].ticket_assigned_to], [true, 1], 'a newer event applies')
// حدثٌ بلا وقت (نسخة أقدم) يُطبَّق.
r = applyAssigneeChange(s, event(10, 2, { at: undefined }), ctx())
is([r.applied, s.rows[0].ticket_assigned_to], [true, 2], 'an event without at still applies')

// أُسندت إليّ والمحادثة مغلقة عندي: «جديدة» حتى أفتحها. فتحتُها: لا.
s = state([row(10, null), row(11, null)], { openContactId: 11 })
applyAssigneeChange(s, event(10, ME), ctx())
applyAssigneeChange(s, event(11, ME), ctx())
is([s.rows[0].ticket_assigned_seen, s.rows[1].ticket_assigned_seen], [false, true], 'new to me unless it is the open conversation')
s = state([row(10, null)])
applyAssigneeChange(s, event(10, ME, { via: 'status' }), ctx())
is(s.rows[0].ticket_assigned_seen, true, 'I closed or reopened it: not new to me')
s = state([row(10, null)])
applyAssigneeChange(s, event(10, ME, { via: 'claim' }), ctx())
is(s.rows[0].ticket_assigned_seen, true, 'I took it by replying: not new to me')

// موظف لا يرى إلا ما أُسند إليه: تُزال المحادثة التي ذهبت لغيره.
s = state([row(10, ME), row(11, ME)])
r = applyAssigneeChange(s, event(10, 2, { previous_assigned_to: ME }), ctx({ seesAll: false }))
is([r.removed, s.rows.map((x) => x.id)], [true, [11]], 'a restricted agent loses the row when it moves to someone else')
s = state([row(10, ME)])
r = applyAssigneeChange(s, event(10, null, { previous_assigned_to: ME }), ctx({ seesAll: false }))
is([r.removed, s.rows.length], [true, 0], 'a restricted agent loses the row when it is unassigned')
s = state([row(10, 2)])
r = applyAssigneeChange(s, event(10, ME, { previous_assigned_to: 2 }), ctx({ seesAll: false }))
is([r.removed, s.rows[0].ticket_assigned_to], [false, ME], 'a restricted agent keeps a row that came to him')

// فلتر «غير مسندة»: ما أُسند يخرج منه.
s = state([row(10, null), row(11, null)])
r = applyAssigneeChange(s, event(10, 2), ctx({ statusFilter: 'unassigned' }))
is([r.removed, s.rows.map((x) => x.id)], [true, [11]], 'the Unassigned filter drops a conversation once it is assigned')
s = state([row(10, 2)])
r = applyAssigneeChange(s, event(10, null), ctx({ statusFilter: 'unassigned' }))
is([r.removed, s.rows[0].ticket_assigned_to], [false, null], 'unassigning under the Unassigned filter keeps the row')

// صفّ غير محمّل: لا شيء يُضاف ولا يُرمى خطأ.
s = state([row(11, null)])
r = applyAssigneeChange(s, event(10, 2), ctx())
is([r.applied, r.removed, s.rows.length], [true, false, 1], 'a row that is not loaded is skipped')

// المحادثة المفتوحة: رأسها يتبع.
s = state([row(10, null)], { openContactId: 10, ticket: { id: 5, status: 'open', assigned_to: null, user: null } })
r = applyAssigneeChange(s, event(10, 2), ctx())
is(r.ticket, { id: 5, status: 'open', assigned_to: 2, user: { id: 2, first_name: 'سارة', full_name: 'سارة علي' } }, 'the open conversation header gets the new assignee')
r = applyAssigneeChange(s, event(10, null, { at: 3000 }), ctx())
is(r.ticket, { id: 5, status: 'open', assigned_to: null, user: null }, 'unassigning clears the header')
s = state([row(10, null)], { openContactId: 12, ticket: { id: 7, assigned_to: 3, user: null } })
r = applyAssigneeChange(s, event(10, 2), ctx())
is(r.ticket, null, 'another conversation is open: its header is left alone')

// موظف أُضيف بعد تحميل الصفحة: اسمه من الحدث.
s = state([row(10, null)])
applyAssigneeChange(s, event(10, 42, { assigned_to_name: 'رامي نبيل', assigned_to_first_name: 'رامي' }), ctx())
is(assigneeChip(42, s.members, ME, 'You'), { label: 'رامي', title: 'رامي نبيل', mine: false, active: true }, 'a member added after the page loaded gets his name from the event')

// حدث مشوّه لا يكسر شيئاً.
s = state([row(10, null)])
r = applyAssigneeChange(s, { foo: 1 }, ctx())
is([r.applied, s.rows[0].ticket_assigned_to], [false, null], 'a malformed event is ignored')
r = applyAssigneeChange(s, null, ctx())
is(r.applied, false, 'a null event is ignored')

// ── الأسلاك: الحدث يصل للصفحة، والصفحة تمرّر الأسماء للقائمة والرأس ──
const { readFileSync } = await import('node:fs')
const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/<!--[\s\S]*?-->/g, '').split('\n').filter((l) => !l.trim().startsWith('//')).join('\n')
const read = (f) => strip(readFileSync(new URL('../../' + f, import.meta.url), 'utf8'))
const echo = read('resources/js/echo.js')
const index = read('resources/js/Pages/User/Chat/Index.vue')

is(/channel\.listen\(\s*'ConversationAssigneeChanged'/.test(echo), true, 'echo.js listens for ConversationAssigneeChanged on the chats channel')
is(/subscribeAssigneeUpdates\(handler\)/.test(echo), true, 'echo.js exposes subscribeAssigneeUpdates')
is(/subscribeAssigneeUpdates\(onAssigneeChanged\)/.test(index), true, 'the chat page subscribes to assignee changes')
is(/unsubscribeAssigneeUpdates\.value\(\)/.test(index), true, 'the chat page unsubscribes on unmount')
is(/<ChatTable[\s\S]*?:teamMembers="teamMembers"/.test(index), true, 'the list gets the team names')
is(/<ChatHeader[\s\S]*?:ticket="currentTicket"[\s\S]*?:teamMembers="teamMembers"[\s\S]*?:canAssign="canAssignConversations"/.test(index), true, 'the header gets the live ticket, the names and canAssign')
is(/ticket_assigned_to: currentChat\.ticket_assigned_to \?\? null/.test(index), true, 'a row pushed by a new message carries its assignee')

if (fail.length) {
    console.error(`conversation-assignee: ${fail.length} of ${checks} checks failed`)
    for (const f of fail) console.error(' - ' + f)
    process.exit(1)
}
console.log(`conversation-assignee: ${checks} checks passed`)

/**
 * متى يُقفل صندوق الكتابة لأن المحادثة مع زميل («أول من يرد يستلم المحادثة»)
 * — resources/js/Composables/conversationOwnership.js.
 *
 * دالّة نقيّة بلا Vue: node tests/js/conversation-ownership.mjs
 */
import { composerLockFor } from '../../resources/js/Composables/conversationOwnership.js'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    const a = JSON.stringify(actual)
    const e = JSON.stringify(expected)
    if (a !== e) fail.push(`${msg}\n     expected ${e}\n     got      ${a}`)
}

const ME = 1
const members = {
    1: { id: 1, first_name: 'أحمد', full_name: 'أحمد سالم', active: true },
    2: { id: 2, first_name: 'سارة', full_name: 'سارة علي', active: true },
    3: { id: 3, first_name: 'منى', full_name: 'منى كمال', active: false },
}
const state = (extra = {}) => ({ claim_on_reply: true, assigned_to: null, assigned_to_name: null, assignee_active: false, can_take_over: false, ...extra })
const lock = (holder, name, canTakeOver = false) => ({ code: 'conversation_assigned_to_other', holder, name, canTakeOver })

is(composerLockFor({ replyState: null, members, currentUserId: ME }), null, 'no reply state (older server): never locked')
is(composerLockFor({ replyState: state({ claim_on_reply: false, assigned_to: 2 }), members, currentUserId: ME }), null, 'option off: never locked')
is(composerLockFor({ replyState: state(), members, currentUserId: ME }), null, 'unassigned: open to reply (first reply takes it)')
is(composerLockFor({ replyState: state({ assigned_to: ME }), members, currentUserId: ME }), null, 'mine: open')
is(composerLockFor({ replyState: state({ assigned_to: 2, assigned_to_name: 'سارة علي', assignee_active: true }), members, currentUserId: ME }), lock(2, 'سارة علي'), 'a colleague has it: locked with her name')
is(composerLockFor({ replyState: state({ assigned_to: 2, assignee_active: true, can_take_over: true }), members, currentUserId: ME }), lock(2, 'سارة علي', true), 'owner or manager: locked, with «Assign to me»')
is(composerLockFor({ replyState: state({ assigned_to: 3, assignee_active: false }), members, currentUserId: ME }), null, 'a colleague who left: open (the reply takes it)')
is(composerLockFor({ replyState: state({ assigned_to: '2', assignee_active: true }), members, currentUserId: '1' }), lock(2, 'سارة علي'), 'ids as strings')

// الإسناد يتغيّر لحظياً: الحالة الحيّة (التذكرة) تسبق ما حُمّلت به الصفحة.
is(composerLockFor({ replyState: state(), assignedTo: 2, members, currentUserId: ME }), lock(2, 'سارة علي'), 'taken by a colleague after the page loaded: locked')
is(composerLockFor({ replyState: state({ assigned_to: 2, assignee_active: true }), assignedTo: ME, members, currentUserId: ME }), null, 'reassigned to me after the page loaded: open')
is(composerLockFor({ replyState: state({ assigned_to: 2, assignee_active: true }), assignedTo: null, members, currentUserId: ME }), null, 'unassigned after the page loaded: open')
is(composerLockFor({ replyState: state(), assignedTo: 42, members, currentUserId: ME }), lock(42, ''), 'an unknown member (added after load) still locks')

// الخادم رفض (409) قبل أن يصل الحدث: الرفض يقفل باسم من يحملها.
const refusal = { code: 'conversation_assigned_to_other', assignee: { id: 2, name: 'سارة علي' } }
is(composerLockFor({ replyState: state(), members, currentUserId: ME, refusal }), lock(2, 'سارة علي'), 'a refusal locks even before the broadcast arrives')
is(composerLockFor({ replyState: state(), members: {}, currentUserId: ME, refusal }), lock(2, 'سارة علي'), 'the refusal carries the name')
is(composerLockFor({ replyState: state({ claim_on_reply: false }), members, currentUserId: ME, refusal }), lock(2, 'سارة علي'), 'a refusal locks even if the page thought the option was off')
is(composerLockFor({ replyState: state(), members, currentUserId: ME, refusal: { code: 'something_else' } }), null, 'another error code does not lock')

// ── الأسلاك في صفحة المحادثات ──
const { readFileSync } = await import('node:fs')
const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/<!--[\s\S]*?-->/g, '').split('\n').filter((l) => !l.trim().startsWith('//')).join('\n')
const index = strip(readFileSync(new URL('../../resources/js/Pages/User/Chat/Index.vue', import.meta.url), 'utf8'))

is(/<ChatForm[\s\S]*?:composerLock="composerLock"[\s\S]*?@replyRefused="onReplyRefused"[\s\S]*?@takeOver="takeOverConversation"/.test(index), true, 'the page passes the lock to ChatForm and listens for refusals and take-over')
is(/composerLockFor\(\{[\s\S]*?replyState: contact\.value\?\.reply_state[\s\S]*?assignedTo: liveAssignee\.value[\s\S]*?refusal: replyRefusal\.value/.test(index), true, 'the lock reads reply_state, the live assignee and the refusal')
is(/router\.put\('\/tickets\/' \+ contact\.value\.uuid \+ '\/assign', \{ id: props\.user\?\.id \}/.test(index), true, '«Assign to me» assigns the conversation to the current user')
is(/liveAssignee\.value = result\.ticket\.assigned_to/.test(index), true, 'a live assignee change of the open conversation updates the lock')
is(/\(\) => contact\.value\?\.id,\s*\(\) => \{\s*liveAssignee\.value = undefined\s*replyRefusal\.value = null/.test(index), true, 'switching conversations clears the previous lock state')

if (fail.length) {
    console.error(`conversation-ownership: ${fail.length} of ${checks} checks failed`)
    for (const f of fail) console.error(' - ' + f)
    process.exit(1)
}
console.log(`conversation-ownership: ${checks} checks passed`)

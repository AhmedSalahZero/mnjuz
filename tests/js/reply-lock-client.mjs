/**
 * «منع ردّين في الوقت نفسه» في صفحة المحادثات:
 *   - resources/js/Composables/replyLock.js: الحجز وهو يكتب، والتجديد، والفكّ،
 *     وحجز الزميل بساعة الصفحة.
 *   - conversationOwnership.js: القفل «فلان يكتب ردّاً الآن».
 *   - الأسلاك في ChatForm.vue وIndex.vue وecho.js.
 *
 * بلا متصفّح: node tests/js/reply-lock-client.mjs
 */
import { readFileSync } from 'node:fs'
import {
    applyReplyLockEvent,
    createReplyLockClient,
    REPLY_LOCKED,
    remoteLock,
    remoteLockFromRefusal,
} from '../../resources/js/Composables/replyLock.js'
import { ASSIGNED_TO_OTHER, composerLockFor } from '../../resources/js/Composables/conversationOwnership.js'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    const a = JSON.stringify(actual)
    const e = JSON.stringify(expected)
    if (a !== e) fail.push(`${msg}\n     expected ${e}\n     got      ${a}`)
}
const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

/** خادم وهمي: يسجّل الطلبات، ويردّ بما يُطلب منه. */
function harness({ reply = () => ({ data: { enabled: true, acquired: true } }) } = {}) {
    const calls = []
    const refusals = []
    let clock = 1_000_000
    let pending = null
    const client = createReplyLockClient({
        hold: (uuid) => {
            calls.push(['hold', uuid])
            const answer = reply(uuid)
            if (answer === 'hang') return new Promise((resolve) => { pending = resolve })
            if (answer instanceof Error) return Promise.reject(answer)
            return Promise.resolve(answer)
        },
        release: (uuid) => {
            calls.push(['release', uuid])
            return Promise.resolve({})
        },
        releaseOnUnload: (uuid) => calls.push(['unload', uuid]),
        onRefused: (body) => refusals.push(body),
        now: () => clock,
    })

    return {
        client,
        calls,
        refusals,
        tick: (ms) => { clock += ms },
        answer: (value) => { pending?.(value); pending = null },
    }
}

const refusalError = (body) => Object.assign(new Error('409'), { response: { status: 409, data: body } })

// ── مطفأ أو بلا محادثة: لا طلب ──
{
    const h = harness()
    h.client.setContact('c1', { enabled: false })
    h.client.input('أهلاً')
    await flush()
    is(h.calls, [], 'option off: typing sends nothing')

    h.client.setContact(null, { enabled: true })
    h.client.input('أهلاً')
    await flush()
    is(h.calls, [], 'no open conversation: nothing')
}

// ── أول حرف يحجز، والتجديد مرّة كل ping_seconds ──
{
    const h = harness()
    h.client.setContact('c1', { enabled: true, pingSeconds: 5 })
    h.client.input('أ')
    await flush()
    is(h.calls, [['hold', 'c1']], 'the first letter holds the conversation')
    is(h.client.holding, true, 'held')

    h.client.input('أه')
    h.tick(4999)
    h.client.input('أهل')
    await flush()
    is(h.calls.length, 1, 'typing within ping_seconds sends no new request')

    h.tick(1)
    h.client.input('أهلا')
    await flush()
    is(h.calls, [['hold', 'c1'], ['hold', 'c1']], 'typing after ping_seconds refreshes the hold')

    h.client.input('   ')
    await flush()
    is(h.calls.at(-1), ['release', 'c1'], 'clearing the text releases it')
    is(h.client.holding, false, 'not held after clearing')

    h.client.input('ب')
    await flush()
    is(h.calls.at(-1), ['hold', 'c1'], 'typing again right after clearing holds again at once')
}

// ── الطلب في الطريق ──
{
    const h = harness({ reply: () => 'hang' })
    h.client.setContact('c1', { enabled: true })
    h.client.input('أ')
    h.tick(6000)
    h.client.input('أه')
    is(h.calls.length, 1, 'no second request while the first is on its way')

    h.client.input('')
    h.answer({ data: { enabled: true, acquired: true } })
    await flush()
    is(h.calls.at(-1), ['release', 'c1'], 'text cleared while holding was on its way: released when it lands')
    is(h.client.holding, false, 'and not held')
}

// ── أُرسل الرد: الخادم فكّه ──
{
    const h = harness()
    h.client.setContact('c1', { enabled: true })
    h.client.input('أهلاً')
    await flush()
    h.client.sent()
    h.client.input(null)
    await flush()
    is(h.calls, [['hold', 'c1']], 'after a sent reply the cleared box sends no extra release')
    is(h.client.holding, false, 'not held after sending')
}

// ── الانتقال إلى محادثة أخرى، وإغلاق التبويب ──
{
    const h = harness()
    h.client.setContact('c1', { enabled: true })
    h.client.input('نص')
    await flush()
    h.client.setContact('c2', { enabled: true })
    is(h.calls.at(-1), ['release', 'c1'], 'switching conversations releases the previous one')
    h.client.setContact('c2', { enabled: true })
    is(h.calls.length, 2, 'the same conversation again releases nothing')

    h.client.input('نص')
    await flush()
    is(h.calls.at(-1), ['hold', 'c2'], 'the new conversation is held on its own first letter')
    h.client.unload()
    is(h.calls.at(-1), ['unload', 'c2'], 'closing the tab releases with keepalive')
    h.client.unload()
    is(h.calls.length, 4, 'nothing to release twice')
}
{
    const h = harness({ reply: () => 'hang' })
    h.client.setContact('c1', { enabled: true })
    h.client.input('نص')
    h.client.setContact('c2', { enabled: true })
    h.answer({ data: { enabled: true, acquired: true } })
    await flush()
    is(h.calls.at(-1), ['release', 'c1'], 'a hold that lands after leaving is released at once')
    is(h.client.holding, false, 'and does not count for the new conversation')
}

// المحادثة نفسها ثانيةً (تغيّر إعدادها): لا يُفكّ حجزها.
{
    const h = harness()
    h.client.setContact('c1', { enabled: true, pingSeconds: 5 })
    h.client.input('نص')
    await flush()
    h.client.setContact('c1', { enabled: true, pingSeconds: 10 })
    is(h.calls, [['hold', 'c1']], 'the same conversation with a new setting keeps its hold')
    is(h.client.holding, true, 'still held')
}

// ردّ عن محادثة سابقة يصل بعد الانتقال: لا يمسّ الجديدة.
{
    const body = { code: REPLY_LOCKED, replying: { id: 2, name: 'سارة', expires_at: 2_000_000 }, server_time: 1_990_000 }
    const h = harness({ reply: () => 'hang' })
    h.client.setContact('c1', { enabled: true })
    h.client.input('نص')
    h.client.setContact('c2', { enabled: true })
    h.answer(Promise.reject(refusalError(body)))
    await flush()
    is(h.refusals, [], 'a refusal about the previous conversation does not lock the new one')
}
{
    let first = true
    const h = harness({ reply: () => (first ? (first = false, 'hang') : { data: { enabled: true, acquired: true } }) })
    h.client.setContact('c1', { enabled: true })
    h.client.input('نص')
    h.client.setContact('c2', { enabled: true })
    h.answer({ data: { enabled: false, acquired: false } })
    await flush()
    h.client.input('نص')
    await flush()
    is(h.calls.at(-1), ['hold', 'c2'], '«option off» about the previous conversation does not stop the new one')
}

// ردّ المحادثة السابقة يصل وطلب الجديدة ما زال في الطريق: لا طلب ثانٍ للجديدة.
{
    const resolvers = []
    const asked = []
    let clock = 0
    const client = createReplyLockClient({
        hold: (uuid) => {
            asked.push(uuid)
            return new Promise((resolve) => resolvers.push(resolve))
        },
        release: () => Promise.resolve(),
        now: () => clock,
    })
    client.setContact('c1', { enabled: true })
    client.input('نص')
    client.setContact('c2', { enabled: true })
    client.input('نص')
    resolvers[0]({ data: { enabled: true, acquired: true } })
    await flush()
    clock += 6000
    client.input('نص آخر')
    await flush()
    is(asked, ['c1', 'c2'], 'a late answer for the previous conversation does not open a second request for the new one')
}

// الخادم لم يحجز (طلب آخر يحجز في اللحظة نفسها): ليس حاجزاً، ولا فكّ عند المسح.
{
    const h = harness({ reply: () => ({ data: { enabled: true, acquired: false, lock: null } }) })
    h.client.setContact('c1', { enabled: true })
    h.client.input('نص')
    await flush()
    is(h.client.holding, false, 'acquired=false: not held')
    h.client.input('')
    await flush()
    is(h.calls, [['hold', 'c1']], 'nothing to release')
}

// ── رفض الخادم والخيار المطفأ ──
{
    const body = { code: REPLY_LOCKED, replying: { id: 2, name: 'سارة علي', expires_at: 2_000_000 }, server_time: 1_990_000 }
    const h = harness({ reply: () => refusalError(body) })
    h.client.setContact('c1', { enabled: true })
    h.client.input('أ')
    await flush()
    is(h.refusals, [body], 'a colleague holds it: the page is told who')
    is(h.client.holding, false, 'not held')
    h.client.input('أه')
    await flush()
    is(h.calls.length, 1, 'no hammering the server on every letter after a refusal')
}
{
    const h = harness({ reply: () => Object.assign(new Error('500'), { response: { status: 500, data: {} } }) })
    h.client.setContact('c1', { enabled: true })
    h.client.input('أ')
    await flush()
    is(h.refusals, [], 'a server error is not a refusal')
}
{
    const h = harness({ reply: () => ({ data: { enabled: false, acquired: false } }) })
    h.client.setContact('c1', { enabled: true })
    h.client.input('أ')
    await flush()
    h.tick(60000)
    h.client.input('أه')
    await flush()
    is(h.calls.length, 1, 'the server says the option is off: no more requests in this conversation')
}

// ── حجز الزميل بساعة الصفحة ──
is(remoteLock({ user_id: 2, name: 'سارة', expires_at: 1015 }, 1000, 5000), { userId: 2, name: 'سارة', expiresAt: 5015 }, 'the server clock is shifted to the page clock')
is(remoteLock({ user_id: 2, name: 'سارة', expires_at: 1015 }, 1020, 5000), null, 'already over on the server: no lock')
is(remoteLock({ user_id: '2', expires_at: 6000 }, undefined, 5000), { userId: 2, name: '', expiresAt: 6000 }, 'no server time: taken as is')
is(remoteLock(null, 1000, 5000), null, 'no lock')
is(remoteLock({ user_id: null, expires_at: 6000 }, 1000, 5000), null, 'no holder')
is(remoteLockFromRefusal({ code: REPLY_LOCKED, replying: { id: 2, name: 'سارة', expires_at: 1015 }, server_time: 1000 }, 5000), { userId: 2, name: 'سارة', expiresAt: 5015 }, 'a refusal carries the lock')
is(remoteLockFromRefusal({ code: ASSIGNED_TO_OTHER, assignee: { id: 2 } }, 5000), null, 'the other refusal is not a typing lock')

const open = { openContactId: 7, localNow: 5000 }
const locked = { contact_id: 7, state: 'locked', user_id: 2, name: 'سارة', expires_at: 1015, at: 1000 }
is(applyReplyLockEvent(null, locked, open), { lock: { userId: 2, name: 'سارة', expiresAt: 5015 }, lastAt: 1000 }, 'a colleague started typing in the open conversation')
is(applyReplyLockEvent(null, { ...locked, contact_id: 8 }, open), { lock: null, lastAt: 0 }, 'another conversation is ignored')
const held = applyReplyLockEvent(null, locked, open)
is(applyReplyLockEvent(held, { contact_id: 7, state: 'released', user_id: 2, at: 1005 }, open), { lock: null, lastAt: 1005 }, 'she sent or cleared: unlocked')
is(applyReplyLockEvent(held, { contact_id: 7, state: 'released', user_id: 3, at: 1005 }, open).lock?.userId, 2, 'someone else releasing does not unlock hers')
const released = applyReplyLockEvent(held, { contact_id: 7, state: 'released', user_id: 2, at: 1005 }, open)
is(applyReplyLockEvent(released, { ...locked, at: 1001 }, open), released, 'an older event arriving late does not lock again')
is(applyReplyLockEvent(held, { ...locked, user_id: 3, name: 'منى', at: 1020, expires_at: 1035 }, open).lock, { userId: 3, name: 'منى', expiresAt: 5015 }, 'a newer holder replaces the old one')

// ── القفل في صندوق الكتابة ──
const ME = 1
const members = { 1: { id: 1, full_name: 'أحمد سالم', active: true }, 2: { id: 2, full_name: 'سارة علي', active: true } }
const typing = (userId, name = '', expiresAt = 9000) => ({ userId, name, expiresAt })
const replyingLock = (holder, name) => ({ code: REPLY_LOCKED, holder, name, canTakeOver: false })
is(composerLockFor({ replyState: null, members, currentUserId: ME, replying: typing(2, 'سارة علي'), now: 5000 }), replyingLock(2, 'سارة علي'), 'a colleague typing locks the box with her name')
is(composerLockFor({ replyState: { can_take_over: true }, members, currentUserId: ME, replying: typing(2, ''), now: 5000 }), replyingLock(2, 'سارة علي'), 'the name falls back to the team list, and nobody takes over a typing lock')
is(composerLockFor({ replyState: null, members, currentUserId: ME, replying: typing(1, 'أحمد'), now: 5000 }), null, 'my own typing never locks me')
is(composerLockFor({ replyState: null, members, currentUserId: ME, replying: typing(2, 'سارة', 5000), now: 5000 }), null, 'an expired lock does not lock')
is(composerLockFor({ replyState: null, members, currentUserId: ME, replying: null, now: 5000 }), null, 'nobody typing')
is(
    composerLockFor({ replyState: { claim_on_reply: true, assigned_to: 2, assignee_active: true, assigned_to_name: 'سارة علي' }, members, currentUserId: ME, replying: typing(2, 'سارة علي'), now: 5000 })?.code,
    ASSIGNED_TO_OTHER,
    'the conversation is with a colleague: that lock comes first',
)

// ── الأسلاك ──
const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/<!--[\s\S]*?-->/g, '').split('\n').filter((l) => !l.trim().startsWith('//')).join('\n')
const read = (path) => strip(readFileSync(new URL(path, import.meta.url), 'utf8'))
const form = read('../../resources/js/Components/ChatComponents/ChatForm.vue')
const index = read('../../resources/js/Pages/User/Chat/Index.vue')
const echo = read('../../resources/js/echo.js')
const banner = read('../../resources/js/Components/ChatComponents/ChatOwnershipComposeBanner.vue')

is(/axios\.post\(`\/chats\/\$\{uuid\}\/reply-lock`\)/.test(form), true, 'ChatForm holds through POST /chats/{uuid}/reply-lock')
is(/axios\.delete\(`\/chats\/\$\{uuid\}\/reply-lock`\)/.test(form), true, 'ChatForm releases through DELETE /chats/{uuid}/reply-lock')
is(/keepalive: true/.test(form) && /method: 'DELETE'/.test(form), true, 'closing the tab releases with keepalive')
is(/watch\(formTextInput, \(text\) => replyLockClient\.input\(text\)\)/.test(form), true, 'every change of the text reaches the lock')
is(/replyLockClient\.setContact\(/.test(form) && /props\.replyLockEnabled/.test(form), true, 'the open conversation and its setting reach the lock')
is(/replyLockClient\.sent\(\)\s*\n\s*form\.value\.message = null\s*\n\s*formTextInput\.value = null/.test(form), true, 'a sent reply is marked before the box is cleared')
is(/onBeforeUnmount\(\(\) => \{[\s\S]*?replyLockClient\.leave\(\)/.test(form), true, 'leaving the page releases')
is(/addEventListener\('pagehide', onReplyLockPageHide\)/.test(form) && /removeEventListener\('pagehide', onReplyLockPageHide\)/.test(form), true, 'pagehide is bound and unbound')
is(/data\?\.code === 'conversation_assigned_to_other' \|\| data\?\.code === REPLY_LOCKED/.test(form), true, 'ChatForm reports both refusals to the page')

is(/:replyLockEnabled="!!contact\?\.reply_state\?\.reply_lock_enabled"/.test(index), true, 'the page passes the setting to ChatForm')
is(/replying: replyingLock\.value/.test(index), true, 'the box lock reads who is typing')
is(/subscribeReplyLockUpdates\(onReplyLockChanged\)/.test(index), true, 'the page listens for typing locks')
is(/remoteLockFromRefusal\(body\)/.test(index), true, 'a 409 refusal shows who is typing')
is(/remoteLock\(state\?\.reply_lock, state\?\.server_time\)/.test(index), true, 'opening the conversation shows who is typing')
is(/clearTimeout\(replyingTimer\)/.test(index), true, 'the expiry timer is cleared')

is(/channel\.listen\('ConversationReplyLockChanged', fanOut\(replyLockHandlers/.test(echo), true, 'echo listens for ConversationReplyLockChanged')
is(/subscribeReplyLockUpdates\(handler\)/.test(echo), true, 'echo exposes subscribeReplyLockUpdates')

is(/\$t\('\{name\} is replying now', \{ name \}\)/.test(banner), true, 'the banner says who is typing')

if (fail.length) {
    console.error(`reply-lock-client: ${fail.length} of ${checks} checks failed`)
    for (const f of fail) console.error(' - ' + f)
    process.exit(1)
}
console.log(`reply-lock-client: ${checks} checks passed`)

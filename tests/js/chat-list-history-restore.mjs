/**
 * قائمة المحادثات بعد زرّ الرجوع في المتصفّح.
 *
 * فتح محادثة يضيف خطوة في سجلّ المتصفّح. زرّ الرجوع (أو السحب للرجوع في
 * Safari على الجوّال) يعيد Inertia بناء صفحة المحادثات من النسخة المحفوظة في
 * السجلّ، أي كما كانت عند أوّل تحميل. المحادثة التي وصلتها رسالة بعد ذلك صعدت
 * إلى الصفحة الأولى على الخادم، فلا تكون في النسخة القديمة ولا في الصفحات
 * التالية، فتختفي من القائمة حتى إعادة تحميل الصفحة (شكوى منشأة 54، 7 ديسمبر).
 *
 * الإصلاح: الصفحة تعرف أنها رجعت من السجلّ فتطلب القائمة من الخادم من جديد،
 * وتُهمل أي صفحة «تحميل المزيد» طُلبت للنسخة القديمة. والمحادثة المفتوحة
 * تُطلب أيضاً. والأمر نفسه حين يعود الاتصال اللحظي بعد انقطاعه.
 */
import { readFileSync } from 'node:fs'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    if (actual !== expected) fail.push(`${msg} — توقّعنا "${expected}" ووجدنا "${actual}"`)
}
const has = (h, n, msg) => { checks++; if (!h.includes(n)) fail.push(`${msg} — لم نجد "${n}"`) }

// ----------------------------------------- معرفة الرجوع من السجلّ

// المتصفّح غير موجود في Node: نافذة بسيطة تكفي لحدث popstate.
globalThis.window = new EventTarget()
const popstate = (state) => {
    const event = new Event('popstate')
    event.state = state
    window.dispatchEvent(event)
}

const { takeChatListHistoryRestore } = await import('../../resources/js/Composables/chatListHistoryRestore.js')

is(takeChatListHistoryRestore(), false, 'تحميل عادي للصفحة ليس رجوعاً من السجلّ')

popstate({ component: 'User/Chat/Index', url: '/chats' })
is(takeChatListHistoryRestore(), true, 'الرجوع إلى صفحة المحادثات يُعرَف')
is(takeChatListHistoryRestore(), false, 'ويُستهلك مرّة واحدة: تنقّل عادي بعده لا يُعدّ رجوعاً')

popstate({ component: 'User/Dashboard', url: '/dashboard' })
is(takeChatListHistoryRestore(), false, 'الرجوع إلى صفحة أخرى لا يخصّ قائمة المحادثات')

popstate({ component: 'User/Chat/Index', url: '/chats' })
popstate({ component: 'User/Dashboard', url: '/dashboard' })
is(takeChatListHistoryRestore(), false, 'آخر رجوع هو الذي يُحسب')

popstate(null)
is(takeChatListHistoryRestore(), false, 'رجوع بلا حالة (رابط # مثلاً) لا يُعدّ')

popstate({ component: 'User/Chat/Index', url: '/chats/abc' })
is(takeChatListHistoryRestore(), true, 'والرجوع إلى محادثة مفتوحة في الصفحة نفسها يُعدّ أيضاً')

// ----------------------------------------- رجوع يحمّل الصفحة كاملة

// زرّ الرجوع قد يحمّل المستند من جديد (بعد نشر نسخة جديدة مثلاً)، فلا يقع
// popstate، ويبني Inertia الصفحة من history.state القديمة.
const loadModule = async (navigationType, state, tag) => {
    globalThis.performance = { getEntriesByType: () => [{ type: navigationType }] }
    globalThis.window = new EventTarget()
    globalThis.history = { state }
    return import(`../../resources/js/Composables/chatListHistoryRestore.js?${tag}`)
}

let bf = await loadModule('back_forward', { component: 'User/Chat/Index', url: '/chats' }, 'bf-chat')
is(bf.takeChatListHistoryRestore(), true, 'تحميل كامل بزرّ الرجوع إلى صفحة المحادثات يُعدّ رجوعاً')
is(bf.takeChatListHistoryRestore(), false, 'ومرّة واحدة فقط')

bf = await loadModule('back_forward', { component: 'User/Dashboard', url: '/dashboard' }, 'bf-other')
is(bf.takeChatListHistoryRestore(), false, 'تحميل كامل بزرّ الرجوع إلى صفحة أخرى لا يخصّ القائمة')

bf = await loadModule('reload', { component: 'User/Chat/Index', url: '/chats' }, 'reload')
is(bf.takeChatListHistoryRestore(), false, 'إعادة التحميل العادية تأتي بقائمة جديدة فلا تُعدّ رجوعاً')

async function loadEcho() {
    const src = readFileSync(new URL('../../resources/js/echo.js', import.meta.url), 'utf8').replace(/^import .*$/gm, '')
    const harness = `
const router = { on() { return () => {} } }
const Pusher = {}
globalThis.window = globalThis.window ?? {}
globalThis.document = globalThis.document ?? { cookie: '', querySelector: () => null }
const hereCallbacks = []
class Echo {
    constructor() { this.connector = { pusher: { connection: { bind() {}, unbind() {} } } } }
    join() { const ch = { listen: () => ch, here: (cb) => { hereCallbacks.push(cb); return ch }, joining: () => ch, leaving: () => ch, error: () => ch }; return ch }
    leave() {}
    disconnect() {}
}
${src}
export const __succeed = () => hereCallbacks.forEach((cb) => cb([]))
`
    return import('data:text/javascript;base64,' + Buffer.from(harness).toString('base64'))
}

// ----------------------------------------- عودة الاتصال اللحظي

// الهاتف المقفول يقطع الاتصال، وما يُبثّ أثناء الانقطاع لا يُعاد إرساله.
// الإشارة نجاح الاشتراك في القناة من جديد، لا عودة الاتصال: بينهما طلب
// /broadcasting/auth، وما يُبثّ فيه يضيع.
const { whenNoVisitInFlight } = await import('../../resources/js/Composables/broadcastReconnect.js')
const echoMod = await loadEcho()
const { createResubscribeNotifier } = echoMod

let reconnects = 0
const notifier = createResubscribeNotifier()
let stop = notifier.onResubscribe(() => reconnects++)
notifier.subscribed()
is(reconnects, 0, 'أوّل اشتراك ليس عودة: ما في الصفحة وصل للتوّ')
notifier.subscribed()
is(reconnects, 1, 'كل اشتراك بعده عودة بعد انقطاع')
stop()
notifier.subscribed()
is(reconnects, 1, 'وبعد مغادرة الصفحة لا يُستدعى')
notifier.onResubscribe(() => reconnects++)
notifier.subscribed()
is(reconnects, 2, 'صفحة رُكّبت والاتصال مقطوع: الاشتراك التالي عودة')

// echo.js نفسه: قناة المحادثات تُبلغ بنجاح الاشتراك من جديد.
{
    const config = { provider: 'pusher', key: 'k', cluster: 'mt1' }
    const layoutApi = echoMod.getOrJoinChatChannel(1, 7, config)
    echoMod.__succeed()
    const pageApi = echoMod.getOrJoinChatChannel(1, 7, config)
    let resubscribed = 0
    checks++
    if (typeof pageApi.onResubscribe !== 'function') {
        fail.push('قناة المحادثات تعطي onResubscribe')
    } else {
        pageApi.onResubscribe(() => resubscribed++)
        is(resubscribed, 0, 'صفحة المحادثات تُركَّب بعد اشتراك الـlayout: لا تحديث')
        echoMod.__succeed()
        is(resubscribed, 1, 'الاشتراك نجح من جديد بعد انقطاع: الصفحة تُبلَّغ')
    }
    void layoutApi
}

// زيارة Inertia شغّالة (فتح محادثة): التحديث ينتظرها، وإلا ألغاها.
{
    const finishHandlers = new Set()
    const fakeRouter = {
        activeVisit: null,
        on(name, h) { if (name === 'finish') finishHandlers.add(h); return () => finishHandlers.delete(h) },
    }
    const tick = () => new Promise((r) => setTimeout(r, 5))
    let ran = 0
    whenNoVisitInFlight(fakeRouter, () => ran++)
    is(ran, 1, 'لا زيارة: يعمل فوراً')

    ran = 0
    fakeRouter.activeVisit = { completed: true, cancelled: false, interrupted: false }
    whenNoVisitInFlight(fakeRouter, () => ran++)
    is(ran, 1, 'زيارة انتهت: يعمل فوراً')

    ran = 0
    const visitB = { completed: false, cancelled: false, interrupted: false }
    fakeRouter.activeVisit = visitB
    whenNoVisitInFlight(fakeRouter, () => ran++)
    is(ran, 0, 'فتح محادثة جارٍ: لا يعمل الآن')
    // زيارة أحدث قطعت B: finish لـB ثم تبدأ الجديدة.
    visitB.interrupted = true
    const visitC = { completed: false, cancelled: false, interrupted: false }
    finishHandlers.forEach((h) => h())
    fakeRouter.activeVisit = visitC
    await tick()
    is(ran, 0, 'زيارة أحدث بدأت: ينتظرها هي أيضاً')
    visitC.completed = true
    finishHandlers.forEach((h) => h())
    await tick()
    is(ran, 1, 'وبعد انتهائها يعمل مرّة واحدة')
    is(finishHandlers.size, 0, 'والمستمع يُزال')

    ran = 0
    const visitD = { completed: false, cancelled: false, interrupted: false }
    fakeRouter.activeVisit = visitD
    const cancel = whenNoVisitInFlight(fakeRouter, () => ran++)
    cancel()
    visitD.completed = true
    finishHandlers.forEach((h) => h())
    await tick()
    is(ran, 0, 'الصفحة أُزيلت قبل انتهاء الزيارة: لا يعمل')
}

// ----------------------------------------- الرسائل الأقدم المحمّلة

const { keepOlderLoadedMessages } = await import('../../resources/js/Composables/mergeChatIntoThread.js')
const msg = (id, type = 'chat') => [{ type, value: { id } }]
const ids = (list) => list.map((m) => m[0].type + m[0].value.id).join(',')
const keep = (current, fresh) => { keepOlderLoadedMessages(current, fresh); return fresh }
is(ids(keep([msg(1), msg(2), msg(3), msg(4)], [msg(3), msg(4), msg(5)])),
    'chat1,chat2,chat3,chat4,chat5',
    'ما حمّله الموظف بـ«تحميل المزيد» يبقى فوق الصفحة الجديدة')
is(ids(keep([msg(1), msg(2)], [msg(7), msg(8)])), 'chat7,chat8',
    'لا تداخل (فاتته رسائل أكثر من صفحة): الصفحة الجديدة وحدها، بلا فجوة مخفية')
is(ids(keep([msg(3, 'ticket'), msg(3)], [msg(3), msg(4)])), 'ticket3,chat3,chat4',
    'المطابقة بالنوع والمعرّف معاً')
is(ids(keep([msg(1)], [])), '', 'محادثة فارغة من الخادم: فارغة')
{
    // الصفحة تضيف الرسائل اللحظية على مصفوفتها هي. لو عُرضت نسخة، لا يظهر ما يصل بعد التحديث.
    const fresh = [msg(3), msg(4)]
    const returned = keepOlderLoadedMessages([msg(1), msg(2), msg(3)], fresh)
    checks++
    if (returned !== fresh) fail.push('الرسائل الأقدم تُضاف في مصفوفة الصفحة نفسها، لا في نسخة منها')
    fresh.push(msg(9))
    is(ids(returned), 'chat1,chat2,chat3,chat4,chat9', 'ورسالة لحظية بعد التحديث تظهر')
}

{
    // «تحميل المزيد» بعد Back (السجلّ حفظ 100 رسالة ورقم الصفحة 2) أو بعد وصول رسائل جديدة
    // (حدود الصفحات تتأخّر): لا تظهر رسالة مرّتين.
    const { olderMessagesNotShown } = await import('../../resources/js/Composables/mergeChatIntoThread.js')
    is(ids(olderMessagesNotShown([msg(3), msg(4)], [msg(1), msg(2), msg(3)])), 'chat1,chat2', 'المكرّر لا يُضاف')
    is(ids(olderMessagesNotShown([msg(3), msg(4)], [msg(3), msg(4)])), '', 'صفحة كلها ظاهرة: لا شيء')
    is(ids(olderMessagesNotShown([msg(3)], [msg(3, 'ticket'), msg(2)])), 'ticket3,chat2', 'المطابقة بالنوع والمعرّف معاً')
}

{
    // حلقة «تحميل المزيد»: سلوك فعلي لا نصّ.
    const { fetchOlderMessages } = await import('../../resources/js/Composables/mergeChatIntoThread.js')
    const server = (pages) => {
        const asked = []
        return { asked, fetchPage: async (n) => { asked.push(n); const r = pages[n]; if (r instanceof Error) throw r; return r } }
    }
    const shown = [msg(5), msg(6)]
    const run = (pages, { page = 2, stale = () => false } = {}) => {
        const s = server(pages)
        return fetchOlderMessages({ page, fetchPage: s.fetchPage, shown: () => shown, isStale: stale }).then((r) => ({ r, asked: s.asked.join(',') }), (e) => ({ error: e.message, asked: s.asked.join(',') }))
    }

    let out = await run({ 2: { messages: [msg(3), msg(4)], hasMoreMessages: true, nextPage: 3 } })
    is(`${ids(out.r.older)}|${out.r.hasMore}|${out.r.nextPage}|${out.asked}`, 'chat3,chat4|true|3|2', 'صفحة فيها جديد: تُضاف وحدها بطلب واحد')

    out = await run({
        2: { messages: [msg(5), msg(6)], hasMoreMessages: true, nextPage: 3 },
        3: { messages: [msg(1), msg(2)], hasMoreMessages: false, nextPage: 4 },
    })
    is(`${ids(out.r.older)}|${out.r.hasMore}|${out.r.nextPage}|${out.asked}`, 'chat1,chat2|false|4|2,3', 'صفحة كلها ظاهرة: تُطلب التي بعدها')

    out = await run({ 2: { messages: [], hasMoreMessages: false, nextPage: 3 } })
    is(`${ids(out.r.older)}|${out.r.hasMore}|${out.asked}`, '|false|2', 'صفحة فارغة: يتوقّف')

    out = await run({ 2: { messages: [msg(5)], hasMoreMessages: false, nextPage: 3 } })
    is(`${ids(out.r.older)}|${out.r.hasMore}|${out.asked}`, '|false|2', 'لا أقدم بعد هذه الصفحة: يتوقّف ولو كانت كلها ظاهرة')

    out = await run({ 2: new Error('500') })
    is(`${out.error}|${out.asked}`, '500|2', 'خطأ من الخادم: يصل للمستدعي ولا يُطلب غيره')

    let switched = false
    const s1 = server({ 2: { messages: [msg(3)], hasMoreMessages: true, nextPage: 3 } })
    const first = fetchOlderMessages({ page: 2, fetchPage: async (n) => { const r = await s1.fetchPage(n); switched = true; return r }, shown: () => shown, isStale: () => switched })
    is(String(await first), 'null', 'فتح الموظف محادثة أخرى أثناء الطلب: لا يُضاف شيء')

    let calls = 0
    const second = await fetchOlderMessages({
        page: 2,
        fetchPage: async (n) => { calls++; return { messages: [msg(5), msg(6)], hasMoreMessages: true, nextPage: n + 1 } },
        shown: () => shown,
        isStale: () => calls >= 2,
    })
    is(`${second}|${calls}`, 'null|2', 'ولو تغيّرت المحادثة في الصفحة الثانية من الحلقة: لا شيء ولا طلب ثالث')
}

// ----------------------------------------- حراسة على الصفحة

const thread = readFileSync(new URL('../../resources/js/Components/ChatComponents/ChatThread.vue', import.meta.url), 'utf8')
has(thread, 'messages.value.unshift(...result.older)',
    '«تحميل المزيد» يضيف في مصفوفة الصفحة نفسها، فتظهر الرسائل اللحظية بعده')
has(thread, 'if (!result) return', 'ردّ محادثة سابقة لا يلمس المحادثة المفتوحة')
has(thread, 'isStale: () => threadGeneration !== generation',
    'الردّ يُقبل لنفس نسخة المحادثة فقط: فتح العميل نفسه من جديد (أ ثم ب ثم أ) نسخة جديدة')
has(thread, 'onUnmounted(() => {\n\tthreadGeneration++',
    'والمكوّن الذي أُزيل (Back) لا يكتب ترقيم صفحاته في صفحة محادثة أخرى')
has(thread, 'if (threadGeneration === generation) loading.value = false',
    'وردّ قديم لا يُطفئ تحميل المحادثة الجديدة')
has(thread, 'if (!keptOlder) {', 'إعادة المحادثة نفسها مع إبقاء الأقدم: ترقيم الصفحات المحلي يبقى')
has(thread, 'page.props.nextPage = nextPage.value', 'وترقيم الصفحات يُحفظ في الصفحة فيرجع مع Back')
checks++
if (/messages\.value = \[\.\.\./.test(thread)) fail.push('لا تُستبدل مصفوفة الرسائل بنسخة جديدة')

const page = readFileSync(new URL('../../resources/js/Pages/User/Chat/Index.vue', import.meta.url), 'utf8')
const app = readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8')

has(app, "import './Composables/chatListHistoryRestore'",
    'المستمع يُسجَّل مع أوّل تحميل لأي صفحة، لا حين تُحمَّل صفحة المحادثات')
has(page, 'takeChatListHistoryRestore()', 'الصفحة تسأل هل رجعت من السجلّ')
has(page, "axios.get('/chats/load-more?' + params.toString())",
    'والقائمة تُطلب من مسار القائمة وحدها')
checks++
if (/router\.reload\(\{\s*only:\s*\['rows'/.test(page)) fail.push('القائمة لا تُطلب بإعادة الصفحة: على /chats/{uuid} يعلّم ذلك المحادثة مقروءة')
has(page, "['contact', 'chatThread', 'hasMoreMessages', 'nextPage', 'ticket', 'unreadMessages', 'flash']",
    'والمحادثة المفتوحة تُطلب من جديد فتظهر رسائلها')
has(page, 'channel.onResubscribe(refreshFromServer)', 'وعند نجاح الاشتراك من جديد تُطلب القائمة والمحادثة')
has(page, 'const openRow = newContact?.id ? rows.value?.data?.find((c) => c.id === newContact.id) : null',
    'المحادثة التي فُتحت لا يعود على صفّها عدد قديم من تحديث سبق فتحها')
has(page, 'if (refreshingOpenChat && contactId === previousContactId && !isThreadScrolledToBottom()) return',
    'تحديث المحادثة لا ينقل من يقرأ رسائل أقدم إلى آخرها')
has(page, 'if (olderMessagesPrepended(current, previous)) return',
    '«تحميل المزيد» يضيف في مصفوفة الصفحة، فلا ينقل ذلك الموظف إلى آخر المحادثة')
has(page, 'whenNoVisitInFlight(router,', 'والتحديث لا يقطع فتح محادثة جارياً')
has(page, "'unreadMessages', 'flash']", 'ورسالة الخادم (محادثة حُذفت أو لا صلاحية) تظهر')
has(page, "only: uuid ? OPEN_CHAT_PROPS : ['unreadMessages']", 'وبلا محادثة مفتوحة يُحدَّث عدّاد غير المقروءة')
has(page, 'replace: true', 'ولا يضيف التحديث خطوة في سجلّ المتصفّح')
has(page, ':isLoadingMoreContacts="isLoadingMoreContacts || refreshingList"',
    'ولا تطلب «تحميل المزيد» حتى تصل القائمة الجديدة')
has(page, 'if (generation !== listGeneration) return',
    'وصفحة طُلبت للنسخة القديمة تُهمَل')

if (fail.length) {
    console.error(`chat-list-history-restore: ${fail.length} من ${checks} فشلت`)
    fail.forEach((f) => console.error(' - ' + f))
    process.exit(1)
}
console.log(`chat-list-history-restore: ${checks} ok`)

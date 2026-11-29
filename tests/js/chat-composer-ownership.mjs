/**
 * صندوق الكتابة حين تكون المحادثة مع زميل («أول من يرد يستلم المحادثة»)،
 * في Chrome حقيقي (resources/js/Components/ChatComponents/ChatForm.vue).
 *
 * - القفل (composerLock): لافتة «هذه المحادثة مع …» مكان الحقل، ولا يُرسل شيء
 *   ولو بضغط Enter أو لصق ملف.
 * - المالك والمدير يرون «إسناد إليّ» (takeOver)، والموظف لا.
 * - الخادم يرفض (409) ⇒ ChatForm يُبلغ الصفحة (replyRefused) لتقفل.
 * - مع نافذة مغلقة: لافتة القفل وحدها — القوالب تُرفض أيضاً.
 * - «منع ردّين في الوقت نفسه»: الكتابة تحجز المحادثة (POST …/reply-lock) ومسحها
 *   يفكّه (DELETE)، وزميل يكتب ⇒ لافتة «فلان يكتب ردّاً الآن» مكان الحقل.
 *
 * يحتاج Chrome (CHROME_PATH أو /usr/bin/google-chrome). بدونه يخرج بالرمز 3.
 */
import { existsSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { createServer } from 'node:http'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const chrome = process.env.CHROME_PATH || '/usr/bin/google-chrome'

if (!existsSync(chrome)) {
    console.log(`skip: Chrome not found at ${chrome}`)
    process.exit(3)
}

const { build } = await import(resolve(root, 'node_modules/vite/dist/node/index.js'))
const { default: vue } = await import(resolve(root, 'node_modules/@vitejs/plugin-vue/dist/index.mjs'))
const { default: puppeteer } = await import(resolve(root, 'node_modules/puppeteer-core/lib/esm/puppeteer/puppeteer-core.js'))

const tmp = mkdtempSync(join(tmpdir(), 'chat-ownership-'))

writeFileSync(join(tmp, 'tailwind.css'), '@tailwind base;\n@tailwind components;\n@tailwind utilities;\n')

// axios: يسجّل كل طلب، ويُرجع 409 «المحادثة مع زميل» حين يُطلب ذلك.
writeFileSync(join(tmp, 'axios-stub.js'), `
const refusal = { success: false, code: 'conversation_assigned_to_other', message: 'This conversation is with سارة علي. Only they can reply to it.', assignee: { id: 2, name: 'سارة علي' } }
const replying = { success: false, code: 'conversation_reply_locked', message: 'سارة علي is replying to this conversation now. Wait until they send their reply.', assignee: null, replying: { id: 2, name: 'سارة علي', expires_at: Date.now() + 15000 }, server_time: Date.now() }
const record = (method, url) => window.__requests.push({ method, url })
export default {
    delete(url) {
        record('delete', url)
        return Promise.resolve({ data: { success: true, released: true } })
    },
    get(url) {
        record('get', url)
        if (url === '/shortcuts/available') return Promise.resolve({ data: { shortcuts: [] } })
        return Promise.resolve({ data: { success: true } })
    },
    post(url) {
        record('post', url)
        // قالب التوثيق: الويب يُرجع ردّ واجهة التطبيق بـ 200 (ChatController::sendAuthTemplate).
        if (url.endsWith('/send/auth-template') && window.__authReply) {
            return Promise.resolve({ data: window.__authReply === 'replying' ? { statusCode: 409, ...replying } : { statusCode: 409, ...refusal } })
        }
        if (url.endsWith('/reply-lock')) {
            if (window.__lockRefuse) {
                const error = new Error('Request failed with status code 409')
                error.response = { status: 409, data: replying }
                return Promise.reject(error)
            }
            return Promise.resolve({ data: { success: true, enabled: true, acquired: true, lock: { user_id: 1, name: 'أحمد', expires_at: Date.now() + 15000 } } })
        }
        if (window.__refuse) {
            const error = new Error('Request failed with status code 409')
            error.response = { status: 409, data: window.__refuse === 'replying' ? replying : refusal }
            return Promise.reject(error)
        }
        return Promise.resolve({ data: { success: true } })
    },
}
`)

writeFileSync(join(tmp, 'mic-stub.js'), `export default class MicRecorder { start() { return Promise.resolve() } stop() { return { getMp3: () => Promise.resolve([[], new Blob()]) } } }`)
writeFileSync(join(tmp, 'inertia-stub.js'), `export const usePage = () => ({ props: { config: [], organization: null } })`)

writeFileSync(join(tmp, 'Harness.vue'), `
<script setup>
import { reactive } from 'vue'
import ChatForm from '@/Components/ChatComponents/ChatForm.vue'

const state = reactive(window.__state)
window.__reactive = state
</script>
<template>
  <div style="max-width:900px;margin:24px auto">
    <ChatForm :contact="state.contact" :simpleForm="true" :alwaysWideComposer="state.wide" :chatLimitReached="false"
      :composerLock="state.lock"
      :replyLockEnabled="state.replyLock" :replyLockPingSeconds="5"
      @takeOver="window.__events.push('takeOver')"
      @replyRefused="(body) => window.__events.push({ refused: body })"
      @viewTemplate="window.__events.push('viewTemplate')" />
  </div>
</template>
`)

writeFileSync(join(tmp, 'harness.js'), `
import './tailwind.css'
import { createApp } from 'vue'
import { createI18n } from 'vue-i18n'
import Harness from './Harness.vue'

window.__requests = []
window.__events = []
window.__mount = (state) => {
    window.__state = state
    // كما في lang/en.json: المفتاح بمتغيّره يُحمَّل فيُستبدل الاسم.
    const i18n = createI18n({ legacy: false, locale: 'en', missingWarn: false, fallbackWarn: false, messages: { en: { 'This conversation is with {name}': 'This conversation is with {name}', '{name} is replying now': '{name} is replying now' } } })
    const app = createApp(Harness)
    app.config.globalProperties.window = window
    app.use(i18n).mount('#host')
}
`)

let html

try {
    const result = await build({
        configFile: false,
        root,
        logLevel: 'silent',
        plugins: [vue()],
        resolve: {
            alias: [
                { find: /^axios$/, replacement: join(tmp, 'axios-stub.js') },
                { find: /^mic-recorder-to-mp3-fixed$/, replacement: join(tmp, 'mic-stub.js') },
                { find: /^@inertiajs\/vue3$/, replacement: join(tmp, 'inertia-stub.js') },
                { find: /^vue-i18n$/, replacement: resolve(root, 'node_modules/vue-i18n') },
                { find: /^@\//, replacement: resolve(root, 'resources/js') + '/' },
            ],
        },
        define: { 'process.env.NODE_ENV': '"production"' },
        build: {
            write: false,
            minify: false,
            modulePreload: false,
            rollupOptions: { input: join(tmp, 'harness.js'), output: { format: 'iife', inlineDynamicImports: true } },
        },
    })
    const output = (Array.isArray(result) ? result[0] : result).output
    const js = output.find((chunk) => chunk.type === 'chunk').code
    const css = output.filter((asset) => asset.type === 'asset' && asset.fileName.endsWith('.css')).map((asset) => asset.source).join('\n')
    html = `<!doctype html><html dir="rtl"><head><meta charset="utf-8"><style>${css}</style></head><body><div id="host"></div><script>${js.replace(/<\/script/g, '<\\/script')}</script></body></html>`
} finally {
    rmSync(tmp, { recursive: true, force: true })
}

let checks = 0
const fail = []
const ok = (cond, msg) => {
    checks++
    if (!cond) fail.push(msg)
}

// أصل حقيقي: sendMessage يستعمل crypto.randomUUID والطابور IndexedDB.
const server = createServer((req, res) => {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' })
    res.end(html)
})
await new Promise((r) => server.listen(0, '127.0.0.1', r))
const origin = `http://127.0.0.1:${server.address().port}/`

const browser = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] })
const OPEN = { uuid: 'contact-1', is_blocked: false, is_messaging_window_open: true, channel_capabilities: {} }
const CLOSED = { uuid: 'contact-1', is_blocked: false, is_messaging_window_open: false, channel_capabilities: { templates: true } }
const LOCK = { code: 'conversation_assigned_to_other', holder: 2, name: 'سارة علي', canTakeOver: false }
const settle = (ms = 150) => new Promise((r) => setTimeout(r, ms))

const open = async (state) => {
    const page = await browser.newPage()
    await page.setViewport({ width: 1440, height: 900 })
    page.errors = []
    page.on('pageerror', (e) => page.errors.push(e.message))
    page.on('console', (m) => m.type() === 'error' && page.errors.push(m.text()))
    await page.goto(origin, { waitUntil: 'load' })
    await page.evaluate((s) => window.__mount(s), state)
    await settle()
    return page
}
const view = (page) => page.evaluate(() => {
    const banner = document.querySelector('[data-test="ownership-banner"]')
    const textarea = document.querySelector('textarea')
    return {
        banner: banner ? banner.innerText.replace(/\s+/g, ' ') : null,
        takeOver: !!document.querySelector('[data-test="take-over"]'),
        textareaVisible: !!textarea && textarea.offsetParent !== null,
        windowBanner: [...document.querySelectorAll('p')].some((p) => p.offsetParent !== null && /24|hours/i.test(p.textContent)),
        posts: window.__requests.filter((r) => r.method === 'post').length,
        sends: window.__requests.filter((r) => r.method === 'post' && !r.url.endsWith('/reply-lock')).length,
        holds: window.__requests.filter((r) => r.method === 'post' && r.url === '/chats/contact-1/reply-lock').length,
        releases: window.__requests.filter((r) => r.method === 'delete' && r.url === '/chats/contact-1/reply-lock').length,
        events: window.__events,
    }
})
const typeAndEnter = (page, text) => page.evaluate((t) => {
    const textarea = document.querySelector('textarea')
    textarea.value = t
    textarea.dispatchEvent(new Event('input', { bubbles: true }))
    textarea.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
}, text)

try {
    for (const wide of [false, true]) {
        const tag = wide ? 'wide' : 'compact'

        // ── بلا قفل: كما كان ──
        let page = await open({ contact: OPEN, wide, lock: null })
        let v = await view(page)
        ok(v.banner === null && v.textareaVisible, `${tag} no lock: the compose box is there and no banner`)
        await typeAndEnter(page, 'أهلاً')
        await settle()
        ok((await view(page)).posts === 1, `${tag} no lock: Enter sends`)

        // ── الخادم رفض: ChatForm يُبلغ الصفحة بجسم الرفض ──
        await page.evaluate(() => { window.__refuse = true })
        await typeAndEnter(page, 'رد مكرر')
        await settle()
        v = await view(page)
        const refused = v.events.find((e) => e && e.refused)
        ok(refused && refused.refused.code === 'conversation_assigned_to_other' && refused.refused.assignee.id === 2, `${tag}: a 409 is reported to the page, got ${JSON.stringify(v.events)}`)

        // الإرسال رُفض لأن زميلاً يكتب (سبقه قبل أن يصل خبره): يُبلَّغ أيضاً.
        await page.evaluate(() => { window.__refuse = 'replying'; window.__events.length = 0 })
        await typeAndEnter(page, 'رد مكرر')
        await settle()
        v = await view(page)
        const refusedTyping = v.events.find((e) => e && e.refused)
        ok(refusedTyping && refusedTyping.refused.code === 'conversation_reply_locked' && refusedTyping.refused.replying.id === 2, `${tag}: a send refused because a colleague types is reported to the page, got ${JSON.stringify(v.events)}`)
        await page.close()

        // ── مقفل لموظف ──
        page = await open({ contact: OPEN, wide, lock: LOCK })
        v = await view(page)
        ok(v.banner !== null && v.banner.includes('This conversation is with سارة علي'), `${tag} locked: the banner names the holder, got ${v.banner}`)
        ok(v.banner !== null && v.banner.includes('Only they can reply to it.'), `${tag} locked: the banner says only they reply`)
        ok(!v.textareaVisible, `${tag} locked: the compose box is hidden`)
        ok(!v.takeOver, `${tag} locked for an agent: no «Assign to me»`)
        await page.evaluate(() => {
            const textarea = document.querySelector('textarea')
            textarea.value = 'محاولة'
            textarea.dispatchEvent(new Event('input', { bubbles: true }))
            textarea.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
            textarea.form?.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
            const paste = new Event('paste', { bubbles: true })
            paste.clipboardData = { files: [new File(['x'], 'a.pdf', { type: 'application/pdf' })], items: [] }
            textarea.dispatchEvent(paste)
        })
        await settle()
        ok((await view(page)).posts === 0, `${tag} locked: nothing is sent, not by Enter, submit or paste`)
        await page.close()

        // ── مقفل لمالك أو مدير: «إسناد إليّ» ──
        page = await open({ contact: OPEN, wide, lock: { ...LOCK, canTakeOver: true } })
        v = await view(page)
        ok(v.takeOver && v.banner.includes('To reply, assign it to yourself.'), `${tag} locked for an owner: «Assign to me» is offered`)
        await page.evaluate(() => document.querySelector('[data-test="take-over"]')?.click())
        await settle()
        ok((await view(page)).events.includes('takeOver'), `${tag}: «Assign to me» asks the page to take over`)

        // القفل يُرفع لحظياً (أُسندت له): يعود الحقل.
        await page.evaluate(() => { window.__reactive.lock = null })
        await settle()
        v = await view(page)
        ok(v.banner === null && v.textareaVisible, `${tag}: lifting the lock brings the compose box back`)
        await page.close()

        // ── نافذة مغلقة ومقفلة: لافتة القفل وحدها ──
        page = await open({ contact: CLOSED, wide, lock: LOCK })
        v = await view(page)
        ok(v.banner !== null && !v.windowBanner, `${tag} closed window + locked: only the lock banner (templates are refused too), got ${JSON.stringify(v)}`)
        await page.close()

        // ── «منع ردّين في الوقت نفسه»: الكتابة تحجز، والمسح يفكّ، والإرسال يفكّه الخادم ──
        page = await open({ contact: OPEN, wide, lock: null, replyLock: true })
        const typeOnly = (text) => page.evaluate((t) => {
            const textarea = document.querySelector('textarea')
            textarea.value = t
            textarea.dispatchEvent(new Event('input', { bubbles: true }))
        }, text)
        await typeOnly('أ')
        await settle()
        v = await view(page)
        ok(v.holds === 1 && v.sends === 0, `${tag} reply lock: the first letter holds the conversation, got ${JSON.stringify(v)}`)
        await typeOnly('')
        await settle()
        ok((await view(page)).releases === 1, `${tag} reply lock: clearing the text releases it`)
        await typeOnly('أهلاً')
        await settle()
        await page.evaluate(() => document.querySelector('textarea').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true })))
        await settle()
        v = await view(page)
        ok(v.holds === 2 && v.sends === 1 && v.releases === 1, `${tag} reply lock: the reply goes out and the server releases (no extra DELETE), got ${JSON.stringify(v)}`)
        await page.close()

        // Enter قبل أن يعود طلب الحجز: يصل بعد الإرسال فيُفكّ فوراً — لا يبقى حجز معلّق.
        page = await open({ contact: OPEN, wide, lock: null, replyLock: true })
        await typeAndEnter(page, 'أهلاً')
        await settle()
        v = await view(page)
        ok(v.sends === 1 && v.holds === 1 && v.releases === 1, `${tag} reply lock: a hold that lands after the send is released, got ${JSON.stringify(v)}`)
        await page.close()

        // الخيار مطفأ: لا طلب حجز.
        page = await open({ contact: OPEN, wide, lock: null, replyLock: false })
        await typeAndEnter(page, 'أهلاً')
        await settle()
        v = await view(page)
        ok(v.holds === 0 && v.sends === 1, `${tag} reply lock off: typing holds nothing, got ${JSON.stringify(v)}`)
        await page.close()

        // زميل سبق إلى الكتابة: الخادم يرفض الحجز ⇒ تُبلَّغ الصفحة.
        page = await open({ contact: OPEN, wide, lock: null, replyLock: true })
        await page.evaluate(() => { window.__lockRefuse = true })
        await page.evaluate(() => {
            const textarea = document.querySelector('textarea')
            textarea.value = 'أ'
            textarea.dispatchEvent(new Event('input', { bubbles: true }))
        })
        await settle()
        v = await view(page)
        const lockRefused = v.events.find((e) => e && e.refused)
        ok(lockRefused && lockRefused.refused.code === 'conversation_reply_locked' && lockRefused.refused.replying.id === 2, `${tag}: a refused hold is reported to the page, got ${JSON.stringify(v.events)}`)
        await page.close()

        // زميل يكتب: لافتة باسمه مكان الحقل، بلا «إسناد إليّ»، ولا إرسال.
        page = await open({ contact: OPEN, wide, lock: { code: 'conversation_reply_locked', holder: 2, name: 'سارة علي', canTakeOver: false }, replyLock: true })
        v = await view(page)
        ok(v.banner !== null && v.banner.includes('سارة علي is replying now'), `${tag} typing lock: the banner says who is typing, got ${v.banner}`)
        ok(v.banner !== null && v.banner.includes('so the customer does not get two replies'), `${tag} typing lock: the banner says why`)
        ok(!v.textareaVisible && !v.takeOver, `${tag} typing lock: the compose box is hidden and there is nothing to take over`)
        await page.evaluate(() => {
            const textarea = document.querySelector('textarea')
            textarea.value = 'رد مكرر'
            textarea.dispatchEvent(new Event('input', { bubbles: true }))
            textarea.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
        })
        await settle()
        ok((await view(page)).sends === 0, `${tag} typing lock: nothing is sent`)
        await page.evaluate(() => { window.__reactive.lock = null })
        await settle()
        v = await view(page)
        ok(v.banner === null && v.textareaVisible, `${tag}: when she sends, the compose box comes back`)
        ok(page.errors.length === 0, `${tag} reply lock: no page errors, got ${JSON.stringify(page.errors)}`)
        await page.close()

        // ── قالب التوثيق مرفوض (200 بجسم الرفض): يُبلَّغ السببان ──
        for (const reason of ['assigned', 'replying']) {
            page = await open({ contact: CLOSED, wide, lock: null })
            await page.evaluate((r) => { window.__authReply = r }, reason)
            await page.evaluate(() => {
                const button = [...document.querySelectorAll('button')].find((b) => b.offsetParent !== null && b.textContent.trim() === 'Send Template')
                button?.click()
            })
            await settle()
            v = await view(page)
            const code = reason === 'replying' ? 'conversation_reply_locked' : 'conversation_assigned_to_other'
            ok(v.events.some((e) => e && e.refused && e.refused.code === code), `${tag}: a refused auth template (${reason}) is reported to the page, got ${JSON.stringify(v.events)}`)
            await page.evaluate(() => { window.__authReply = null })
            await page.close()
        }

        // ── نافذة مغلقة بلا قفل: لافتة النافذة كما كانت ──
        page = await open({ contact: CLOSED, wide, lock: null })
        v = await view(page)
        ok(v.banner === null && v.windowBanner, `${tag} closed window: the window banner as before`)
        ok(page.errors.length === 0, `${tag}: no page errors, got ${JSON.stringify(page.errors)}`)
        await page.close()
    }
} finally {
    await browser.close()
    server.close()
}

if (fail.length) {
    console.error(`chat-composer-ownership: ${fail.length} of ${checks} checks failed`)
    for (const f of fail) console.error(' - ' + f)
    process.exit(1)
}
console.log(`chat-composer-ownership: ${checks} checks passed`)

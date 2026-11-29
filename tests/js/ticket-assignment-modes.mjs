/**
 * كروت «طريقة إسناد المحادثات الجديدة» في صفحة إعدادات التذاكر، في Chrome حقيقي.
 *
 * التجّار لم يفهموا أسماء الأوضاع (Off / Auto / Round robin / All employees)،
 * فصار لكل وضع اسم يقول ما يحدث، ووصفٌ ومثالٌ ومتى يُختار. القيم المحفوظة
 * لم تتغيّر: manual / auto / round_robin / shared.
 *
 * يُبنى Ticket.vue بـ Vite كما في ticket-busy-notice.mjs. بدون Chrome يخرج بالرمز 3.
 */
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const chrome = process.env.CHROME_PATH || '/usr/bin/google-chrome'

let checks = 0
const fail = []
const ok = (cond, msg) => {
    checks++
    if (!cond) fail.push(msg)
}

const MODES = [
    {
        value: 'manual',
        label: 'Manual',
        description: 'New conversations are not assigned automatically. They wait in Unassigned until the owner or a manager assigns them to an employee.',
        note: 'Employees see only the conversations assigned to them, unless you let them view all chats with the option below.',
        example: 'The manager assigns order questions to Sara and returns to Ahmed.',
        when: 'When each employee handles one kind of request and one person decides who serves each customer.',
    },
    {
        value: 'auto',
        label: 'Least busy',
        description: 'Each new conversation goes to the online employee with the fewest open conversations.',
        example: 'Sara has 2 open conversations and Mohamed has 8, so new customers go to Sara until the numbers are close.',
        when: 'When there is a lot of work and some conversations take longer than others. Close conversations when they are done, because open ones are what counts.',
    },
    {
        value: 'round_robin',
        label: 'Take turns',
        description: 'New conversations go to online employees in turn: the first, then the second, then the third, then the first again.',
        example: '9 customers write to you, so Sara, Mohamed and Mona get 3 conversations each, however many open conversations each one has.',
        when: 'When conversations are similar and you want every employee to get the same number of customers.',
    },
    {
        value: 'shared',
        label: 'Shared with everyone',
        description: 'Conversations are not assigned to anyone. Every employee sees every conversation and anyone can reply.',
        example: '9 new conversations show up for Sara, Mohamed and Mona at the same time, and whoever is free first replies.',
        when: 'For a small team that answers quick, repeated questions. Turn on «First reply takes the conversation» below so two employees do not answer the same customer.',
    },
]
const HEADING = 'How new conversations are assigned'
const SUBTITLE = 'Choose who receives a new conversation when a customer writes to you.'
const FOOTNOTE = 'An online employee is one who has the platform or the app open now, including the owner and managers. A conversation that arrives when nobody is online waits in Unassigned and is not assigned later by itself.'
const CLAIM_TITLE = 'First reply takes the conversation'
const CLAIM_DESCRIPTION = 'When an employee sends the first reply in an unassigned conversation, it is assigned to them. After that only they can reply to it, and other employees see it with their name. The owner or a manager can reassign it.'
const CLAIM_WARNING = 'Conversations that are already assigned also become reply-only for their assignee.'
const REPLY_LOCK_TITLE = 'Prevent two replies at the same time'
const REPLY_LOCK_DESCRIPTION = 'When an employee starts typing a reply, the message box closes for the other employees in that conversation and they see who is replying. It opens again when the reply is sent, when the text is cleared, when they leave the conversation, or within {seconds} seconds after they stop typing.'
const EXAMPLE = 'Example'
const WHEN = 'When to choose it'
const BUSY_HINT = 'Only conversations assigned to the employee count. Replying without assigning does not, so in the Manual and Shared with everyone modes the message is sent only when nobody is online.'

// ── النصوص الجديدة مترجمة في كل ملفات اللغة ──
const NEW_KEYS = [
    HEADING, SUBTITLE, FOOTNOTE, EXAMPLE, WHEN, BUSY_HINT, CLAIM_TITLE, CLAIM_DESCRIPTION, CLAIM_WARNING,
    ...MODES.flatMap((m) => [m.label, m.description, m.example, m.when, m.note].filter(Boolean)),
]
const files = {}
for (const file of ['ar', 'en', 'default_en', 'es', 'fr', 'sw', 'tr']) {
    files[file] = JSON.parse(readFileSync(resolve(root, `lang/${file}.json`), 'utf8'))
    for (const key of NEW_KEYS) {
        ok(typeof files[file][key] === 'string' && files[file][key].trim() !== '', `${file}.json: «${key}» ناقص`)
        // vue-i18n يفسّر @ و | و { } في القيم: نصّ عادي لا يحملها.
        ok(!/[@|{}]/.test(files[file][key] ?? ''), `${file}.json: «${key}» فيه رمز يفسّره vue-i18n`)
    }
}
for (const key of NEW_KEYS) {
    ok(files.en[key] === key && files.default_en[key] === key, `en/default_en: «${key}» يساوي المفتاح`)
    ok(files.ar[key] !== key && /\p{Script=Arabic}/u.test(files.ar[key] ?? ''), `ar.json: «${key}» بلا ترجمة عربية`)
    // الجمل مترجمة فعلاً في اللغات الأخرى، لا منسوخة بالإنجليزية.
    if (key.length > 25) {
        for (const file of ['es', 'fr', 'sw', 'tr']) {
            ok(files[file][key] !== key, `${file}.json: «${key}» غير مترجم`)
        }
    }
}
ok(!/قم ب|سيتم/.test(NEW_KEYS.map((key) => files.ar[key] ?? '').join(' ')), 'ar.json: لا «قم بـ» ولا «سيتم» في النصوص الجديدة')
// «منع ردّين في الوقت نفسه»: الوصف بمتغيّر {seconds} وحده.
for (const file of Object.keys(files)) {
    ok(typeof files[file][REPLY_LOCK_TITLE] === 'string' && !/[@|{}]/.test(files[file][REPLY_LOCK_TITLE]), `${file}.json: «${REPLY_LOCK_TITLE}» ناقص أو فيه رمز`)
    const value = files[file][REPLY_LOCK_DESCRIPTION] ?? ''
    ok((value.match(/\{seconds\}/g) ?? []).length === 1 && !/[@|]/.test(value) && (value.match(/[{}]/g) ?? []).length === 2, `${file}.json: وصف «${REPLY_LOCK_TITLE}» ناقص أو بلا {seconds}`)
    if (!['en', 'default_en'].includes(file)) ok(value !== REPLY_LOCK_DESCRIPTION && files[file][REPLY_LOCK_TITLE] !== REPLY_LOCK_TITLE, `${file}.json: «${REPLY_LOCK_TITLE}» غير مترجم`)
}
ok(files.ar[REPLY_LOCK_TITLE] === 'منع ردّين في الوقت نفسه', 'ar.json: the reply lock title')
const AR_LABELS = { Manual: 'يدوي', 'Least busy': 'الأقل انشغالاً', 'Take turns': 'بالدور', 'Shared with everyone': 'مشترك للجميع' }
for (const [key, value] of Object.entries(AR_LABELS)) {
    ok(files.ar[key] === value, `ar.json: «${key}» = «${value}», got «${files.ar[key]}»`)
}

if (!existsSync(chrome)) {
    console.log(`skip: Chrome not found at ${chrome}`)
    process.exit(3)
}

const { build } = await import(resolve(root, 'node_modules/vite/dist/node/index.js'))
const { default: vue } = await import(resolve(root, 'node_modules/@vitejs/plugin-vue/dist/index.mjs'))
const { default: puppeteer } = await import(resolve(root, 'node_modules/puppeteer-core/lib/esm/puppeteer/puppeteer-core.js'))

const tmp = mkdtempSync(join(tmpdir(), 'ticket-modes-'))

writeFileSync(join(tmp, 'inertia.js'), `
import { reactive, toRaw } from 'vue'
window.__posts = []
export function useForm(initial) {
    const form = reactive({ ...initial, errors: {} })
    form.post = (url) => {
        const data = {}
        for (const key of Object.keys(initial)) data[key] = toRaw(form)[key]
        window.__posts.push({ url, data: JSON.parse(JSON.stringify(data)) })
    }
    return form
}
export const router = { visit: () => {}, post: () => {} }
`)

writeFileSync(join(tmp, 'Layout.vue'), `<template><div><slot /></div></template>`)

writeFileSync(join(tmp, 'harness.js'), `
import { createApp, h } from 'vue'
import { createI18n } from 'vue-i18n'
import Ticket from '@/Pages/User/Settings/Ticket.vue'

const props = (tickets, extra) => ({
    rows: [], filters: {}, modules: [],
    settings: { metadata: JSON.stringify({ tickets }) },
    ratingSurvey: { active: false, message: '', button_label: '', cooldown_days: 30 },
    ratingLinkValidDays: 7, ratingMaxCooldownDays: 365, ratingButtonLabelMax: 20,
    markReadAfterAutoReply: true, alwaysWideComposer: false,
    busyNotice: { active: false, message: '', default_message: '', max_open: 2, max_open_limit: 50, window_minutes: 60 },
    ...extra,
})
// الوصف بمتغيّر: vue-i18n لا يُعوّض في مفتاح غير محمّل.
const i18n = createI18n({ legacy: false, globalInjection: true, locale: 'en', messages: { en: { ${JSON.stringify(REPLY_LOCK_DESCRIPTION)}: ${JSON.stringify(REPLY_LOCK_DESCRIPTION)} } }, missingWarn: false, fallbackWarn: false })
let app
window.mountTicket = (tickets, extra = {}) => {
    if (app) app.unmount()
    window.__posts = []
    app = createApp({ render: () => h(Ticket, props(tickets, extra)) })
    app.use(i18n)
    app.mount('#host')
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
                { find: /^vue-i18n$/, replacement: resolve(root, 'node_modules/vue-i18n/dist/vue-i18n.mjs') },
                { find: '@inertiajs/vue3', replacement: join(tmp, 'inertia.js') },
                { find: /^\.\/Layout\.vue$/, replacement: join(tmp, 'Layout.vue') },
                { find: /^@\//, replacement: resolve(root, 'resources/js') + '/' },
            ],
        },
        define: { 'process.env.NODE_ENV': '"production"', __VUE_I18N_FULL_INSTALL__: true, __VUE_I18N_LEGACY_API__: false, __INTLIFY_PROD_DEVTOOLS__: false },
        build: {
            write: false,
            minify: false,
            modulePreload: false,
            rollupOptions: { input: join(tmp, 'harness.js'), output: { format: 'iife', inlineDynamicImports: true } },
        },
    })
    const output = (Array.isArray(result) ? result[0] : result).output
    const js = output.find((chunk) => chunk.type === 'chunk').code
    html = `<!doctype html><html><head><meta charset="utf-8"></head><body><div id="host"></div><script>${js.replace(/<\/script/g, '<\\/script')}</script></body></html>`
} finally {
    rmSync(tmp, { recursive: true, force: true })
}

const browser = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] })

try {
    const page = await browser.newPage()
    const errors = []
    page.on('pageerror', (e) => errors.push(e.message))
    page.on('console', (m) => m.type() === 'error' && errors.push(m.text()))
    await page.setContent(html, { waitUntil: 'load' })

    const settle = (ms = 60) => new Promise((r) => setTimeout(r, ms))
    const mount = async (tickets) => {
        await page.evaluate((t) => window.mountTicket(t), tickets)
        await settle()
    }
    const cards = () => page.evaluate(() => [...document.querySelectorAll('[data-test="assignment-mode-card"]')].map((card) => ({
        value: card.getAttribute('data-mode'),
        checked: card.getAttribute('aria-checked'),
        role: card.getAttribute('role'),
        text: card.innerText.replace(/\s+/g, ' '),
    })))
    const pageText = () => page.evaluate(() => document.body.innerText.replace(/\s+/g, ' '))
    const posts = () => page.evaluate(() => window.__posts)

    // ── التذاكر مفعّلة، الوضع المحفوظ auto ──
    await mount({ active: true, assignment_mode: 'auto', auto_assignment: true })
    const shown = await cards()
    ok(shown.length === 4, `four cards, got ${shown.length}`)
    ok(JSON.stringify(shown.map((c) => c.value)) === JSON.stringify(MODES.map((m) => m.value)), `cards in order manual/auto/round_robin/shared, got ${JSON.stringify(shown.map((c) => c.value))}`)
    MODES.forEach((mode, i) => {
        const text = shown[i]?.text ?? ''
        ok(text.includes(mode.label), `${mode.value}: label «${mode.label}»`)
        ok(text.includes(mode.description), `${mode.value}: description`)
        ok(text.includes(`${EXAMPLE}: ${mode.example}`), `${mode.value}: example line, got «${text}»`)
        ok(text.includes(`${WHEN}: ${mode.when}`), `${mode.value}: when-to-choose line`)
        if (mode.note) ok(text.includes(mode.note), `${mode.value}: note`)
        ok(shown[i]?.role === 'radio', `${mode.value}: the card is a radio for screen readers`)
    })
    ok(shown.map((c) => c.checked).join() === 'false,true,false,false', `auto is the checked card, got ${shown.map((c) => c.checked).join()}`)

    const text = await pageText()
    ok(text.includes(HEADING) && text.includes(SUBTITLE), 'the section heading and subtitle are the new ones')
    ok(text.includes(FOOTNOTE), 'the online footnote is shown')
    for (const old of ['Auto assignment', 'Use auto-assignment rules to evenly distribute chats among agents automatically.', 'Round robin', 'All employees', 'Team members pick conversations manually from Unassigned folder.']) {
        ok(!text.includes(old), `old text «${old}» is gone from the page`)
    }
    ok(!/(^| )Off( |$)/.test(shown[0]?.text ?? ''), 'the manual card is not called Off')

    // ── الضغط على كل كارت يحفظ القيمة القديمة نفسها ──
    for (const mode of MODES) {
        await mount({ active: true, assignment_mode: 'manual' })
        await page.evaluate((value) => document.querySelector(`[data-test="assignment-mode-card"][data-mode="${value}"]`)?.click(), mode.value)
        await settle()
        const sent = await posts()
        const data = sent[sent.length - 1]?.data ?? {}
        ok(sent.length === 1 && sent[0].url === '/settings/tickets', `${mode.value}: one save, got ${sent.length}`)
        ok(data.assignment_mode === mode.value, `${mode.value}: assignment_mode sent, got ${data.assignment_mode}`)
        ok(data.auto_assignment === ['auto', 'round_robin'].includes(mode.value), `${mode.value}: auto_assignment = ${['auto', 'round_robin'].includes(mode.value)}, got ${data.auto_assignment}`)
    }

    // ── لوحة المفاتيح: الكارت قابل للتركيز ويُختار بالمسافة ──
    await mount({ active: true, assignment_mode: 'manual' })
    const focused = await page.evaluate(() => {
        const card = document.querySelector('[data-test="assignment-mode-card"][data-mode="shared"]')
        card?.focus()
        return !!card && document.activeElement === card
    })
    ok(focused, 'keyboard: the card can take focus')
    await page.keyboard.press('Space')
    await settle()
    const keyed = await posts()
    ok(keyed[keyed.length - 1]?.data.assignment_mode === 'shared', `keyboard: Space selects the focused card, got ${JSON.stringify(keyed.map((p) => p.data.assignment_mode))}`)

    // ── تذكرة قديمة بلا assignment_mode: يُستنتج من auto_assignment كما كان ──
    await mount({ active: true, auto_assignment: true })
    ok((await cards()).find((c) => c.value === 'auto')?.checked === 'true', 'legacy auto_assignment=true still shows Least busy as checked')
    await mount({ active: true })
    ok((await cards()).find((c) => c.value === 'manual')?.checked === 'true', 'no mode saved: Manual is checked')

    // ── التذاكر مطفأة: لا كروت ──
    await mount({ active: false })
    ok((await cards()).length === 0, 'tickets off: the cards are hidden')

    // ── «أول من يرد يستلم المحادثة»: في «يدوي» و«مشترك للجميع» وحدهما ──
    const claimCard = () => page.evaluate(() => {
        const card = document.querySelector('[data-test="claim-on-reply-card"]')
        const toggle = card?.querySelector('[role="switch"]')
        return card ? { checked: toggle?.getAttribute('aria-checked') ?? null, label: toggle?.getAttribute('aria-label') ?? null, text: card.innerText.replace(/\s+/g, ' ') } : null
    })
    const mountWith = async (tickets, extra) => {
        await page.evaluate((t, e) => window.mountTicket(t, e), tickets, extra)
        await settle()
    }
    for (const mode of ['shared', 'manual']) {
        await mountWith({ active: true, assignment_mode: mode }, { claimOnReply: false })
        const card = await claimCard()
        ok(card !== null, `${mode}: the claim option is shown`)
        ok(card?.checked === 'false', `${mode}: off by default, got ${card?.checked}`)
        ok(card?.label === CLAIM_TITLE, `${mode}: the switch has an accessible name`)
        ok((card?.text ?? '').includes(CLAIM_DESCRIPTION) && (card?.text ?? '').includes(CLAIM_WARNING), `${mode}: the card explains it and warns about current assignments`)
    }
    for (const mode of ['auto', 'round_robin']) {
        await mountWith({ active: true, assignment_mode: mode }, { claimOnReply: true })
        ok((await claimCard()) === null, `${mode}: the claim option is hidden (the system assigns by itself)`)
    }
    await mountWith({ active: true, assignment_mode: 'shared' }, { claimOnReply: false })
    await page.evaluate(() => document.querySelector('[data-test="claim-on-reply-card"] [role="switch"]')?.click())
    await settle()
    let sentClaim = await posts()
    ok(sentClaim.length === 1 && sentClaim[0].data.claim_on_reply === true, `turning it on saves claim_on_reply=true, got ${JSON.stringify(sentClaim.map((p) => p.data.claim_on_reply))}`)
    ok((await claimCard())?.checked === 'true', 'the switch shows on')
    await page.evaluate(() => document.querySelector('[data-test="claim-on-reply-card"] [role="switch"]')?.click())
    await settle()
    sentClaim = await posts()
    ok(sentClaim[1]?.data.claim_on_reply === false, 'turning it off saves claim_on_reply=false')
    await mountWith({ active: true, assignment_mode: 'shared' }, { claimOnReply: true })
    ok((await claimCard())?.checked === 'true', 'a saved option opens on')
    // صفحة من خادم أقدم بلا الـ prop: مطفأ ولا تنكسر.
    await mountWith({ active: true, assignment_mode: 'shared' }, {})
    ok((await claimCard())?.checked === 'false', 'no prop: the option opens off')

    // ── «منع ردّين في الوقت نفسه»: في كل الأوضاع، والتذاكر مطفأة أيضاً ──
    const lockCard = () => page.evaluate(() => {
        const card = document.querySelector('[data-test="reply-lock-card"]')
        const toggle = card?.querySelector('[role="switch"]')
        return card ? { checked: toggle?.getAttribute('aria-checked') ?? null, label: toggle?.getAttribute('aria-label') ?? null, text: card.innerText.replace(/\s+/g, ' ') } : null
    })
    for (const tickets of [{ active: false }, ...['manual', 'auto', 'round_robin', 'shared'].map((mode) => ({ active: true, assignment_mode: mode }))]) {
        await mountWith(tickets, { replyLock: false, replyLockSeconds: 15 })
        const card = await lockCard()
        const tag = tickets.active ? tickets.assignment_mode : 'tickets off'
        ok(card !== null, `${tag}: the reply lock option is shown`)
        ok(card?.checked === 'false', `${tag}: the reply lock is off by default`)
        ok(card?.label === REPLY_LOCK_TITLE, `${tag}: the reply lock switch has an accessible name`)
        ok((card?.text ?? '').includes(REPLY_LOCK_DESCRIPTION.replace('{seconds}', '15')), `${tag}: the card explains it with the server's seconds, got ${card?.text}`)
    }
    await mountWith({ active: true, assignment_mode: 'auto' }, { replyLock: false, replyLockSeconds: 15 })
    await page.evaluate(() => document.querySelector('[data-test="reply-lock-card"] [role="switch"]')?.click())
    await settle()
    let sentLock = await posts()
    ok(sentLock.length === 1 && sentLock[0].data.reply_lock === true, `turning it on saves reply_lock=true, got ${JSON.stringify(sentLock.map((p) => p.data.reply_lock))}`)
    ok((await lockCard())?.checked === 'true', 'the reply lock switch shows on')
    await page.evaluate(() => document.querySelector('[data-test="reply-lock-card"] [role="switch"]')?.click())
    await settle()
    sentLock = await posts()
    ok(sentLock[1]?.data.reply_lock === false, 'turning it off saves reply_lock=false')
    await mountWith({ active: false }, { replyLock: true, replyLockSeconds: 15 })
    ok((await lockCard())?.checked === 'true', 'a saved reply lock opens on')
    await mountWith({ active: true, assignment_mode: 'shared' }, {})
    ok((await lockCard())?.checked === 'false', 'no prop: the reply lock opens off')

    ok(errors.length === 0, `no page errors, got ${JSON.stringify(errors)}`)
} finally {
    await browser.close()
}

if (fail.length) {
    console.error(`ticket-assignment-modes: ${fail.length} of ${checks} checks failed`)
    for (const f of fail) console.error(' - ' + f)
    process.exit(1)
}
console.log(`ticket-assignment-modes: ${checks} checks passed`)

/**
 * كارت «إرسال رسالة عند انشغال جميع الموظفين» في صفحة إعدادات التذاكر، في Chrome حقيقي.
 *
 * تُبنى Ticket.vue بـ Vite و@vitejs/plugin-vue كما في التطبيق. useForm بديلٌ
 * يسجّل كل post بما فيه من حقول، وLayout.vue بديلٌ يعرض المحتوى وحده.
 * يُفحص: الكارت يظهر مع التذاكر فقط، والمفتاح يحفظ فوراً، والنص والحدّ
 * يُحفظان بزرّ «حفظ» بأسماء الحقول التي يقرؤها الخادم.
 *
 * يحتاج Chrome (CHROME_PATH أو /usr/bin/google-chrome). بدونه يخرج بالرمز 3.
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

// ── النصوص الجديدة مترجمة في كل ملفات اللغة ──
const KEYS = [
    'Send a message when all employees are busy',
    'When a customer starts talking (a new conversation, or a message after more than an hour of silence) and every online employee already has the set number of active conversations, or nobody is online, the customer receives this message.',
    'Active conversations per employee',
    'An active conversation is open, assigned to the employee, and the customer wrote in it during the last {minutes} minutes. Offline employees are not counted.',
    'Contact fields work in the text, for example',
    'Leave it empty to send the default text.',
    'If a flow has a Transfer to an employee step with its own message, the customer may receive both.',
    'Only conversations assigned to the employee count. Replying without assigning does not, so in the Manual and Shared with everyone modes the message is sent only when nobody is online.',
    // مفتاح قديم يستعمله الكارت، وكان مترجماً في ar.json وحده.
    'Message text',
    // مع «أول من يرد يستلم المحادثة» الرد يُسند، فيُحتسب.
    'Only conversations assigned to the employee count. With «First reply takes the conversation» on, the first reply assigns the conversation, so it counts too.',
]
for (const file of ['ar', 'en', 'default_en', 'es', 'fr', 'sw', 'tr']) {
    const messages = JSON.parse(readFileSync(resolve(root, `lang/${file}.json`), 'utf8'))
    for (const key of KEYS) {
        ok(typeof messages[key] === 'string' && messages[key].trim() !== '', `${file}.json: «${key}» ناقص`)
    }
}
const ar = JSON.parse(readFileSync(resolve(root, 'lang/ar.json'), 'utf8'))
for (const key of KEYS) {
    ok(ar[key] !== key && /\p{Script=Arabic}/u.test(ar[key] ?? ''), `ar.json: «${key}» بلا ترجمة عربية`)
}
ok(!/قم ب|سيتم/.test(KEYS.map((key) => ar[key] ?? '').join(' ')), 'ar.json: لا «قم بـ» ولا «سيتم» في النصوص الجديدة')
ok(KEYS.every((key) => !key.includes('{minutes}') || (ar[key] ?? '').includes('{minutes}')), 'ar.json: المتغيّر {minutes} محفوظ')

if (!existsSync(chrome)) {
    console.log(`skip: Chrome not found at ${chrome}`)
    process.exit(3)
}

const { build } = await import(resolve(root, 'node_modules/vite/dist/node/index.js'))
const { default: vue } = await import(resolve(root, 'node_modules/@vitejs/plugin-vue/dist/index.mjs'))
const { default: puppeteer } = await import(resolve(root, 'node_modules/puppeteer-core/lib/esm/puppeteer/puppeteer-core.js'))

const tmp = mkdtempSync(join(tmpdir(), 'ticket-busy-'))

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

const props = (tickets, busy, extra = {}) => ({
    rows: [], filters: {}, modules: [],
    settings: { metadata: JSON.stringify({ tickets }) },
    ratingSurvey: { active: false, message: '', button_label: '', cooldown_days: 30 },
    ratingLinkValidDays: 7, ratingMaxCooldownDays: 365, ratingButtonLabelMax: 20,
    markReadAfterAutoReply: true, alwaysWideComposer: false,
    busyNotice: busy,
    ...extra,
})
const i18n = createI18n({ legacy: false, globalInjection: true, locale: 'en', messages: { en: {} }, missingWarn: false, fallbackWarn: false })
let app
window.mountTicket = (tickets, busy, extra) => {
    if (app) app.unmount()
    window.__posts = []
    app = createApp({ render: () => h(Ticket, props(tickets, busy, extra)) })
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

const TITLE = KEYS[0]
const DEFAULT_TEXT = 'نظراً لانشغال جميع موظفينا بخدمة عملاء آخرين، سنتواصل معك قريباً.'
const busy = (fields = {}) => ({ active: false, message: 'كل موظفينا مشغولون', default_message: DEFAULT_TEXT, max_open: 2, max_open_limit: 50, window_minutes: 60, ...fields })

const browser = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] })

try {
    const page = await browser.newPage()
    const errors = []
    page.on('pageerror', (e) => errors.push(e.message))
    page.on('console', (m) => m.type() === 'error' && errors.push(m.text()))
    await page.setContent(html, { waitUntil: 'load' })

    const settle = (ms = 60) => new Promise((r) => setTimeout(r, ms))
    const mount = async (tickets, notice, extra = {}) => {
        await page.evaluate((t, b, e) => window.mountTicket(t, b, e), tickets, notice, extra)
        await settle()
    }
    const card = () => page.evaluate((title) => {
        const heading = [...document.querySelectorAll('h4')].find((h) => h.textContent.trim() === title)
        if (!heading) return null
        const box = heading.closest('[data-test="busy-notice-card"]')
        const toggle = box?.querySelector('[role="switch"]')
        const textarea = box?.querySelector('textarea')
        const number = box?.querySelector('input[type="number"]')
        return {
            inCard: !!box,
            checked: toggle?.getAttribute('aria-checked') ?? null,
            label: toggle?.getAttribute('aria-label') ?? null,
            message: textarea ? textarea.value : null,
            placeholder: textarea?.getAttribute('placeholder') ?? null,
            max: number ? number.value : null,
            min: number?.getAttribute('min') ?? null,
            maxAttr: number?.getAttribute('max') ?? null,
            text: box?.innerText ?? '',
        }
    }, TITLE)
    const posts = () => page.evaluate(() => window.__posts)

    // ── التذاكر مطفأة: لا كارت (الرسالة تعتمد على التذاكر) ──
    await mount({ active: false }, busy())
    ok((await card()) === null, 'tickets off: the card is hidden')

    // ── التذاكر مفعّلة والخيار مطفأ: كارت بمفتاح مطفأ بلا حقول ──
    await mount({ active: true, assignment_mode: 'auto' }, busy())
    let c = await card()
    ok(c && c.inCard, 'tickets on: the card is shown')
    ok(c && c.checked === 'false', `off: the switch is off, got ${c?.checked}`)
    ok(c && c.label === TITLE, 'off: the switch has an accessible name')
    ok(c && c.message === null && c.max === null, 'off: the text and the limit are hidden')

    // ── تفعيل: يُحفظ فوراً بالحقول الثلاثة ──
    const toggled = await page.evaluate((title) => {
        const heading = [...document.querySelectorAll('h4')].find((h) => h.textContent.trim() === title)
        const toggle = heading?.closest('[data-test="busy-notice-card"]')?.querySelector('[role="switch"]')
        if (!toggle) return false
        toggle.click()
        return true
    }, TITLE)
    ok(toggled, 'switch: found in the card')
    await settle()
    let sent = await posts()
    ok(sent.length === 1 && sent[0].url === '/settings/tickets', `switch: one save to /settings/tickets, got ${JSON.stringify(sent.map((p) => p.url))}`)
    ok(sent[0]?.data.busy_notice_active === true, `switch: busy_notice_active=true, got ${JSON.stringify(sent[0]?.data)}`)
    ok(sent[0]?.data.busy_notice_message === 'كل موظفينا مشغولون' && sent[0]?.data.busy_notice_max_open === 2, 'switch: the saved text and limit are sent unchanged')
    c = (await card()) ?? {}
    ok(c.checked === 'true', 'on: the switch shows on')
    ok(c.message === 'كل موظفينا مشغولون', `on: the text is prefilled, got ${c.message}`)
    ok(c.max === '2' && c.min === '1' && c.maxAttr === '50', `on: the limit is 2 within 1..50, got ${c.max} ${c.min} ${c.maxAttr}`)
    ok((c.text ?? '').includes('{first_name}'), 'on: the hint shows how to use contact fields')

    // ── تعديل النص والحدّ ثم «حفظ» ──
    const edited = await page.evaluate((title) => {
        const box = [...document.querySelectorAll('h4')].find((h) => h.textContent.trim() === title)?.closest('[data-test="busy-notice-card"]')
        const textarea = box?.querySelector('textarea')
        const number = box?.querySelector('input[type="number"]')
        const save = box && [...box.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Save')
        if (!textarea || !number || !save) return false
        textarea.value = 'نعود إليك خلال دقائق'
        textarea.dispatchEvent(new Event('input', { bubbles: true }))
        number.value = '4'
        number.dispatchEvent(new Event('input', { bubbles: true }))
        save.click()
        return true
    }, TITLE)
    ok(edited, 'save: the text, the limit and Save are in the card')
    await settle()
    sent = await posts()
    const last = sent[sent.length - 1]?.data ?? {}
    ok(sent.length === 2, `save: one more request, got ${sent.length}`)
    ok(last.busy_notice_message === 'نعود إليك خلال دقائق', `save: the new text is sent, got ${last.busy_notice_message}`)
    ok(last.busy_notice_max_open === 4, `save: the limit is sent as a number, got ${JSON.stringify(last.busy_notice_max_open)}`)
    ok(last.busy_notice_active === true && last.active === true, 'save: the rest of the form goes with it')

    // ── خانة N فارغة أو خارج الحدود: تُضبط قبل أي حفظ، فلا يرفض الخادم الصفحة كلها ──
    // (كان مسحها ثم إيقاف المفتاح يُرجع 422 ويبقى الخيار مفعّلاً على الخادم.)
    const setMaxThen = (value, action) => page.evaluate((title, v, a) => {
        const box = [...document.querySelectorAll('h4')].find((h) => h.textContent.trim() === title)?.closest('[data-test="busy-notice-card"]')
        const number = box?.querySelector('input[type="number"]')
        if (!number) return false
        number.value = v
        number.dispatchEvent(new Event('input', { bubbles: true }))
        const button = a === 'save'
            ? [...box.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Save')
            : box.querySelector('[role="switch"]')
        button.click()
        return true
    }, TITLE, value, action)
    const lastPost = async () => { const all = await posts(); return all[all.length - 1]?.data ?? {} }

    await mount({ active: true }, busy({ active: true, max_open: 3 }))
    ok(await setMaxThen('', 'switch'), 'clear: the limit field is there')
    await settle()
    let posted = await lastPost()
    ok(posted.busy_notice_active === false && posted.busy_notice_max_open === 3, `clear then off: the saved limit (3) is sent, got ${JSON.stringify(posted.busy_notice_max_open)}`)

    for (const [typed, expected] of [['0', 1], ['-4', 1], ['75', 50], ['2.6', 3], ['abc', 3]]) {
        await mount({ active: true }, busy({ active: true, max_open: 3 }))
        await setMaxThen(typed, 'save')
        await settle()
        posted = await lastPost()
        ok(posted.busy_notice_max_open === expected, `typed ${typed}: sent ${expected}, got ${JSON.stringify(posted.busy_notice_max_open)}`)
    }

    // التوضيح: المسندة وحدها تُحتسب.
    await mount({ active: true }, busy({ active: true }))
    c = (await card()) ?? {}
    ok((c.text ?? '').includes(KEYS[7]), 'hint: only assigned conversations count')

    // مع «أول من يرد يستلم المحادثة» في «يدوي» و«مشترك» الرد يُسند فيُحتسب؛
    // وفي الوضعين الآخرين لا استلام بالرد، فالجملة كما كانت.
    const CLAIM_HINT = KEYS[KEYS.length - 1]
    for (const [mode, claim, expected] of [
        ['shared', true, CLAIM_HINT], ['manual', true, CLAIM_HINT],
        ['auto', true, KEYS[7]], ['round_robin', true, KEYS[7]],
        ['shared', false, KEYS[7]], ['manual', false, KEYS[7]],
    ]) {
        await mount({ active: true, assignment_mode: mode }, busy({ active: true }), { claimOnReply: claim })
        c = (await card()) ?? {}
        const other = expected === CLAIM_HINT ? KEYS[7] : CLAIM_HINT
        ok((c.text ?? '').includes(expected) && !(c.text ?? '').includes(other), `hint (${mode}, claim ${claim}): shows the right sentence`)
    }

    // يتبع المفتاح وهو يُقلب في الصفحة، لا ما حُفظ وحده.
    await mount({ active: true, assignment_mode: 'shared' }, busy({ active: true }), { claimOnReply: false })
    await page.evaluate(() => [...document.querySelectorAll('[role="switch"]')].find((el) => el.getAttribute('aria-label') === 'First reply takes the conversation')?.click())
    await settle()
    c = (await card()) ?? {}
    ok((c.text ?? '').includes(CLAIM_HINT), 'hint follows the claim switch as it is flipped')

    // ── النص الافتراضي placeholder لا قيمة: الخانة الفارغة تُحفظ فارغة ──
    await mount({ active: true }, busy({ active: true, message: '' }))
    c = (await card()) ?? {}
    ok(c.message === '' && c.placeholder === DEFAULT_TEXT, `default text: shown as a placeholder, not filled in, got ${JSON.stringify([c.message, c.placeholder])}`)
    await setMaxThen('3', 'save')
    await settle()
    posted = await lastPost()
    ok(posted.busy_notice_message === '', `default text: an untouched field is sent empty, got ${JSON.stringify(posted.busy_notice_message)}`)

    // ── محفوظ مفعّلاً: يُفتح مفعّلاً ──
    await mount({ active: true }, busy({ active: true, message: 'نص محفوظ', max_open: 7 }))
    c = (await card()) ?? {}
    ok(c.checked === 'true' && c.message === 'نص محفوظ' && c.max === '7', `saved on: opens with the saved values, got ${JSON.stringify(c)}`)

    // ── صفحة بلا prop (خادم أقدم): لا تنكسر ──
    await mount({ active: true }, undefined)
    c = await card()
    ok(c && c.checked === 'false', 'no prop: the card opens off')

    ok(errors.length === 0, `no page errors, got ${JSON.stringify(errors)}`)
} finally {
    await browser.close()
}

if (fail.length) {
    console.error(`ticket-busy-notice: ${fail.length} of ${checks} checks failed`)
    for (const f of fail) console.error(' - ' + f)
    process.exit(1)
}
console.log(`ticket-busy-notice: ${checks} checks passed`)

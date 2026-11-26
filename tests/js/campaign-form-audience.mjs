/**
 * «إرسال إلى» داخل نموذج الحملة الحقيقي (CampaignForm)، في Chrome.
 *
 * يُبنى النموذج بـ Vite كما في التطبيق، وuseForm بديلٌ يسجّل ما يُرسَل بعد
 * transform — فيُفحص العقد مع الخادم: audience، والمجموعة أو contact_uuids
 * نصّ JSON، وأن «كل جهات الاتصال» لم يعد خياراً.
 *
 * يحتاج Chrome (CHROME_PATH أو /usr/bin/google-chrome). بدونه يخرج بالرمز 3.
 */
import { existsSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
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

const tmp = mkdtempSync(join(tmpdir(), 'campaign-form-'))

writeFileSync(join(tmp, 'axios.js'), `
window.__requests = []
const axios = {
    get(url, config = {}) {
        return new Promise((resolve, reject) => {
            window.__requests.push({ url, params: JSON.parse(JSON.stringify(config.params ?? {})), resolve, reject })
        })
    },
    delete() { return Promise.resolve({ data: {} }) },
}
window.__respond = (index, data) => window.__requests[index].resolve({ data })
export default axios
`)

// useForm بديلاً: post يسجّل الحمولة بعد transform كما يفعل Inertia.
writeFileSync(join(tmp, 'inertia.js'), `
import { defineComponent, h, reactive } from 'vue'
window.__posts = []
export function useForm(initial) {
    let transformer = (data) => data
    const form = reactive({
        ...JSON.parse(JSON.stringify(initial)),
        errors: {},
        transform(fn) { transformer = fn; return form },
        post(url, options = {}) {
            const data = {}
            for (const key of Object.keys(initial)) data[key] = form[key]
            window.__posts.push({ url, payload: JSON.parse(JSON.stringify(transformer(data))) })
            options.onFinish?.()
        },
    })
    window.__form = form
    window.__formInitial = JSON.parse(JSON.stringify(initial))
    return form
}
export const Link = defineComponent({
    props: { href: String },
    setup(props, { slots }) { return () => h('a', { href: props.href, onClick: (e) => e.preventDefault() }, slots.default?.()) },
})
export const router = { visit: () => {}, post: () => {} }
export const usePage = () => ({ props: {} })
`)

writeFileSync(join(tmp, 'harness.js'), `
import { createApp, h } from 'vue'
import { createI18n } from 'vue-i18n'
import en from '${resolve(root, 'lang/en.json')}'
import CampaignForm from '@/Components/CampaignForm.vue'

const channel = (value, label) => ({ value, label, connected: true, coming_soon: false, rules: { text_max: 4096 }, connect_url: null })
const i18n = createI18n({ legacy: false, globalInjection: true, locale: 'en', messages: { en }, missingWarn: false, fallbackWarn: false })
const app = createApp({
    render: () => h(CampaignForm, {
        templates: [],
        contactGroups: [{ uuid: 'g-1', name: 'VIP' }, { uuid: 'g-2', name: 'Eid' }],
        settings: { metadata: JSON.stringify({ whatsapp: { phone_number_id: '1' } }) },
        campaignChannels: [channel('whatsapp', 'WhatsApp'), channel('telegram', 'Telegram')],
        maxSelectedContacts: 300,
    }),
})
app.use(i18n)
app.mount('#host')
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
                { find: /^axios$/, replacement: join(tmp, 'axios.js') },
                { find: /^vue-i18n$/, replacement: resolve(root, 'node_modules/vue-i18n/dist/vue-i18n.mjs') },
                { find: '@inertiajs/vue3', replacement: join(tmp, 'inertia.js') },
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

const contact = (n, fields = {}) => ({ uuid: `c-${n}`, full_name: `عميل ${n}`, phone: `+96650000000${n}`, email: null, opted_out: false, selectable: true, groups: [], ...fields })
const pageOf = (data) => ({ data, current_page: 1, last_page: 1, total: data.length, per_page: 20 })

const browser = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] })

try {
    const page = await browser.newPage()
    const errors = []
    page.on('pageerror', (e) => errors.push(e.message))
    page.on('console', (m) => m.type() === 'error' && errors.push(m.text()))
    await page.setContent(html, { waitUntil: 'load' })

    const settle = (ms = 150) => new Promise((r) => setTimeout(r, ms))
    const requests = () => page.evaluate(() => window.__requests.map(({ url, params }) => ({ url, params })))
    const respond = (index, data) => page.evaluate((i, d) => window.__respond(i, d), index, data)
    const posts = () => page.evaluate(() => window.__posts)
    const audienceText = () => page.evaluate(() => document.querySelector('[data-test="campaign-audience"]')?.innerText ?? null)
    const chooseAudience = (label) => page.evaluate((l) => {
        const option = [...document.querySelectorAll('[data-test="campaign-audience"] [role="radiogroup"] label')].find((el) => el.innerText.trim() === l)
        if (!option) throw new Error('no audience option: ' + l)
        option.querySelector('input').click()
    }, label)
    const submit = () => page.evaluate(() => {
        // حدث submit مباشرةً: التحقّق الأصلي للمتصفّح (الحقول المطلوبة) خارج ما نختبره.
        document.querySelector('form').dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }))
    })
    const openGroupSelect = () => page.evaluate(() => {
        document.querySelector('[data-test="campaign-audience"] button[id^="headlessui-listbox-button"]').click()
    })
    const groupOptionLabels = () => page.evaluate(() => [...document.querySelectorAll('[data-test="campaign-audience"] [role="option"]')].map((el) => el.innerText.trim()))
    const chooseGroup = (label) => page.evaluate((l) => {
        const option = [...document.querySelectorAll('[data-test="campaign-audience"] [role="option"]')].find((el) => el.innerText.trim() === l)
        option.click()
    }, label)

    await settle()

    // ── الوضع الافتراضي: مجموعة، بلا «كل جهات الاتصال» ──
    const text = await audienceText()
    ok(text && text.includes('Send to a group') && text.includes('Send to specific contacts'), `audience: two modes, got ${text}`)
    ok((await requests()).length === 0, 'group mode: the contact list is not fetched')
    await openGroupSelect()
    await settle()
    const labels = await groupOptionLabels()
    ok(JSON.stringify(labels) === '["VIP","Eid"]', `group mode: only the groups, no All contacts, got ${JSON.stringify(labels)}`)
    await chooseGroup('Eid')
    await settle()

    await page.evaluate(() => { window.__form.name = 'عرض' })
    await submit()
    await settle()
    let sent = await posts()
    ok(sent.length === 1 && sent[0].url === '/campaigns', `submit: posts to /campaigns, got ${JSON.stringify(sent)}`)
    ok(sent[0]?.payload.audience === 'group' && sent[0]?.payload.contacts === 'g-2' && sent[0]?.payload.contact_uuids === null,
        `group payload: audience, group uuid and no list, got ${JSON.stringify(sent[0]?.payload)}`)

    // ── جهات اتصال محددة ──
    await chooseAudience('Send to specific contacts')
    await settle()
    let sentRequests = await requests()
    ok(sentRequests.length === 1 && sentRequests[0].url === '/campaigns/recipients' && sentRequests[0].params.channel === 'whatsapp',
        `contacts mode: the picker loads the campaign channel, got ${JSON.stringify(sentRequests)}`)
    ok((await page.evaluate(() => document.querySelector('[data-test="campaign-audience"] button[id^="headlessui-listbox-button"]'))) === null, 'contacts mode: the group select is hidden')
    await respond(0, pageOf([contact(1), contact(2), contact(3)]))
    await settle()
    for (const uuid of ['c-1', 'c-3']) {
        await page.evaluate((u) => document.querySelector(`[data-test="recipient-row"][data-uuid="${u}"] [data-test="recipient-checkbox"]`).click(), uuid)
        await settle(50)
    }

    await submit()
    await settle()
    sent = await posts()
    ok(sent[1]?.payload.audience === 'contacts' && sent[1]?.payload.contact_uuids === '["c-1","c-3"]' && sent[1]?.payload.contacts === null,
        `contacts payload: the list as one JSON string, group cleared, got ${JSON.stringify(sent[1]?.payload)}`)

    // ── خطأ الخادم على القائمة يظهر تحت المنتقي ──
    await page.evaluate(() => { window.__form.errors = { contact_uuids: 'Select at least one contact.' } })
    await settle()
    ok((await page.evaluate(() => document.querySelector('[data-test="recipient-error"]')?.innerText)) === 'Select at least one contact.', 'server error: shown under the picker')

    // ── تغيير القناة يمسح الاختيار ويعيد القائمة ──
    await page.evaluate(() => {
        const option = [...document.querySelectorAll('[role="radio"]')].find((el) => el.innerText.includes('Telegram'))
        option.click()
    })
    await settle()
    sentRequests = await requests()
    ok(sentRequests.length === 2 && sentRequests[1].params.channel === 'telegram', `channel: the list reloads for Telegram, got ${JSON.stringify(sentRequests[1])}`)
    await respond(1, pageOf([]))
    await submit()
    await settle()
    sent = await posts()
    ok(sent[2]?.payload.contact_uuids === '[]' && sent[2]?.payload.channel === 'telegram', `channel: the selection was cleared, got ${JSON.stringify(sent[2]?.payload)}`)

    // ── تغيير القناة والمنتقي مخفيّ (وضع المجموعة) يمسح الاختيار أيضاً ──
    await chooseAudience('Send to specific contacts')
    await settle()
    await page.evaluate(() => {
        const option = [...document.querySelectorAll('[role="radio"]')].find((el) => el.innerText.includes('WhatsApp'))
        option.click()
    })
    await settle()
    sentRequests = await requests()
    await respond(sentRequests.length - 1, pageOf([contact(1)]))
    await settle()
    await page.evaluate(() => document.querySelector('[data-test="recipient-row"][data-uuid="c-1"] [data-test="recipient-checkbox"]').click())
    await settle()
    await chooseAudience('Send to a group')
    await settle()
    await page.evaluate(() => {
        const option = [...document.querySelectorAll('[role="radio"]')].find((el) => el.innerText.includes('Telegram'))
        option.click()
    })
    await settle()
    await chooseAudience('Send to specific contacts')
    await settle()
    ok((await page.evaluate(() => document.querySelectorAll('[data-test="recipient-selected-item"]').length)) === 0,
        'channel: a WhatsApp selection does not survive a switch to Telegram made in group mode')
    await submit()
    await settle()
    sent = await posts()
    ok(sent[sent.length - 1]?.payload.contact_uuids === '[]', `channel: nothing stale is sent, got ${JSON.stringify(sent[sent.length - 1]?.payload)}`)

    // ── خارج نموذج الحملة (المحادثة) لا يُضاف audience إلى الطلب ──
    ok(!('audience' in (await page.evaluate(() => window.__formInitial))), 'chat form: audience is not part of the template form data')

    ok(errors.length === 0, 'page errors: ' + errors.join('; '))
} finally {
    await browser.close()
}

if (fail.length) {
    console.error('✗ ' + fail.join('\n✗ '))
    process.exit(1)
}

console.log(`✓ campaign-form-audience: ${checks} checks`)

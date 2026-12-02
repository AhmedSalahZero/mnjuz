/**
 * ملف ترويسة القالب داخل نموذج الحملة الحقيقي (CampaignForm)، في Chrome.
 *
 * الشكوى: صورة القالب لا تظهر في صفحة الحملة وتُطلب من جديد كل مرّة. الملف
 * الآن مختار من البداية في الحملة والمحادثة، ويُستبدل بالرفع أو بملف سابق.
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

const tmp = mkdtempSync(join(tmpdir(), 'campaign-template-media-'))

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
            form.errors = window.__nextErrors ?? {}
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

const i18n = createI18n({ legacy: false, globalInjection: true, locale: 'en', messages: { en }, missingWarn: false, fallbackWarn: false })
const settings = { metadata: JSON.stringify({ whatsapp: { phone_number_id: '1' } }) }
const template = (uuid) => ({ uuid, name: uuid, language: 'ar' })
const common = { templates: ['with-file', 'other-file', 'no-file', 'pdf-file'].map(template), contactGroups: [], settings }
const pages = {
    campaign: { ...common, campaignChannels: [{ value: 'whatsapp', label: 'WhatsApp', connected: true, coming_soon: false, rules: { text_max: 4096 }, connect_url: null }] },
    chat: { ...common, isCampaignFlow: false, contact: 'c-1', displayCancelBtn: false, displayTitle: true, scheduleTemplate: false },
    settings: { ...common, isCampaignFlow: false, submitEnabled: false, showTemplateSelector: false, initialTemplate: 'with-file' },
}
window.__closed = 0
window.__parameters = null
const app = createApp({
    render: () => h(CampaignForm, {
        ...pages[window.__page],
        onViewTemplate: () => { window.__closed++ },
        'onUpdate:parameters': (value) => { window.__parameters = JSON.parse(JSON.stringify(value)) },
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
    html = `<!doctype html><html dir="rtl"><head><meta charset="utf-8"><style>${css}</style></head><body><div id="host"></div><script>window.__page = '%PAGE%'</script><script>${js.replace(/<\/script/g, '<\\/script')}</script></body></html>`
} finally {
    rmSync(tmp, { recursive: true, force: true })
}

let checks = 0
const fail = []
const ok = (cond, msg) => {
    checks++
    if (!cond) fail.push(msg)
}

// صور حقيقية صغيرة: المعاينة والصفوف تطلبها فلا تبقى أخطاء شبكة في الصفحة.
const pixel = (tag) => `data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==#${tag}`
const FILE = pixel('template-file')
const OTHER = pixel('other-file')
const HISTORY = { uuid: 'h-1', name: 'old.jpg', path: pixel('history'), media_type: 'IMAGE' }

const details = (url, handle) => ({
    template_media_url: url,
    metadata: JSON.stringify({ components: [
        { type: 'HEADER', format: 'IMAGE', ...(handle ? { example: { header_handle: [handle] } } : {}) },
        { type: 'BODY', text: 'عرض الجمعة' },
    ] }),
})
// رابط Meta موقَّع: الامتداد قبل علامة الاستفهام.
const PDF = 'https://scontent.whatsapp.net/v/price-list.pdf?ccb=1-7&oe=a.b'
const pdfDetails = { template_media_url: PDF, metadata: JSON.stringify({ components: [
    { type: 'HEADER', format: 'DOCUMENT', example: { header_handle: [PDF] } }, { type: 'BODY', text: 'الأسعار' },
] }) }
const TEMPLATES = { 'pdf-file': pdfDetails, 'with-file': details(FILE, FILE), 'other-file': details(OTHER, OTHER), 'no-file': details(null, '4::aW1h') }

const browser = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] })
const settle = (ms = 150) => new Promise((r) => setTimeout(r, ms))

async function open(name, history = [HISTORY]) {
    const page = await browser.newPage()
    const errors = []
    page.on('pageerror', (e) => errors.push(e.message))
    page.on('console', (m) => m.type() === 'error' && errors.push(m.text()))
    await page.setContent(html.replace('%PAGE%', name), { waitUntil: 'load' })
    await settle()

    let answered = 0
    const answer = async () => {
        for (let idle = 0; idle < 2;) {
            const requests = await page.evaluate(() => window.__requests.map(({ url }) => url))
            if (answered === requests.length) { idle++; await settle(60); continue }
            const url = requests[answered]
            const data = url.startsWith('/templates/') ? TEMPLATES[url.slice('/templates/'.length)] : { data: history }
            await page.evaluate((i, d) => window.__respond(i, d), answered, data)
            answered++
            await settle(60)
        }
    }

    return {
        page, errors, answer,
        choose: async (template) => {
            // من القائمة نفسها: هي التي تحمّل القالب.
            await page.evaluate(() => document.querySelector('button[id^="headlessui-listbox-button"]').click())
            await settle()
            await page.evaluate((t) => [...document.querySelectorAll('[role="option"]')].find((el) => el.innerText.trim() === `${t} [ar]`).click(), template)
            await settle()
            await answer()
        },
        parameter: () => page.evaluate(() => JSON.parse(JSON.stringify(window.__form.header.parameters[0] ?? null))),
        row: () => page.evaluate(() => document.querySelector('[data-test="template-media"]')?.innerText ?? null),
        clickRow: () => page.evaluate(() => document.querySelector('[data-test="template-media"] button').click()),
        label: () => page.evaluate(() => document.querySelector('[data-test="header-media-label"]')?.innerText.trim() ?? null),
        text: () => page.evaluate(() => document.body.innerText),
        previews: () => page.evaluate(() => [...document.querySelectorAll('.speech-bubble-left img')].map((el) => el.getAttribute('src'))),
        clickHistory: () => page.evaluate(() => [...document.querySelectorAll('button')].find((el) => el.title === 'old.jpg').click()),
        deleteHistory: () => page.evaluate(() => { window.confirm = () => true; document.querySelector('button[aria-label="Delete"]').click() }),
        upload: async () => {
            const input = await page.$('#file-upload-0')
            await input.uploadFile(resolve(root, 'public/images/image-placeholder.png'))
            await settle()
        },
        submit: async (errors = {}) => {
            await page.evaluate((e) => {
                window.__nextErrors = e
                document.querySelector('form').dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }))
            }, errors)
            await settle()
            return page.evaluate(() => window.__posts[window.__posts.length - 1])
        },
    }
}

try {
    for (const name of ['campaign', 'chat']) {
        // ── مختار من البداية ويُرسَل بلا أي ضغطة ──
        const p = await open(name)
        await p.choose('with-file')
        ok((await p.parameter())?.selection === 'template', `${name}: the template file is chosen from the start, got ${JSON.stringify(await p.parameter())}`)
        ok((await p.previews()).includes(FILE), `${name}: the preview shows it, got ${JSON.stringify(await p.previews())}`)
        ok((await p.label()) === 'Template file', `${name}: the label says so, got ${await p.label()}`)
        ok((await p.row())?.includes('Selected'), `${name}: its row is marked selected, got ${await p.row()}`)
        ok(!(await p.text()).includes('No file chosen'), `${name}: it does not say that no file was chosen`)
        let sent = await p.submit()
        ok(sent.payload.header.parameters[0]?.selection === 'template' && sent.payload.header.parameters[0].value === null,
            `${name}: submitted without any click, got ${JSON.stringify(sent.payload.header)}`)

        // ── الرفع يستبدله، والصفّ يعيده ──
        await p.upload()
        ok((await p.parameter()).selection === 'upload', `${name}: an upload replaces it`)
        ok((await p.label()) === 'image-placeholder.png', `${name}: the label is the uploaded file, got ${await p.label()}`)
        ok(!(await p.row()).includes('Selected'), `${name}: its row is no longer selected`)
        await p.clickRow()
        await settle()
        ok((await p.parameter()).selection === 'template' && (await p.previews()).includes(FILE), `${name}: the row brings it back`)

        // ── قالب آخر يبدأ بملفه، وقالب بلا ملف لا يختار شيئاً ──
        await p.upload()
        await p.choose('other-file')
        ok((await p.parameter()).selection === 'template' && (await p.previews()).includes(OTHER), `${name}: another template starts from its own file`)
        await p.choose('no-file')
        const none = await p.parameter()
        ok(none.selection === 'default' && none.value === null, `${name}: a template without a file chooses nothing, got ${JSON.stringify(none)}`)
        ok((await p.row()) === null && (await p.label()) === 'No file chosen', `${name}: no row and no label without a file`)
        ok(p.errors.length === 0, `${name} page errors: ` + p.errors.join('; '))
        await p.page.close()
    }

    // ── الملفات السابقة في الحملة ──
    const c = await open('campaign')
    await c.choose('with-file')
    await c.clickHistory()
    await settle()
    ok((await c.parameter()).selection === 'history' && !(await c.row()).includes('Selected'), 'campaign: a previous file replaces it')

    // ── نفس الملف المرفوع مرة ثانية بعد ملف آخر يرجع له ──
    await c.upload()
    await c.clickHistory()
    await settle()
    await c.upload()
    ok((await c.parameter()).selection === 'upload' && (await c.label()) === 'image-placeholder.png',
        `campaign: picking the same uploaded file again after another file selects it, got ${JSON.stringify(await c.parameter())}`)
    await c.clickHistory()
    await settle()
    await c.deleteHistory()
    await c.answer()
    ok((await c.parameter()).selection === 'template' && (await c.previews()).includes(FILE), `campaign: deleting the chosen previous file goes back to the template file, got ${JSON.stringify(await c.parameter())}`)
    await c.page.close()

    const pdf = await open('campaign', [])
    await pdf.choose('pdf-file')
    const bubble = await pdf.page.evaluate(() => document.querySelector('.speech-bubble-left').innerText)
    ok(bubble.includes('PDF') && !bubble.includes('Unknown'), `campaign: a signed PDF link shows as PDF, got ${bubble}`)
    ok((await pdf.row()).includes('DOC'), 'campaign: the document row')
    await pdf.page.close()

    const empty = await open('campaign', [])
    await empty.choose('with-file')
    ok(!(await empty.text()).includes('No previous files for this media type'), 'campaign: the empty message does not sit under the template file')
    ok(!(await empty.text()).includes('Previously used files'), 'campaign: nor an empty list title')
    await empty.choose('no-file')
    ok((await empty.text()).includes('No previous files for this media type'), 'campaign: the empty message stays without a template file')
    await empty.page.close()

    // ── المحادثة: الخطأ يبقي النموذج مفتوحاً، والنجاح يغلقه ──
    const chat = await open('chat')
    await chat.choose('with-file')
    await chat.submit({ 'header.parameters.0.value': 'Upload a file' })
    ok((await chat.page.evaluate(() => window.__closed)) === 0, 'chat: an error keeps the form open')
    ok((await chat.text()).includes('Upload a file'), 'chat: and shows the reason')
    await chat.submit()
    ok((await chat.page.evaluate(() => window.__closed)) === 1, 'chat: a success closes the form')
    await chat.page.close()

    // ── إعدادات قالب التحقق: كما كانت ──
    const s = await open('settings')
    await s.answer()
    ok((await s.parameter())?.selection === 'default' && (await s.row()) === null, `settings: nothing is chosen, got ${JSON.stringify(await s.parameter())}`)
    ok((await s.page.evaluate(() => window.__parameters?.header.parameters[0].selection)) === 'default', 'settings: the saved parameters are unchanged')
    await s.page.close()
} finally {
    await browser.close()
}

if (fail.length) {
    console.error('✗ ' + fail.join('\n✗ '))
    process.exit(1)
}

console.log(`✓ campaign-template-media: ${checks} checks`)

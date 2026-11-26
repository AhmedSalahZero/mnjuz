/**
 * منتقي «جهات اتصال محددة» في نموذج الحملة، في Chrome حقيقي.
 *
 * يُبنى CampaignContactPicker بـ Vite و@vitejs/plugin-vue كما في التطبيق،
 * وترجمات lang/en.json الحقيقية؛ وaxios بديلٌ يسجّل الطلبات ويترك للاختبار
 * متى وبماذا يردّ — فيُفحص البحث المؤجَّل، والردّ القديم، والاختيار، والجهة
 * المعطّلة، و«تحديد كل النتائج» عند الحدّ، وتغيير القناة.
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

const tmp = mkdtempSync(join(tmpdir(), 'campaign-picker-'))

writeFileSync(join(tmp, 'axios.js'), `
window.__requests = []
const axios = {
    get(url, config = {}) {
        return new Promise((resolve, reject) => {
            window.__requests.push({ url, params: JSON.parse(JSON.stringify(config.params ?? {})), resolve, reject })
        })
    },
}
window.__respond = (index, data) => window.__requests[index].resolve({ data })
window.__reject = (index) => window.__requests[index].reject(new Error('Network Error'))
export default axios
`)

writeFileSync(join(tmp, 'harness.js'), `
import { createApp, h, reactive } from 'vue'
import { createI18n } from 'vue-i18n'
import en from '${resolve(root, 'lang/en.json')}'
import CampaignContactPicker from '@/Components/CampaignContactPicker.vue'

const state = reactive({ selected: [], channel: 'whatsapp', error: null })
window.__state = state
window.setChannel = (channel) => { state.channel = channel }
window.setError = (error) => { state.error = error }
const i18n = createI18n({ legacy: false, globalInjection: true, locale: 'en', messages: { en }, missingWarn: false, fallbackWarn: false })
const app = createApp({
    render: () => h(CampaignContactPicker, {
        modelValue: state.selected,
        channel: state.channel,
        limit: 3,
        error: state.error,
        'onUpdate:modelValue': (value) => { state.selected = value },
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

const contact = (n, fields = {}) => ({ uuid: `c-${n}`, full_name: `عميل ${n}`, phone: `+966 50 000 000${n}`, email: null, opted_out: false, selectable: true, groups: [], ...fields })
const pageOf = (data, current_page = 1, last_page = 1, total = data.length) => ({ data, current_page, last_page, total, per_page: 20 })

const browser = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] })

try {
    const page = await browser.newPage()
    const errors = []
    page.on('pageerror', (e) => errors.push(e.message))
    page.on('console', (m) => m.type() === 'error' && errors.push(m.text()))
    await page.setContent(html, { waitUntil: 'load' })

    const settle = (ms = 120) => new Promise((r) => setTimeout(r, ms))
    const requests = () => page.evaluate(() => window.__requests.map(({ url, params }) => ({ url, params })))
    const respond = (index, data) => page.evaluate((i, d) => window.__respond(i, d), index, data)
    const reject = (index) => page.evaluate((i) => window.__reject(i), index)
    const selected = () => page.evaluate(() => window.__state.selected.map((c) => c.uuid))
    const testId = (name) => page.evaluate((n) => {
        const el = document.querySelector(`[data-test="${n}"]`)
        return el ? { text: el.innerText.replace(/\s+/g, ' ').trim(), disabled: el.disabled ?? null } : null
    }, name)
    const press = (name) => page.evaluate((n) => {
        const el = document.querySelector(`[data-test="${n}"]`)
        if (!el) throw new Error('no element: ' + n)
        el.click()
    }, name)
    const rows = () => page.evaluate(() => [...document.querySelectorAll('[data-test="recipient-row"]')].map((row) => {
        const box = row.querySelector('[data-test="recipient-checkbox"]')
        return {
            uuid: row.getAttribute('data-uuid'),
            text: row.innerText.replace(/\s+/g, ' ').trim(),
            checked: box?.checked ?? null,
            disabled: box?.disabled ?? null,
            optedOut: row.querySelector('[data-test="recipient-opted-out"]')?.innerText ?? null,
            unreachable: row.querySelector('[data-test="recipient-unreachable"]')?.innerText ?? null,
            groups: row.querySelector('[data-test="recipient-groups"]')?.innerText ?? null,
        }
    }))
    const tick = (uuid) => page.evaluate((u) => {
        document.querySelector(`[data-test="recipient-row"][data-uuid="${u}"] [data-test="recipient-checkbox"]`).click()
    }, uuid)
    const type = (value) => page.evaluate((v) => {
        const field = document.querySelector('[data-test="recipient-search"]')
        field.value = v
        field.dispatchEvent(new Event('input', { bubbles: true }))
    }, value)
    const selectedItems = () => page.evaluate(() => [...document.querySelectorAll('[data-test="recipient-selected-item"]')].map((el) => el.innerText.replace(/\s+/g, ' ').trim()))

    // ── التحميل الأول: الصفحة الأولى على قناة الحملة ──
    await settle()
    let sent = await requests()
    ok(sent.length === 1 && sent[0].url === '/campaigns/recipients' && sent[0].params.channel === 'whatsapp' && sent[0].params.page === 1 && !('search' in sent[0].params),
        `load: page 1 of the channel, got ${JSON.stringify(sent)}`)
    ok((await testId('recipient-loading')) !== null, 'load: loading state while waiting')

    await respond(0, pageOf([
        contact(1, { groups: ['VIP', 'العيد'] }),
        contact(2, { opted_out: true, selectable: false }),
        contact(3, { selectable: false }),
        contact(4, { full_name: '', phone: null, email: 'x@example.com' }),
    ], 1, 2, 24))
    await settle()
    let list = await rows()
    ok(list.length === 4, `list: four rows, got ${list.length}`)
    ok(list[0].text.includes('عميل 1') && list[0].text.includes('+966 50 000 0001'), `list: name and phone, got ${list[0].text}`)
    ok(list[0].groups && list[0].groups.includes('VIP') && list[0].groups.includes('العيد'), `list: group names, got ${list[0].groups}`)
    ok(list[1].optedOut === 'Opted out of marketing' && list[1].disabled === true, `list: an opted-out contact is marked and disabled, got ${JSON.stringify(list[1])}`)
    ok(list[2].unreachable !== null && list[2].optedOut === null && list[2].disabled === true, `list: another unreachable contact is disabled, got ${JSON.stringify(list[2])}`)
    ok(list[0].disabled === false && list[0].checked === false, 'list: a reachable contact can be ticked')
    ok(list[3].text.includes('x@example.com'), 'list: the email when there is no name or phone')
    ok((await testId('recipient-summary'))?.text === '1 / 2 · 24', `pagination: summary, got ${JSON.stringify(await testId('recipient-summary'))}`)
    ok((await testId('recipient-previous'))?.disabled === true && (await testId('recipient-next'))?.disabled === false, 'pagination: only Next on the first page')
    ok((await testId('recipient-select-all'))?.text.includes('24'), `select all: shows the result count, got ${JSON.stringify(await testId('recipient-select-all'))}`)
    ok((await testId('recipient-selected-count')) === null, 'selection: no count before anything is ticked')

    // ── الاختيار والإلغاء ──
    await tick('c-1')
    await settle()
    ok(JSON.stringify(await selected()) === '["c-1"]', `tick: selects, got ${JSON.stringify(await selected())}`)
    ok((await rows())[0].checked === true, 'tick: the box shows it')
    ok((await testId('recipient-selected-count'))?.text.includes('1'), 'tick: the count shows 1')
    ok((await selectedItems()).some((t) => t.includes('عميل 1')), 'tick: the name appears in the selected list')
    await tick('c-2')
    await settle()
    ok(JSON.stringify(await selected()) === '["c-1"]', 'disabled: an opted-out contact cannot be ticked')
    await tick('c-1')
    await settle()
    ok(JSON.stringify(await selected()) === '[]', 'tick again: unselects')

    // ── الصفحة التالية تحفظ الاختيار ──
    await tick('c-1')
    await press('recipient-next')
    await settle()
    sent = await requests()
    ok(sent.length === 2 && sent[1].params.page === 2, `next: page 2, got ${JSON.stringify(sent[1])}`)
    await respond(1, pageOf([contact(5), contact(1)], 2, 2, 24))
    await settle()
    list = await rows()
    ok(list[1].uuid === 'c-1' && list[1].checked === true, 'next: a contact selected on page 1 stays ticked')

    // ── البحث: انتظار قبل الطلب، وطلب واحد لكتابة متتالية ──
    await type('V')
    await type('VI')
    await type('VIP')
    await settle(100)
    ok((await requests()).length === 2, 'search: nothing sent while typing')
    await settle(350)
    sent = await requests()
    ok(sent.length === 3 && sent[2].params.search === 'VIP' && sent[2].params.page === 1 && sent[2].params.channel === 'whatsapp', `search: one request from page 1, got ${JSON.stringify(sent.slice(2))}`)

    // ── ردّ قديم يصل بعد الأحدث لا يُعرض ──
    await type('نورة')
    await settle(450)
    await respond(3, pageOf([contact(6, { full_name: 'نورة' })]))
    await settle()
    await respond(2, pageOf([contact(7, { full_name: 'VIP قديم' })]))
    await settle()
    list = await rows()
    ok(list.length === 1 && list[0].text.includes('نورة'), `stale: the older response is ignored, got ${JSON.stringify(list)}`)

    // ── تحديد كل النتائج: بحث الحالي، وحتى الحدّ (3) ──
    await press('recipient-select-all')
    await settle()
    sent = await requests()
    ok(sent.length === 5 && sent[4].url === '/campaigns/recipients/ids' && sent[4].params.search === 'نورة' && sent[4].params.channel === 'whatsapp',
        `select all: asks the server for every match, got ${JSON.stringify(sent[4])}`)
    await respond(4, { contacts: [contact(1), contact(6, { full_name: 'نورة' }), contact(8), contact(9)], total: 4, truncated: false, limit: 3 })
    await settle()
    ok(JSON.stringify(await selected()) === '["c-1","c-6","c-8"]', `select all: merges without duplicates up to the limit, got ${JSON.stringify(await selected())}`)
    ok((await testId('recipient-limit-notice')) !== null, 'select all: says the limit was reached')

    // ── الحذف من المختارين، ثم إلغاء التحديد ──
    await page.evaluate(() => document.querySelector('[data-test="recipient-selected-item"] [data-test="recipient-remove"]').click())
    await settle()
    ok(JSON.stringify(await selected()) === '["c-6","c-8"]', `remove: drops one, got ${JSON.stringify(await selected())}`)
    await press('recipient-clear')
    await settle()
    ok(JSON.stringify(await selected()) === '[]', 'clear: empties the selection')
    ok((await testId('recipient-limit-notice')) === null, 'clear: the limit notice goes away')

    // ── بحث بلا نتائج ──
    await type('لا أحد')
    await settle(450)
    await respond(5, pageOf([]))
    await settle()
    ok((await testId('recipient-empty'))?.text === 'No matching contacts', `empty: says so, got ${JSON.stringify(await testId('recipient-empty'))}`)
    ok((await testId('recipient-select-all')) === null && (await testId('recipient-summary')) === null, 'empty: no select-all and no pagination')

    // ── خطأ ثم إعادة المحاولة ──
    await type('')
    await settle(450)
    await reject(6)
    await settle()
    ok((await testId('recipient-failed')) !== null, 'error: a message')
    await press('recipient-retry')
    await settle()
    sent = await requests()
    ok(sent.length === 8 && sent[7].params.page === 1 && !('search' in sent[7].params), `retry: asks again, got ${JSON.stringify(sent[7])}`)
    await respond(7, pageOf([contact(1)]))
    await settle()

    // ── تغيير القناة: الاختيار يُمسح والقائمة تُعاد ──
    await tick('c-1')
    await settle()
    ok(JSON.stringify(await selected()) === '["c-1"]', 'channel: selected before switching')
    await page.evaluate(() => window.setChannel('telegram'))
    await settle()
    sent = await requests()
    ok(JSON.stringify(await selected()) === '[]', 'channel: switching clears the selection')
    ok(sent.length === 9 && sent[8].params.channel === 'telegram' && sent[8].params.page === 1, `channel: reloads for the new channel, got ${JSON.stringify(sent[8])}`)
    await respond(8, pageOf([]))
    await settle()
    ok((await testId('recipient-empty'))?.text === 'No contacts on this channel yet', `channel: empty channel says so, got ${JSON.stringify(await testId('recipient-empty'))}`)

    // ── خطأ التحقّق من الخادم ──
    await page.evaluate(() => window.setError('Select at least one contact.'))
    await settle()
    ok((await testId('recipient-error'))?.text === 'Select at least one contact.', 'server error: shown under the picker')

    ok(errors.length === 0, 'page errors: ' + errors.join('; '))
} finally {
    await browser.close()
}

if (fail.length) {
    console.error('✗ ' + fail.join('\n✗ '))
    process.exit(1)
}

console.log(`✓ campaign-contact-picker: ${checks} checks`)

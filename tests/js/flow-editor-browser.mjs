/**
 * محرّر المسارات في Chrome حقيقي: القماش الحقيقي (main-canvas.vue) بعقده،
 * مبنيّاً بـ Vite مع Tailwind المشروع. المستبدَل فقط: axios وusePage.
 *
 * 1. «إعادة تشغيل المسار لجهة الاتصال» في عقدة البداية: بالساعات، والمحفوظ
 *    fields.timeout بالدقائق كما كان.
 * 2. نافذة تعديل الإجراء تغطّي الشاشة كلها مهما كان زوم القماش، وزرّ الحفظ
 *    في متناول اليد. قبل 53a606011 كانت النافذة داخل العقدة (transform)،
 *    فتظهر بحجمها وعلى جانبيها شريطان رماديان ويُقصّ زرّ الحفظ.
 *    FLOW_MODAL_LEGACY=1 يبني النسخة القديمة من «Remove from group» ليرى
 *    الفحصُ العطلَ نفسه.
 * 3. الترجمة كما تُرى: كل نصّ ظاهر (ونصوص placeholder/title/alt) في العقد
 *    ونوافذها بالعربية والإسبانية ليس هو النصّ الإنجليزي نفسه، إلا ما هو
 *    مقصود في ملف اللغة (اسم علم مثل Webhook).
 *
 * يُشغَّل من جذر المشروع: node tests/js/flow-editor-browser.mjs
 * يحتاج Chrome (CHROME_PATH أو /usr/bin/google-chrome). بدونه يخرج بالرمز 3.
 */
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { execFileSync } from 'node:child_process'
import { createServer } from 'node:http'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const chrome = process.env.CHROME_PATH || '/usr/bin/google-chrome'
const legacy = process.env.FLOW_MODAL_LEGACY === '1'

if (!existsSync(chrome)) {
    console.log(`skip: Chrome not found at ${chrome}`)
    process.exit(3)
}

const { build } = await import(resolve(root, 'node_modules/vite/dist/node/index.js'))
const { default: vue } = await import(resolve(root, 'node_modules/@vitejs/plugin-vue/dist/index.mjs'))
const { default: puppeteer } = await import(resolve(root, 'node_modules/puppeteer-core/lib/esm/puppeteer/puppeteer-core.js'))

const tmp = mkdtempSync(join(tmpdir(), 'flow-editor-'))

writeFileSync(join(tmp, 'tailwind.css'), '@tailwind base;\n@tailwind components;\n@tailwind utilities;\n')

writeFileSync(join(tmp, 'axios-stub.js'), `
export default {
    get: () => Promise.resolve({ data: {} }),
    post: () => Promise.resolve({ data: { success: true } }),
}
`)

writeFileSync(join(tmp, 'inertia-stub.js'), `
import { reactive } from 'vue'
const page = reactive({ props: {} })
window.__page = page
export const usePage = () => page
export const router = { reload() {}, visit() {}, post() {} }
`)

writeFileSync(join(tmp, 'Harness.vue'), `
<script setup>
import MainCanvas from '@modules/FlowBuilder/Pages/User/Components/main-canvas.vue'

defineProps(['flow', 'contactGroups', 'contactFields'])

const onPayload = (payload) => { window.__payload = JSON.parse(payload) }
</script>
<template>
  <div style="width:100vw;height:100vh">
    <MainCanvas uuid="flow-1" :flow="flow" :contactGroups="contactGroups" :contactFields="contactFields" :invalidNodeIds="[]" @updatePayload="onPayload" />
  </div>
</template>
`)

writeFileSync(join(tmp, 'harness.js'), `
import './tailwind.css'
import { createApp } from 'vue'
import { createI18n } from 'vue-i18n'
import Harness from './Harness.vue'

window.__mount = ({ locale, messages, pageProps, flow, contactGroups, contactFields }) => {
    Object.assign(window.__page.props, pageProps)
    const i18n = createI18n({ legacy: false, locale, fallbackLocale: locale, missingWarn: false, fallbackWarn: false, messages: { [locale]: messages } })
    createApp(Harness, { flow, contactGroups, contactFields }).use(i18n).mount('#host')
}
`)

const aliases = [
    { find: /^axios$/, replacement: join(tmp, 'axios-stub.js') },
    { find: /^@inertiajs\/vue3$/, replacement: join(tmp, 'inertia-stub.js') },
    { find: /^vue-i18n$/, replacement: resolve(root, 'node_modules/vue-i18n') },
    { find: /^@modules\//, replacement: resolve(root, 'modules') + '/' },
    { find: /^@\//, replacement: resolve(root, 'resources/js') + '/' },
]

// «Remove from group» قبل الإصلاح: النافذة fixed داخل العقدة نفسها. يُكتب تحت
// node_modules/.cache ليجد حزم المشروع (@vue-flow/core) كما يجدها الأصل.
const legacyDir = legacy ? mkdtempSync(join(root, 'node_modules/.cache/flow-legacy-')) : null

if (legacy) {
    const old = execFileSync('git', ['show', '53a606011^:modules/FlowBuilder/Pages/User/Components/vue-flow/nodes/actions/RemoveFromGroup-node.vue'], { cwd: root, encoding: 'utf8' })
        .replace(/'(\.\.\/)+resources\/js\//g, "'@/")
    writeFileSync(join(legacyDir, 'RemoveFromGroup-legacy.vue'), old)
    aliases.unshift({ find: /^\.\/actions\/RemoveFromGroup-node\.vue$/, replacement: join(legacyDir, 'RemoveFromGroup-legacy.vue') })
}

let html

try {
    const result = await build({
        configFile: false,
        root,
        logLevel: 'silent',
        plugins: [vue()],
        resolve: { alias: aliases },
        define: { 'process.env.NODE_ENV': '"production"' },
        build: {
            write: false,
            minify: false,
            modulePreload: false,
            assetsInlineLimit: 100000000,
            rollupOptions: { input: join(tmp, 'harness.js'), output: { format: 'iife', inlineDynamicImports: true } },
        },
    })
    const output = (Array.isArray(result) ? result[0] : result).output
    const js = output.find((chunk) => chunk.type === 'chunk').code
    const css = output.filter((asset) => asset.type === 'asset' && asset.fileName.endsWith('.css')).map((asset) => asset.source).join('\n')
    html = `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><style>${css}</style></head><body style="margin:0"><div id="host"></div><script>${js.replace(/<\/script/g, '<\\/script')}</script></body></html>`
} finally {
    rmSync(tmp, { recursive: true, force: true })
    if (legacyDir) rmSync(legacyDir, { recursive: true, force: true })
}

let checks = 0
const fail = []
const ok = (cond, msg) => {
    checks++
    if (!cond) fail.push(msg)
}

const lang = (code) => JSON.parse(readFileSync(resolve(root, `lang/${code}.json`), 'utf8'))
const MESSAGES = { en: lang('en'), ar: lang('ar'), es: lang('es') }

// ── المسارات المحفوظة كما يحفظها المحرّر ──

const startNode = (fields, position = { x: 20, y: 20 }) => ({
    id: '1', type: 'start', label: 'start', position, deletable: false,
    data: { uuid: 'flow-1', title: 'start', metadata: { fields: { channels: ['whatsapp'], ...fields } } },
})

const actionNode = (id, actionType, config, position) => ({
    id, type: 'action', label: `${actionType} action`, position,
    data: { uuid: 'flow-1', title: actionType, actionType, config, is_active: true },
})

const messageNode = (id, type, fields, position) => ({
    id, type, label: `${type} node`, position,
    data: { uuid: 'flow-1', title: type, metadata: { fields } },
})

const flowOf = (nodes, zoom = 1) => ({
    uuid: 'flow-1',
    name: 'مسار',
    channels: ['whatsapp'],
    metadata: JSON.stringify({ nodes, edges: [], viewport: { x: 0, y: 0, zoom }, lastNodeId: 20 }),
})

// بيانات التاجر عربية: النصّ العربي في الصفحة الإسبانية بيانٌ لا واجهة.
const CONTACT_GROUPS = [{ value: 1, label: 'عملاء الرياض' }]
const CONTACT_FIELDS = [{ value: 'city_custom', label: 'المدينة المفضلة' }]
const PAGE_PROPS = (locale) => ({
    automationChannels: [{ value: 'whatsapp', label: locale === 'en' ? 'WhatsApp' : (MESSAGES[locale]['WhatsApp'] ?? 'WhatsApp') }],
    teamMembers: [{ value: 7, label: 'أحمد الموظف' }, { value: 8, label: 'فواز الموظف' }],
    ticketingActive: true,
    flow: { channels: ['whatsapp'] },
})

const server = createServer((req, res) => {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' })
    res.end(html)
})
await new Promise((r) => server.listen(0, '127.0.0.1', r))
const origin = `http://127.0.0.1:${server.address().port}/`

const browser = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] })

const settle = (ms = 150) => new Promise((r) => setTimeout(r, ms))

const open = async ({ locale = 'en', nodes, zoom = 1, viewport = { width: 1440, height: 900 } }) => {
    const page = await browser.newPage()
    await page.setViewport(viewport)
    page.errors = []
    page.on('pageerror', (e) => page.errors.push(e.message))
    await page.goto(origin, { waitUntil: 'load' })
    await page.evaluate((args) => window.__mount(args), {
        locale,
        messages: MESSAGES[locale],
        pageProps: PAGE_PROPS(locale),
        flow: flowOf(nodes, zoom),
        contactGroups: CONTACT_GROUPS,
        contactFields: CONTACT_FIELDS,
    })
    await page.waitForSelector('.vue-flow__node')
    await settle(300)
    return page
}

const startFields = (page) => page.evaluate(() => window.__payload?.nodes?.find((n) => n.type === 'start')?.data?.metadata?.fields ?? null)

// الحقل بعنوانه الظاهر: <label> يحمل النصّ، والحقل داخله أو مربوط به.
const controlByLabel = (page, text) => page.evaluateHandle((t) => {
    const scope = document.querySelector('.vue-flow__node-start')
    const label = [...scope.querySelectorAll('label')].find((l) => l.textContent.trim() === t)
    if (!label) return null
    return label.control ?? label.querySelector('input') ?? null
}, text)

const startText = (page) => page.$eval('.vue-flow__node-start', (el) => el.innerText)

try {
    // ───────────── 1. إعادة تشغيل المسار ─────────────
    if (!legacy) {
        // مسار قديم بلا مدة: الخيار مطفأ، وتفعيله يقترح 24 ساعة.
        {
            const page = await open({ nodes: [startNode({ type: 'first_message', timeout: null })] })
            const toggle = await controlByLabel(page, 'Re-run the flow for the contact')
            const found = await toggle.evaluate((el) => el !== null)
            ok(found, 'rerun: «Re-run the flow for the contact» checkbox in the start node')

            if (found) {
                ok(!(await toggle.evaluate((el) => el.checked)), 'rerun: off for a flow without a period')
                ok(!(await startText(page)).includes('Hours'), 'rerun: the period is hidden while off')

                await toggle.asElement().click()
                await settle()

                const amount = await page.$eval('.vue-flow__node-start input[type="number"]', (el) => el.value).catch(() => null)
                ok(amount === '24', `rerun: turning it on suggests 24 (got ${amount})`)
                ok((await startText(page)).includes('Hours'), 'rerun: the unit is hours')
                ok((await startFields(page))?.timeout === 1440, `rerun: saved as 1440 minutes (got ${JSON.stringify((await startFields(page))?.timeout)})`)

                // 48 ساعة
                await page.click('.vue-flow__node-start input[type="number"]', { clickCount: 3 })
                await page.keyboard.type('48')
                await settle()
                ok((await startFields(page))?.timeout === 2880, `rerun: 48 hours saved as 2880 (got ${JSON.stringify((await startFields(page))?.timeout)})`)

                // إطفاؤه يُسقط المدة
                await toggle.asElement().click()
                await settle()
                ok((await startFields(page))?.timeout === null, `rerun: off saves no period (got ${JSON.stringify((await startFields(page))?.timeout)})`)
            }
            ok(page.errors.length === 0, `rerun: no page errors (${page.errors.join(' | ')})`)
            await page.close()
        }

        // القيم المحفوظة بالدقائق تُعرض كما هي.
        for (const [minutes, amount, unit] of [[60, '1', 'Hours'], [90, '90', 'Minutes']]) {
            const page = await open({ nodes: [startNode({ type: 'new_contact', timeout: minutes })] })
            const toggle = await controlByLabel(page, 'Re-run the flow for the contact')
            ok(await toggle.evaluate((el) => el?.checked === true), `rerun ${minutes}: shown as on`)
            const shown = await page.$eval('.vue-flow__node-start input[type="number"]', (el) => el.value).catch(() => null)
            ok(shown === amount, `rerun ${minutes}: shows ${amount} (got ${shown})`)
            ok((await startText(page)).includes(unit), `rerun ${minutes}: unit ${unit}`)
            await page.close()
        }

        // الكلمات المفتاحية: لا مدة، وتلميحٌ بأنه يعيد نفسه بالكلمة.
        {
            const page = await open({ nodes: [startNode({ type: 'keywords', keywords: 'menu', timeout: null })] })
            const toggle = await controlByLabel(page, 'Re-run the flow for the contact')
            ok(await toggle.evaluate((el) => el === null), 'keywords: no rerun option')
            ok((await startText(page)).includes('Keyword flows start again every time the contact sends one of the keywords.'), 'keywords: hint shown')
            await page.close()
        }
    }

    // ───────────── 2. نافذة التعديل تغطّي الشاشة ─────────────
    {
        const cases = legacy
            ? [['remove_from_group', {}]]
            : [['add_to_group', { group_id: 1 }], ['send_email', { to: '{email}', subject: 'مرحبا', body: 'نص', smtp_host: 'smtp.example.com' }]]

        for (const [type, config] of cases) {
            for (const zoom of [1.5, 0.6]) {
                const viewport = { width: 1280, height: 600 }
                const page = await open({ nodes: [actionNode('5', type, config, { x: 40, y: 40 })], zoom, viewport })
                const label = `modal ${type} @${zoom}`

                const opened = await page.evaluate(() => {
                    const edit = [...document.querySelectorAll('.vue-flow__node button')].find((b) => b.querySelector('path[d^="m18.5 2.5"]'))
                    if (!edit) return false
                    edit.click()
                    return true
                })
                ok(opened, `${label}: edit button`)
                await settle(250)

                const geometry = await page.evaluate(() => {
                    const save = [...document.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Save Changes')
                    if (!save) return null
                    const overlay = save.closest('.fixed.inset-0')
                    const box = overlay?.getBoundingClientRect()
                    const panel = overlay?.firstElementChild?.getBoundingClientRect()

                    // زرّ الحفظ: يُمرَّر إليه داخل النافذة، ثم يجب أن يكون هو ما تحت المؤشّر.
                    save.scrollIntoView({ block: 'nearest' })
                    const r = save.getBoundingClientRect()
                    const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2)

                    return {
                        overlay: box ? { left: box.left, top: box.top, width: box.width, height: box.height } : null,
                        panel: panel ? { left: panel.left, top: panel.top, right: panel.right, bottom: panel.bottom } : null,
                        saveReachable: !!hit && (hit === save || save.contains(hit)),
                        insideNode: !!save.closest('.vue-flow__node'),
                    }
                })

                ok(geometry !== null, `${label}: Save Changes button rendered`)
                if (geometry) {
                    const o = geometry.overlay
                    ok(o && o.left === 0 && o.top === 0 && o.width === viewport.width && o.height === viewport.height,
                        `${label}: backdrop covers the whole screen (got ${JSON.stringify(o)})`)
                    const p = geometry.panel
                    ok(p && p.left >= 0 && p.top >= 0 && p.right <= viewport.width && p.bottom <= viewport.height,
                        `${label}: panel inside the screen (got ${JSON.stringify(p)})`)
                    ok(geometry.saveReachable, `${label}: Save Changes is reachable`)
                    ok(!geometry.insideNode, `${label}: modal not rendered inside the zoomed node`)
                }
                await page.close()
            }
        }
    }

    // ───────────── 3. الترجمة كما تُرى ─────────────
    if (!legacy) {
        const NODES = [
            startNode({ type: 'first_message', timeout: 1440 }, { x: 20, y: 20 }),
            messageNode('2', 'text', { type: 'text', body: 'نص الرسالة' }, { x: 600, y: 20 }),
            messageNode('3', 'media', { type: 'media', mediaType: 'image', caption: '' }, { x: 1100, y: 20 }),
            messageNode('4', 'list', { type: 'interactive list', body: 'اختر', sections: [{ title: 'قسم', rows: [{ title: 'صف', description: '' }] }] }, { x: 20, y: 700 }),
            actionNode('6', 'add_to_group', { group_id: 1 }, { x: 600, y: 700 }),
            actionNode('7', 'assign_agent', { user_ids: [7, 8] }, { x: 1100, y: 700 }),
            actionNode('8', 'conditional', { condition_type: 'contact_field', field: 'first_name', operator: 'not_equals', value: 'سارة', conditions: [] }, { x: 20, y: 1300 }),
            actionNode('9', 'ai_response', { prompt: 'أجب', proceed_condition: 'always', confidence_threshold: 70 }, { x: 600, y: 1300 }),
            actionNode('10', 'webhook', { url: 'https://example.com/hook', method: 'POST' }, { x: 1100, y: 1300 }),
            actionNode('11', 'send_email', { to: '{email}', subject: 'مرحبا', body: 'نص', smtp_host: 'smtp.example.com' }, { x: 20, y: 1900 }),
            actionNode('12', 'delay', { duration: 5 }, { x: 600, y: 1900 }),
            actionNode('13', 'update_contact', { field: 'first_name', value: 'سارة' }, { x: 1100, y: 1900 }),
            actionNode('14', 'remove_from_group', {}, { x: 20, y: 2500 }),
            actionNode('15', 'resubscribe_marketing', {}, { x: 600, y: 2500 }),
        ]

        // النصوص الظاهرة: عُقد النصّ والسمات التي يقرؤها المستخدم، في العقد ثم في
        // نافذة تعديل كل إجراء.
        const collect = (page) => page.evaluate(async () => {
            const strings = new Set()
            const harvest = (rootEl) => {
                const walker = document.createTreeWalker(rootEl, NodeFilter.SHOW_TEXT)
                while (walker.nextNode()) {
                    const node = walker.currentNode
                    const parent = node.parentElement
                    if (!parent || parent.closest('script,style,svg,.sr-only,[aria-hidden="true"]')) continue
                    if (parent.offsetParent === null && getComputedStyle(parent).position !== 'fixed') continue
                    const text = node.textContent.replace(/\s+/g, ' ').trim()
                    if (text) strings.add(text)
                }
                for (const el of rootEl.querySelectorAll('[placeholder],[title],[alt],[aria-label]')) {
                    for (const attr of ['placeholder', 'title', 'alt', 'aria-label']) {
                        const value = el.getAttribute(attr)?.replace(/\s+/g, ' ').trim()
                        if (value) strings.add(value)
                    }
                }
            }

            harvest(document.querySelector('.vue-flow__nodes'))

            const edits = [...document.querySelectorAll('.vue-flow__node button')].filter((b) => b.querySelector('path[d^="m18.5 2.5"]'))
            for (const edit of edits) {
                edit.click()
                await new Promise((r) => setTimeout(r, 120))
                const dialog = document.querySelector('[role="dialog"]')
                if (dialog) {
                    harvest(dialog)
                    dialog.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }))
                    await new Promise((r) => setTimeout(r, 80))
                }
            }

            return [...strings]
        })

        const enPage = await open({ locale: 'en', nodes: NODES })
        const english = new Set(await collect(enPage))
        await enPage.close()

        // ما ليس نصّ واجهة: أرقام ورموز، نطاق أو بريد أو رابط، متغيّر، اختصار
        // تقني بالأحرف الكبيرة (POST، TLS)، وبيانات التاجر العربية.
        const technical = (s) => /^[\d\s%:.,/()*+-]*$/.test(s)
            || /^[^\s]+[@.][^\s]+$/.test(s)
            || /^\{[a-z_]+\}$/.test(s)
            || /^[A-Z]{2,6}$/.test(s)
            || /[؀-ۿ]/.test(s) && !/[A-Za-z]{3,}/.test(s)

        // في الجملة العربية تبقى أسماء التقنيات والصيغ والأمثلة لاتينية عمداً.
        const LATIN_KEPT = /\b(Webhook|API|URL|SMTP|TLS|SSL|PNG|JPG|JPEG|PDF|POST|GET|PUT|PATCH|DELETE|HTTPS?|AI|ID)\b|[^\s]+@[^\s]+|https?:\/\/[^\s]+|\b[\w-]+(\.[\w-]+)+\b|\{[a-z_]+\}/g

        // أسماء علم تبقى كما هي في كل لغة.
        const BRANDS = new Set(['WhatsApp', 'Telegram', 'Webhook', 'Webhook:'])

        for (const locale of ['ar', 'es']) {
            const page = await open({ locale, nodes: NODES })
            const shown = await collect(page)
            const messages = MESSAGES[locale]

            // نصّ ظهر بالإنجليزية نفسها: مقبول فقط إن كان ملف اللغة يقول ذلك صراحةً.
            const untranslated = shown.filter((s) => english.has(s) && !technical(s) && !BRANDS.has(s) && messages[s] !== s)
            ok(untranslated.length === 0, `${locale}: shown in English — ${JSON.stringify(untranslated)}`)

            if (locale === 'ar') {
                const latin = shown.filter((s) => !technical(s) && /[A-Za-z]{3,}/.test(s.replace(LATIN_KEPT, '')))
                ok(latin.length === 0, `ar: Latin text left — ${JSON.stringify(latin)}`)
            }

            ok(page.errors.length === 0, `${locale}: no page errors (${page.errors.join(' | ')})`)
            await page.close()
        }
    }
} finally {
    await browser.close()
    server.close()
}

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}

console.log(`OK — ${checks} فحصاً${legacy ? ' (legacy)' : ''}`)

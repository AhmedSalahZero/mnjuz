/**
 * صورة المحادثة في صفّ ChatTable.vue لا تغطّي الاسم ولا معاينة آخر رسالة
 * حين تضيق قائمة المحادثات (القائمة 30% من الشاشة بعد القائمة الجانبية،
 * فتصير قرابة 210px على شاشة 1024px)، في Chrome حقيقي، بالعربية والإنجليزية.
 *
 *
 * والتصنيفات تبقى في سطر واحد: ما لا يتّسع له السطر يُجمع في شارة «+N»
 * بأسمائه عند الوقوف عليها، فلا ينزل تصنيف إلى سطر ثانٍ ويقصّ المعاينة
 * من أسفل الصفّ (الصفّ 72px ثابت للقائمة الافتراضية).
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

const tmp = mkdtempSync(join(tmpdir(), 'chat-row-avatar-'))

writeFileSync(join(tmp, 'tailwind.css'), '@tailwind base;\n@tailwind components;\n@tailwind utilities;\n')

writeFileSync(join(tmp, 'inertia-stub.js'), `
import { h, reactive } from 'vue'
window.__visits = []
export const usePage = () => ({ props: { auth: { user: { id: 1 } }, config: [], organization: null, flash: {} } })
export const Link = { props: ['href'], setup(props, { slots }) { return () => h('a', { href: props.href }, slots.default?.()) } }
export const router = {
    put: (url, data) => window.__visits.push({ method: 'put', url, data }),
    visit: (url, options) => window.__visits.push({ method: options?.method ?? 'get', url }),
    get: (url) => window.__visits.push({ method: 'get', url }),
}
export function useForm(initial) {
    const form = reactive({ ...initial, errors: {}, processing: false })
    form.post = () => {}
    form.reset = () => {}
    return form
}
`)

writeFileSync(join(tmp, 'Harness.vue'), `
<script setup>
import { provide, reactive } from 'vue'
import ChatTable from '@/Components/ChatComponents/ChatTable.vue'

const state = reactive(window.__state)
provide('updateTotalUnreadMessages', () => {})
</script>
<template>
  <div :style="{ width: state.width + 'px', height: '700px', display: 'flex', flexDirection: 'column' }">
    <ChatTable :rows="state.rows" :rowCount="state.rows.data.length" :filters="{}"
      :ticketingIsEnabled="true" status="all" chatSortDirection="desc" :contactCategoriesEnabled="true"
      :teamMembers="state.members" />
  </div>
</template>
`)

writeFileSync(join(tmp, 'harness.js'), `
import './tailwind.css'
import { createApp } from 'vue'
import { createI18n } from 'vue-i18n'
import Harness from './Harness.vue'

window.__fetches = []
const realFetch = window.fetch
window.fetch = (url, ...rest) => { window.__fetches.push(String(url)); return Promise.resolve(new Response('{"rows":[]}', { headers: { 'Content-Type': 'application/json' } })) }
window.__mount = (state) => {
    window.__state = state
    const i18n = createI18n({ legacy: false, globalInjection: true, locale: 'en', missingWarn: false, fallbackWarn: false, messages: { en: {} } })
    createApp(Harness).use(i18n).mount('#host')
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
    html = (dir) => `<!doctype html><html dir="${dir}"><head><meta charset="utf-8"><style>${css}</style></head><body><div id="host"></div><script>${js.replace(/<\/script/g, '<\\/script')}</script></body></html>`
} finally {
    rmSync(tmp, { recursive: true, force: true })
}

let checks = 0
const fail = []
const ok = (cond, msg) => {
    checks++
    if (!cond) fail.push(msg)
}

const MEMBERS = {
    2: { id: 2, first_name: 'Shaimaa', last_name: 'Ali', full_name: 'Shaimaa Ali', active: true },
}
const row = (id, name, extra = {}) => ({
    id, uuid: 'uuid-' + id, full_name: name, channel: 'whatsapp', avatar: null, is_blocked: false,
    ticket_status: 'open', ticket_assigned_to: 2, ticket_assigned_seen: true, unread_messages: 4,
    contact_categories: [],
    last_chat: { metadata: JSON.stringify({ type: 'text', text: { body: 'شكرا جزيلا على الرد السريع' } }), deleted_at: null, created_at: '2026-12-04 01:57:00' },
    ...extra,
})
const ROWS = [
    row(1, 'عهود محمد'),
    row(2, 'ebrahim', { contact_categories: [{ id: 1, uuid: 'c1', name: 'محمد', background_color: '#0000ff', text_color: '#fff' }] }),
    row(3, 'nora'),
    row(4, 'سارة أحمد', { contact_categories: [
        { id: 2, uuid: 'c2', name: 'عملاء مميزين', background_color: '#7e22ce', text_color: '#fff' },
        { id: 3, uuid: 'c3', name: 'متابعة', background_color: '#0000ff', text_color: '#fff' },
        { id: 4, uuid: 'c4', name: 'شكوى', background_color: '#dc2626', text_color: '#fff' },
        { id: 5, uuid: 'c5', name: 'VIP', background_color: '#000000', text_color: '#fff' },
    ] }),
]
const CATEGORY_NAMES = Object.fromEntries(ROWS.map((r) => ['uuid-' + r.id, r.contact_categories.map((c) => c.name)]))

// نفس الصفّ قبل الإصلاح كان يُظهر المشكلة تحت قرابة 265px. 420px ضابط إيجابي.
const WIDTHS = [420, 300, 260, 230, 210]
const MIN_GAP = 6

const browser = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] })

try {
    const page = await browser.newPage()
    await page.setViewport({ width: 1024, height: 800 })
    const errors = []
    page.on('pageerror', (e) => errors.push(e.message))
    page.on('console', (m) => m.type() === 'error' && errors.push(m.text()))

    for (const dir of ['ltr', 'rtl']) {
        for (const width of WIDTHS) {
            await page.setContent(html(dir), { waitUntil: 'load' })
            await page.evaluate((members, rows, width) => window.__mount({ members, width, rows: { data: rows } }), MEMBERS, ROWS, width)
            await new Promise((r) => setTimeout(r, 120))

            const measured = await page.evaluate(() => [...document.querySelectorAll('a[href^="/chats/uuid-"]')].map((a) => {
                const avatar = a.querySelector('.relative.w-10.h-10').getBoundingClientRect()
                const name = a.querySelector('h3').getBoundingClientRect()
                const preview = a.querySelector('[data-test="row-line-2"]').firstElementChild.getBoundingClientRect()
                const rtl = getComputedStyle(a).direction === 'rtl'
                const box = a.getBoundingClientRect()
                const line2 = a.querySelector('[data-test="row-line-2"]').getBoundingClientRect()
                const time = a.querySelector('[data-test="row-line-2"]').previousElementSibling.lastElementChild.getBoundingClientRect()
                const visible = (el) => el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden'
                const chips = [...a.querySelectorAll('[role="button"]')].filter(visible)
                const more = [...a.querySelectorAll('[data-test="category-more"]')].filter(visible)[0] ?? null
                const inLine1 = (el) => {
                    const r = el.getBoundingClientRect()
                    const clear = rtl ? r.left >= time.right - 1 : r.right <= time.left + 1
                    return clear && r.bottom <= line2.top + 1 && r.top >= box.top
                }
                // المسافة بين حافّة الصورة وبداية النص، سالبة إذا غطّت الصورة النص.
                const gap = (r) => (rtl ? avatar.left - r.right : r.left - avatar.right)
                return {
                    uuid: a.getAttribute('href').split('/').pop(),
                    avatarWidth: Math.round(avatar.width),
                    nameGap: Math.round(gap(name)),
                    previewGap: Math.round(gap(preview)),
                    height: Math.round(a.getBoundingClientRect().height),
                    line2Inside: line2.bottom <= box.bottom - 8,
                    chips: chips.map((c) => c.textContent.trim()),
                    nameCut: (() => { const h = a.querySelector('h3'); return h.scrollWidth > h.clientWidth + 1 })(),
                    chipsInLine1: chips.every(inLine1),
                    more: more ? { text: more.textContent.trim(), title: more.getAttribute('title'), inLine1: inLine1(more) } : null,
                }
            }))

            ok(measured.length === ROWS.length, `${dir} ${width}px: ${ROWS.length} rows rendered, got ${measured.length}`)
            for (const m of measured) {
                const where = `${dir} ${width}px ${m.uuid}`
                ok(m.avatarWidth === 40, `${where}: the avatar stays 40px, got ${m.avatarWidth}`)
                ok(m.nameGap >= MIN_GAP, `${where}: the avatar does not cover the name (gap >= ${MIN_GAP}px), got ${m.nameGap}`)
                ok(m.previewGap >= MIN_GAP, `${where}: the avatar does not cover the last message (gap >= ${MIN_GAP}px), got ${m.previewGap}`)
                ok(m.height === 72, `${where}: the row stays 72px, got ${m.height}`)
                ok(m.line2Inside, `${where}: the last message line is not cut at the bottom of the row`)
                ok(m.chipsInLine1, `${where}: every shown category sits on the first line, before the time, got ${JSON.stringify(m.chips)}`)
                // الاسم أولى من التصنيفات: لا يُقصّ الاسم وتصنيفٌ ظاهر بجواره.
                ok(!(m.nameCut && m.chips.length), `${where}: the name is not cut while a category is shown, got ${JSON.stringify(m.chips)}`)
                const all = CATEGORY_NAMES[m.uuid]
                if (!all.length) ok(!m.nameCut, `${where}: a short name without categories shows in full`)
                const hidden = all.filter((n) => !m.chips.includes(n))
                ok(JSON.stringify(m.chips) === JSON.stringify(all.slice(0, m.chips.length)), `${where}: categories keep their order, got ${JSON.stringify(m.chips)}`)
                if (hidden.length) {
                    ok(m.more?.text === '+' + hidden.length, `${where}: «+${hidden.length}» for the hidden categories, got ${JSON.stringify(m.more)}`)
                    ok(m.more?.title === hidden.join('، '), `${where}: the «+N» title lists the hidden names, got ${m.more?.title}`)
                    ok(m.more?.inLine1 === true, `${where}: «+N» sits on the first line`)
                } else {
                    ok(m.more === null, `${where}: no «+N» when every category is shown, got ${JSON.stringify(m.more)}`)
                }
            }
            if (width === 420) {
                const by = Object.fromEntries(measured.map((m) => [m.uuid, m]))
                ok(JSON.stringify(by['uuid-2']?.chips) === '["محمد"]', `${dir} 420px: a short category still shows in full, got ${JSON.stringify(by['uuid-2']?.chips)}`)
                ok(measured.every((m) => !m.nameCut), `${dir} 420px: every name shows in full`)
                ok((by['uuid-4']?.chips.length ?? 0) >= 2, `${dir} 420px: a wide list shows more than one category, got ${JSON.stringify(by['uuid-4']?.chips)}`)
            }
            if (width === 420) {
                // الضغط على تصنيف ظاهر ما زال يفلتر القائمة به.
                const visits = await page.evaluate(() => {
                    window.__visits = []
                    document.querySelector('a[href="/chats/uuid-4"] [role="button"]').click()
                    return window.__visits
                })
                ok(visits.length === 1 && visits[0].url.includes('c2'), `${dir} 420px: clicking a category filters by it, got ${JSON.stringify(visits)}`)
            }
        }
    }

    ok(errors.length === 0, `no page errors, got ${JSON.stringify(errors)}`)
} finally {
    await browser.close()
}

if (fail.length) {
    console.error(`chat-row-avatar: ${fail.length} of ${checks} checks failed`)
    for (const f of fail) console.error(' - ' + f)
    process.exit(1)
}
console.log(`chat-row-avatar: ${checks} checks passed`)

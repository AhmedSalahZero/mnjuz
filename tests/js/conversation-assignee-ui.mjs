/**
 * اسم الموظف المسؤول على صفّ المحادثة (ChatTable.vue) وفي رأسها (ChatHeader.vue)،
 * في Chrome حقيقي.
 *
 * - الصفّ: شارة رمادية في آخر السطر الثاني باسم الموظف الأول، «You» لمحادثاتي،
 *   ولا شيء لغير المسندة. التصنيفات تبقى في السطر الأول، والصفّ 72px.
 * - الرأس: المكوّن يبقى حيّاً بين المحادثات، وكان اسم المسؤول يُحسب مرّة واحدة،
 *   فيبقى اسم المحادثة السابقة بعد الانتقال.
 * - قائمة «إسناد إلى» من أسماء الصفحة (chatTeam) لا من GET /team.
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

const tmp = mkdtempSync(join(tmpdir(), 'assignee-ui-'))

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
import ChatHeader from '@/Components/ChatComponents/ChatHeader.vue'

const state = reactive(window.__state)
window.__reactive = state
provide('updateTotalUnreadMessages', () => {})
</script>
<template>
  <div style="display:flex;gap:16px">
    <div style="width:420px;height:700px;display:flex;flex-direction:column">
      <ChatTable v-if="state.table" :rows="state.table.rows" :rowCount="state.table.rows.data.length" :filters="{}"
        :ticketingIsEnabled="true" status="all" chatSortDirection="desc" :contactCategoriesEnabled="true"
        :teamMembers="state.members" />
    </div>
    <div style="flex:1">
      <ChatHeader v-if="state.header" :contact="state.header.contact" :ticket="state.header.ticket"
        :ticketingIsEnabled="true" :displayContactInfo="false" :addon="0"
        :teamMembers="state.members" :canAssign="state.canAssign" />
    </div>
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

const MEMBERS = {
    1: { id: 1, first_name: 'أحمد', last_name: 'سالم', full_name: 'أحمد سالم', active: true },
    2: { id: 2, first_name: 'سارة', last_name: 'علي', full_name: 'سارة علي', active: true },
    3: { id: 3, first_name: 'منى', last_name: 'كمال', full_name: 'منى كمال', active: false },
    4: { id: 4, first_name: 'خليل', last_name: 'منصور', full_name: 'خليل منصور', active: true },
}
const text = (body) => ({ type: 'text', text: { body } })
const row = (id, assigned, extra = {}) => ({
    id, uuid: 'uuid-' + id, full_name: 'عميل ' + id, channel: 'whatsapp', avatar: null, is_blocked: false,
    ticket_status: 'open', ticket_assigned_to: assigned, ticket_assigned_seen: true, unread_messages: 0,
    contact_categories: [], last_chat: { metadata: JSON.stringify(text('رسالة ' + id)), deleted_at: null, created_at: '2026-11-28 10:00:00' },
    ...extra,
})

const browser = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] })

try {
    const page = await browser.newPage()
    await page.setViewport({ width: 1440, height: 900 })
    const errors = []
    page.on('pageerror', (e) => errors.push(e.message))
    page.on('console', (m) => m.type() === 'error' && errors.push(m.text()))
    await page.setContent(html, { waitUntil: 'load' })
    const settle = (ms = 120) => new Promise((r) => setTimeout(r, ms))

    // ── الصفّ ──
    await page.evaluate((members, rows) => window.__mount({ members, canAssign: true, table: { rows: { data: rows } }, header: null }), MEMBERS, [
        row(10, 2, { contact_categories: [{ id: 1, uuid: 'c1', name: 'VIP', background_color: '#000', text_color: '#fff' }], unread_messages: 3 }),
        row(11, 1),
        row(12, null),
        row(13, 3),
        row(14, 2, { last_chat: null }),
        row(15, 99),
    ])
    await settle()

    const rows = await page.evaluate(() => [...document.querySelectorAll('a[href^="/chats/uuid-"]')].map((a) => {
        const chip = a.querySelector('[data-test="assignee-chip"]')
        const pill = [...a.querySelectorAll('span')].find((s) => /^\d+$/.test(s.textContent.trim()) && s.className.includes('bg-green-600'))
        return {
            uuid: a.getAttribute('href').split('/').pop(),
            height: a.getBoundingClientRect().height,
            chip: chip ? chip.textContent.trim() : null,
            title: chip?.getAttribute('title') ?? null,
            inactive: chip?.dataset.inactive ?? null,
            chipLine: chip ? (chip.closest('[data-test="row-line-2"]') ? 2 : 1) : null,
            pillAfterChip: chip && pill ? !!(chip.compareDocumentPosition(pill) & Node.DOCUMENT_POSITION_FOLLOWING) : null,
            category: a.querySelector('[role="button"]')?.textContent.trim() ?? null,
        }
    }))
    const by = Object.fromEntries(rows.map((r) => [r.uuid, r]))

    ok(by['uuid-10']?.chip === 'سارة' && by['uuid-10']?.title === 'سارة علي', `colleague: first name with full name on hover, got ${JSON.stringify(by['uuid-10'])}`)
    ok(by['uuid-10']?.chipLine === 2, 'the chip sits on the second line')
    ok(by['uuid-10']?.category === 'VIP', 'the category stays on the first line')
    ok(by['uuid-10']?.pillAfterChip === true, 'the unread count comes after the chip')
    ok(by['uuid-11']?.chip === 'You', `mine: «You», got ${by['uuid-11']?.chip}`)
    ok(by['uuid-12']?.chip === null, 'unassigned: no chip')
    ok(by['uuid-13']?.chip === 'منى' && by['uuid-13']?.inactive === 'true', `removed member: name kept and marked, got ${JSON.stringify(by['uuid-13'])}`)
    ok(by['uuid-14']?.chip === 'سارة', `a row without a last message still shows the chip, got ${by['uuid-14']?.chip}`)
    ok(by['uuid-15']?.chip === null, 'an unknown member: no chip')
    ok(rows.every((r) => Math.round(r.height) === 72), `every row stays 72px, got ${rows.map((r) => r.height).join(',')}`)

    // الاسم يتبع تغيّر الإسناد لحظياً (الصفّ نفسه يتغيّر في Index.vue).
    await page.evaluate(() => { window.__reactive.table.rows.data[2].ticket_assigned_to = 4 })
    await settle()
    const live = await page.evaluate(() => document.querySelector('a[href="/chats/uuid-12"] [data-test="assignee-chip"]')?.textContent.trim() ?? null)
    ok(live === 'خليل', `the chip follows a live change, got ${live}`)

    // ── الرأس ──
    const sara = { id: 2, first_name: 'سارة', last_name: 'علي', full_name: 'سارة علي' }
    const ahmed = { id: 1, first_name: 'أحمد', last_name: 'سالم', full_name: 'أحمد سالم' }
    const contact = (id) => ({ id, uuid: 'uuid-' + id, full_name: 'عميل ' + id, first_name: 'عميل', last_name: String(id), channel: 'whatsapp', avatar: null, is_blocked: false, channel_capabilities: {}, ai_assistance_enabled: false })

    await page.reload({ waitUntil: 'load' })
    await page.setContent(html, { waitUntil: 'load' })
    await page.evaluate((members, c, t) => window.__mount({ members, canAssign: true, table: null, header: { contact: c, ticket: t } }), MEMBERS, contact(20), { id: 1, status: 'open', assigned_to: 2, user: sara })
    await settle()
    const headerValue = () => page.evaluate(() => document.querySelector('input[id^="headlessui-combobox-input"]')?.value ?? null)
    ok((await headerValue()) === 'سارة علي', `header shows the assignee, got ${await headerValue()}`)

    // الانتقال لمحادثة أخرى: المكوّن نفسه، والمسؤول الجديد.
    await page.evaluate((c, t) => { window.__reactive.header = { contact: c, ticket: t } }, contact(21), { id: 2, status: 'open', assigned_to: 1, user: ahmed })
    await settle()
    ok((await headerValue()) === 'أحمد سالم', `after switching conversations the header shows the new assignee, got ${await headerValue()}`)

    // غير مسندة.
    await page.evaluate((c) => { window.__reactive.header = { contact: c, ticket: { id: 3, status: 'open', assigned_to: null, user: null } } }, contact(22))
    await settle()
    ok((await headerValue()) === 'Unassigned', `an unassigned conversation shows «Unassigned», got ${await headerValue()}`)

    // حدث لحظي بلا كائن user: الاسم من أسماء الصفحة.
    await page.evaluate(() => { window.__reactive.header.ticket = { ...window.__reactive.header.ticket, assigned_to: 4, user: null } })
    await settle()
    ok((await headerValue()) === 'خليل منصور', `a live change without a user object takes the name from the team, got ${await headerValue()}`)

    // قائمة الإسناد: النشطون فقط، بلا GET /team.
    await page.evaluate(() => document.querySelector('button[id^="headlessui-combobox-button"]')?.click())
    await settle()
    const options = await page.evaluate(() => [...document.querySelectorAll('[role="option"]')].map((o) => o.textContent.trim()))
    ok(JSON.stringify(options.sort()) === JSON.stringify(['أحمد سالم', 'خليل منصور', 'سارة علي'].sort()), `assign options are the active members, got ${JSON.stringify(options)}`)
    const fetches = await page.evaluate(() => window.__fetches)
    ok(!fetches.some((u) => u.startsWith('/team')), `no request to /team, got ${JSON.stringify(fetches)}`)

    // من لا يملك الإسناد (موظف): لا خيارات، كما كان.
    await page.setContent(html, { waitUntil: 'load' })
    await page.evaluate((members, c, t) => window.__mount({ members, canAssign: false, table: null, header: { contact: c, ticket: t } }), MEMBERS, contact(20), { id: 1, status: 'open', assigned_to: 2, user: sara })
    await settle()
    await page.evaluate(() => document.querySelector('button[id^="headlessui-combobox-button"]')?.click())
    await settle()
    const agentOptions = await page.evaluate(() => [...document.querySelectorAll('[role="option"]')].length)
    ok(agentOptions === 0, `an agent gets no assign options, got ${agentOptions}`)
    ok((await headerValue()) === 'سارة علي', 'an agent still sees who has the conversation')

    ok(errors.length === 0, `no page errors, got ${JSON.stringify(errors)}`)
} finally {
    await browser.close()
}

if (fail.length) {
    console.error(`conversation-assignee-ui: ${fail.length} of ${checks} checks failed`)
    for (const f of fail) console.error(' - ' + f)
    process.exit(1)
}
console.log(`conversation-assignee-ui: ${checks} checks passed`)

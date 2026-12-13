/**
 * وضع «مضمَّن» للـ widget (data-mnjz-embedded): صفحة المحادثة المباشرة مع
 * الدعم في WebView التطبيق. النافذة مفتوحة من البداية وتملأ الشاشة، بلا زرّ
 * إغلاق ولا زرّ عائم، وEscape لا يغلقها: لو أُغلقت بقيت صفحة فارغة.
 *
 * يُشغَّل من جذر المشروع: node tests/js/webchat-embedded.mjs
 * يحتاج Chrome (CHROME_PATH أو /usr/bin/google-chrome). بدونه يخرج بالرمز 3.
 */
import { build } from 'esbuild'
import { existsSync, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { dirname, resolve } from 'node:path'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const chrome = process.env.CHROME_PATH || '/usr/bin/google-chrome'

if (!existsSync(chrome)) {
    console.log(`skip: Chrome not found at ${chrome}`)
    process.exit(3)
}

const { default: puppeteer } = await import(resolve(root, 'node_modules/puppeteer-core/lib/esm/puppeteer/puppeteer-core.js'))

const harness = `
import { render } from 'preact'
import { Widget } from './resources/widget/src/app/Widget.tsx'

window.fetch = async (url) => {
    const json = (data) => new Response(JSON.stringify(data), { status: 200, headers: { 'Content-Type': 'application/json' } })
    return String(url).includes('/messages') ? json({ messages: [], has_more: false }) : json({})
}

window.mountWidget = (embedded) => {
    // زائر معروف كما تكتبه صفحة الدعم: لا أسئلة بداية.
    localStorage.setItem('mnjz:wc_test', JSON.stringify({ token: 'tok', visitorId: 'v1', name: 'محمد علي - محل العطور', channel: null }))
    const host = document.getElementById('host')
    render(null, host)
    const config = {
        widget: {
            name: 'دعم واز',
            appearance: { color: '#16a34a', position: 'right', offset_x: 20, offset_y: 20, logo_url: null, title: 'الدعم', subtitle: '', welcome_message: 'أهلاً بك', language: 'ar' },
            prechat: { default_country: 'SA', phone: 'required', email: 'optional', name_label: null, phone_label: null, consent_text: null, handoff_message: null, handoff_message_en: null,
                questions: [{ id: 'name', target: 'name', validation: 'text', required: true, label_ar: null, label_en: null }] },
            behavior: { show_agent_names: true, sound: false, uploads: true },
        },
        available: true, open_now: true, realtime: null, bundle: null,
        limits: { text: 2000, media: {}, accept: [], files_per_send: 3 },
        faqs: 0,
    }
    render(<Widget ctx={{ base: 'https://app.test', key: 'wc_test', config, preview: false, open: false, embedded, typingMs: 0 }} />, host)
}
`

const bundle = await build({
    stdin: { contents: harness, resolveDir: root, loader: 'tsx', sourcefile: 'harness.tsx' },
    bundle: true,
    write: false,
    format: 'iife',
    jsx: 'automatic',
    jsxImportSource: 'preact',
    logLevel: 'silent',
})

const css = readFileSync(resolve(root, 'resources/widget/src/widget.css'), 'utf8')
const html = `<!doctype html><html><head><meta charset="utf-8"><style>${css}</style></head><body><div id="host"></div><script>${bundle.outputFiles[0].text}</script></body></html>`

let checks = 0
const fail = []
const ok = (cond, msg) => {
    checks++
    if (!cond) fail.push(msg)
}

const browser = await puppeteer.launch({ executablePath: chrome, headless: 'new', args: ['--no-sandbox'] })

try {
    const page = await browser.newPage()
    const errors = []
    page.on('pageerror', (e) => errors.push(e.message))
    await page.setRequestInterception(true)
    page.on('request', (request) => request.url().startsWith('https://app.test/')
        ? request.respond({ status: 200, contentType: 'text/html', body: html })
        : request.abort())

    const state = () => page.evaluate(() => {
        const panel = document.querySelector('.mnjz-panel')
        const r = panel?.getBoundingClientRect()

        return {
            panel: r ? { top: r.top, left: r.left, width: r.width, height: r.height } : null,
            close: Boolean(document.querySelector('.mnjz-close')),
            launcher: Boolean(document.querySelector('.mnjz-launcher')),
            intake: Boolean(document.querySelector('.mnjz-answer')),
            compose: Boolean(document.querySelector('.mnjz-compose')),
            viewport: { width: innerWidth, height: innerHeight },
        }
    })

    for (const [width, height] of [[390, 844], [1366, 768]]) {
        await page.setViewport({ width, height })
        await page.goto('https://app.test/support-chat')
        await page.evaluate(() => window.mountWidget(true))
        await page.waitForSelector('.mnjz-panel')

        const s = await state()
        ok(s.panel && Math.abs(s.panel.top) < 1 && Math.abs(s.panel.left) < 1, `${width}: panel starts at the corner (${JSON.stringify(s.panel)})`)
        ok(s.panel && Math.abs(s.panel.width - s.viewport.width) < 1 && Math.abs(s.panel.height - s.viewport.height) < 1, `${width}: panel fills the screen (${JSON.stringify(s.panel)} vs ${JSON.stringify(s.viewport)})`)
        ok(!s.close, `${width}: no close button`)
        ok(!s.launcher, `${width}: no floating button`)
        ok(!s.intake && s.compose, `${width}: known visitor goes straight to the composer`)

        await page.keyboard.press('Escape')
        ok((await state()).panel !== null, `${width}: Escape keeps the chat open`)
    }

    // تحكّم: الـ widget العادي لا يتغيّر (مغلق، بزرّ عائم).
    await page.setViewport({ width: 1366, height: 768 })
    await page.goto('https://app.test/shop')
    await page.evaluate(() => window.mountWidget(false))
    await page.waitForSelector('.mnjz-launcher')
    const normal = await state()
    ok(normal.panel === null && normal.launcher, 'normal widget stays closed with its floating button')

    ok(errors.length === 0, `page errors: ${errors.join(' | ')}`)

    // ---- الـ loader المبنيّ (public/widget/v1) كما تحمّله صفحة الدعم.
    // الصفحة نفسها شكلاً: نصّ بديل مخفي يظهر مع mnjz:unavailable.
    const built = (file) => readFileSync(resolve(root, 'public/widget/v1', file), 'utf8')
    const loaderPage = `<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"></head><body>`
        + `<p class="note" id="fallback" hidden>fallback</p>`
        + `<script>localStorage.setItem('mnjz:wc_live', JSON.stringify({ token: 'tok', visitorId: 'v1', name: 'محمد علي - محل العطور', channel: null }));`
        + `window.addEventListener('mnjz:unavailable', function () { document.getElementById('fallback').hidden = false })</script>`
        + `<script async src="https://app.test/widget/v1/loader.js" data-mnjz-key="wc_live" data-mnjz-embedded="1"></script></body></html>`
    let configStatus = 200
    const json = (request, status, data) => request.respond({ status, contentType: 'application/json', body: JSON.stringify(data) })

    const live = await browser.newPage()
    const liveErrors = []
    live.on('pageerror', (e) => liveErrors.push(e.message))
    await live.setRequestInterception(true)
    live.on('request', (request) => {
        const url = request.url()

        if (url === 'https://app.test/support-chat') return request.respond({ status: 200, contentType: 'text/html', body: loaderPage })
        if (url.startsWith('https://app.test/widget/v1/')) return request.respond({ status: 200, contentType: 'application/javascript', body: built(url.includes('app.js') ? 'app.js' : 'loader.js') })
        if (url.includes('/config')) {
            const config = JSON.parse(JSON.stringify(liveConfig))
            return configStatus === 200 ? json(request, 200, config) : json(request, configStatus, { message: 'error' })
        }
        if (url.includes('/messages')) return json(request, 200, { messages: [], has_more: false })
        if (url.startsWith('https://app.test/')) return json(request, 200, {})

        return request.abort()
    })

    const liveConfig = {
        widget: {
            name: 'دعم واز',
            appearance: { color: '#16a34a', position: 'right', offset_x: 20, offset_y: 20, logo_url: null, title: 'الدعم', subtitle: '', welcome_message: 'أهلاً بك', language: 'ar' },
            prechat: { default_country: 'SA', phone: 'required', email: 'optional', name_label: null, phone_label: null, consent_text: null, handoff_message: null, handoff_message_en: null,
                questions: [{ id: 'name', target: 'name', validation: 'text', required: true, label_ar: null, label_en: null }] },
            behavior: { show_agent_names: true, sound: false, uploads: true },
        },
        available: true, open_now: true, realtime: null, bundle: 'https://app.test/widget/v1/app.js',
        limits: { text: 2000, media: {}, accept: [], files_per_send: 3 },
        faqs: 0,
    }

    const shadowState = () => live.evaluate(() => {
        const shadow = document.querySelector('[id^="mnjz-webchat-"]')?.shadowRoot
        const r = shadow?.querySelector('.mnjz-panel')?.getBoundingClientRect()

        return {
            panel: r ? { top: r.top, left: r.left, width: r.width, height: r.height } : null,
            launcher: Boolean(shadow?.querySelector('button.l')),
            close: Boolean(shadow?.querySelector('.mnjz-close')),
            intake: Boolean(shadow?.querySelector('.mnjz-answer')),
            fallback: !document.getElementById('fallback').hidden,
            viewport: { width: innerWidth, height: innerHeight },
        }
    })

    await live.setViewport({ width: 390, height: 844 })
    await live.goto('https://app.test/support-chat')
    await live.waitForFunction(() => document.querySelector('[id^="mnjz-webchat-"]')?.shadowRoot?.querySelector('.mnjz-panel'), { timeout: 10000 }).catch(() => {})
    const opened = await shadowState()
    ok(opened.panel && Math.abs(opened.panel.width - opened.viewport.width) < 1 && Math.abs(opened.panel.height - opened.viewport.height) < 1, `built loader: panel opens full screen (${JSON.stringify(opened)})`)
    ok(!opened.launcher && !opened.close && !opened.intake, `built loader: no floating button, no close, no intake (${JSON.stringify(opened)})`)
    ok(!opened.fallback, 'built loader: fallback stays hidden when the chat works')

    // config يفشل: لا نافذة، والنصّ البديل يظهر بدل صفحة بيضاء.
    configStatus = 500
    await live.goto('https://app.test/support-chat')
    await live.waitForFunction(() => !document.getElementById('fallback').hidden, { timeout: 5000 }).catch(() => {})
    const failed = await shadowState()
    ok(failed.fallback && failed.panel === null, `built loader: failed config shows the fallback (${JSON.stringify(failed)})`)

    ok(liveErrors.length === 0, `built loader page errors: ${liveErrors.join(' | ')}`)
} finally {
    await browser.close()
}

if (fail.length) {
    console.error('✗ ' + fail.join('\n✗ '))
    process.exit(1)
}

console.log(`✓ webchat-embedded (${checks} checks)`)

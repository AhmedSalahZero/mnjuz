/**
 * رسالة لم تُرسل واتساب محتواها (رمز 131051) كما يراها الموظّف.
 *
 * الشكوى: «رمز الخطأ: 131051 — Message type is currently not supported»
 * بالإنجليزية، فيظنّ الموظّف أن النظام أضاع بيانات العميل. في الإنتاج
 * نوعان يحملان الرمز نفسه:
 *   - علامة ألبوم: واتساب يرسلها قبل مجموعة صور، والصور نفسها تصل تحتها
 *     (423 من 577 رسالة واردة في آخر 30 يوماً).
 *   - رسالة لم يصل محتواها فعلاً، فيطلب الموظّف من العميل إعادتها.
 *
 * وفقاعة Telegram/TikTok من النوع نفسه كانت ترمي TypeError لأن errors[0]
 * فيها بلا error_data — فتُرسم فارغة.
 *
 * المكوّنان يُترجَمان فعلاً ويُرسمان بـ @vue/server-renderer.
 */
import { readFileSync, writeFileSync, mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { pathToFileURL } from 'node:url'
import { parse, compileScript } from '@vue/compiler-sfc'
import { createSSRApp, h } from 'vue'
import { renderToString } from '@vue/server-renderer'
import { groupMediaAlbums, ALBUM_MARKER_SECONDS } from '../../resources/js/Composables/mediaAlbums.js'
import {
    WHATSAPP_REJECTED_INBOUND,
    WHATSAPP_REJECTED_OUTBOUND,
    UNSUPPORTED_ON_OTHER_CHANNEL,
} from '../../resources/js/Composables/unsupportedMessage.js'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    if (actual !== expected) fail.push(`${msg} — توقّعنا "${expected}" ووجدنا "${actual}"`)
}
const ok = (cond, msg) => {
    checks++
    if (!cond) fail.push(msg)
}

const ALBUM_MARKER_TEXT = 'Several photos were sent; they appear below.'
const META_ERROR = {
    code: 131051,
    title: 'Message type unknown',
    message: 'Message type unknown',
    error_data: { details: 'Message type is currently not supported.' },
}

let nextId = 1
const at = (seconds) => {
    const base = Date.parse('2026-11-26T14:19:00')
    const d = new Date(base + seconds * 1000)
    const pad = (n) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
}
const row = (metadata, seconds, direction = 'inbound', extra = {}) => ([{
    type: 'chat',
    value: {
        id: nextId++,
        uuid: 'u' + nextId,
        type: direction,
        metadata: JSON.stringify(metadata),
        created_at: at(seconds),
        deleted_at: null,
        status: 'delivered',
        logs: [],
        media: null,
        user: null,
        channel: 'whatsapp',
        ...extra,
    },
}])
const unsupported = (seconds, direction = 'inbound', extra = {}) =>
    row({ type: 'unsupported', errors: [META_ERROR], unsupported_type: 'unknown' }, seconds, direction, extra)
const image = (seconds, direction = 'inbound') =>
    row({ type: 'image', image: { caption: null } }, seconds, direction, { media: { path: 'https://cdn.test/a.jpg', type: 'image/jpeg' } })
const text = (seconds, direction = 'inbound') => row({ type: 'text', text: { body: 'مرحباً' } }, seconds, direction)

const markerOf = (items) => items.find((item) => item.kind === 'single'
    && JSON.parse(item.chat[0].value.metadata).type === 'unsupported')

// ------------------------------------------------- علامة الألبوم

is(ALBUM_MARKER_SECONDS, 15, 'مهلة علامة الألبوم 15 ثانية كما قيست في الإنتاج')

{
    const items = groupMediaAlbums([unsupported(0), image(3), image(4), image(5)])
    is(items.length, 2, 'العلامة مفردة والصور ألبوم واحد')
    is(markerOf(items)?.albumMarker, true, 'علامة قبل ألبوم بثلاث ثوانٍ تُعلَّم')
    is(items[1].kind, 'album', 'الألبوم نفسه يبقى كما هو')
    is(items[1].messages.length, 3, 'الألبوم يحمل صوره الثلاث')
}

is(markerOf(groupMediaAlbums([unsupported(0), image(0), image(1)]))?.albumMarker, true,
   'في الثانية نفسها تُعلَّم (المثال الإنتاجي)')
is(markerOf(groupMediaAlbums([unsupported(0), image(15), image(16)]))?.albumMarker, true,
   'عند 15 ثانية بالضبط تُعلَّم — الحدّ شامل')
ok(!markerOf(groupMediaAlbums([unsupported(0), image(16), image(17)]))?.albumMarker,
   'بعد 16 ثانية ليست علامة ألبوم')
ok(!markerOf(groupMediaAlbums([unsupported(5), image(2), image(3)]))?.albumMarker,
   'ألبوم أقدم من الرسالة لا يجعلها علامته')
ok(!markerOf(groupMediaAlbums([unsupported(0), image(2, 'outbound'), image(3, 'outbound')]))?.albumMarker,
   'ألبوم من الطرف الآخر لا يجعلها علامة')
ok(!markerOf(groupMediaAlbums([unsupported(0), text(1), image(2), image(3)]))?.albumMarker,
   'نصّ بينها وبين الصور يقطعها')

// سطر التذكرة يُكتب متزامناً في الثانية نفسها بعد الرسالة (محادثة جديدة أو
// مُعاد فتحها) فيقع بينها وبين الصور عند إعادة التحميل — 9 من 426 في الإنتاج.
const ticket = (seconds) => ([{ type: 'ticket', value: { id: nextId++, description: 'Conversation was opened', created_at: at(seconds) } }])
const note = (seconds) => ([{ type: 'notes', value: { id: nextId++, content: 'ملاحظة', created_at: at(seconds) } }])
is(markerOf(groupMediaAlbums([unsupported(0), ticket(0), image(0), image(2)]))?.albumMarker, true,
   'سطر تذكرة بينها وبين الصور لا يقطعها')
is(markerOf(groupMediaAlbums([unsupported(0), note(1), image(2), image(3)]))?.albumMarker, true,
   'ملاحظة بينها وبين الصور لا تقطعها')
is(markerOf(groupMediaAlbums([unsupported(0), ticket(0), note(1), image(2), image(3)]))?.albumMarker, true,
   'تذكرة وملاحظة معاً لا تقطعانها')
ok(!markerOf(groupMediaAlbums([unsupported(0), ticket(5), image(16), image(17)]))?.albumMarker,
   'مع التذكرة تبقى المهلة 15 ثانية من الرسالة نفسها لا من التذكرة')
ok(!markerOf(groupMediaAlbums([unsupported(0), ticket(0), text(1), image(2), image(3)]))?.albumMarker,
   'نصّ بعد التذكرة ما زال يقطعها')
ok(!markerOf(groupMediaAlbums([unsupported(0), ticket(1)]))?.albumMarker,
   'تذكرة في آخر القائمة بلا ألبوم بعدها لا تُعلِّم')
ok(!markerOf(groupMediaAlbums([unsupported(0), image(2)]))?.albumMarker,
   'صورة واحدة ليست ألبوماً')
ok(!markerOf(groupMediaAlbums([image(0), unsupported(1)]))?.albumMarker,
   'آخر القائمة بلا ما بعدها لا تُعلَّم')
ok(!markerOf(groupMediaAlbums([unsupported(0, 'inbound', { channel: 'telegram' }), image(2), image(3)]))?.albumMarker,
   'علامة الألبوم ظاهرة واتساب وحده — رسالة Telegram تبقى كما هي')
is(markerOf(groupMediaAlbums([unsupported(0, 'outbound'), image(4, 'outbound'), image(5, 'outbound')]))?.albumMarker, true,
   'الصادر من تطبيق واتساب للأعمال (التعايش) يُعلَّم كذلك')
is(markerOf(groupMediaAlbums([unsupported(0, 'inbound', { channel: null }), image(1), image(2)]))?.albumMarker, true,
   'صفّ قديم بلا قناة يُعامل واتساب')
ok(!markerOf(groupMediaAlbums([unsupported(0, 'inbound', { created_at: 'تالف' }), image(1), image(2)]))?.albumMarker,
   'تاريخ لا يُفهم لا يُعلِّم')

{
    const plain = groupMediaAlbums([text(0), image(3), image(4)])
    ok(plain.every((item) => item.albumMarker === undefined), 'العناصر الأخرى لا تحمل المفتاح أصلاً')
}

// ------------------------------------------------- الرسم الفعلي

const ROOT = new URL('../../', import.meta.url)
const tmp = mkdtempSync(join(tmpdir(), 'unsupported-ui-'))
const vueUrl = import.meta.resolve('vue')
const t = (key) => key

const stub = (name, body) => {
    const file = join(tmp, name)
    writeFileSync(file, body)
    return pathToFileURL(file).href
}
const emptyComponent = stub('empty.mjs', 'export default { render: () => null }\n')
const mapStub = stub('map.mjs', 'export const GoogleMap = { render: () => null }\nexport const Marker = { render: () => null }\n')
const inertiaStub = stub('inertia.mjs', 'export const usePage = () => ({ props: { config: [] } })\n')
const axiosStub = stub('axios.mjs', 'export default { get: async () => ({ data: {} }) }\n')
const bubbleStub = stub('bubble.mjs', `import { h } from '${vueUrl}'\nexport default { props: ['content', 'type'], render() { return h('div', 'BUBBLE:' + this.content.id) } }\n`)
const albumStub = stub('album.mjs', `import { h } from '${vueUrl}'\nexport default { props: ['messages', 'type'], render() { return h('div', 'ALBUM:' + this.messages.map((m) => m.id).join(',')) } }\n`)
const composable = (name) => new URL(`resources/js/Composables/${name}.js`, ROOT).href

const load = async (relative, replacements) => {
    const filename = relative.split('/').pop()
    const { descriptor, errors } = parse(readFileSync(new URL(relative, ROOT), 'utf8'), { filename })
    ok(errors.length === 0, `${filename}: خطأ في التحليل`)

    let code = compileScript(descriptor, { id: filename, inlineTemplate: true }).content
        .replace(/from ['"]vue['"]/g, `from '${vueUrl}'`)
    for (const [pattern, target] of replacements) {
        code = code.replace(pattern, `from '${target}'`)
    }
    code = code.replace(/from ['"]@\/Composables\/(\w+)['"]/g, (_, name) => `from '${composable(name)}'`)
    ok(!/from ['"](@\/|\.\/)/.test(code), `${filename}: استيراد لم يُحلّ في الاختبار`)

    const file = join(tmp, filename.replace('.vue', '.mjs'))
    writeFileSync(file, code)
    return (await import(pathToFileURL(file))).default
}

const Bubble = await load('resources/js/Components/ChatComponents/ChatBubble.vue', [
    [/from ['"]@inertiajs\/vue3['"]/g, inertiaStub],
    [/from ['"]vue3-google-map['"]/g, mapStub],
    [/from ['"](@\/Components\/Modal\.vue|\.\/ImageLightbox\.vue|\.\/ContactCardBubble\.vue|@\/Components\/Template\/CarouselCardsStrip\.vue)['"]/g, emptyComponent],
])
const Thread = await load('resources/js/Components/ChatComponents/ChatThread.vue', [
    [/from ['"]axios['"]/g, axiosStub],
    [/from ['"]@inertiajs\/vue3['"]/g, inertiaStub],
    [/from ['"]@\/Components\/ChatComponents\/ChatBubble\.vue['"]/g, bubbleStub],
    [/from ['"]@\/Components\/ChatComponents\/ChatMediaAlbum\.vue['"]/g, albumStub],
])

const render = async (component, props) => {
    const app = createSSRApp({ render: () => h(component, props) })
    app.config.globalProperties.$t = t
    app.config.errorHandler = (error) => { throw error }
    try {
        return (await renderToString(app)).replace(/<!--[^>]*-->/g, '')
    } catch (error) {
        return 'THREW: ' + error.message
    }
}
const bubble = (entry) => render(Bubble, { content: entry[0].value, type: entry[0].value.type })

{
    const html = await bubble(unsupported(0))
    ok(!html.startsWith('THREW'), `واتساب الوارد يُرسم — ${html}`)
    ok(html.includes(WHATSAPP_REJECTED_INBOUND), 'واتساب الوارد: الموظّف يُطلب منه ما يفعل')
    ok(html.includes('131051'), 'رمز الخطأ يبقى ظاهراً')
    ok(!html.includes('Message type is currently not supported.'), 'النصّ الإنجليزي من Meta لم يعد يُعرض')
}

{
    const html = await bubble(unsupported(0, 'outbound'))
    ok(html.includes(WHATSAPP_REJECTED_OUTBOUND), 'الصادر لا يقول «المرسلة من العميل»')
    ok(!html.includes(WHATSAPP_REJECTED_INBOUND), 'الصادر لا يطلب من الموظّف مراسلة العميل')
}

{
    const html = await bubble(unsupported(0, 'inbound', { channel: null }))
    ok(html.includes(WHATSAPP_REJECTED_INBOUND), 'صفّ قديم بلا قناة يُعامل واتساب')
}

{
    const telegram = row({ type: 'unsupported', errors: [{ title: 'Unsupported Telegram message type' }] }, 0, 'inbound', { channel: 'telegram' })
    const html = await bubble(telegram)
    ok(!html.startsWith('THREW'), `Telegram بلا error_data لا يرمي — ${html}`)
    ok(html.includes(UNSUPPORTED_ON_OTHER_CHANNEL), 'Telegram يقول إن النوع لا يُعرض، لا «رفض واتساب»')
    ok(!html.includes(WHATSAPP_REJECTED_INBOUND), 'لا ذكر لواتساب في قناة أخرى')
    ok(!/Error code/.test(html), 'لا رمز خطأ حين لا رمز')
}

{
    const html = await bubble(row({ type: 'unsupported' }, 0, 'inbound', { channel: 'tiktok' }))
    ok(!html.startsWith('THREW'), `بلا errors إطلاقاً لا يرمي — ${html}`)
    ok(html.includes(UNSUPPORTED_ON_OTHER_CHANNEL), 'بلا errors: النصّ العام')
}

{
    const html = await bubble(row({ type: 'unsupported', errors: [] }, 0, 'inbound'))
    ok(!html.startsWith('THREW'), `errors فارغة لا ترمي — ${html}`)
    ok(html.includes(WHATSAPP_REJECTED_INBOUND), 'واتساب بلا رمز: النصّ نفسه')
    ok(!/Error code/.test(html), 'errors فارغة: لا سطر رمز')
}

{
    const marker = unsupported(0)
    const first = image(3)
    const second = image(4)
    const html = await render(Thread, {
        contactId: 1,
        initialMessages: [marker, first, second],
        hasMoreMessages: false,
        initialNextPage: 1,
    })
    ok(!html.startsWith('THREW'), `المحادثة تُرسم — ${html}`)
    ok(html.includes(ALBUM_MARKER_TEXT), 'علامة الألبوم سطر يقول إن الصور تحتها')
    ok(!html.includes('BUBBLE:' + marker[0].value.id), 'علامة الألبوم لا تُرسم فقاعة خطأ')
    ok(html.includes(`ALBUM:${first[0].value.id},${second[0].value.id}`), 'الصور تبقى ألبوماً تحت السطر')
}

{
    const lone = unsupported(0)
    const html = await render(Thread, {
        contactId: 1,
        initialMessages: [lone, text(30)],
        hasMoreMessages: false,
        initialNextPage: 1,
    })
    ok(html.includes('BUBBLE:' + lone[0].value.id), 'الرسالة وحدها تبقى فقاعة')
    ok(!html.includes(ALBUM_MARKER_TEXT), 'الرسالة وحدها بلا سطر الألبوم')
}

rmSync(tmp, { recursive: true, force: true })

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}

console.log(`OK — ${checks} فحصاً`)

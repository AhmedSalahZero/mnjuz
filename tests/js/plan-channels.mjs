/**
 * القنوات في الباقة: ما تعرضه الشاشات حين تُقفل قناة.
 *
 * - صفحة الباقة تنبّه قبل قفل قناة تستخدمها منشآت.
 * - بطاقة القناة تعرض «غير متاحة في باقتك» مع الترقية، ومع الفصل إن كانت مربوطة.
 * - المحادثة تعرض لافتة مكان صندوق الكتابة حسب قناة جهة الاتصال.
 */
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'
import { channelsInUseBeingClosed, contactChannelClosed, planChannelValues } from '../../resources/js/Composables/planChannels.js'
import { inPlanStatus } from '../../resources/js/Composables/channelStatus.js'
import { isSelectableChannel, initialCampaignChannel } from '../../resources/js/Composables/campaignChannels.js'

const root = new URL('../../', import.meta.url)
const read = (path) => readFileSync(new URL(path, root), 'utf8')

let checks = 0
const fail = []
const ok = (cond, msg) => {
    checks++
    if (!cond) fail.push(msg)
}
const is = (actual, expected, msg) => {
    const a = JSON.stringify(actual)
    const e = JSON.stringify(expected)
    ok(a === e, `${msg} — توقّعنا ${e} ووجدنا ${a}`)
}

const row = (channel, open, connected) => ({ channel, label: channel, open, connected })

// ------------------------------------- أزرار الباقة والتنبيه

const rows = [row('whatsapp', true, 5), row('telegram', true, 3), row('email', true, 0), row('tiktok', false, 2)]

is(planChannelValues(rows), { whatsapp: true, telegram: true, email: true, tiktok: false }, 'الأزرار تبدأ بالمحفوظ')
is(planChannelValues(undefined), {}, 'بلا صفوف لا تسقط الصفحة')

const closing = (values) => channelsInUseBeingClosed(rows, values).map((r) => r.channel)

is(closing({ whatsapp: true, telegram: false, email: true, tiktok: false }), ['telegram'], 'قناة مستخدمة تُقفل: تنبيه')
is(closing({ whatsapp: true, telegram: true, email: false, tiktok: false }), [], 'قناة لا يستخدمها أحد: بلا تنبيه')
is(closing({ whatsapp: true, telegram: true, email: true, tiktok: false }), [], 'المقفولة من قبل: بلا تنبيه')
is(closing({ whatsapp: true, telegram: true, email: true, tiktok: true }), [], 'الفتح: بلا تنبيه')
is(closing({ whatsapp: false, telegram: false, email: false, tiktok: false }), ['whatsapp', 'telegram'], 'أكثر من قناة: كلها في التنبيه')

// ------------------------------------- بطاقة القناة

const connected = { key: 'Connected', tone: 'success', detail: '@shop_bot' }

is(inPlanStatus(connected, true), connected, 'المتاحة كما هي')
is(inPlanStatus(connected, false), { key: 'Not in your plan', tone: 'muted', detail: '@shop_bot' }, 'المقفولة تقول السبب وتبقي اسم الحساب')

// ------------------------------------- لافتة المحادثة

is(contactChannelClosed({ channel: 'telegram' }, ['telegram']), true, 'قناة المحادثة مقفولة')
is(contactChannelClosed({ channel: 'whatsapp' }, ['telegram']), false, 'قناة أخرى مقفولة لا تمسّ واتساب')
is(contactChannelClosed({ channel: null }, ['whatsapp']), true, 'جهة بلا قناة هي واتساب')
is(contactChannelClosed(null, ['whatsapp']), false, 'بلا محادثة مفتوحة')
is(contactChannelClosed({ channel: 'telegram' }, undefined), false, 'بلا قائمة من الخادم')

// ------------------------------------- منتقي الحملة

const option = (value, extra = {}) => ({ value, connected: true, coming_soon: false, available: true, ...extra })

is(isSelectableChannel(option('telegram', { available: false })), false, 'مربوطة خارج الباقة لا تُختار')
is(isSelectableChannel(option('telegram')), true, 'مربوطة داخل الباقة تُختار')
is(initialCampaignChannel([option('whatsapp', { available: false }), option('telegram')]), 'telegram', 'واتساب مقفولة: أوّل متاحة')

// ------------------------------------- الشاشات تُترجَم وفيها ما يلزم

const compile = (path) => {
    const source = read(path)
    const { descriptor, errors } = parse(source, { filename: path })
    ok(errors.length === 0, `${path}: ${errors.map((e) => e.message).join('؛ ')}`)
    const script = descriptor.scriptSetup ? compileScript(descriptor, { id: path }) : null
    const template = compileTemplate({ source: descriptor.template?.content ?? '', filename: path, id: path, compilerOptions: { prefixIdentifiers: true, bindingMetadata: script?.bindings } })
    ok(template.errors.length === 0, `${path}: ${template.errors.map((e) => e.message ?? e).join('؛ ')}`)

    return descriptor.template?.content ?? ''
}

const pages = {
    plan: compile('resources/js/Pages/Admin/SubscriptionPlan/Show.vue'),
    channels: compile('resources/js/Pages/User/Settings/Channels.vue'),
    channel: compile('resources/js/Pages/User/Settings/Channel.vue'),
    email: compile('resources/js/Pages/User/Settings/EmailChannel.vue'),
    whatsapp: compile('resources/js/Pages/User/Settings/Whatsapp.vue'),
    dashboard: compile('resources/js/Pages/User/Dashboard.vue'),
    chat: compile('resources/js/Pages/User/Chat/Index.vue'),
    composer: compile('resources/js/Components/ChatComponents/ChatForm.vue'),
    campaign: compile('resources/js/Components/CampaignForm.vue'),
    billing: compile('resources/js/Pages/User/Billing/Plan.vue'),
    landing: compile('resources/js/Pages/Frontend/Index.vue'),
    notice: compile('resources/js/Components/ChannelNotInPlan.vue'),
}

ok(pages.plan.includes('form.channels[row.channel]'), 'صفحة الباقة: زر لكل قناة')
ok(pages.plan.includes('<AlertModal'), 'صفحة الباقة: تأكيد قبل القفل')
ok(pages.notice.includes('href="/subscription"'), 'الترقية تفتح صفحة الباقات')
for (const name of ['channel', 'email', 'whatsapp']) {
    ok(pages[name].includes('<ChannelNotInPlan'), `صفحة ${name}: لافتة الترقية`)
}
ok(pages.dashboard.includes('whatsappAvailable'), 'لوحة التحكم: بطاقة واتساب تعرف الباقة')
ok(pages.composer.includes('v-else-if="channelClosed"'), 'المحادثة: لافتة القناة المقفولة')
ok((pages.composer.match(/!channelClosed &&/g) ?? []).length === 2, 'المحادثة: نموذجا الكتابة يختفيان')
ok(pages.chat.includes(':closedChannels="props.closedChannels"'), 'المحادثة تمرّر القنوات المقفولة')
ok(pages.campaign.includes('option.available === false'), 'منتقي الحملة يقول إن القناة خارج الباقة')
for (const name of ['billing', 'landing']) {
    ok(pages[name].includes('in (item.channels'), `أسعار ${name}: سطر لكل قناة`)
}

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}

console.log(`OK — ${checks} فحصاً`)

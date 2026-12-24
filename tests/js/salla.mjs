// فحص منطق سلة في الواجهة: node tests/js/salla.mjs
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import * as salla from '../../resources/js/Composables/salla.js'

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8')
const php = (path, name) => read(path).match(new RegExp(name))[1]

// كل حدث وقيمة وسبب يكتبه الخادم له نص، فلا يرى التاجر مفتاحاً داخلياً.
const model = read('app/Models/SallaAutomation.php')
const statuses = [...php('app/Models/SallaAutomation.php', 'STATUSES = \\[([^\\]]+)').matchAll(/'([a-z_]+)'/g)].map((m) => m[1])
const events = [...model.matchAll(/const (?:CART|COD|PAYMENT|TRACKING|RATING|NEW_ORDER) = '([a-z_]+)'/g)].map((m) => m[1]).concat(statuses)
assert.equal(events.length, 10)
assert.deepEqual(events.filter((event) => !salla.eventLabels[event]), [])

const fields = [...read('app/Services/Salla/SallaMessage.php').matchAll(/^ {12}'([a-z_]+)' => /gm)].map((m) => m[1])
assert.ok(fields.length >= 9)
assert.deepEqual(fields.filter((field) => !salla.fieldLabels[field]), [])

const engine = read('app/Services/Salla/SallaAutomations.php')
const reasons = new Set([...engine.matchAll(/(?:cancel\(|SKIPPED, |FAILED, |CANCELLED, |return \[null, )'([a-z]+_[a-z_]+|error|unknown)'/g)].map((m) => m[1]))
for (const reason of ['order_changed', 'cart_changed', 'link_missing', 'not_connected', 'opted_out', 'contacts_limit', 'send_failed', 'salla_refused', 'message_limit', 'too_late', 'unknown', 'error', 'confirmed_by_button', 'channel_not_in_plan', 'rule_off', 'no_phone', 'cancel_asked', 'order_old', 'shipment_done', 'buttons_changed', ...reasons]) {
    assert.ok(salla.runReasons[reason], `no text for the reason ${reason}`)
}
for (const state of ['waiting', 'active', 'reconnect_required', 'uninstalled']) assert.ok(salla.connectionStatuses[state])

// كل نص له ترجمة.
const arabic = JSON.parse(read('lang/ar.json'))
const english = JSON.parse(read('lang/en.json'))
const texts = [salla.eventLabels, salla.fieldLabels, salla.buttonActions, salla.runReasons, salla.orderMessages].flatMap((group) => Object.values(group))
    .concat(Object.values(salla.connectionStatuses).flatMap(([label, , hint]) => [label, hint].filter(Boolean)), salla.orderMessage('down'), salla.shipmentMessage('not_found'), salla.runReason('pending', 'error'))
for (const file of ['Pages/User/Settings/Salla.vue', 'Pages/User/Settings/SallaAutomations.vue', 'Components/Salla/SallaOrders.vue']) {
    texts.push(...[...read(`resources/js/${file}`).matchAll(/\$t\('((?:[^'\\]|\\.)+)'/g)].map((m) => m[1]))
}
assert.deepEqual([...new Set(texts)].filter((text) => !arabic[text] || !english[text]), [])

// الأزرار: التاجر يختار لكل زر (قالب يبدأ بزر الإلغاء كان سيُحفظ معكوساً)، والمحفوظ يبقى كما هو.
const buttons = [{ index: 1, text: 'تأكيد' }, { index: 2, text: 'إلغاء' }, { index: 3, text: 'اتصل بنا' }]
assert.deepEqual(salla.buttonsFor(buttons), { 1: null, 2: null, 3: null })
assert.deepEqual(salla.buttonsFor(buttons, { 2: 'confirm' }), { 1: null, 2: 'confirm', 3: null })
assert.deepEqual(salla.buttonsFor(undefined), {})
// اسم كل زر يذهب مع الحفظ: القالب قد يتغيّر والصفحة مفتوحة.
assert.deepEqual(salla.buttonTexts(buttons), { 1: 'تأكيد', 2: 'إلغاء', 3: 'اتصل بنا' })
assert.deepEqual(salla.buttonTexts(undefined), {})

// تغيير الحدث: رابط التقييم لا يبقى في قاعدة شحن.
assert.deepEqual(salla.keepKnownFields([{ source: 'salla', value: 'rating_url' }, { source: 'text', value: 'x' }, { source: 'salla', value: 'reference' }], ['customer', 'reference']),
    [{ source: 'salla', value: 'customer' }, { source: 'text', value: 'x' }, { source: 'salla', value: 'reference' }])

assert.equal(salla.money({ amount: 1350.5, currency: 'SAR' }, 'ar'), '1,350.5 ريال')
assert.equal(salla.money({ amount: 0, currency: 'SAR' }, 'en'), '0 SAR')
assert.equal(salla.money({ amount: null, currency: 'SAR' }), '—')
assert.equal(salla.money(null), '—')
assert.equal(arabic[salla.runReason('pending', 'error')], 'حدث خطأ، وسنعيد المحاولة.')
assert.equal(salla.runReason('failed', 'error'), salla.runReasons.error)
assert.equal(salla.runReason('failed', 'new_reason'), 'Other reason')
assert.deepEqual(['KWD', 'BHD', 'OMR', 'JOD', 'SAR'].map((currency) => salla.money({ amount: 12.345, currency }, 'en')), ['12.345 KWD', '12.345 BHD', '12.345 OMR', '12.345 JOD', '12.35 SAR'])

// صف الشحنة يتكلم عن الطلب، لا عن رقم العميل.
assert.equal(salla.shipmentMessage('not_found'), 'This order is no longer available.')
assert.equal(salla.shipmentMessage('busy'), salla.orderMessages.busy)
assert.equal(arabic[salla.runReasons.link_missing], 'لا يوجد رابط من سلة، فلم تُرسل الرسالة.')
assert.equal(arabic[salla.eventLabels.new_order], 'وصول طلب جديد')

assert.equal(salla.showsSalla({ connected: true }, { channel: null }), true)
assert.equal(salla.showsSalla({ connected: true }, { channel: 'telegram' }), false)
assert.equal(salla.showsSalla({ connected: false }, {}), false)
assert.equal(salla.showsSalla(null, {}), false)

assert.equal(salla.canRetry('down'), true)
assert.equal(salla.canRetry('reconnect'), false)
console.log('salla: ok')

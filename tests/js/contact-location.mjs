/**
 * «آخر موقع مُشارَك» في بطاقة جهة الاتصال.
 *
 * contacts.location يصل كائناً من cast الموديل، وقد يصل نصّاً من مسار قديم
 * أو null لمن لم يشارك. والرابط نفسه رابط فقاعة الموقع في المحادثة.
 */
import { googleMapsUrl, normalizeContactLocation } from '../../resources/js/Composables/contactLocation.js'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    const a = JSON.stringify(actual)
    const e = JSON.stringify(expected)
    if (a !== e) fail.push(`${msg} — توقّعنا ${e} ووجدنا ${a}`)
}

const stored = { latitude: 24.7136, longitude: 46.6753, name: 'المكتب', address: 'الرياض', shared_at: '2026-11-18T11:06:40Z', chat_id: 9 }

is(normalizeContactLocation(stored), { latitude: 24.7136, longitude: 46.6753, name: 'المكتب', address: 'الرياض', sharedAt: '2026-11-18T11:06:40Z' }, 'كائن من الموديل')
is(normalizeContactLocation(JSON.stringify(stored)).latitude, 24.7136, 'نصّ JSON')
is(normalizeContactLocation({ latitude: '21.5', longitude: '39.2' }), { latitude: 21.5, longitude: 39.2, name: null, address: null, sharedAt: null }, 'نقطة خام بنصوص')
is(normalizeContactLocation(null), null, 'لم يشارك')
is(normalizeContactLocation('nope'), null, 'نصّ تالف')
is(normalizeContactLocation({ latitude: 'x', longitude: 1 }), null, 'إحداثيات غير رقمية')
is(normalizeContactLocation({ latitude: 0, longitude: 0 }), null, '0,0 ليست موقعاً')
is(normalizeContactLocation({ latitude: 91, longitude: 0 }), null, 'خارج النطاق')

is(googleMapsUrl(normalizeContactLocation(stored)), 'https://www.google.com/maps/search/?api=1&query=24.7136,46.6753', 'رابط الخرائط كما في فقاعة المحادثة')
is(googleMapsUrl(null), null, 'بلا موقع لا رابط')

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}

console.log(`contact-location: ${checks} checks passed`)

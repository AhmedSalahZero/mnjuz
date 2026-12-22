/**
 * اسم العميل على المحادثة المعروضة حين يصل مع الرسالة.
 *
 * العطل: عميل إنستغرام بلا اسم يكتب، فيُحفظ اسمه على الخادم، والصفحة المفتوحة
 * تبقى بلا اسم حتى إعادة التحميل.
 */
import { fillMissingName } from '../../resources/js/Composables/contactName.js'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    if (actual !== expected) fail.push(`${msg} — توقّعنا "${expected}" ووجدنا "${actual}"`)
}

const open = (over = {}) => ({ id: 7, uuid: 'aaa-111', full_name: '', ...over })
const message = (over = {}) => ({ contact_id: 7, contact_full_name: 'Ahmed Ali', ...over })

{
    const c = open({ full_name: '' })
    fillMissingName(c, message())
    is(c.full_name, 'Ahmed Ali', 'محادثة بلا اسم تأخذ الاسم')
}

{
    const c = open({ full_name: null })
    fillMissingName(c, message())
    is(c.full_name, 'Ahmed Ali', 'والاسم null كذلك')
}

{
    const c = open({ full_name: 'عميل مهم' })
    fillMissingName(c, message())
    is(c.full_name, 'عميل مهم', 'اسم موجود لا يتغيّر')
}

{
    // الخادم يحذف الاسم من حمولة كبيرة.
    const c = open({ full_name: '' })
    fillMissingName(c, message({ contact_full_name: null }))
    is(c.full_name, '', 'رسالة بلا اسم لا تغيّر شيئاً')
}

{
    const c = open({ full_name: '' })
    fillMissingName(c, message({ contact_id: 8 }))
    is(c.full_name, '', 'رسالة محادثة أخرى لا تغيّر شيئاً')
}

{
    // لا محادثة مفتوحة، أو رسالة بلا حمولة: لا خطأ.
    fillMissingName(null, message())
    fillMissingName(open(), null)
}

if (fail.length) {
    console.error(fail.join('\n'))
    process.exit(1)
}

console.log(`OK — ${checks} فحصاً`)

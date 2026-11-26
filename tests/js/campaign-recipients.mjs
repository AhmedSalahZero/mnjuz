/**
 * «إرسال إلى» في نموذج الحملة: مجموعة (بلا «كل جهات الاتصال») أو جهات
 * اتصال محددة. منطق الاختيار وحقول الطلب، بلا متصفّح.
 *
 * القائمة تُرسَل نصّ JSON واحداً: الطلب يصير multipart مع ملف الترويسة،
 * وفيه يقطع PHP ما بعد 1000 حقل بلا خطأ.
 */
import {
    AUDIENCE_CONTACTS,
    AUDIENCE_GROUP,
    addContacts,
    audienceRequestFields,
    groupOptions,
    isSelected,
    removeContact,
    toggleContact,
} from '../../resources/js/Composables/campaignRecipients.js'

let checks = 0
const fail = []
const is = (actual, expected, msg) => {
    checks++
    const a = JSON.stringify(actual)
    const e = JSON.stringify(expected)
    if (a !== e) fail.push(`${msg} — توقّعنا ${e} ووجدنا ${a}`)
}

const contact = (n, fields = {}) => ({ uuid: `c-${n}`, full_name: `عميل ${n}`, phone: `+96650000000${n}`, selectable: true, ...fields })
const uuids = (list) => list.map((c) => c.uuid)

// ------------------------------------- الثوابت

is(AUDIENCE_GROUP, 'group', 'وضع المجموعة')
is(AUDIENCE_CONTACTS, 'contacts', 'وضع المحددة')

// ------------------------------------- خيارات المجموعة: بلا «الكل»

is(
    groupOptions([{ uuid: 'g-1', name: 'VIP' }, { uuid: 'g-2', name: 'العيد' }]),
    [{ value: 'g-1', label: 'VIP' }, { value: 'g-2', label: 'العيد' }],
    'المجموعات وحدها'
)
is(groupOptions([]).some((o) => o.value === 'all'), false, 'لا «كل جهات الاتصال» ولو بلا مجموعات')
is(groupOptions(null), [], 'بلا مجموعات = قائمة فارغة')

// ------------------------------------- اختيار وإلغاء

let result = toggleContact([], contact(1), 10)
is(uuids(result.selected), ['c-1'], 'الضغط يختار')
is(result.limitReached, false, 'لا حدّ بعد')
is(isSelected(result.selected, 'c-1'), true, 'مختارة')
is(isSelected(result.selected, 'c-2'), false, 'غير مختارة')

result = toggleContact(result.selected, contact(1), 10)
is(uuids(result.selected), [], 'الضغط الثاني يلغي')

const before = [contact(1)]
toggleContact(before, contact(2), 10)
is(uuids(before), ['c-1'], 'لا يغيّر القائمة الأصلية')

result = toggleContact([], contact(3, { selectable: false }), 10)
is(uuids(result.selected), [], 'جهة لا تصلها الحملة لا تُختار')

result = toggleContact([contact(1), contact(2)], contact(3), 2)
is(uuids(result.selected), ['c-1', 'c-2'], 'الحدّ يمنع الإضافة')
is(result.limitReached, true, 'ويقول ذلك')

result = toggleContact([contact(1), contact(2)], contact(2), 2)
is(uuids(result.selected), ['c-1'], 'الإلغاء متاح عند الحدّ')

is(uuids(removeContact([contact(1), contact(2)], 'c-1')), ['c-2'], 'الحذف من المختارين')

// ------------------------------------- تحديد كل النتائج

result = addContacts([contact(1)], [contact(1), contact(2), contact(3)], 10)
is(uuids(result.selected), ['c-1', 'c-2', 'c-3'], 'الدمج بلا تكرار، والقديم أولاً')
is(result.added, 2, 'عدد ما أُضيف فعلاً')
is(result.limitReached, false, 'دون الحدّ')

result = addContacts([contact(1)], [contact(2), contact(3), contact(4)], 3)
is(uuids(result.selected), ['c-1', 'c-2', 'c-3'], 'يتوقّف عند الحدّ')
is(result.added, 2, 'أُضيف ما يتّسع له')
is(result.limitReached, true, 'ويقول إن الباقي لم يُضَف')

result = addContacts([], [contact(1, { selectable: false }), contact(2)], 10)
is(uuids(result.selected), ['c-2'], 'ما لا يُختار لا يُضاف')

result = addContacts([contact(1)], [contact(1)], 1)
is(result.limitReached, false, 'لا شيء جديد = لا تنبيه بالحدّ')

// ------------------------------------- حقول الطلب

is(
    audienceRequestFields(AUDIENCE_GROUP, 'g-1', [contact(1)]),
    { audience: 'group', contacts: 'g-1', contact_uuids: null },
    'المجموعة: uuid المجموعة، بلا قائمة'
)
is(
    audienceRequestFields(AUDIENCE_CONTACTS, 'g-1', [contact(1), contact(2)]),
    { audience: 'contacts', contacts: null, contact_uuids: '["c-1","c-2"]' },
    'المحددة: القائمة نصّ JSON، وحقل المجموعة فارغ'
)
is(
    audienceRequestFields(AUDIENCE_CONTACTS, null, []),
    { audience: 'contacts', contacts: null, contact_uuids: '[]' },
    'المحددة الفارغة تصل فارغة فيرفضها الخادم برسالته'
)

if (fail.length) {
    console.error('✗ ' + fail.join('\n✗ '))
    process.exit(1)
}

console.log(`✓ campaign-recipients: ${checks} checks`)

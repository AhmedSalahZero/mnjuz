/**
 * «إرسال إلى» في نموذج الحملة: مجموعة، أو جهات اتصال محددة.
 *
 * منطق خالص ليُختبر في node (tests/js/campaign-recipients.mjs). المختارون
 * قائمة {uuid, full_name, phone}، ولا تُعدَّل القائمة الأصلية أبداً.
 */

export const AUDIENCE_GROUP = 'group'
export const AUDIENCE_CONTACTS = 'contacts'

/**
 * خيارات المجموعة — بلا «كل جهات الاتصال»: من أراد الجميع يرسل إلى مجموعة،
 * أو يختارهم في «جهات اتصال محددة».
 */
export const groupOptions = (contactGroups) => (Array.isArray(contactGroups) ? contactGroups : [])
    .map((group) => ({ value: group.uuid, label: group.name }))

export const isSelected = (selected, uuid) => selected.some((contact) => contact.uuid === uuid)

const pick = (contact) => ({ uuid: contact.uuid, full_name: contact.full_name ?? '', phone: contact.phone ?? null })

/** ضغطة على جهة: تُختار، أو يُلغى اختيارها. الإلغاء متاح دائماً، والإضافة حتى الحدّ. */
export const toggleContact = (selected, contact, limit) => {
    if (isSelected(selected, contact.uuid)) {
        return { selected: removeContact(selected, contact.uuid), limitReached: false }
    }

    if (contact.selectable === false) {
        return { selected, limitReached: false }
    }

    if (selected.length >= limit) {
        return { selected, limitReached: true }
    }

    return { selected: [...selected, pick(contact)], limitReached: false }
}

/** «تحديد كل النتائج»: يُضاف الجديد بعد القديم، حتى الحدّ. */
export const addContacts = (selected, contacts, limit) => {
    const known = new Set(selected.map((contact) => contact.uuid))
    const next = [...selected]
    let added = 0
    let limitReached = false

    for (const contact of contacts) {
        if (contact.selectable === false || known.has(contact.uuid)) {
            continue
        }

        if (next.length >= limit) {
            limitReached = true
            break
        }

        known.add(contact.uuid)
        next.push(pick(contact))
        added++
    }

    return { selected: next, added, limitReached }
}

export const removeContact = (selected, uuid) => selected.filter((contact) => contact.uuid !== uuid)

/**
 * حقول الطلب: audience، والمجموعة أو القائمة. القائمة نصّ JSON واحد — الطلب
 * يصير multipart مع ملف الترويسة، وفيه يقطع PHP ما بعد 1000 حقل بلا خطأ.
 */
export const audienceRequestFields = (audience, groupUuid, selected) => (audience === AUDIENCE_CONTACTS
    ? { audience: AUDIENCE_CONTACTS, contacts: null, contact_uuids: JSON.stringify(selected.map((contact) => contact.uuid)) }
    : { audience: AUDIENCE_GROUP, contacts: groupUuid, contact_uuids: null })

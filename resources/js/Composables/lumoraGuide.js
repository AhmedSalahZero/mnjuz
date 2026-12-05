/**
 * دليل ربط لامورا للتاجر.
 *
 * لامورا تعرض الصلاحيات بالعربي: قسم مثل «الموظفون» وتحته مربعات عرض وإنشاء وتعديل.
 * هنا كل صلاحية نطلبها مع قسمها ومربعها، حتى يجدها التاجر كما تظهر عنده.
 * القيم مفاتيح ترجمة، والعربي في ar.json مطابق لنص شاشة لامورا.
 */
export const guideScopes = {
    'branches:read': ['Branches', 'View'],
    'clients:read': ['Clients', 'View'],
    'clients:create': ['Clients', 'Create'],
    'bookings:read': ['Bookings', 'View'],
    'bookings:create': ['Bookings', 'Create'],
    'bookings:update': ['Bookings', 'Edit'],
    'bookings:cancel': ['Bookings', 'Cancel'],
    'services:read': ['Services', 'View'],
    'employees:read': ['Employees', 'View'],
    'availability:read': ['Available times', 'View'],
    'custom_fields:read': ['Custom fields', 'View'],
    'cancellation_reasons:read': ['Cancellation reasons', 'View'],
    'client_tags:read': ['Client tags', 'View'],
    'client_groups:read': ['Client groups', 'View'],
    'client_segments:read': ['Client segments', 'View'],
    'client_health:read': ['Client health file', 'View'],
}

/** أسماء الأحداث كما تظهر في نافذة «إضافة وجهة» في لامورا. */
export const guideEventLabels = {
    'booking.created': 'Booking created',
    'booking.updated': 'Booking updated',
    'booking.status_changed': 'Booking status changed',
    'booking.deleted': 'Booking deleted',
    'client.created': 'New client in a branch',
    'client.updated': 'Client details updated',
}

/**
 * صفوف الجدول لكل مجموعة صلاحيات.
 * مربعات القسم الواحد تُجمع في سطر واحد، بترتيب أول ظهور.
 */
export function guideRows(scopes) {
    return Object.entries(scopes).map(([group, list]) => {
        const items = []
        for (const scope of list) {
            const place = guideScopes[scope]
            if (!place) continue

            const [section, box] = place
            const row = items.find((item) => item.section === section)
            if (row) {
                row.boxes.push(box)
            } else {
                items.push({ section, boxes: [box] })
            }
        }

        return { group, items }
    })
}

/**
 * جدول الدليل: الصلاحيات اللازمة معًا، فيظهر كل قسم في سطر واحد بكل مربعاته،
 * ثم الاختيارية وحدها. المجموعة الفارغة لا تظهر.
 */
export function guideTable(scopes) {
    return guideRows({
        needed: [...(scopes.basic ?? []), ...(scopes.booking ?? []), ...(scopes.write ?? [])],
        optional: scopes.optional ?? [],
    }).filter((row) => row.items.length)
}

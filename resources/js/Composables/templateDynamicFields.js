/**
 * قائمة «ديناميكي» في متغيّرات قالب واتساب: الحقول الأساسية ثم حقول جهة
 * الاتصال التي أضافتها المنشأة.
 *
 * الخادم يرسل حقول المنشأة (TemplateDynamicFields::customFields) بالشكل
 * {id: 'field:<اسم الحقل>', label}، وid هو ما يُحفظ في الحملة كما هو.
 * منطق خالص ليُختبر في node (tests/js/campaign-custom-dynamic-fields.mjs).
 *
 * @param {Array<{value: string, label: string}>} builtIn
 * @param {Array<{id: string, label?: string}>|null|undefined} contactFields
 * @returns {Array<{value: string, label: string}>}
 */
export const withContactFields = (builtIn, contactFields) => [
    ...builtIn,
    ...(Array.isArray(contactFields) ? contactFields : [])
        .filter((field) => field && typeof field.id === 'string' && field.id !== '')
        .map((field) => ({
            value: field.id,
            label: typeof field.label === 'string' && field.label !== '' ? field.label : field.id.replace(/^field:/, ''),
        })),
]

/**
 * رسالة النظام (flash) التي لم تُعرض بعد، أو null.
 *
 * القالب يُبنى من جديد مع كل صفحة، فيسأل عن الرسالة نفسها أكثر من مرّة.
 * وزرّ الرجوع يعيد الصفحة المحفوظة برسالتها القديمة. في الحالتين لا نعرضها.
 */
let lastStatus = null
let restoredFromHistory = performance.getEntriesByType('navigation')[0]?.type === 'back_forward'

window.addEventListener('popstate', () => {
    restoredFromHistory = true
})

// زيارة جديدة إلى الخادم: ما يأتي بعدها رسالة جديدة.
document.addEventListener('inertia:start', () => {
    restoredFromHistory = false
})

export function takeFlashMessage(status) {
    if (status == null || status === lastStatus) return null
    lastStatus = status

    return restoredFromHistory ? null : status.message
}

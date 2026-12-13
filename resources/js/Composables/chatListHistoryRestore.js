/**
 * هل رجعت صفحة المحادثات من سجلّ المتصفّح؟
 *
 * فتح محادثة يضيف خطوة في السجلّ. عند زرّ الرجوع (أو السحب للرجوع في Safari)
 * يبني Inertia الصفحة من النسخة المحفوظة في السجلّ، فتغيب عنها المحادثات
 * والرسائل التي وصلت بعدها. الصفحة تسأل هنا عند تركيبها لتطلب القائمة
 * والمحادثة المفتوحة من الخادم من جديد.
 *
 * الرجوع يصل بطريقتين:
 * - حدث popstate والصفحة محمّلة.
 * - تحميل كامل للمستند (بعد نشر نسخة جديدة مثلاً). لا يقع popstate هنا،
 *   وInertia يبني الصفحة من history.state.
 *
 * app.js يستورد هذا الملف، فالمستمع يُسجَّل مع أوّل تحميل لأي صفحة. لو سُجّل
 * من ملف صفحة المحادثات لفاته الرجوع إليها من صفحة لم تحمّله بعد.
 */
const CHAT_PAGE = 'User/Chat/Index'

function isBackForwardLoadOfChatPage() {
    try {
        const navigation = globalThis.performance?.getEntriesByType?.('navigation')?.[0]

        return navigation?.type === 'back_forward' && globalThis.history?.state?.component === CHAT_PAGE
    } catch {
        return false
    }
}

let restoredFromHistory = isBackForwardLoadOfChatPage()

if (typeof window !== 'undefined') {
    window.addEventListener('popstate', (event) => {
        restoredFromHistory = event.state?.component === CHAT_PAGE
    })
}

/** true مرّة واحدة بعد الرجوع إلى صفحة المحادثات، ثم false. */
export function takeChatListHistoryRestore() {
    const restored = restoredFromHistory
    restoredFromHistory = false

    return restored
}

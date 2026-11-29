/**
 * «أول من يرد يستلم المحادثة»: متى يُقفل صندوق الكتابة لأن المحادثة مع زميل.
 *
 * دالّة نقيّة (tests/js/conversation-ownership.mjs). المصادر بالأسبقية:
 *   1. رفض الخادم (409) — يعرف ما لم يصل الصفحة بعد.
 *   2. التذكرة الحيّة (ConversationAssigneeChanged يحدّثها).
 *   3. reply_state كما حُمّلت به المحادثة (ChatService::replyState).
 * الخادم يرفض في كل الأحوال (ReplyGuard)؛ القفل هنا لكي لا يكتب الموظف ردّاً
 * لن يُرسل.
 *
 * وبعده «منع ردّين في الوقت نفسه»: زميل يكتب ردّاً الآن (replyLock.js و
 * tests/js/reply-lock-client.mjs).
 */

export const ASSIGNED_TO_OTHER = 'conversation_assigned_to_other'
// «منع ردّين في الوقت نفسه»: زميل يكتب ردّاً الآن (replyLock.js).
export const REPLY_LOCKED = 'conversation_reply_locked'

function idOf(value) {
    if (value === null || value === undefined || value === '') return null
    const id = Number(value)
    return Number.isFinite(id) && id > 0 ? id : null
}

/**
 * @param {{ replyState: ?object, assignedTo?: (number|string|null), members?: object, currentUserId: (number|string), refusal?: ?object, replying?: ?{userId: number, name: string, expiresAt: number}, now?: number }} input
 *        assignedTo: undefined = لا حالة حيّة بعد (يُقرأ reply_state)، null = بلا أحد الآن.
 *        replying: زميل يكتب الآن بساعة الصفحة (replyLock.js: remoteLock). المحادثة
 *        مع زميل تسبقه: لا تُفتح لغيره بانتهاء كتابته.
 * @returns {{ code: string, holder: number, name: string, canTakeOver: boolean } | null}
 */
export function composerLockFor({ replyState, assignedTo, members = {}, currentUserId, refusal = null, replying = null, now = Date.now() }) {
    return claimLockFor({ replyState, assignedTo, members, currentUserId, refusal })
        ?? replyingLockFor({ members, currentUserId, replying, now })
}

/** زميل يكتب ردّاً الآن: لا «إسناد إليّ» هنا — ينتهي بإرساله. */
function replyingLockFor({ members, currentUserId, replying, now }) {
    const holder = idOf(replying?.userId)
    if (holder === null || holder === idOf(currentUserId) || !(Number(replying.expiresAt) > now)) return null

    return { code: REPLY_LOCKED, holder, name: replying.name || members?.[holder]?.full_name || '', canTakeOver: false }
}

function claimLockFor({ replyState, assignedTo, members, currentUserId, refusal }) {
    const me = idOf(currentUserId)
    const canTakeOver = replyState?.can_take_over === true

    if (refusal && refusal.code === ASSIGNED_TO_OTHER) {
        const holder = idOf(refusal.assignee?.id)
        if (holder !== null && holder !== me) {
            const name = refusal.assignee?.name || members?.[holder]?.full_name || ''
            return { code: ASSIGNED_TO_OTHER, holder, name, canTakeOver }
        }
    }

    if (replyState?.claim_on_reply !== true) return null

    const holder = assignedTo === undefined ? idOf(replyState.assigned_to) : idOf(assignedTo)
    if (holder === null || holder === me) return null

    const member = members?.[holder]
    const fromPage = holder === idOf(replyState.assigned_to)
    // من خرج من الفريق لا يحجب المحادثة: الرد يستلمها.
    const active = member ? member.active !== false : (fromPage ? replyState.assignee_active === true : true)
    if (!active) return null

    const name = member?.full_name || (fromPage ? replyState.assigned_to_name : null) || ''

    return { code: ASSIGNED_TO_OTHER, holder, name, canTakeOver }
}

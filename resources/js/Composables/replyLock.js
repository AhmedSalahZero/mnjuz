/**
 * «منع ردّين في الوقت نفسه» (chat.reply_lock): حجز المحادثة ما دام الموظف يكتب.
 *
 * الخادم هو الحَكَم (ReplyLock + ReplyGuard): يرفض إرسال غير صاحب الحجز. هنا:
 *   - createReplyLockClient: صفحة من يكتب. أول حرف يحجز، والكتابة تجدّد الحجز
 *     مرّة كل ping_seconds (لا مع كل حرف)، ومسح النص أو مغادرة المحادثة أو
 *     إغلاق التبويب يفكّه. الإرسال الناجح يفكّه الخادم بنفسه.
 *   - remoteLock / applyReplyLockEvent: صفحة زميله. يأتيها الحجز مع فتح
 *     المحادثة (reply_state) ومن البثّ (ConversationReplyLockChanged) ومن رفض
 *     الخادم (409)، وتُخفيه بنفسها عند expires_at.
 *
 * بلا Vue ولا axios (tests/js/reply-lock-client.mjs).
 */

export const REPLY_LOCKED = 'conversation_reply_locked'
export const DEFAULT_PING_SECONDS = 5

const hasText = (text) => typeof text === 'string' && text.trim() !== ''

/**
 * @param {{
 *   hold: (uuid: string) => Promise<{ data: any }>,
 *   release: (uuid: string) => Promise<any>,
 *   releaseOnUnload?: (uuid: string) => void,
 *   onRefused?: (body: object) => void,
 *   now?: () => number,
 * }} deps
 */
export function createReplyLockClient({ hold, release, releaseOnUnload = () => {}, onRefused = () => {}, now = () => Date.now() }) {
    let contactUuid = null
    let enabled = false
    let pingMs = DEFAULT_PING_SECONDS * 1000
    let holding = false
    let wanted = false
    let inFlight = false
    let lastPingAt = -Infinity
    // يتغيّر مع كل محادثة: ردّ وصل بعد الانتقال لا يمسّ المحادثة الجديدة.
    let generation = 0

    const forget = () => {
        holding = false
        lastPingAt = -Infinity
    }

    const releaseNow = (uuid) => {
        try {
            Promise.resolve(release(uuid)).catch(() => { })
        } catch (e) {
            // ينتهي الحجز وحده بعد ttl_seconds.
        }
    }

    async function ping() {
        if (!enabled || !contactUuid || inFlight) return
        const at = now()
        if (at - lastPingAt < pingMs) return

        inFlight = true
        lastPingAt = at
        const uuid = contactUuid
        const mine = generation

        try {
            const { data } = await hold(uuid)
            if (mine !== generation) {
                if (data?.acquired) releaseNow(uuid)
                return
            }
            if (data?.enabled === false) {
                // الخيار مطفأ: لا محاولة أخرى في هذه المحادثة.
                enabled = false
                forget()
                return
            }
            holding = data?.acquired === true
            // مسح ما كتب (أو أرسل) والطلب في الطريق: لا يبقى حاجزاً بلا نصّ.
            if (holding && !wanted) {
                forget()
                releaseNow(uuid)
            }
        } catch (error) {
            if (mine !== generation) return
            holding = false
            const body = error?.response?.data
            if (error?.response?.status === 409 && body?.code) onRefused(body)
        } finally {
            if (mine === generation) inFlight = false
        }
    }

    /** غادر المحادثة (انتقال أو إغلاق المكوّن). */
    function leave() {
        generation++
        inFlight = false
        wanted = false
        if (holding && contactUuid) releaseNow(contactUuid)
        forget()
    }

    return {
        /** المحادثة المعروضة وإعدادها من reply_state. محادثة أخرى ⇒ يُفكّ حجز السابقة. */
        setContact(uuid, { enabled: on = false, pingSeconds } = {}) {
            if ((uuid || null) !== contactUuid) leave()
            contactUuid = uuid || null
            enabled = !!on
            if (Number(pingSeconds) > 0) pingMs = Number(pingSeconds) * 1000
        },

        /** كل تغيّر في نصّ الصندوق. */
        input(text) {
            wanted = hasText(text)
            if (wanted) {
                ping()
                return
            }
            if (holding && contactUuid) {
                const uuid = contactUuid
                forget()
                releaseNow(uuid)
            }
        },

        /** أُرسل الرد: الخادم فكّ الحجز بنفسه (ReplyGuard::send). */
        sent() {
            wanted = false
            forget()
        },

        leave,

        /** التبويب يُغلق أو يختفي: طلب يكمل بعد الإغلاق (keepalive). */
        unload() {
            if (holding && contactUuid) {
                try {
                    releaseOnUnload(contactUuid)
                } catch (e) {
                    // ينتهي وحده.
                }
            }
            forget()
        },

        get holding() {
            return holding
        },
    }
}

const idOf = (value) => {
    if (value === null || value === undefined || value === '') return null
    const id = Number(value)
    return Number.isFinite(id) && id > 0 ? id : null
}

/**
 * حجز زميل بساعة هذه الصفحة. الخادم يرسل expires_at بساعته ومعه وقته
 * (server_time أو at)، والفرق بين الساعتين يُطرح.
 *
 * @param {{ user_id: any, name?: string, expires_at: any } | null} lock
 * @returns {{ userId: number, name: string, expiresAt: number } | null}
 */
export function remoteLock(lock, serverNow, localNow = Date.now()) {
    const userId = idOf(lock?.user_id)
    const expiresAt = Number(lock?.expires_at)
    if (userId === null || !Number.isFinite(expiresAt) || expiresAt <= 0) return null

    const server = Number(serverNow)
    const offset = Number.isFinite(server) && server > 0 ? localNow - server : 0
    const local = expiresAt + offset

    return local > localNow ? { userId, name: lock?.name || '', expiresAt: local } : null
}

/** رفض الخادم (409 conversation_reply_locked) ⇒ حجز زميل. */
export function remoteLockFromRefusal(body, localNow = Date.now()) {
    const replying = body?.replying || {}

    return remoteLock({ user_id: replying.id, name: replying.name, expires_at: replying.expires_at }, body?.server_time, localNow)
}

/**
 * حدث ConversationReplyLockChanged ⇒ حجز المحادثة المفتوحة بعده.
 *
 * @param {{ lock: object|null, lastAt: number }} state  lastAt: وقت آخر حدث طُبّق (بساعة الخادم).
 * @returns {{ lock: object|null, lastAt: number }}
 */
export function applyReplyLockEvent(state, event, { openContactId, localNow = Date.now() }) {
    const current = state ?? { lock: null, lastAt: 0 }
    if (!event || idOf(event.contact_id) === null || idOf(event.contact_id) !== idOf(openContactId)) return current

    // حدث أقدم من آخر ما طُبّق (وصل متأخراً): لا يُعيد حجزاً فُكّ.
    const at = Number(event.at) || 0
    if (at && at < current.lastAt) return current

    if (event.state === 'released') {
        const lock = current.lock && current.lock.userId === idOf(event.user_id) ? null : current.lock
        return { lock, lastAt: at || current.lastAt }
    }

    if (event.state === 'locked') {
        return { lock: remoteLock(event, event.at, localNow), lastAt: at || current.lastAt }
    }

    return current
}

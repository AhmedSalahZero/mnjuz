/**
 * دمج رسالة واردة من البثّ في شريط المحادثة.
 *
 * الرسالة الواحدة تصل أكثر من مرّة: بثّ عند الإرسال يحمل معرّفنا المؤقّت،
 * ثم بثّ لكل تغيّر حالة (sent/delivered/read) يحمل wam_id مكان المعرّف
 * المؤقّت. وصولها بترتيب غير متوقّع كان يُنتج فقاعات مكرّرة — ملفّان مرفوعان
 * يظهران ثلاثة حتى إعادة تحميل الصفحة.
 *
 * فُصلت دالّةً نقيّة لتُختبر بلا Vue: المنطق هنا هو موضع العلّة، لا العرض.
 *
 * @param {Array} thread شريط المحادثة (يُعدَّل في مكانه)
 * @param {Array} chat   الحمولة المبثوثة: [{ type, value, tempMessageId? }]
 * @returns {{ merged: boolean, appended: boolean }}
 */
export function mergeChatIntoThread(thread, chat) {
	const entry = chat?.[0]
	if (!entry?.value || entry.value.deleted_at != null) {
		return { merged: false, appended: false }
	}

	const wamId = entry.value.wam_id

	// الفقاعة المتفائلة تُخزَّن بـwam_id = المعرّف المؤقّت.
	const tempIndex = entry.tempMessageId
		? thread.findIndex((item) => item?.[0]?.value?.wam_id === entry.tempMessageId)
		: -1

	const realIndex = wamId
		? thread.findIndex((item) => item?.[0]?.value?.wam_id === wamId)
		: -1

	// الرسالة موجودة بالفعل: نُحدّثها ونُسقط أي فقاعة مؤقّتة باقية لها.
	// بدون هذا الإسقاط تبقى الفقاعتان معاً — وهو أصل التكرار.
	if (realIndex !== -1) {
		thread[realIndex] = chat
		if (tempIndex !== -1 && tempIndex !== realIndex) {
			thread.splice(tempIndex, 1)
		}
		return { merged: true, appended: false }
	}

	if (tempIndex !== -1) {
		thread[tempIndex] = chat
		return { merged: true, appended: false }
	}

	thread.push(chat)
	return { merged: true, appended: true }
}

const messageKey = (item) => {
	const entry = item?.[0]
	return entry?.value?.id != null ? `${entry.type}:${entry.value.id}` : null
}

/**
 * المحادثة نفسها جاءت من الخادم من جديد (بعد عودة الاتصال مثلاً): الخادم
 * يرسل آخر صفحة فقط، فتضيع الرسائل الأقدم التي حمّلها الموظف بـ«تحميل المزيد»
 * ويُعاد إلى آخر المحادثة. ما قبل أوّل رسالة في الصفحة الجديدة يبقى.
 *
 * بلا تداخل (فاتته رسائل أكثر من صفحة) تُعرض الصفحة الجديدة وحدها: إبقاء
 * القديمة فوقها كان سيخفي فجوة بينهما.
 *
 * @param {Array} current ما في الشاشة الآن، الأقدم أوّلاً
 * @param {Array} fresh   الصفحة الأخيرة من الخادم، الأقدم أوّلاً. تُعدَّل في مكانها
 *                        ولا تُنسخ: الصفحة تضيف الرسائل اللحظية على هذه المصفوفة
 *                        نفسها، فلو عُرضت نسخة لما ظهر ما يصل بعد التحديث.
 * @returns {Array}
 */
export function keepOlderLoadedMessages(current, fresh) {
	const firstKey = messageKey(fresh?.[0])
	if (!firstKey || !Array.isArray(current)) return fresh

	const at = current.findIndex((item) => messageKey(item) === firstKey)
	if (at <= 0) return fresh

	fresh.unshift(...current.slice(0, at))
	return fresh
}

/**
 * رسائل «تحميل المزيد» التي ليست في الشاشة بعد.
 *
 * الصفحات تُعدّ من الأحدث، فكل رسالة جديدة تؤخّر حدودها: الصفحة التالية تبدأ
 * بما هو ظاهر. وبعد الرجوع بـ Back يعيد سجلّ المتصفّح الرسائل المحمّلة مع رقم
 * الصفحة القديم.
 *
 * @param {Array} current ما في الشاشة الآن
 * @param {Array} older   صفحة أقدم من الخادم
 * @returns {Array}
 */
export function olderMessagesNotShown(current, older) {
	const shown = new Set((current ?? []).map(messageKey).filter(Boolean))
	return (older ?? []).filter((item) => !shown.has(messageKey(item)))
}

/**
 * «تحميل المزيد»: أوّل صفحة أقدم فيها رسائل ليست في الشاشة.
 *
 * صفحة كلها ظاهرة (بعد Back مثلاً) تُتخطّى إلى التي بعدها. والموظف قد يفتح
 * محادثة أخرى قبل وصول الرد: حينها لا تُعاد صفحة، فلا تظهر رسائل عميل في
 * محادثة غيره.
 *
 * @param {object}   options
 * @param {number}   options.page       أوّل صفحة تُطلب
 * @param {Function} options.fetchPage  (page) => Promise<{messages, hasMoreMessages, nextPage}>
 * @param {Function} options.shown      () => ما في الشاشة الآن
 * @param {Function} options.isStale    () => true إن تغيّرت المحادثة
 * @returns {Promise<{older: Array, hasMore: boolean, nextPage: number}|null>}
 */
export async function fetchOlderMessages({ page, fetchPage, shown, isStale }) {
	let nextPage = page
	for (;;) {
		const response = await fetchPage(nextPage)
		if (isStale()) return null

		const fetched = response.messages ?? []
		const older = olderMessagesNotShown(shown(), fetched)
		const hasMore = Boolean(response.hasMoreMessages)
		nextPage = response.nextPage
		if (older.length || !fetched.length || !hasMore) return { older, hasMore, nextPage }
	}
}

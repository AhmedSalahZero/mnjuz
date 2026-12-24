<template>
	<AppLayout v-slot:default="slotProps">
		<div class="md:flex md:flex-grow md:overflow-hidden md:h-screen min-h-0">
			<div class="md:w-[30%] md:flex flex-col h-full min-h-0 bg-white border-r border-l" :class="contact ? 'hidden' : ''">
				<!--
					محادثات وصلت أثناء البحث. لا تُدرج في النتائج كي لا تلتبس
					بها، ولا تُخفى كي لا تفوت.

					والنصّ يقول «غير معروضة» لا «خارج بحثك»: المحادثة قد تكون
					مطابِقة للبحث لكنها في صفحة لم تُحمَّل بعد، والحدث لا يحمل
					الرقم فلا سبيل إلى تمييز الحالتين. فنقول المؤكَّد.
				-->
				<button v-if="heldArrivals.length" type="button" @click="showAllChats"
					class="flex w-full items-center justify-between gap-2 border-b border-amber-200 bg-amber-50 px-3 py-2 text-start text-xs text-amber-900 hover:bg-amber-100">
					<span>
						{{ $t('New conversations arrived that are not shown') }}
						<span class="font-semibold">({{ heldArrivals.length }})</span>
					</span>
					<span class="shrink-0 font-semibold underline">{{ $t('Clear search') }}</span>
				</button>
				<ChatTable class="flex-1 min-h-0" :rows="rows" :filters="props.filters" :rowCount="props.rowCount"
					:ticketingIsEnabled="ticketingIsEnabled" :status="props?.status"
					:chatSortDirection="props.chat_sort_direction"
					:contactCategoriesEnabled="props.contactCategoriesEnabled"
					:hasMoreContacts="hasMoreContacts"
					:isLoadingMoreContacts="isLoadingMoreContacts || refreshingList"
					:connectedChannels="props.connectedChannels || []"
					:teamMembers="teamMembers"
					@load-more-contacts="loadMoreContacts" />
			</div>
			<div class="min-w-0 bg-cover flex flex-col chat-bg"
				:class="contact ? 'h-screen md:w-[70%]' : 'md:h-screen md:w-[70%]'">
				<ChatHeader v-if="contact" :ticketingIsEnabled="ticketingIsEnabled" :contact="contact"
					:displayContactInfo="displayContactInfo" :ticket="currentTicket" :addon="addon"
					:teamMembers="teamMembers" :canAssign="canAssignConversations" :lumora="props.lumora" :salla="props.salla"
					@toggleView="toggleContactView" @deleteThread="deleteThread" @closeThread="closeThread" />
				<div v-if="contact && !displayTemplate" class="flex-1 overflow-y-auto" ref="scrollContainer2">
					<ChatThread v-if="!displayContactInfo && !loadingThread" :contactId="contact.id"
						:initialMessages="chatThread" :hasMoreMessages="hasMoreMessages" :initialNextPage="nextPage" />
					<Contact v-if="displayContactInfo" class="bg-white h-full" :fields="props.fields" :contact="contact"
						:locationSettings="props.locationSettings" />
				</div>
				<div v-if="props.contact?.is_blocked"
					class="is-blocked flex justify-center items-center gap-2 px-3 py-1 h-[80px] text-center bg-red-50/80 backdrop-blur-sm border border-red-200 rounded-lg">
					<div class="relative flex h-2 w-2">
						<span
							class="animate-ping absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75"></span>
						<span class="relative inline-flex rounded-full h-2 w-2 bg-red-500"></span>
					</div>
					<span class="text-xs font-bold text-red-800 uppercase tracking-tighter">{{ $t('Blocked')
					}}</span>
				</div>
				<div v-if="
					contact &&
					!contact.is_blocked &&
					!displayContactInfo &&
					!formLoading &&
					!displayTemplate
				" class="w-full py-4">
					<ChatForm :contact="contact" :simpleForm="simpleForm" :alwaysWideComposer="alwaysWideComposer" :chatLimitReached="isChatLimitReached" :closedChannels="props.closedChannels"
						:composerLock="composerLock" :takingOver="takingOver"
						:replyLockEnabled="!!contact?.reply_state?.reply_lock_enabled"
						:replyLockPingSeconds="contact?.reply_state?.reply_lock_ping_seconds"
						@viewTemplate="displayTemplate = true" @newMessage="generateNewMessage"
						@removeMessage="removeOptimisticMessage"
						@replyRefused="onReplyRefused" @takeOver="takeOverConversation" />
				</div>
				<div v-if="displayTemplate && contact" class="flex-1 overflow-y-hidden">
					<CampaignForm v-if="displayTemplate && contact" class="bg-white h-full" :contact="contact.uuid"
						:templates="templates" :contactGroups="[]" :settings="props.settings" :displayCancelBtn="false"
						:displayTitle="true" :isCampaignFlow="false" :scheduleTemplate="false"
						:contactFieldOptions="props.contactFieldOptions || []"
						:sendText="'Send Message'" @viewTemplate="displayTemplate = false" />
				</div>
			</div>
			<!--<div v-if="contact" class="md:w-[25%] min-w-0 bg-cover flex flex-col bg-white border-l">
                <ChatContact v-if="contact" class="bg-white h-full" :contact="contact" />
            </div>-->
		</div>
		<button class="hidden" ref="toggleNavbarBtn" @click="slotProps.toggleNavBar"></button>
	</AppLayout>
</template>
<script setup>
import CampaignForm from '@/Components/CampaignForm.vue'
import ChatForm from '@/Components/ChatComponents/ChatForm.vue'
import ChatHeader from '@/Components/ChatComponents/ChatHeader.vue'
import ChatTable from '@/Components/ChatComponents/ChatTable.vue'
import ChatThread from '@/Components/ChatComponents/ChatThread.vue'
import Contact from '@/Components/ContactInfo.vue'
import { router, usePage } from '@inertiajs/vue3'
import { default as axios } from 'axios'
import debounce from 'lodash/debounce'
import { computed, nextTick, onMounted, onUnmounted, ref, toRaw, watch } from 'vue'
import { getOrJoinChatChannel } from '../../../echo'
import { applyAiAssistanceUpdate } from '@/Composables/contactUpdates'
import { fillMissingName } from '@/Composables/contactName'
import { mergeChatIntoThread } from '@/Composables/mergeChatIntoThread'
import { holdArrival, shouldHoldArrival } from '@/Composables/filteredChatArrivals'
import { applyAssigneeChange, teamMemberMap } from '@/Composables/conversationAssignee'
import { composerLockFor } from '@/Composables/conversationOwnership'
import { applyReplyLockEvent, REPLY_LOCKED, remoteLock, remoteLockFromRefusal } from '@/Composables/replyLock'
import { takeChatListHistoryRestore } from '@/Composables/chatListHistoryRestore'
import { whenNoVisitInFlight } from '@/Composables/broadcastReconnect'
import AppLayout from './../Layout/App.vue'
const props = defineProps({
	rows: Array,
	rowCount: Number,
	pusherSettings: Object,
	organizationId: Number,
	isChatLimitReached: Boolean,
	// قنوات خارج باقة المنشأة: تُقرأ محادثاتها ولا يُرد عليها.
	closedChannels: { type: Array, default: () => [] },
	toggleNavBar: Function,
	settings: Object,
	status: String,
	chatThread: Array,
	hasMoreMessages: Boolean,
	nextPage: Number,
	addon: Object,
	contact: Object,
	ticket: Object,
	chat_sort_direction: String,
	filters: Object,
	templates: Array,
	fields: Array,
	// حقول جهة الاتصال المخصّصة لقائمة «ديناميكي» في إرسال القالب.
	contactFieldOptions: { type: Array, default: () => [] },
	lumora: { type: Object, default: null },
	salla: { type: Object, default: null },
	locationSettings: Object,
	simpleForm: Boolean,
	// صندوق الكتابة الكبير دائماً (إعدادات التذاكر)؛ الافتراضي false = كما كان.
	alwaysWideComposer: Boolean,
	user: Array,
	timezone: String,
	contactCategoriesEnabled: Boolean,
	hasMoreContacts: { type: Boolean, default: false },
	nextContactsPage: { type: Number, default: null },
	// القنوات المربوطة فعلاً — الفلتر لا يظهر إلّا مع أكثر من واحدة.
	connectedChannels: { type: Array, default: () => [] },
	channelFilter: { type: String, default: null },
	// أسماء الفريق ومن يملك الإسناد ومن يرى الكل (ChatService::chatTeam) — مع التحميل الكامل.
	chatTeam: { type: Object, default: null },
})

/** إلغاء اشتراك هذا المكوّن عند الـ unmount (لا نستدعي leave لتبقى القناة للمكوّنات الأخرى) */
const unsubscribeChatChannel = ref(null)
const unsubscribeContactUpdates = ref(null)
// عند وصول رسالة جديدة والمحادثة مفتوحة بالفعل: علّمها كمقروءة على الخادم مباشرة
// حتى لا تبقى غير مقروءة في قاعدة البيانات رغم أن الموظف يشاهدها الآن.
const markCurrentConversationRead = debounce((uuid) => {
	if (!uuid) return
	axios.post('/chats/' + uuid + '/read').catch(() => { })
}, 600)

// deduplication helper: يزيل جهات الاتصال المكررة بنفس id (قد تنتج عن JOIN مع tickets)
function deduplicateContacts(data) {
	if (!Array.isArray(data)) return data
	const seen = new Set()
	return data.filter(c => {
		if (seen.has(c.id)) return false
		seen.add(c.id)
		return true
	})
}

const rows = ref(
	props.rows?.data
		? { ...props.rows, data: deduplicateContacts(props.rows.data) }
		: props.rows
)
const rowCount = ref(props.rowCount)
const scrollContainer2 = ref(null)
const scrollResizeCleanup = ref(null)
const loadingThread = ref(false)
const displayContactInfo = ref(false)
const displayTemplate = ref(false)
const formLoading = ref(false)
const isChatLimitReached = ref(props.isChatLimitReached)
const toggleNavbarBtn = ref(null)
const config = ref(props.settings.metadata)
const settings = ref(config.value ? JSON.parse(config.value) : null)
const ticketingIsEnabled = ref(settings.value?.tickets?.active ?? false)
const chatThread = ref(props.chatThread)
const contact = ref(props.contact)
const templates = ref(props.templates ?? [])

// من يحمل كل محادثة: أسماء الفريق تأتي مع التحميل الكامل، والتغيّر لحظةً بلحظة
// من ConversationAssigneeChanged. التذكرة نسخة محلية ليتبعها رأس المحادثة.
const teamMembers = ref(teamMemberMap(props.chatTeam?.members))
const canAssignConversations = ref(!!props.chatTeam?.can_assign)
const seesAllConversations = ref(props.chatTeam?.sees_all !== false)
const currentTicket = ref(props.ticket)
const assigneeLastAt = {}
const unsubscribeAssigneeUpdates = ref(null)

watch(
	() => props.chatTeam,
	(team) => {
		// الطلب الجزئي لا يحمله: يبقى ما وصل مع التحميل الكامل.
		if (!team) return
		teamMembers.value = teamMemberMap(team.members)
		canAssignConversations.value = !!team.can_assign
		seesAllConversations.value = team.sees_all !== false
	},
)
watch(
	() => props.ticket,
	(newTicket) => {
		currentTicket.value = newTicket
	},
)

function onAssigneeChanged(event) {
	const result = applyAssigneeChange(
		{
			rows: rows.value?.data ?? [],
			ticket: currentTicket.value,
			openContactId: contact.value?.id ?? null,
			members: teamMembers.value,
			lastAt: assigneeLastAt,
		},
		event,
		{ currentUserId: props.user?.id, seesAll: seesAllConversations.value, statusFilter: props.status ?? 'all' },
	)
	if (result.removed && typeof rowCount.value === 'number') {
		rowCount.value = Math.max(0, rowCount.value - 1)
	}
	if (result.ticket) {
		currentTicket.value = result.ticket
		// الإسناد الحيّ للمحادثة المفتوحة يسبق ما حُمّلت به ورفضاً سابقاً.
		liveAssignee.value = result.ticket.assigned_to
		replyRefusal.value = null
	}
}

// «أول من يرد يستلم المحادثة»: صندوق الكتابة يُقفل حين تكون المحادثة مع زميل.
// liveAssignee: undefined = لا حدث بعد للمحادثة المفتوحة (يُقرأ reply_state).
const liveAssignee = ref(undefined)
const replyRefusal = ref(null)
const takingOver = ref(false)

// «منع ردّين في الوقت نفسه»: زميل يكتب في المحادثة المفتوحة الآن، بساعة هذه
// الصفحة. يأتي مع فتح المحادثة ومن البثّ ومن رفض الخادم، ويُخفى عند انتهائه.
const replyingLock = ref(null)
let replyingTimer = null
let replyLockLastAt = 0
const unsubscribeReplyLockUpdates = ref(null)

function setReplyingLock(lock) {
	clearTimeout(replyingTimer)
	replyingTimer = null
	replyingLock.value = lock
	if (lock) {
		replyingTimer = setTimeout(() => {
			replyingLock.value = null
		}, Math.max(0, lock.expiresAt - Date.now()))
	}
}

function onReplyLockChanged(event) {
	const next = applyReplyLockEvent(
		{ lock: replyingLock.value, lastAt: replyLockLastAt },
		event,
		{ openContactId: contact.value?.id ?? null },
	)
	replyLockLastAt = next.lastAt
	if (next.lock !== replyingLock.value) setReplyingLock(next.lock)
}

const composerLock = computed(() => composerLockFor({
	replyState: contact.value?.reply_state ?? null,
	assignedTo: liveAssignee.value,
	members: teamMembers.value,
	currentUserId: props.user?.id,
	refusal: replyRefusal.value,
	replying: replyingLock.value,
}))

watch(
	() => contact.value?.id,
	() => {
		liveAssignee.value = undefined
		replyRefusal.value = null
		takingOver.value = false
	},
)
// المحادثة نفسها أُعيد تحميلها (بعد «إسناد إليّ» مثلاً): reply_state الجديد هو الأحدث.
watch(
	() => contact.value?.reply_state,
	(state) => {
		liveAssignee.value = undefined
		replyRefusal.value = null
		// ومن يكتب فيها الآن كما عرفه الخادم عند فتحها.
		replyLockLastAt = 0
		setReplyingLock(remoteLock(state?.reply_lock, state?.server_time))
	},
	{ immediate: true },
)

const onReplyRefused = (body) => {
	if (body?.code === REPLY_LOCKED) {
		setReplyingLock(remoteLockFromRefusal(body))
		return
	}
	replyRefusal.value = body
}

/** المالك أو المدير يأخذ المحادثة ثم يردّ (الخادم يُرجع الصفحة بـ reply_state جديد). */
const takeOverConversation = () => {
	if (!contact.value?.uuid || takingOver.value) return
	takingOver.value = true
	router.put('/tickets/' + contact.value.uuid + '/assign', { id: props.user?.id }, {
		preserveScroll: true,
		onFinish: () => {
			takingOver.value = false
		},
	})
}

const hasMoreContacts = ref(props.hasMoreContacts)
const nextContactsPage = ref(props.nextContactsPage)
const isLoadingMoreContacts = ref(false)
let consecutiveEmptyContactLoads = 0

// ما في الصفحة قد يكون قديماً في حالتين، فتُطلب القائمة والمحادثة المفتوحة من
// الخادم من جديد:
// - رجعت بزرّ الرجوع: Inertia بناها من نسخة محفوظة في سجلّ المتصفّح.
// - عاد الاتصال اللحظي بعد انقطاع (قفل الهاتف مثلاً): ما بُثّ أثناءه لم يصل.
// وحتى تصل القائمة لا يُطلب «تحميل المزيد» على النسخة القديمة.
const refreshingList = ref(takeChatListHistoryRestore())
// يزيد كلما استُبدلت القائمة، فصفحة «تحميل المزيد» طُلبت قبل الاستبدال تُهمَل.
let listGeneration = 0
let stopWatchingReconnect = null
let stopWaitingForVisit = null
// تحديث المحادثة المفتوحة جارٍ (انظر مراقبة التمرير لآخر المحادثة).
let refreshingOpenChat = false

// من مسار «تحميل المزيد» لا بإعادة الصفحة: إعادة /chats/{uuid} تعلّم رسائل
// المحادثة مقروءة. وطلب axios لا يلغيه فتح محادثة أثناءه.
async function refreshListFromServer() {
	const generation = ++listGeneration
	const query = window.location.search
	refreshingList.value = true
	try {
		const params = new URLSearchParams(query)
		params.set('contact_page', 1)
		const response = await axios.get('/chats/load-more?' + params.toString())
		// قائمة أحدث استُبدلت أثناء الطلب، أو تغيّر البحث أو الفلتر.
		if (generation !== listGeneration || window.location.search !== query) return
		const fresh = response.data
		const data = deduplicateContacts(fresh.data ?? [])
		// المحادثة المفتوحة تُطلب معها فتُعلَّم مقروءة، كما عند فتحها من القائمة.
		const openRow = contact.value?.id ? data.find((c) => c.id === contact.value.id) : null
		if (openRow) openRow.unread_messages = 0
		rows.value = { data }
		rowCount.value = fresh.rowCount ?? rowCount.value
		hasMoreContacts.value = fresh.hasMoreContacts ?? false
		nextContactsPage.value = fresh.nextContactsPage ?? null
		consecutiveEmptyContactLoads = 0
	} catch (e) {
		// فشل الطلب: تبقى القائمة كما هي ويعود «تحميل المزيد» للعمل.
		console.error('refreshListFromServer error', e)
	} finally {
		if (generation === listGeneration) refreshingList.value = false
	}
}

// المحادثة المفتوحة: رسائلها التي وصلت بعد النسخة المحفوظة، أو أثناء الانقطاع.
// فتحها يعلّمها مقروءة على الخادم، وهي الآن ظاهرة للموظف فعلاً. flash: رسالة
// الخادم حين لا تُفتح (حُذفت، أو لم تعد للموظف صلاحية عليها) فيعود إلى /chats.
const OPEN_CHAT_PROPS = ['contact', 'chatThread', 'hasMoreMessages', 'nextPage', 'ticket', 'unreadMessages', 'flash']

// بلا محادثة مفتوحة يُطلب عدّاد غير المقروءة في القائمة الجانبية وحده.
// التحديث ينتظر فتح محادثة جارياً: زيارة Inertia جديدة كانت تلغيه.
function refreshOpenChatFromServer() {
	stopWaitingForVisit?.()
	const uuid = contact.value?.uuid ?? null
	stopWaitingForVisit = whenNoVisitInFlight(router, () => {
		stopWaitingForVisit = null
		// الزيارة التي انتظرناها فتحت محادثة أخرى أو أغلقتها: صفحتها جديدة من الخادم.
		if ((contact.value?.uuid ?? null) !== uuid) return
		refreshingOpenChat = true
		router.reload({
			only: uuid ? OPEN_CHAT_PROPS : ['unreadMessages'],
			replace: true,
			onFinish: () => {
				refreshingOpenChat = false
			},
		})
	})
}

function refreshFromServer() {
	refreshListFromServer()
	refreshOpenChatFromServer()
}

onMounted(() => {
	if (refreshingList.value) refreshFromServer()
	if (!props.organizationId) return
	try {
		const channel = getOrJoinChatChannel(props.organizationId, props.user.id, usePage().props.broadcast)
		stopWatchingReconnect = channel.onResubscribe(refreshFromServer)
	} catch (error) {
		// البثّ ميزة مساعدة: تعذّر الاتصال لا يوقف الصفحة.
	}
})

onUnmounted(() => {
	stopWatchingReconnect?.()
	stopWaitingForVisit?.()
})

async function loadMoreContacts() {
	if (isLoadingMoreContacts.value || refreshingList.value || !hasMoreContacts.value || nextContactsPage.value === null) return
	isLoadingMoreContacts.value = true
	const generation = listGeneration
	try {
		const params = new URLSearchParams(window.location.search)
		params.set('contact_page', nextContactsPage.value)
		const response = await axios.get('/chats/load-more?' + params.toString())
		if (generation !== listGeneration) return
		const newData = response.data
		const currentData = rows.value?.data ?? []
		// Deduplication: avoid showing the same contact twice (pagination boundary issue)
		const existingIds = new Set(currentData.map(c => c.id))
		const uniqueNew = (newData.data ?? []).filter(c => !existingIds.has(c.id))
		rows.value = { data: [...currentData, ...uniqueNew] }
		rowCount.value = newData.rowCount ?? rowCount.value
		hasMoreContacts.value = newData.hasMoreContacts ?? false
		nextContactsPage.value = newData.nextContactsPage ?? null

		if (uniqueNew.length === 0) {
			consecutiveEmptyContactLoads++
			if (consecutiveEmptyContactLoads >= 2) {
				hasMoreContacts.value = false
				nextContactsPage.value = null
			}
		} else {
			consecutiveEmptyContactLoads = 0
		}
	} catch (e) {
		console.error('loadMoreContacts error', e)
	} finally {
		isLoadingMoreContacts.value = false
	}
}



watch(
	() => props.rows,
	(newRows) => {
		const incoming = newRows?.data ? deduplicateContacts(newRows.data) : []
		const current = rows.value?.data ?? []
		const currentLen = current.length

		// Keep accumulated pages unless the server sent a fresh first page (search/filter reload).
		const isFreshServerPage =
			incoming.length <= 50 &&
			(currentLen === 0 ||
				incoming.length < currentLen ||
				(incoming[0]?.id && incoming[0].id !== current[0]?.id))

		if (isFreshServerPage) {
			rows.value = newRows?.data ? { ...newRows, data: incoming } : newRows
			hasMoreContacts.value = props.hasMoreContacts
			nextContactsPage.value = props.nextContactsPage
			consecutiveEmptyContactLoads = 0
		}
	},
)
watch(
	() => props.chatThread,
	(newChatThread) => {
		chatThread.value = newChatThread
	},
)

watch(
	() => props.contact,
	(newContact) => {
		contact.value = newContact
		// فتحها علّمها مقروءة على الخادم. تحديث للقائمة طُلب قبل ذلك (عودة الاتصال
		// أثناء فتحها) يعيد على صفّها عدداً قديماً.
		const openRow = newContact?.id ? rows.value?.data?.find((c) => c.id === newContact.id) : null
		if (openRow) openRow.unread_messages = 0
	},
	{}
)
// «تحميل المزيد» يضيف الرسائل الأقدم في أوّل المصفوفة نفسها: يزيد طولها وآخرها كما هو.
const olderMessagesPrepended = ([contactId, length, thread, last], [previousContactId, previousLength, previousThread, previousLast]) =>
	contactId === previousContactId && thread === previousThread && last === previousLast && length > previousLength

// التمرير لنهاية المحادثة عند فتح محادثة — ننتظر التخطيط والوسائط ثم نستخدم ResizeObserver عند تحميل الصور
watch(
	() => {
		// toRaw: المصفوفة وآخر عنصر للمقارنة فقط، بلا مراقبة جديدة.
		const thread = toRaw(props.chatThread)
		return [props.contact?.id, props.chatThread?.length, thread, thread?.[thread.length - 1]]
	},
	(current, previous = []) => {
		const [contactId] = current
		const [previousContactId] = previous
		if (!props.contact || !props.chatThread?.length) return
		if (olderMessagesPrepended(current, previous)) return
		// تحديث المحادثة نفسها بعد عودة الاتصال: الموظف يقرأ رسائل أقدم فلا
		// يُنقل إلى آخرها. القياس قبل رسم الجديد، فآخرها هنا = ما كان يراه.
		if (refreshingOpenChat && contactId === previousContactId && !isThreadScrolledToBottom()) return
		// إلغاء أي مراقبة سابقة
		if (typeof scrollResizeCleanup.value === 'function') {
			scrollResizeCleanup.value()
			scrollResizeCleanup.value = null
		}

		const runScrollLogic = (container) => {
			if (!container) return
			const scrollToBottomInstant = () => {
				if (container) container.scrollTop = container.scrollHeight
			}
			const runInitialScroll = () => {
				container.scrollTo({ top: container.scrollHeight, behavior: 'smooth' })
				setTimeout(() => { container.scrollTop = container.scrollHeight }, 100)
				setTimeout(() => { container.scrollTop = container.scrollHeight }, 350)
			}
			requestAnimationFrame(() => {
				requestAnimationFrame(runInitialScroll)
			})
			const graceMs = 2500
			let lastScrollHeight = container.scrollHeight
			const maybeScrollToBottom = () => {
				const h = container.scrollHeight
				if (h > lastScrollHeight) {
					scrollToBottomInstant()
					lastScrollHeight = h
				}
			}
			const contentEl = container.firstElementChild
			const observer = contentEl ? new ResizeObserver(() => requestAnimationFrame(maybeScrollToBottom)) : null
			if (observer && contentEl) observer.observe(contentEl)
			const intervalId = setInterval(maybeScrollToBottom, 200)
			const timeoutId = setTimeout(() => {
				clearInterval(intervalId)
				if (observer) observer.disconnect()
				scrollResizeCleanup.value = null
			}, graceMs)
			scrollResizeCleanup.value = () => {
				clearTimeout(timeoutId)
				clearInterval(intervalId)
				if (observer) observer.disconnect()
			}
		}

		// الحاوية تُصيّر فقط عند وجود contact (v-if) — نقرأ الـ ref بعد nextTick وأيضاً بعد تأخير بسيط للموبايل
		nextTick(() => {
			let container = scrollContainer2.value
			if (container) {
				runScrollLogic(container)
				return
			}
			setTimeout(() => {
				container = scrollContainer2.value
				if (container) runScrollLogic(container)
			}, 50)
		})
	},
)
watch(
	() => props.templates,
	(newTemplates) => {
		templates.value = newTemplates ?? []
	},
)

function toggleContactView(value) {
	displayContactInfo.value = value
}

function isThreadScrolledToBottom() {
	const container = scrollContainer2.value
	if (!container) return true
	return container.scrollHeight - container.scrollTop - container.clientHeight < 80
}

const scrollToBottom = () => {
	const container = scrollContainer2.value
	if (container) {
		container.scrollTo({
			top: container.scrollHeight,
			behavior: 'smooth',
		})
	}
}

const closeThread = () => {
	displayTemplate.value = false
	toggleNavbarBtn.value.click()
	contact.value = null
}

const deleteThread = async () => {
	chatThread.value = []
	await axios.delete('/chats/' + contact.value.uuid)
}

function getCurrentDateTime(timezone) {
	const now = new Date()
	const options = {
		timeZone: timezone,
		year: 'numeric',
		month: '2-digit',
		day: '2-digit',
		hour: '2-digit',
		minute: '2-digit',
		second: '2-digit',
		hour12: false,
	}

	const formatter = new Intl.DateTimeFormat('sv-SE', options)
	return formatter.format(now).replace(',', '').replace(/\//g, '-')
}

const getFileTypeCategory = (mimeType) => {
	if (mimeType.startsWith('image/')) return 'image'
	if (mimeType.startsWith('video/')) return 'video'
	if (mimeType.startsWith('audio/')) return 'audio'
	return 'document'
}

const generateNewMessage = (form) => {
	const isText = form.value.type == 'text'
	let file = null
	const isMedia = !isText && !!form.value.file
	if (isText && !(form.value.message ?? '').trim()) {
		return
	}
	let metadata = {
		text: {
			body: form.value.message,
		},
		type: 'text',
	}

	if (isMedia) {
		file = form.value.file
		const fileTypeCategory = getFileTypeCategory(file.type)
		const caption = (form.value.message ?? '').trim()
		metadata = {
			type: fileTypeCategory,
		}

		if (fileTypeCategory === 'image') {
			metadata.image = {
				mime_type: file.type,
				...(caption ? { caption } : {}),
			}
		} else if (fileTypeCategory === 'video') {
			metadata.video = {
				mime_type: file.type,
				...(caption ? { caption } : {}),
			}
		} else if (fileTypeCategory === 'audio') {
			metadata.audio = {
				mime_type: file.type,
			}
		} else {
			metadata.document = {
				mime_type: file.type,
				...(caption ? { caption } : {}),
			}
		}
	}

	let chat = [
		{
			type: 'chat',
			value: {
				created_at: getCurrentDateTime(props.timezone),
				deleted_at: null,
				logs: [],
				media: isMedia
					? {
						created_at: new Date().toISOString().slice(0, 19).replace('T', ' '),
						id: Math.floor(Math.random() * 100000),
						name: file.name,
						path: URL.createObjectURL(file),
						size: file.size,
						type: file.type,
					}
					: null,
				media_id: null,
				metadata: JSON.stringify(metadata),
				status: 'sent',
				type: 'outbound',
				user: {
					first_name: props.user.first_name,
					last_name: props.user.last_name,
					// نفس شكل البثّ: الفقاعة تُستبدل بحمولة الخادم لحظة وصولها،
					// فاختلاف الشكلين يجعل الاسم يظهر ثم يختفي.
					full_name: [props.user.first_name, props.user.last_name]
						.filter(Boolean).join(' ').trim(),
				},
				wam_id: form.value.tempMessageId,
			},
		},
	]
	updateChatThread(chat)
}

const updateChatThread = (chat) => {
	// المنطق في دالّة نقيّة مفصولة: الرسالة تصل أكثر من مرّة (بثّ الإرسال ثم
	// بثّ كل تغيّر حالة)، وترتيب وصولها غير مضمون — وهو ما كان يُنتج فقاعات
	// مكرّرة. الفصل يجعل الدمج قابلاً للاختبار بلا Vue.
	const { appended } = mergeChatIntoThread(chatThread.value, chat)

	if (appended) {
		setTimeout(scrollToBottom, 100)
	}
}

const removeOptimisticMessage = (tempMessageId) => {
	if (!tempMessageId) return
	const idx = chatThread.value.findIndex(
		(item) => item[0]?.value?.wam_id === tempMessageId,
	)
	if (idx !== -1) {
		chatThread.value.splice(idx, 1)
	}
}

// 1s: يوازن بين استجابة سريعة وتجميع أحداث متتالية (تجنب طلبات متكررة)
// const refetchChatsList = debounce(async () => {
// 	try {
// 		const response = await axios.get('/chats')
// 		if (response?.data?.result) {
// 			rows.value = response.data.result
// 		}
// 	} catch (error) {
// 		// تجاهل أخطاء تحديث القائمة
// 	}
// }, 1500)

/** محادثات وصلت أثناء البحث ولم تُعرض — تُعدّ بجهة الاتصال لا بالرسالة. */
const heldArrivals = ref([])

const showAllChats = () => {
	heldArrivals.value = []

	// المحادثة المفتوحة تبقى مفتوحة — يُمسح البحث وحده.
	const params = new URLSearchParams(window.location.search)
	params.delete('search')
	params.delete('contact_page')

	const query = params.toString()
	router.visit(window.location.pathname + (query ? '?' + query : ''), {
		only: ['rows', 'rowCount', 'filters', 'flash'],
		preserveState: true,
		preserveScroll: true,
	})
}

const updateSidePanel = async (chat, statusChanged) => {
	console.log('event chat', chat)
	const isChatFormOpen = contact.value && contact.value.id == chat[0].value.contact_id
	let currentContact = rows.value.data.find(row => row.id === chat[0].value.contact_id)
	let currentChat = chat[0].value
	const isInboundChat = currentChat.type === 'inbound'

	fillMissingName(currentContact, currentChat)
	fillMissingName(contact.value, currentChat)

	//	const isCurrentContact = contact.value && contact.value.id === chat[0].value.contact_id
	if (isChatFormOpen) {
		updateChatThread(chat)
		// المحادثة المفتوحة قد لا تكون في القائمة المحمّلة (بحث، فلتر، أو لم تُحمَّل
		// صفحتها بعد). بلا هذا الفحص يرمي السطر خطأً يبتلعه echo.js، فلا يصل
		// ما بعده — ومنه تصفير عدّاد نافذة الـ24 ساعة.
		if (currentContact) {
			currentContact.last_chat = currentChat
		}
	}

	if (statusChanged) {
		console.log('status changed do nothing')
		return false
	}
	/**
	 * ! Temp 
	 */
	// if (isChatFormOpen) {
	// 	contact.value.last_inbound_chat = currentChat
	// 	contact.value.last_inbound_chat_created_at = currentChat.created_at
	// }

	if (isInboundChat) {
		const inboundIso = new Date().toISOString()

		// رسالة واردة تفتح النافذة من جديد. نحدّث المحادثة المفتوحة هنا، قبل أي
		// خروج مبكّر أدناه وبمعزل عن وجودها في القائمة، ليتصفّر العدّاد دائماً.
		if (isChatFormOpen) {
			contact.value.last_inbound_chat = {
				created_at: inboundIso,
				created_at_iso: inboundIso,
			}
			contact.value.last_inbound_chat_created_at = inboundIso
			contact.value.last_inbound_chat_created_at_iso = inboundIso
			contact.value.is_messaging_window_open = true
		}

		//	console.log('isInboundChat', currentContact)
		if (currentContact) {
			currentContact.last_chat = currentChat
			currentContact.last_inbound_chat = {
				created_at: inboundIso,
				created_at_iso: inboundIso,
			}
			// المحادثة مفتوحة الآن ⇒ الرسالة مقروءة: نعلّمها على الخادم ولا نزيد
			// شارة المحادثة. والعدّاد العام لا يُعوَّض من هنا — App.vue ابنٌ لا
			// سلف، فـinject لا يصله؛ صار يقرّر بنفسه من المسار.
			if (isChatFormOpen) {
				markCurrentConversationRead(contact.value.uuid)
			} else {
				currentContact.unread_messages = currentContact.unread_messages + 1
			}
			currentContact.last_inbound_chat_created_at = inboundIso
			currentContact.last_inbound_chat_created_at_iso = inboundIso
			currentContact.is_messaging_window_open = true
			currentContact.latest_chat_created_at = currentChat.created_at
		} else if (chat[0].value.contact_uuid) {
			// بحثٌ نشط: المحادثة الواصلة لا تُدرج في نتائجه.
			//
			// كانت تُدرج بلا فحص، فتظهر محادثة عميل آخر داخل نتيجة بحثٍ عن
			// رقم بعينه — فتظنّ الموظّفة أن للرقم محادثتين أو أن البحث لا
			// يعمل. ولا نُسقطها: تُحجَز ويُعرض شريط يدلّ عليها.
			if (shouldHoldArrival(window.location.search)) {
				heldArrivals.value = holdArrival(heldArrivals.value, currentChat.contact_id)

				return
			}

			rows.value.data.push({
				id: currentChat.contact_id,
				uuid: chat[0].value.contact_uuid,
				last_inbound_chat: {
					created_at: inboundIso,
					created_at_iso: inboundIso,
				},
				last_chat: currentChat,
				unread_messages: 1,
				last_inbound_chat_created_at: inboundIso,
				last_inbound_chat_created_at_iso: inboundIso,
				is_messaging_window_open: true,
				latest_chat_created_at: currentChat.created_at,
				full_name: currentChat.contact_full_name,
				// أيقونة القناة ورقم العرض من أوّل رسالة، لا بعد إعادة التحميل.
				channel: currentChat.channel ?? 'whatsapp',
				formatted_phone_number: currentChat.formatted_phone_number,
				ticket_status: null,
				// الإسناد التلقائي يسبق البثّ، فالرسالة تحمل من استلمها للتوّ.
				ticket_assigned_to: currentChat.ticket_assigned_to ?? null,
			})
		}



	}

	//console.log(rows.value.data, chat[0], '*---*', currentChat.contact_id)



	// console.log('refetching chats list')
	// console.log('chat', chat, '*---*', rows.value)
	//	refetchChatsList()

	//	if (isCurrentContact && !statusChanged) {
	//	console.log('updateChatThread', isCurrentContact)
	//	updateChatThread(chat)
	// تحديث حالة رسالة في المحادثة الحالية — لا حاجة لإعادة جلب القائمة
	//	return
	//	}
	// updateChatThread(chat)
	// refetchChatsList()

}


onMounted(() => {
	try {
		if (!props.organizationId) return

		const { subscribe, subscribeContactUpdates, subscribeAssigneeUpdates, subscribeReplyLockUpdates } = getOrJoinChatChannel(
			props.organizationId,
			props.user.id,
			// المشتركة لا prop الصفحة: ChatController لا يمرّر pusherSettings،
			// فكانت undefined — واتصال بلا مفتاح يفشل صامتاً.
			usePage().props.broadcast,
		)
		unsubscribeChatChannel.value = subscribe((event) => {
			updateSidePanel(event.chat, event.statusChanged)
		})
		// الخادم يغيّر مساعد الذكاء الاصطناعي بنفسه (كلمة بدء/إيقاف، تفعيل تلقائي):
		// المفتاح في الترويسة يتبع ذلك فوراً بدل أن يبقى على ما حُمّلت به الصفحة.
		unsubscribeContactUpdates.value = subscribeContactUpdates((event) => {
			applyAiAssistanceUpdate(contact.value, event)
		})
		// اسم الموظف على الصفّ وفي رأس المحادثة يتبع الإسناد لحظةً بلحظة.
		unsubscribeAssigneeUpdates.value = subscribeAssigneeUpdates(onAssigneeChanged)
		// «فلان يكتب ردّاً الآن» في المحادثة المفتوحة.
		unsubscribeReplyLockUpdates.value = subscribeReplyLockUpdates(onReplyLockChanged)

		scrollToBottom()
	} catch (error) {
		// تجاهل
	}
})

onUnmounted(() => {
	try {
		if (typeof unsubscribeChatChannel.value === 'function') {
			unsubscribeChatChannel.value()
		}
		unsubscribeChatChannel.value = null
		if (typeof unsubscribeContactUpdates.value === 'function') {
			unsubscribeContactUpdates.value()
		}
		unsubscribeContactUpdates.value = null
		if (typeof unsubscribeAssigneeUpdates.value === 'function') {
			unsubscribeAssigneeUpdates.value()
		}
		unsubscribeAssigneeUpdates.value = null
		if (typeof unsubscribeReplyLockUpdates.value === 'function') {
			unsubscribeReplyLockUpdates.value()
		}
		unsubscribeReplyLockUpdates.value = null
		clearTimeout(replyingTimer)
	} catch (error) {
		// تجاهل
	}
	try {
		if (typeof scrollResizeCleanup.value === 'function') {
			scrollResizeCleanup.value()
		}
		scrollResizeCleanup.value = null
	} catch (error) {
		// تجاهل
	}
})

</script>

<template>
	<div :class="rtlClass">
		<div v-if="adminOrganizationImpersonation"
			class="sticky top-0 z-40 border-b border-slate-200 bg-slate-50">
			<div
				class="mx-auto flex max-w-[100rem] flex-col gap-2 px-3 py-2 sm:flex-row sm:items-center sm:justify-between sm:gap-4 sm:py-2.5 md:px-6"
				role="status"
				aria-live="polite">
				<div class="flex min-w-0 flex-1 items-start gap-2.5 sm:items-center">
					<span class="mt-2 h-2 w-2 shrink-0 rounded-full bg-primary sm:mt-0.5" aria-hidden="true" />
					<p class="min-w-0 flex-1 text-sm leading-relaxed text-slate-600">
						<span class="font-semibold text-slate-900">{{ $t('Admin preview mode') }}</span>
						<template v-if="impersonationOrgName">
							<span class="text-slate-300"> · </span>
							<span class="font-medium text-slate-800">{{ impersonationOrgName }}</span>
						</template>
						<span class="text-slate-300"> — </span>
						<span>{{ $t('You are viewing this workspace as an administrator.') }}</span>
					</p>
				</div>
				<button type="button"
					class="shrink-0 self-stretch rounded-md border border-slate-300 bg-white px-3 py-1.5 text-center text-xs font-medium text-slate-800 shadow-sm transition-colors hover:border-slate-400 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50 sm:self-center sm:px-4 md:text-sm"
					:disabled="exitForm.processing" @click="submitExitPreview">
					{{ $t('Return to organizations') }}
				</button>
			</div>
		</div>
		<MobileSidebar :user="user" :config="config" :organization="organization" :organizations="organizations"
			:title="currentPageTitle" :displayCreateBtn="displayCreateBtn" :displayTopBar="viewTopBar"></MobileSidebar>
		<div class="md:mt-0 md:pt-0 flex md:h-screen w-full tracking-[0.3px] bg-gray-300/10"
			:class="viewTopBar === false ? 'mt-0 pt-0' : ''">
			<Sidebar :user="user" :config="config" :organization="organization" :organizations="organizations"
				:unreadMessages="unreadMessages"></Sidebar>
			<div class="md:min-h-screen flex flex-col w-full min-w-0">
				<slot :user="user" :toggleNavBar="toggleTopBar"></slot>
			</div>
		</div>
		<audio ref="audioPlayer" allow="autoplay"></audio>
		<PlatformAnnouncementModal />
	</div>
</template>
<script setup>
import { useRtl } from '@/Composables/useRtl'
import { useForm, usePage } from "@inertiajs/vue3"
import { default as axios } from 'axios'
import { computed, onMounted, onUnmounted, provide, ref, watch } from 'vue'
import { toast } from 'vue3-toastify'
import 'vue3-toastify/dist/index.css'
import { shouldCountAsUnread, shouldPlaySound } from '@/Composables/unreadBadge'
import { takeFlashMessage } from '@/Composables/flashMessage'
import { getOrJoinChatChannel } from '../../../echo'
import { startAgentHeartbeat, stopAgentHeartbeat } from '@/Composables/agentHeartbeat'
import MobileSidebar from "./MobileSidebar.vue"
import Sidebar from "./Sidebar.vue"
import PlatformAnnouncementModal from '@/Components/PlatformAnnouncementModal.vue'

const { rtlClass, isRtl } = useRtl()

const viewTopBar = ref(true)
const user = computed(() => usePage().props.auth.user)
const config = computed(() => usePage().props.config)
// إعداد البثّ يشاركه HandleInertiaRequests مع كل صفحة، فيتبع مفتاح التبديل
// بلا إعادة بناء. قراءته من هنا تُبقي كل نقاط الاتصال على مصدر واحد.
const broadcast = computed(() => usePage().props.broadcast)
const organization = computed(() => usePage().props.organization)
const organizations = computed(() => usePage().props.organizations)
const adminOrganizationImpersonation = computed(() => usePage().props.admin_organization_impersonation)
const impersonationOrgName = computed(() => usePage().props.admin_impersonation_org_name || '')
const exitForm = useForm({})

const submitExitPreview = () => {
	exitForm.post('/admin-exit-organization-preview')
}
const currentPageTitle = computed(() => usePage().props.title)
const displayCreateBtn = computed(() => usePage().props.allowCreate)
const unreadMessages = ref(usePage().props.unreadMessages)

// إعادة مزامنة العدّاد العام من الخادم عند أي إعادة تحميل جزئية للصفحة،
// لتجنّب انحراف العدّاد بسبب التحديثات المتفائلة عبر الويب سوكِت.
watch(
	() => usePage().props.unreadMessages,
	(val) => {
		if (val !== undefined && val !== null) {
			unreadMessages.value = val
		}
	}
)

const audioPlayer = ref(null)

watch(
	() => usePage().props.flash,
	() => {
		const message = takeFlashMessage(usePage().props.flash?.status)
		if (message) {
			toast(message, { autoClose: 3000 })
		}
	},
	// immediate: الرجوع من موقع خارجي (ربط فيسبوك) يحمّل الصفحة كاملة،
	// فتكون الرسالة موجودة من البداية ولا تتغيّر.
	{ deep: true, immediate: true }
)

const toggleTopBar = () => {
	viewTopBar.value = !viewTopBar.value
}

const setupSound = () => {
	if (!organization.value) return
	const notifications = organization.value.notifications || {}

	if (notifications?.enable_sound && audioPlayer.value) {
		audioPlayer.value.src = notifications?.tone
		audioPlayer.value.volume = notifications?.volume || 1.0
	}
}

const playSound = () => {
	if (audioPlayer.value) {
		audioPlayer.value.play().catch((error) => {
			console.warn("Audio playback failed:", error)
		})
	}
}
provide('updateTotalUnreadMessages', (val) => {
	unreadMessages.value -= val
})

// نبضة حضور التبويب: «متصل الآن» لكل الباقات — خطوة «تحويل إلى موظف» في
// الأتمتة تسأل عنه — ووقت النشاط لصفحة الأداء (يحسبه الخادم لمن في باقته
// الميزة فقط). presenceAllPlans مفتاح أمان من الخادم: إطفاؤه يعيد النبض لمن
// في باقته الميزة وحده. مؤقّتها على مستوى التبويب لا هذا الـ layout الذي
// يُركَّب من جديد مع كل تنقّل — انظر agentHeartbeat.js.
const setupActivityHeartbeat = () => {
	const beats = usePage().props.presenceAllPlans
		|| organization.value?.plan?.features?.agent_performance

	// بلا منشأة، أو المفتاح مطفأ وشركة بلا الميزة (بعد التبديل): يتوقّف ما
	// كان ينبض للسابقة.
	if (!organization.value?.id || !beats) {
		stopAgentHeartbeat()
		return
	}
	startAgentHeartbeat(organization.value.id)
}

// هذا الـlayout يُركَّب من جديد مع كل تنقّل، والقناة مشتركة تبقى بين الصفحات.
// معالجٌ لا يُلغى عند الإزالة كان يتراكم: closure على نسخة ميّتة مع كل رسالة.
let unsubscribeChatChannel = null

const subscribeToChatChannel = () => {
	unsubscribeChatChannel?.()
	unsubscribeChatChannel = null

	if (!organization.value?.id || !user.value?.id) {
		return
	}

	try {
		const { subscribe } = getOrJoinChatChannel(
			organization.value.id,
			user.value.id,
			broadcast.value,
		)
		unsubscribeChatChannel = subscribe((event) => {
			const chat = event.chat

			if (shouldPlaySound(chat)) {
				playSound()
			}

			if (shouldCountAsUnread(chat, window.location.pathname)) {
				unreadMessages.value += 1
			}
		})
	} catch (error) {
		console.warn('Chat channel subscription failed', error)
	}
}

// تبديل المنشأة POST، و router.post في Inertia يحفظ الحالة افتراضياً: من لوحة
// التحكّم يعود التحويل إلى المكوّن نفسه فلا يُعاد تركيب الـlayout ولا يعمل
// onMounted. فكانت قناة المنشأة السابقة تبقى ولا يُنضمّ إلى الجديدة.
watch(
	() => `${organization.value?.id ?? ''}.${user.value?.id ?? ''}`,
	() => subscribeToChatChannel(),
)

onUnmounted(() => {
	unsubscribeChatChannel?.()
})

onMounted(() => {
	setupSound()

	if (!organization.value?.id || !user.value?.id) {
		return
	}

	// النبضة أولاً ومستقلّة عن البثّ: كانت تأتي بعد الاشتراك في القناة، فإن رمى
	// الاشتراك (مفتاح بثّ غير صالح مثلاً) لم تنطلق النبضة قطّ ولا يظهر الموظف
	// متصلاً — وهما أمران لا علاقة لأحدهما بالآخر.
	setupActivityHeartbeat()

	subscribeToChatChannel()

	// const SB_BASE = 'https://business.waz.com.sa/support'
	// const loadExternalScript = (src, id) =>
	// 	new Promise((resolve, reject) => {
	// 		if (id && document.getElementById(id)) {
	// 			resolve()
	// 			return
	// 		}
	// 		const el = document.createElement('script')
	// 		el.src = src
	// 		if (id) el.id = id
	// 		el.onload = () => resolve()
	// 		el.onerror = () => reject(new Error(`Failed to load script: ${src}`))
	// 		document.body.appendChild(el)
	// 	})

	// window.SB_INIT_URL = SB_BASE
	// loadExternalScript(`${SB_BASE}/js/min/jquery.min.js`, 'sb-support-jquery')
	// 	.then(() => loadExternalScript(`${SB_BASE}/js/main.js`, 'sbinit'))
	// 	.catch((e) => console.warn('Support board widget failed to load:', e))
})
</script>

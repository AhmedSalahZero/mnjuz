<script setup>
import AlertModal from '@/Components/AlertModal.vue'
import Dropdown from '@/Components/Dropdown.vue'
import DropdownItem from '@/Components/DropdownItem.vue'
import DropdownItemGroup from '@/Components/DropdownItemGroup.vue'
import FormSelectCombo from '@/Components/FormSelectCombo.vue'
import FormTextArea from '@/Components/FormTextArea.vue'
import MessagingWindowCountdown from '@/Components/ChatComponents/MessagingWindowCountdown.vue'
import Modal from '@/Components/Modal.vue'
import ChannelIcon from '@/Components/ChannelIcon.vue'
import LumoraModal from '@/Components/Lumora/LumoraModal.vue'
import { showsLumora } from '@/Composables/lumora'
import SallaOrders from '@/Components/Salla/SallaOrders.vue'
import { showsSalla } from '@/Composables/salla'
import { Link, router, useForm, usePage } from '@inertiajs/vue3'
import { useTrans } from '@/Composables/useTrans'

const trans = useTrans()
import { computed, ref, watch, watchEffect } from 'vue'
import { toast } from 'vue3-toastify'
import 'vue3-toastify/dist/index.css'

const showBlockAlert = ref(false)
const showUnblockAlert = ref(false)
const props = defineProps({
	contact: Object,
	displayContactInfo: Boolean,
	ticketingIsEnabled: Boolean,
	ticket: [Object, Array],
	addon: [Object, Number, String, Boolean],
	// أعضاء الفريق مفهرسين بالرقم (prop chatTeam في Chat/Index.vue).
	teamMembers: { type: Object, default: () => ({}) },
	// من يملك «إسناد إلى»: الموظف لم يكن يحمّل القائمة (GET /team محجوب عنه).
	canAssign: { type: Boolean, default: false },
	// لامورا مربوطة بالمنشأة؟ (LumoraContactGate::chatProp)
	lumora: { type: Object, default: null },
	// متجر سلة مربوط بالمنشأة؟ (SallaContactGate::chatProp)
	salla: { type: Object, default: null },
})
/**
 * ما يظهر تحت الاسم: الرقم على واتساب، واسم المستخدم على غيرها.
 *
 * لا نعرض المعرّف الخام (PSID أو conversation_id): سلسلة أرقام لا تعني
 * الموظّف شيئاً، وإظهارها يُوهم أنها رقم هاتف.
 */
const contactSubtitle = computed(() => {
	const contact = props.contact || {}

	if ((contact.channel || 'whatsapp') === 'whatsapp') {
		return contact.formatted_phone_number || ''
	}

	// المحادثة المباشرة: الرقم الذي كتبه الزائر في النموذج (للعرض لا للإرسال).
	if (contact.channel === 'webchat') {
		return contact.formatted_phone_number || ''
	}

	let username = null

	try {
		username = contact.metadata ? JSON.parse(contact.metadata)?.channel_username : null
	} catch {
		username = null
	}

	return username ? '@' + username : ''
})

/** القدرات كما أعلنها الخادم — بلا افتراضات في الواجهة. */
const capabilities = computed(() => props.contact?.channel_capabilities || {})

const blockContact = (contactId) => {
	router.visit('/chat/' + props.contact.id + '/block', {
		method: 'post',
		onSuccess: (res) => {
			if (res.props.flash.status?.type == 'error') {
				toast(usePage().props.flash.status.message, {
					autoClose: 3000,
				})
			} else {
				toast(usePage().props.flash.status.message, {
					autoClose: 3000,
				})
			}
		},
		onError: (errors) => { },
	})
}
const unblockContact = (contactId) => {
	router.visit('/chat/' + props.contact.id + '/unblock', {
		method: 'post',
		onSuccess: (res) => {
			if (res.props.flash.status?.type == 'error') {
				toast(usePage().props.flash.status.message, {
					autoClose: 3000,
				})
			} else {
				toast(usePage().props.flash.status.message, {
					autoClose: 3000,
				})
			}
		},
		onError: (errors) => { },
	})
}
const showAlert = ref(false)
const displayContact = ref(props.displayContactInfo)
const ticketState = ref(null)
const isOpenModal = ref(false)
const isLumoraOpen = ref(false)
const lumoraVisible = computed(() => showsLumora(props.lumora, props.contact))
const isSallaOpen = ref(false)
const sallaVisible = computed(() => showsSalla(props.salla, props.contact))
// زر سلة أيقونة بلا نص حتى تتسع الشاشة، وإلا أخفى اسم الموظف. وزر لامورا كذلك إن ظهرا معاً.
const lumoraLabel = computed(() => (sallaVisible.value ? '2xl:inline' : 'md:inline'))
const user = ref({ label: trans('Unassigned'), value: 0 })

// المكوّن يبقى حيّاً بين المحادثات، فكان المسؤول يُحسب مرّة عند التحميل ويبقى
// اسم المحادثة السابقة بعد الانتقال. يُعاد مع كل محادثة وكل تغيّر لحظي في الإسناد
// (الحدث يحمل الرقم وقد لا يحمل user، فالاسم من أسماء الفريق).
watch(
	() => [props.contact?.id, props.ticket?.assigned_to, props.ticket?.user?.id, props.ticket?.user?.full_name],
	() => {
		const assignedTo = props.ticket?.assigned_to ?? props.ticket?.user?.id ?? null
		if (assignedTo === null || assignedTo === undefined || Number(assignedTo) === 0) {
			user.value = { label: trans('Unassigned'), value: 0 }
			return
		}
		const name = props.ticket?.user?.full_name || props.teamMembers?.[Number(assignedTo)]?.full_name || ''
		user.value = { label: name || trans('Unassigned'), value: Number(assignedTo) }
	},
	{ immediate: true },
)

watchEffect(() => {
	displayContact.value = props.displayContactInfo
	ticketState.value = props.ticket?.status
})

const emit = defineEmits(['toggleView', 'deleteThread', 'closeThread'])

const closeThread = () => {
	emit('closeThread', true)
}

const toggleView = () => {
	displayContact.value = !displayContact.value
	emit('toggleView', displayContact.value)
}

const deleteThread = () => {
	router.visit('/chats/' + props.contact.uuid, {
		method: 'delete',
		onFinish: () => {
			showAlert.value = false
		},
	})
}

const form = useForm({
	status: ticketState,
})

const form2 = useForm({
	notes: null,
	contact: null,
})

const form3 = useForm({
	ai_assistant: !!props.contact?.ai_assistance_enabled,
})

// المكوّن يبقى حيّاً عند التنقّل بين المحادثات (preserveState)، فكان المفتاح
// يحمل حالة المحادثة السابقة. نُعيد مزامنته مع كل محادثة ومع كل تحديث للـ prop.
watch(
	() => [props.contact?.id, props.contact?.ai_assistance_enabled],
	() => {
		form3.ai_assistant = !!props.contact?.ai_assistance_enabled
	},
	{ immediate: true },
)

const changeTicketStatus = (value) => {
	router.put(
		'/tickets/' + props.contact.uuid + '/update',
		{
			status: value,
		},
		{},
	)
}

const changeTicketAgent = () => {
	router.put(
		'/tickets/' + props.contact.uuid + '/assign',
		{
			id: user.value.value,
		},
		{},
	)
}

// خيارات «إسناد إلى» من أسماء الصفحة: كان GET /team يُرجع users.* كاملة،
// ويرفض الموظف بـ403 فتبقى القائمة فارغة عنده — وتبقى كذلك (canAssign).
// المحذوف أو الموقوف لا يُسند إليه. والتصفية بالنصّ يتولّاها FormSelectCombo.
function loadUsers(query, setOptions) {
	if (!props.canAssign) {
		setOptions([])
		return
	}
	setOptions(Object.values(props.teamMembers || {})
		.filter((member) => member.active !== false)
		.map((member) => ({ id: member.id, first_name: member.first_name, last_name: member.last_name })))
}

const submitForm = () => {
	form2.contact = props.contact.uuid

	form2.post('/notes', {
		preserveState: false,
		onSuccess: () => {
			form2.reset()
			isOpenModal.value = false
		},
	})
}

const submitForm3 = () => {
	const previous = form3.ai_assistant
	form3.ai_assistant = !previous

	form3.post('/automation/contact/' + props.contact.uuid, {
		preserveState: true,
		preserveScroll: true,
		// فشل الحفظ لا يترك المفتاح يُظهر حالة لم تُحفظ.
		onError: () => {
			form3.ai_assistant = previous
		},
	})
}

</script>
<template>
	<div class="h-20 bg-white border-b border-1 flex items-center justify-between px-4 md:px-4">
		<div class="flex items-center gap-x-4 cursor-pointer flex-1 min-w-0">
			<Link href="/chats" :only="['contact', 'chatThread', 'hasMoreMessages', 'nextPage', 'ticket', 'unreadMessages', 'flash']" preserve-state preserve-scroll class="flex md:hidden items-center justify-center min-w-[2.5rem] min-h-[2.5rem] p-1 -m-1 text-current shrink-0 touch-manipulation">
				<svg xmlns="http://www.w3.org/2000/svg" width="2em" height="2em" viewBox="0 0 24 24" class="pointer-events-none">
					<path fill="currentColor"
						d="M19 11H7.14l3.63-4.36a1 1 0 1 0-1.54-1.28l-5 6a1.19 1.19 0 0 0-.09.15c0 .05 0 .08-.07.13A1 1 0 0 0 4 12a1 1 0 0 0 .07.36c0 .05 0 .08.07.13a1.19 1.19 0 0 0 .09.15l5 6A1 1 0 0 0 10 19a1 1 0 0 0 .64-.23a1 1 0 0 0 .13-1.41L7.14 13H19a1 1 0 0 0 0-2" />
				</svg>
			</Link>
			<div @click="toggleView" class="relative shrink-0">
				<img v-if="contact.avatar" class="rounded-full w-14 h-14 object-cover" :src="contact.avatar" />
				<ChannelIcon v-else :channel="contact.channel || 'whatsapp'" :size="40" filled />

				<ChannelIcon v-if="contact.avatar" :channel="contact.channel || 'whatsapp'" :size="18" filled
					class="absolute -bottom-0.5 -right-0.5 ring-2 ring-white" />
			</div>
			<!-- القص للموبايل فقط: على الشاشة الأوسع تتقلص خانة الموظف لا اسم العميل. -->
			<div class="flex items-center w-full min-w-0 md:min-w-[auto] gap-x-4 xl:gap-x-8">
				<div class="min-w-0 md:min-w-[auto]">
					<div class="flex items-center" @click="toggleView">
						<span class="truncate md:overflow-visible md:whitespace-normal">{{ contact.full_name }}</span>
					</div>
					<!--
						السطر الثاني: الرقم لواتساب، واسم المستخدم لغيرها.
						جهات الاتصال على القنوات الأخرى بلا رقم، فكان السطر
						يظهر فارغاً تحت الاسم بلا معنى.
					-->
					<div class="w-full flex items-center text-xs">
						<span @click="toggleView" class="truncate md:overflow-visible" dir="ltr">{{ contactSubtitle }}</span>
					</div>
				</div>
				<FormSelectCombo v-if="ticketingIsEnabled" v-model="user"
					:name="''" :loadOptions="loadUsers" :class="'col-span-1 md:block hidden'"
					:placeholder="'Select Agent'" @update:modelValue="changeTicketAgent()" />
			</div>
		</div>
		<!-- shrink-0: الجزء الأيسر هو اللي يتقلّص، مش الأزرار، فما يتكسّرش نص "وضع علامة مغلقة" -->
		<div class="shrink-0 ms-2 md:ms-4">
			<!-- gap لا space-x: الأخير هامش فيزيائي على اليسار فلا فراغ بين العناصر في صفحة RTL -->
			<div class="flex items-center gap-x-2 md:gap-x-4">
				<MessagingWindowCountdown :contact="contact" />
				<button v-if="lumoraVisible" type="button" :title="$t('Lumora customer')" :aria-label="$t('Lumora customer')" @click="isLumoraOpen = true"
					class="text-sm whitespace-nowrap inline-flex items-center justify-center gap-x-2 rounded-md bg-[#4c12a1] px-2 md:px-4 py-1 text-white">
					<img :src="'/images/lumora.png'" alt="" class="w-5 h-5" />
					<span class="hidden" :class="lumoraLabel">{{ $t('Lumora customer') }}</span>
				</button>
				<button v-if="sallaVisible" type="button" :title="$t('Salla orders')" :aria-label="$t('Salla orders')" @click="isSallaOpen = true"
					class="text-sm whitespace-nowrap inline-flex items-center justify-center gap-x-2 rounded-md bg-[#004d5a] px-2 md:px-4 py-1 text-white">
					<img :src="'/images/salla.png'" alt="" class="w-5 h-5" />
					<span class="hidden 2xl:inline">{{ $t('Salla orders') }}</span>
				</button>
				<button v-if="ticketState === 'open' && ticketingIsEnabled" @click="changeTicketStatus('closed')"
					class="text-sm whitespace-nowrap md:inline-flex hidden justify-center rounded-md border border-transparent bg-red-800 px-4 py-1 text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2">
					{{ $t('Mark as closed') }}
				</button>
				<button v-if="ticketState === 'closed' && ticketingIsEnabled" @click="changeTicketStatus('open')"
					class="text-sm whitespace-nowrap md:inline-flex hidden justify-center rounded-md border border-transparent bg-primary px-4 py-1 text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2">
					{{ $t('Mark as open') }}
				</button>
				<Dropdown v-if="!displayContact">
					<button type="button"
						class="inline-flex w-full justify-center items-center rounded-md text-sm font-medium text-black hover:bg-opacity-30 focus:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-opacity-75">
						<span class="bg-slate-200 p-1 rounded-full cursor-pointer flex items-center justify-center">
							<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24">
								<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
									stroke-width="1.5"
									d="M12 6.75a.75.75 0 1 1 0-1.5a.75.75 0 0 1 0 1.5Zm0 6a.75.75 0 1 1 0-1.5a.75.75 0 0 1 0 1.5Zm0 6a.75.75 0 1 1 0-1.5a.75.75 0 0 1 0 1.5Z" />
							</svg>
						</span>
					</button>
					<template #items>
						<DropdownItemGroup>
							<DropdownItem @click="isOpenModal = true" as="button">{{ $t('Add notes') }}</DropdownItem>
							<DropdownItem v-if="ticketState === 'open' && ticketingIsEnabled"
								@click="changeTicketStatus('closed')" as="button">{{ $t('Mark as closed') }}
							</DropdownItem>
							<DropdownItem v-if="ticketState === 'closed' && ticketingIsEnabled"
								@click="changeTicketStatus('open')" as="button">{{ $t('Mark as open') }}</DropdownItem>
							<!--
								الحظر يظهر فقط حيث تدعمه المنصّة. عرض زرّ
								يرمي خطأً عند الضغط أسوأ من عدم عرضه: الموظّف
								يجرّبه مرّة ثم يفقد الثقة ببقيّة الأزرار.
							-->
							<DropdownItem v-if="capabilities.block_contact !== false && !props.contact.is_blocked"
								@click="showBlockAlert = true" as="button">
								{{ $t('Block') }}
							</DropdownItem>
							<DropdownItem v-if="capabilities.block_contact !== false && props.contact.is_blocked"
								@click="showUnblockAlert = true" as="button">
								{{ $t('Unblock') }}
							</DropdownItem>
							<DropdownItem @click="showAlert = true" as="button">{{ $t('Clear chat') }}</DropdownItem>
						</DropdownItemGroup>
					</template>
				</Dropdown>
				<div v-else @click="toggleView" class="bg-slate-200 p-2 rounded-lg text-sm cursor-pointer">
					<span>{{ $t('Back') }}</span>
				</div>
			</div>
		</div>
	</div>
	<div v-if="addon == 1 && !props.contact?.is_blocked"
		class="flex justify-between items-center bg-white border-b border-1 py-2 px-4 md:px-4">
		<div class="text-sm py-1 px-3 rounded-md flex items-center gap-x-2 w-[fit-content]"
			:class="form3.ai_assistant ? 'bg-green-50' : 'bg-red-50'">
			<span :class="form3.ai_assistant ? 'text-green-500' : 'text-red-500'">
				<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 24 24">
					<path fill="currentColor"
						d="M12 22q-2.075 0-3.9-.788t-3.175-2.137T2.788 15.9T2 12t.788-3.9t2.137-3.175T8.1 2.788T12 2t3.9.788t3.175 2.137T21.213 8.1T22 12t-.788 3.9t-2.137 3.175t-3.175 2.138T12 22" />
				</svg>
			</span>
			<span>{{ $t('AI Assistant') }}</span>
		</div>
		<div class="flex items-center gap-x-2">
			<span class="text-[13px]">{{ $t('Enable/disable AI assistant') }}</span>
			<div class="w-12 h-6 flex items-center bg-gray-300 rounded-full p-1 cursor-pointer"
				:class="{ 'bg-primary': form3.ai_assistant }" @click="submitForm3()">
				<div class="bg-white w-4 h-4 rounded-full shadow-md transform duration-300 ease-in-out"
					:class="{ 'translate-x-6': form3.ai_assistant }"></div>
			</div>
		</div>
	</div>
	<LumoraModal v-if="lumoraVisible" :isOpen="isLumoraOpen" :contact="contact" @close="isLumoraOpen = false" />
	<SallaOrders v-if="sallaVisible" :isOpen="isSallaOpen" :contact="contact" @close="isSallaOpen = false" />
	<Modal :label="'Add Note'" :isOpen="isOpenModal" @close="isOpenModal = false">
		<div class="mt-5 grid grid-cols-1 gap-x-6 gap-y-4">
			<form @submit.prevent="submitForm()" class="">
				<FormTextArea v-model="form2.notes" :error="form2.errors.note" :name="''" :class="'col-span-2'" />
				<div class="mt-4 flex">
					<button type="button" @click.self="isOpenModal = false"
						class="inline-flex justify-center rounded-md border border-transparent bg-slate-50 px-4 py-2 text-sm text-slate-500 hover:bg-slate-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 mr-4">
						{{ $t('Cancel') }}
					</button>
					<button :class="[
						'inline-flex justify-center rounded-md border border-transparent bg-primary px-4 py-2 text-sm text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2',
						{ 'opacity-50': form2.processing },
					]" :disabled="form2.processing">
						<svg v-if="form2.processing" xmlns="http://www.w3.org/2000/svg" width="20" height="20"
							viewBox="0 0 24 24">
							<path fill="currentColor"
								d="M12 2A10 10 0 1 0 22 12A10 10 0 0 0 12 2Zm0 18a8 8 0 1 1 8-8A8 8 0 0 1 12 20Z"
								opacity=".5" />
							<path fill="currentColor" d="M20 12h2A10 10 0 0 0 12 2V4A8 8 0 0 1 20 12Z">
								<animateTransform attributeName="transform" dur="1s" from="0 12 12"
									repeatCount="indefinite" to="360 12 12" type="rotate" />
							</path>
						</svg>
						<span v-else>{{ $t('Save') }}</span>
					</button>
				</div>
			</form>
		</div>
	</Modal>
	<AlertModal v-model="showAlert" :label="$t('Clear chat')"
		:description="$t('Are you sure you want to delete this thread? You can\'t undo this action')"
		@confirm="deleteThread" />
	<AlertModal v-model="showBlockAlert" :label="$t('Block Contact')" @confirm="blockContact(props.contact.id)"
		:description="$t('Are You sure you want to block this contact') +
			' [  ' +
			props.contact.first_name +
			' ' +
			props.contact.last_name +
			' ]'
			" />
	<AlertModal v-model="showUnblockAlert" :label="$t('Unblock Contact')" @confirm="unblockContact(props.contact.id)"
		:description="$t('Are You sure you want to unblock this contact') +
			' [  ' +
			props.contact.first_name +
			' ' +
			props.contact.last_name +
			' ]'
			" />
</template>

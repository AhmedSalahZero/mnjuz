<script setup>
import { senderName } from '@/Composables/senderName'
import Modal from '@/Components/Modal.vue'
import { usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { GoogleMap, Marker } from 'vue3-google-map'
import ImageLightbox from './ImageLightbox.vue'
import ContactCardBubble from './ContactCardBubble.vue'
import CarouselCardsStrip from '@/Components/Template/CarouselCardsStrip.vue'
import { explainWhatsappError } from '@/Composables/whatsappErrors'
import { unsupportedNotice } from '@/Composables/unsupportedMessage'

const props = defineProps({
	content: Object,
	type: String,
})

const downloading = ref(false)

// معاينة الصور بشكل مكبّر (lightbox) عند الضغط عليها
const lightboxOpen = ref(false)
const lightboxSrc = ref('')
function openLightbox(src) {
	if (!src) return
	lightboxSrc.value = src
	lightboxOpen.value = true
}

const openInGoogleMaps = () => {
	const loc = location()
	const url = `https://www.google.com/maps/search/?api=1&query=${loc.lat},${loc.lng}`
	window.open(url, '_blank')
}

const downloadClicked = () => {
	downloading.value = true
	setTimeout(() => {
		downloading.value = false
	}, 2000)
}

const getExtension = (fileFormat) => {
	const formatMap = {
		'text/plain': 'TXT',
		'application/pdf': 'PDF',
		'application/powerpoint': 'PPT',
		'application/vnd.ms-powerpoint': 'PPT',
		'application/msword': 'DOC',
		'application/vnd.ms-excel': 'XLS',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document': 'DOCX',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation': 'PPTX',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': 'XLSX',
	}

	return formatMap[fileFormat] || 'Unknown'
}

const formatFileSize = (sizeInBytes) => {
	if (sizeInBytes === 0) return '0 Bytes'
	const k = 1024
	const sizes = ['Bytes', 'KB', 'MB', 'GB', 'TB']
	const i = parseInt(Math.floor(Math.log(sizeInBytes) / Math.log(k)))
	return Math.round((sizeInBytes / Math.pow(k, i)) * 100) / 100 + ' ' + sizes[i]
}

const getContactDisplayName = () => {
	const contacts = meta.value.contacts ?? []
	if (contacts.length === 1) {
		const contact = contacts[0]
		return contact.name.formatted_name || `${contact.name.first_name} ${contact.name.last_name}`
	} else if (contacts.length > 1) {
		const firstName = contacts[0].name.first_name
		const otherContactsCount = contacts.length - 1
		return `${firstName} and ${otherContactsCount} other contacts`
	} else {
		return 'No contacts available'
	}
}

const location = () => ({
	lat: meta.value.location?.latitude,
	lng: meta.value.location?.longitude,
})

/**
 * الأنواع التي لها فرع عرض فعلي في هذا المكوّن.
 *
 * الاحتياطي أدناه يعتمد على هذه القائمة لا على v-else مجرّد: سلسلة العرض ليست
 * سلسلة واحدة — text و unsupported و button تبدأ كلٌّ بـv-if مستقلّ — فـv-else
 * في آخر السلسلة كان سيصدُق عليها أيضاً ويرسمها مرّتين.
 */
const RENDERED_TYPES = [
	'text', 'unsupported', 'button', 'interactive',
	'image', 'document', 'location', 'sticker', 'contacts', 'audio', 'video',
	'system', 'edit', 'revoke',
]

/**
 * أنواع تُترك بلا عرض بقرار صريح، لا لأننا نجهلها.
 *
 * التفاعل بالإيموجي منها: طُلب إبقاؤه بلا معالجة كما كان. تمييزه عن المجهول
 * ضروري — لولا هذه القائمة لالتقطه الاحتياطي وأظهر «لا يمكن عرض هذا النوع»،
 * وهو أسوأ من صمته.
 */
const SILENT_TYPES = ['reaction']

const parseMetadata = (metadata) => {
	try {
		return JSON.parse(metadata) ?? {}
	} catch {
		return {}
	}
}

/** نوع وصل من واتساب ولا نعرف رسمه — نُخبر الموظّف بدل فقاعة فارغة. */
const isUnrenderableType = () => {
	const type = meta.value.type
	return !RENDERED_TYPES.includes(type) && !SILENT_TYPES.includes(type)
}

/**
 * ميتاداتا الرسالة مفكوكةً مرّة واحدة.
 *
 * كان القالب ينادي meta خمساً وأربعين مرّة في
 * الفقاعة الواحدة — مرّةً لكل شرط عرض ولكل حقل يُقرأ — ويُعاد ذلك مع كل
 * إعادة رسم. الحقل نصّ JSON قد يبلغ عشرات الكيلوبايتات (الصور بتعليقاتها،
 * وجهات الاتصال المشتركة)، فالتحليل نفسه هو أثقل ما في رسم المحادثة.
 *
 * وparseMetadata تُرجع {} عند التلف بدل أن ترمي: الصفّ التالف كان يُسقط
 * المحادثة كلّها بيضاء، والآن يقع في فرع «لا يمكن عرض هذا النوع».
 */
const meta = computed(() => parseMetadata(props.content?.metadata))

/** نصّ الرسالة بعد التعديل. الشكل نفسه في الصفوف القديمة الخام والجديدة المقلَّصة. */
const editedBody = () => meta.value.edit?.message?.text?.body ?? ''

/** رسالة لم يُرسل واتساب محتواها: ما يقوله للموظّف ورمز الخطأ إن وُجد. */
const unsupported = computed(() => unsupportedNotice(meta.value, props.content?.channel, props.type))

const getValueByKey = (key) => {
	const config = computed(() => usePage().props.config)

	const found = config.value.find((item) => item.key === key)
	return found ? found.value : ''
}

const chatStatus = (logs) => {
	// من الحساب المشترك: هذه الدالّة تُنادى مرّاتٍ في القالب (أيقونة لكل
	// حالة)، وكل نداء كان يفكّ الميتاداتا من جديد.
	if (meta.value.transcode_retry_status === 'retrying') {
		return 'retrying'
	}

	if (!logs?.length) {
		return props.content?.status || 'sent'
	}

	const sorted = [...logs].sort(
		(a, b) => new Date(a.created_at).getTime() - new Date(b.created_at).getTime()
	)

	let status = 'sent'

	for (const log of sorted) {
		try {
			const metadata = JSON.parse(log.metadata)
			const logStatus = metadata.status

			if (logStatus === 'failed') {
				status = 'failed'
			} else if (logStatus === 'read') {
				status = 'read'
			} else if (logStatus === 'delivered' && status !== 'read') {
				status = 'delivered'
			} else if (logStatus === 'sent' && status === 'failed') {
				status = 'sent'
			}
		} catch (error) {
			// ignore malformed log metadata
		}
	}

	return status
}

/**
 * حالة الرسالة محسوبةً مرّة واحدة.
 *
 * القالب ينادي هذه الحالة ثماني مرّات (أيقونة لكل حالة، وشريط إعادة
 * المحاولة، وفقاعة الخطأ)، وكل نداء كان يفكّ ميتاداتا كل سجلّ من جديد —
 * ستّة سجلّات في ثمانية نداءات = ثمانٍ وأربعون عملية تحليل للفقاعة الواحدة.
 */
const status = computed(() => chatStatus(props.content?.logs))

const isModalOpen = ref(false)

const getErrors = (logIndex = 0) => {
	try {
		if (!props.content?.logs?.[logIndex]?.metadata) {
			return []
		}
		const metadata = JSON.parse(props.content.logs[logIndex].metadata)
		return metadata.errors || []
	} catch (error) {
		console.error('Error parsing metadata:', error)
		return []
	}
}

const errors = getErrors()

/**
 * سبب الفشل بلغة الموظّف.
 *
 * الفقاعة كانت تعرض code/title/message/details كما تصل من واتساب — إنجليزية
 * وبمصطلحات منصّتها. والموظّف يحتاج جملة واحدة تقول ما جرى وما العمل.
 */
const failureReason = computed(() => {
	for (const log of props.content?.logs ?? []) {
		const explained = explainWhatsappError(log?.metadata)
		if (explained) {
			return explained
		}
	}

	return null
})
const copiedRef = ref(null)

const copyItem = async (token) => {
	copiedRef.value = token

	const tempInput = document.createElement('textarea')
	tempInput.value = token
	document.body.appendChild(tempInput)
	tempInput.select()
	document.execCommand('copy')
	document.body.removeChild(tempInput)

	setTimeout(() => {
		copiedRef.value = null
	}, 2000)
}

const escapeHtml = (str) => {
	if (str == null) return ''
	return String(str)
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;')
		.replace(/"/g, '&quot;')
		.replace(/'/g, '&#039;')
}

/** يحوّل النص إلى HTML مع تحويل الروابط إلى <a href target="_blank"> (يدعم https:// و www. و النطاقات مثل google.com.eg) */
const linkifyText = (text) => {
	if (!text || typeof text !== 'string') return ''
	// تطابق: https?:// | www. | نطاق مثل google.com.eg أو example.co.uk
	const urlRegex = /(https?:\/\/[^\s]+|www\.[^\s]+|[a-zA-Z0-9][-a-zA-Z0-9.]*\.[a-zA-Z]{2,}(?:\/[^\s]*)?)/g
	let result = ''
	let lastIndex = 0
	let match
	while ((match = urlRegex.exec(text)) !== null) {
		result += escapeHtml(text.slice(lastIndex, match.index))
		let url = match[1]
		if (!/^https?:\/\//i.test(url)) {
			url = 'https://' + url
		}
		const safeHref = escapeHtml(url)
		const safeDisplay = escapeHtml(match[1])
		result += `<a href="${safeHref}" target="_blank" rel="noopener noreferrer" class="text-[#00a5f4] underline break-all">${safeDisplay}</a>`
		lastIndex = match.index + match[1].length
	}
	result += escapeHtml(text.slice(lastIndex))
	return result
}

const mediaCaption = (value) => {
	if (value == null) return ''
	const text = String(value).trim()
	return text === '' || text.toLowerCase() === 'null' ? '' : text
}

const brokenMediaKeys = ref(new Set())

function mediaStorageKey(content) {
	return String(content?.id ?? content?.wam_id ?? content?.media?.path ?? '')
}

function isMediaUnavailable(content) {
	const key = mediaStorageKey(content)
	return !content?.media?.path || (key !== '' && brokenMediaKeys.value.has(key))
}

function markMediaUnavailable(content) {
	const key = mediaStorageKey(content)
	if (!key) return
	const next = new Set(brokenMediaKeys.value)
	next.add(key)
	brokenMediaKeys.value = next
}

async function handleMediaDownload(event, content) {
	if (isMediaUnavailable(content)) {
		event.preventDefault()
		return
	}

	const path = content?.media?.path
	if (!path || !path.startsWith('/media/')) {
		return
	}

	try {
		const response = await fetch(path, { method: 'HEAD' })
		if (!response.ok) {
			event.preventDefault()
			markMediaUnavailable(content)
		}
	} catch {
		event.preventDefault()
		markMediaUnavailable(content)
	}
}
</script>
<template>
	<div class="rounded-lg my-1 p-2 text-sm flex flex-col relative" :class="props.type === 'outbound'
		? 'ml-auto rounded-tr-none bg-[#d8fad4] speech-bubble-right'
		: 'mr-auto rounded-tl-none bg-white speech-bubble-left'
		">
		<div>
			<!--Text message formatting-->
			<div v-if="meta.type === 'text'" style="overflow-wrap: break-word"
				class="max-w-[320px]">
				<!-- Header -->
				<div v-if="meta.header?.text">
					<p class="text-sm font-medium text-gray-900">
						{{ meta.header.text }}
					</p>
				</div>
				<!-- Body: الروابط تظهر كـ <a href target="_blank"> -->
				<p class="normal-case whitespace-pre-wrap" v-html="linkifyText(meta.text?.body || '')"></p>
				<!-- ما عرضه الردّ الآلي على زائر المحادثة المباشرة: أزراره أو قائمته -->
				<div v-if="meta.interactive_options && meta.interactive_options.kind !== 'cta_url'"
					class="mt-2 flex flex-col gap-1 text-sm">
					<div v-if="meta.interactive_options.footer" class="text-xs text-slate-500">{{ meta.interactive_options.footer }}</div>
					<template v-if="meta.interactive_options.kind === 'buttons'">
						<span v-for="button in meta.interactive_options.buttons || []" :key="button.id"
							class="rounded-lg border border-slate-200 bg-white text-center py-1.5 text-[#00a5f4]">{{ button.title }}</span>
					</template>
					<template v-else-if="meta.interactive_options.kind === 'list'">
						<span class="rounded-lg border border-slate-200 bg-white text-center py-1.5 text-[#00a5f4]">☰ {{ meta.interactive_options.button }}</span>
						<span v-for="row in (meta.interactive_options.sections || []).flatMap((section) => section.rows || [])" :key="row.id"
							class="text-xs text-slate-600">• {{ row.title }}</span>
					</template>
				</div>
				<!-- بطاقات قالب الـ carousel: الرسالة نصّية، والبطاقات مفتاح إضافي فيها -->
				<CarouselCardsStrip v-if="Array.isArray(meta.carousel?.cards) && meta.carousel.cards.length"
					compact :format="meta.carousel.format" :cards="meta.carousel.cards" />
				<div v-if="meta?.buttons"
					class="mr-auto text-sm text-[#00a5f4] flex flex-col relative max-w-[25em]">
					<div v-for="(item, index) in meta?.buttons" :key="index"
						class="flex justify-center items-center space-x-2 rounded-lg bg-white h-10 my-[0.1em]">
						<span>
							<svg v-if="item.type === 'COPY_CODE'" xmlns="http://www.w3.org/2000/svg" width="18"
								height="18" viewBox="0 0 24 24">
								<path fill="currentColor"
									d="M19 21H8V7h11m0-2H8a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2m-3-4H4a2 2 0 0 0-2 2v14h2V3h12V1Z" />
							</svg>
							<svg v-else-if="item.type === 'PHONE_NUMBER'" xmlns="http://www.w3.org/2000/svg" width="18"
								height="18" viewBox="0 0 24 24">
								<g fill="none">
									<path fill="currentColor"
										d="M20 16v4c-2.758 0-5.07-.495-7-1.325c-3.841-1.652-6.176-4.63-7.5-7.675C4.4 8.472 4 5.898 4 4h4l1 4l-3.5 3c1.324 3.045 3.659 6.023 7.5 7.675L16 15l4 1z" />
									<path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
										stroke-width="2"
										d="M13 18.675c1.93.83 4.242 1.325 7 1.325v-4l-4-1l-3 3.675zm0 0C9.159 17.023 6.824 14.045 5.5 11m0 0C4.4 8.472 4 5.898 4 4h4l1 4l-3.5 3z" />
								</g>
							</svg>
							<img v-else-if="item.type === 'URL'" :src="'/images/icons/link.png'" class="h-4" />
							<img v-else :src="'/images/icons/reply.png'" class="h-4" />
						</span>
						<span>{{ item.text }}</span>
					</div>
				</div>
			</div>
			<!--Unsupported Messages-->
			<div v-if="meta.type === 'unsupported'" style="overflow-wrap: break-word"
				class="max-w-[320px]">
				<span class="text-red-500">
					<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24">
						<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
							stroke-width="2"
							d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3" />
					</svg>
				</span>
				<p class="normal-case whitespace-pre-wrap">
					{{ $t(unsupported.text) }}
				</p>
				<p v-if="unsupported.code !== null" class="text-xs text-slate-500">
					{{ $t('Error code') }} : {{ unsupported.code }}
				</p>
			</div>
			<!--Reply button formatting-->
			<div v-if="meta.type === 'button'" style="overflow-wrap: break-word"
				class="max-w-[320px]">
				<p class="normal-case whitespace-pre-wrap">
					{{ meta.button.text }}
				</p>
			</div>
			<!--Interactive button formatting-->
			<div v-if="meta.type === 'interactive'" style="overflow-wrap: break-word"
				class="max-w-[320px]">
				<div v-if="meta.interactive.type == 'button_reply'">
					<p class="normal-case whitespace-pre-wrap">
						{{ meta.interactive?.button_reply?.title }}
					</p>
				</div>
				<p v-if="meta.interactive.type == 'list_reply'"
					class="normal-case whitespace-pre-wrap">
					{{ meta.interactive?.list_reply?.title }}
				</p>
				<p v-if="meta.interactive.type == 'list_reply'"
					class="normal-case whitespace-pre-wrap">
					{{ meta.interactive?.list_reply?.description }}
				</p>
			</div>
			<!--Image formatting-->
			<div v-else-if="meta.type === 'image'">
				<img v-if="content.media != null && !isMediaUnavailable(content)" :src="content?.media?.path"
					alt="Image" class="mb-2 max-w-[320px] cursor-pointer" @click="openLightbox(content?.media?.path)"
					@error="markMediaUnavailable(content)" />
				<div v-else class="text-slate-500 flex justify-center items-center space-x-4">
					<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24">
						<g fill="none">
							<path
								d="M24 0v24H0V0h24ZM12.593 23.258l-.011.002l-.071.035l-.02.004l-.014-.004l-.071-.035c-.01-.004-.019-.001-.024.005l-.004.01l-.017.428l.005.02l.01.013l.104.074l.015.004l.012-.004l.104-.074l.012-.016l.004-.017l-.017-.427c-.002-.01-.009-.017-.017-.018Zm.265-.113l-.013.002l-.185.093l-.01.01l-.003.011l.018.43l.005.012l.008.007l.201.093c.012.004.023 0 .029-.008l.004-.014l-.034-.614c-.003-.012-.01-.02-.02-.022Zm-.715.002a.023.023 0 0 0-.027.006l-.006.014l-.034.614c0 .012.007.02.017.024l.015-.002l.201-.093l.01-.008l.004-.011l.017-.43l-.003-.012l-.01-.01l-.184-.092Z" />
							<path fill="currentColor"
								d="m13.299 3.148l8.634 14.954a1.5 1.5 0 0 1-1.299 2.25H3.366a1.5 1.5 0 0 1-1.299-2.25l8.634-14.954c.577-1 2.02-1 2.598 0ZM12 4.898L4.232 18.352h15.536L12 4.898ZM12 15a1 1 0 1 1 0 2a1 1 0 0 1 0-2Zm0-7a1 1 0 0 1 1 1v4a1 1 0 1 1-2 0V9a1 1 0 0 1 1-1Z" />
						</g>
					</svg>
					{{ $t('Content not available') }}
				</div>
				<div v-if="mediaCaption(meta.image?.caption)" style="overflow-wrap: break-word"
					class="max-w-[320px] whitespace-pre-wrap" v-html="linkifyText(mediaCaption(meta.image?.caption))"></div>
				<div v-if="meta?.buttons"
					class="mr-auto text-sm text-[#00a5f4] flex flex-col relative max-w-[25em]">
					<div v-for="(item, index) in meta?.buttons" :key="index"
						class="flex justify-center items-center space-x-2 rounded-lg bg-white h-10 my-[0.1em]">
						<span>
							<svg v-if="item.type === 'COPY_CODE'" xmlns="http://www.w3.org/2000/svg" width="18"
								height="18" viewBox="0 0 24 24">
								<path fill="currentColor"
									d="M19 21H8V7h11m0-2H8a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2m-3-4H4a2 2 0 0 0-2 2v14h2V3h12V1Z" />
							</svg>
							<svg v-else-if="item.type === 'PHONE_NUMBER'" xmlns="http://www.w3.org/2000/svg" width="18"
								height="18" viewBox="0 0 24 24">
								<g fill="none">
									<path fill="currentColor"
										d="M20 16v4c-2.758 0-5.07-.495-7-1.325c-3.841-1.652-6.176-4.63-7.5-7.675C4.4 8.472 4 5.898 4 4h4l1 4l-3.5 3c1.324 3.045 3.659 6.023 7.5 7.675L16 15l4 1z" />
									<path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
										stroke-width="2"
										d="M13 18.675c1.93.83 4.242 1.325 7 1.325v-4l-4-1l-3 3.675zm0 0C9.159 17.023 6.824 14.045 5.5 11m0 0C4.4 8.472 4 5.898 4 4h4l1 4l-3.5 3z" />
								</g>
							</svg>
							<img v-else-if="item.type === 'URL'" :src="'/images/icons/link.png'" class="h-4" />
							<img v-else :src="'/images/icons/reply.png'" class="h-4" />
						</span>
						<span>{{ item.text }}</span>
					</div>
				</div>
			</div>
			<!--Document formatting-->
			<div v-else-if="meta.type === 'document'">
				<div v-if="content.media != null && !isMediaUnavailable(content)" class="relative w-[300px]">
					<div class="flex space-x-2 w-full h-1/3 bg-white opacity-90 pt-2">
						<div>
							<svg v-if="getExtension(content?.media?.type) === 'PDF'" xmlns="http://www.w3.org/2000/svg"
								width="36" height="36" viewBox="0 0 1024 1024">
								<path fill="red"
									d="m531.3 574.4l.3-1.4c5.8-23.9 13.1-53.7 7.4-80.7c-3.8-21.3-19.5-29.6-32.9-30.2c-15.8-.7-29.9 8.3-33.4 21.4c-6.6 24-.7 56.8 10.1 98.6c-13.6 32.4-35.3 79.5-51.2 107.5c-29.6 15.3-69.3 38.9-75.2 68.7c-1.2 5.5.2 12.5 3.5 18.8c3.7 7 9.6 12.4 16.5 15c3 1.1 6.6 2 10.8 2c17.6 0 46.1-14.2 84.1-79.4c5.8-1.9 11.8-3.9 17.6-5.9c27.2-9.2 55.4-18.8 80.9-23.1c28.2 15.1 60.3 24.8 82.1 24.8c21.6 0 30.1-12.8 33.3-20.5c5.6-13.5 2.9-30.5-6.2-39.6c-13.2-13-45.3-16.4-95.3-10.2c-24.6-15-40.7-35.4-52.4-65.8zM421.6 726.3c-13.9 20.2-24.4 30.3-30.1 34.7c6.7-12.3 19.8-25.3 30.1-34.7zm87.6-235.5c5.2 8.9 4.5 35.8.5 49.4c-4.9-19.9-5.6-48.1-2.7-51.4c.8.1 1.5.7 2.2 2zm-1.6 120.5c10.7 18.5 24.2 34.4 39.1 46.2c-21.6 4.9-41.3 13-58.9 20.2c-4.2 1.7-8.3 3.4-12.3 5c13.3-24.1 24.4-51.4 32.1-71.4zm155.6 65.5c.1.2.2.5-.4.9h-.2l-.2.3c-.8.5-9 5.3-44.3-8.6c40.6-1.9 45 7.3 45.1 7.4zm191.4-388.2L639.4 73.4c-6-6-14.1-9.4-22.6-9.4H192c-17.7 0-32 14.3-32 32v832c0 17.7 14.3 32 32 32h640c17.7 0 32-14.3 32-32V311.3c0-8.5-3.4-16.7-9.4-22.7zM790.2 326H602V137.8L790.2 326zm1.8 562H232V136h302v216a42 42 0 0 0 42 42h216v494z" />
							</svg>
							<svg v-if="
								getExtension(content?.media?.type) === 'XLSX' ||
								getExtension(content?.media?.type) === 'XLS'
							" xmlns="http://www.w3.org/2000/svg" width="36" height="36" viewBox="0 0 32 32">
								<defs>
									<linearGradient id="vscodeIconsFileTypeExcel0" x1="4.494" x2="13.832" y1="-2092.086"
										y2="-2075.914" gradientTransform="translate(0 2100)"
										gradientUnits="userSpaceOnUse">
										<stop offset="0" stop-color="#18884f" />
										<stop offset=".5" stop-color="#117e43" />
										<stop offset="1" stop-color="#0b6631" />
									</linearGradient>
								</defs>
								<path fill="#185c37"
									d="M19.581 15.35L8.512 13.4v14.409A1.192 1.192 0 0 0 9.705 29h19.1A1.192 1.192 0 0 0 30 27.809V22.5Z" />
								<path fill="#21a366"
									d="M19.581 3H9.705a1.192 1.192 0 0 0-1.193 1.191V9.5L19.581 16l5.861 1.95L30 16V9.5Z" />
								<path fill="#107c41" d="M8.512 9.5h11.069V16H8.512Z" />
								<path
									d="M16.434 8.2H8.512v16.25h7.922a1.2 1.2 0 0 0 1.194-1.191V9.391A1.2 1.2 0 0 0 16.434 8.2Z"
									opacity=".1" />
								<path
									d="M15.783 8.85H8.512V25.1h7.271a1.2 1.2 0 0 0 1.194-1.191V10.041a1.2 1.2 0 0 0-1.194-1.191Z"
									opacity=".2" />
								<path
									d="M15.783 8.85H8.512V23.8h7.271a1.2 1.2 0 0 0 1.194-1.191V10.041a1.2 1.2 0 0 0-1.194-1.191Z"
									opacity=".2" />
								<path
									d="M15.132 8.85h-6.62V23.8h6.62a1.2 1.2 0 0 0 1.194-1.191V10.041a1.2 1.2 0 0 0-1.194-1.191Z"
									opacity=".2" />
								<path fill="url(#vscodeIconsFileTypeExcel0)"
									d="M3.194 8.85h11.938a1.193 1.193 0 0 1 1.194 1.191v11.918a1.193 1.193 0 0 1-1.194 1.191H3.194A1.192 1.192 0 0 1 2 21.959V10.041A1.192 1.192 0 0 1 3.194 8.85Z" />
								<path fill="#fff"
									d="m5.7 19.873l2.511-3.884l-2.3-3.862h1.847L9.013 14.6c.116.234.2.408.238.524h.017c.082-.188.169-.369.26-.546l1.342-2.447h1.7l-2.359 3.84l2.419 3.905h-1.809l-1.45-2.711A2.355 2.355 0 0 1 9.2 16.8h-.024a1.688 1.688 0 0 1-.168.351l-1.493 2.722Z" />
								<path fill="#33c481" d="M28.806 3h-9.225v6.5H30V4.191A1.192 1.192 0 0 0 28.806 3Z" />
								<path fill="#107c41" d="M19.581 16H30v6.5H19.581Z" />
							</svg>
							<svg v-if="
								getExtension(content?.media?.type) === 'DOC' ||
								getExtension(content?.media?.type) === 'DOCX'
							" xmlns="http://www.w3.org/2000/svg" width="36" height="36" viewBox="0 0 32 32">
								<defs>
									<linearGradient id="vscodeIconsFileTypeWord0" x1="4.494" x2="13.832" y1="-1712.086"
										y2="-1695.914" gradientTransform="translate(0 1720)"
										gradientUnits="userSpaceOnUse">
										<stop offset="0" stop-color="#2368c4" />
										<stop offset=".5" stop-color="#1a5dbe" />
										<stop offset="1" stop-color="#1146ac" />
									</linearGradient>
								</defs>
								<path fill="#41a5ee"
									d="M28.806 3H9.705a1.192 1.192 0 0 0-1.193 1.191V9.5l11.069 3.25L30 9.5V4.191A1.192 1.192 0 0 0 28.806 3Z" />
								<path fill="#2b7cd3" d="M30 9.5H8.512V16l11.069 1.95L30 16Z" />
								<path fill="#185abd" d="M8.512 16v6.5l10.418 1.3L30 22.5V16Z" />
								<path fill="#103f91"
									d="M9.705 29h19.1A1.192 1.192 0 0 0 30 27.809V22.5H8.512v5.309A1.192 1.192 0 0 0 9.705 29Z" />
								<path
									d="M16.434 8.2H8.512v16.25h7.922a1.2 1.2 0 0 0 1.194-1.191V9.391A1.2 1.2 0 0 0 16.434 8.2Z"
									opacity=".1" />
								<path
									d="M15.783 8.85H8.512V25.1h7.271a1.2 1.2 0 0 0 1.194-1.191V10.041a1.2 1.2 0 0 0-1.194-1.191Z"
									opacity=".2" />
								<path
									d="M15.783 8.85H8.512V23.8h7.271a1.2 1.2 0 0 0 1.194-1.191V10.041a1.2 1.2 0 0 0-1.194-1.191Z"
									opacity=".2" />
								<path
									d="M15.132 8.85h-6.62V23.8h6.62a1.2 1.2 0 0 0 1.194-1.191V10.041a1.2 1.2 0 0 0-1.194-1.191Z"
									opacity=".2" />
								<path fill="url(#vscodeIconsFileTypeWord0)"
									d="M3.194 8.85h11.938a1.193 1.193 0 0 1 1.194 1.191v11.918a1.193 1.193 0 0 1-1.194 1.191H3.194A1.192 1.192 0 0 1 2 21.959V10.041A1.192 1.192 0 0 1 3.194 8.85Z" />
								<path fill="#fff"
									d="M6.9 17.988c.023.184.039.344.046.481h.028c.01-.13.032-.287.065-.47s.062-.338.089-.465l1.255-5.407h1.624l1.3 5.326a7.761 7.761 0 0 1 .162 1h.022a7.6 7.6 0 0 1 .135-.975l1.039-5.358h1.477l-1.824 7.748h-1.727l-1.237-5.126q-.054-.222-.122-.578t-.084-.52h-.021q-.021.189-.084.561c-.042.249-.075.432-.1.552L7.78 19.871H6.024L4.19 12.127h1.5l1.131 5.418a4.469 4.469 0 0 1 .079.443Z" />
							</svg>
							<svg v-if="
								getExtension(content?.media?.type) === 'PPT' ||
								getExtension(content?.media?.type) === 'PPTX'
							" xmlns="http://www.w3.org/2000/svg" width="36" height="36" viewBox="0 0 32 32">
								<defs>
									<linearGradient id="vscodeIconsFileTypePowerpoint0" x1="4.494" x2="13.832"
										y1="-1748.086" y2="-1731.914" gradientTransform="translate(0 1756)"
										gradientUnits="userSpaceOnUse">
										<stop offset="0" stop-color="#ca4c28" />
										<stop offset=".5" stop-color="#c5401e" />
										<stop offset="1" stop-color="#b62f14" />
									</linearGradient>
								</defs>
								<path fill="#ed6c47" d="M18.93 17.3L16.977 3h-.146A12.9 12.9 0 0 0 3.953 15.854V16Z" />
								<path fill="#ff8f6b"
									d="M17.123 3h-.146v13l6.511 2.6L30 16v-.146A12.9 12.9 0 0 0 17.123 3Z" />
								<path fill="#d35230"
									d="M30 16v.143A12.905 12.905 0 0 1 17.12 29h-.287a12.907 12.907 0 0 1-12.88-12.857V16Z" />
								<path
									d="M17.628 9.389V23.26a1.2 1.2 0 0 1-.742 1.1a1.16 1.16 0 0 1-.45.091H7.027a10.08 10.08 0 0 1-.521-.65a12.735 12.735 0 0 1-2.553-7.657v-.286A12.705 12.705 0 0 1 6.05 8.85a8.82 8.82 0 0 1 .456-.65h9.93a1.2 1.2 0 0 1 1.192 1.189Z"
									opacity=".1" />
								<path
									d="M16.977 10.04v13.871a1.15 1.15 0 0 1-.091.448a1.2 1.2 0 0 1-1.1.741H7.62q-.309-.314-.593-.65a10.08 10.08 0 0 1-.521-.65a12.735 12.735 0 0 1-2.553-7.657v-.286A12.705 12.705 0 0 1 6.05 8.85h9.735a1.2 1.2 0 0 1 1.192 1.19Z"
									opacity=".2" />
								<path
									d="M16.977 10.04v12.571a1.2 1.2 0 0 1-1.192 1.189H6.506a12.735 12.735 0 0 1-2.553-7.657v-.286A12.705 12.705 0 0 1 6.05 8.85h9.735a1.2 1.2 0 0 1 1.192 1.19Z"
									opacity=".2" />
								<path
									d="M16.326 10.04v12.571a1.2 1.2 0 0 1-1.192 1.189H6.506a12.735 12.735 0 0 1-2.553-7.657v-.286A12.705 12.705 0 0 1 6.05 8.85h9.084a1.2 1.2 0 0 1 1.192 1.19Z"
									opacity=".2" />
								<path fill="url(#vscodeIconsFileTypePowerpoint0)"
									d="M3.194 8.85h11.938a1.193 1.193 0 0 1 1.194 1.191v11.918a1.193 1.193 0 0 1-1.194 1.191H3.194A1.192 1.192 0 0 1 2 21.959V10.041A1.192 1.192 0 0 1 3.194 8.85Z" />
								<path fill="#fff"
									d="M9.293 12.028a3.287 3.287 0 0 1 2.174.636a2.27 2.27 0 0 1 .756 1.841a2.555 2.555 0 0 1-.373 1.376a2.49 2.49 0 0 1-1.059.935a3.607 3.607 0 0 1-1.591.334H7.687v2.8H6.141v-7.922ZM7.686 15.94h1.331a1.735 1.735 0 0 0 1.177-.351a1.3 1.3 0 0 0 .4-1.025q0-1.309-1.525-1.31H7.686v2.686Z" />
							</svg>
						</div>
						<div>
							<div>
								<p class="overflow-ellipsis overflow-hidden line-clamp-2 w-[200px]">
									{{ content?.media?.name }}
								</p>
							</div>
							<div class="flex items-center text-slate-500 text-[11px]">
								<!--<span>6 pages</span>
                                <span>
                                    <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24"><circle cx="12.1" cy="12.1" r="1" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"/></svg>
                                </span>-->
								<span>{{ getExtension(content?.media?.type) }}</span>
								<span>
									<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24">
										<circle cx="12.1" cy="12.1" r="1" fill="none" stroke="currentColor"
											stroke-linecap="round" stroke-linejoin="round" stroke-width="2" />
									</svg>
								</span>
								<span>{{ formatFileSize(content?.media?.size) }}</span>
							</div>
						</div>
						<a v-if="!isMediaUnavailable(content)" :href="content?.media?.path"
							:download="content?.media?.name" target="_blank"
							@click="handleMediaDownload($event, content)" class="flex justify-end w-full">
							<svg v-if="!downloading" xmlns="http://www.w3.org/2000/svg" width="30" height="30"
								viewBox="0 0 24 24">
								<path fill="currentColor"
									d="M4.025 11.975q0 2.825 1.725 5t4.4 2.825q.375.1.6.425t.225.725q0 .4-.275.663t-.625.187q-3.5-.7-5.775-3.437t-2.275-6.388q0-3.65 2.288-6.387T10.1 2.15q.35-.075.625.188T11 3q0 .4-.225.725t-.6.425q-2.7.65-4.425 2.825t-1.725 5Zm8.95 1.15l1.85-1.85q.3-.3.725-.3t.725.3q.3.3.288.725t-.313.725L12.675 16.3q-.3.3-.7.3t-.7-.3L7.65 12.65q-.3-.3-.288-.713t.313-.712q.3-.3.713-.3t.712.3l1.875 1.9V8q0-.425.288-.713T11.975 7q.425 0 .713.288t.287.712v5.125Zm3.05 5.75q.375-.225.813-.2t.762.35q.3.3.25.713t-.4.637q-.8.5-1.675.863t-1.8.562q-.4.075-.7-.175t-.3-.675q0-.425.263-.75t.687-.45q.55-.15 1.075-.375t1.025-.5ZM13.975 4.2q-.425-.125-.7-.45T13 3q0-.425.288-.675t.687-.175q.95.2 1.838.562T17.5 3.6q.35.225.375.625t-.25.7q-.3.325-.738.35t-.812-.2q-.5-.275-1.025-.5T13.975 4.2Zm5.75 9.75q.125-.425.463-.7t.762-.275q.425 0 .688.325t.162.725q-.2.95-.575 1.812t-.9 1.663q-.225.35-.625.35t-.675-.275q-.3-.3-.337-.725t.187-.8q.275-.5.488-1.012t.362-1.088Zm-.85-6.075q-.225-.375-.188-.788t.338-.712q.275-.275.675-.263t.625.338q.55.8.925 1.688t.575 1.837q.075.4-.187.7t-.688.3q-.425 0-.762-.287t-.463-.713q-.15-.55-.363-1.075t-.487-1.025Z" />
							</svg>
							<svg v-else xmlns="http://www.w3.org/2000/svg" width="30" height="30" viewBox="0 0 24 24">
								<g fill="none" stroke="currentColor" stroke-linecap="round" stroke-width="2">
									<path stroke-dasharray="2 4" stroke-dashoffset="6"
										d="M12 3C16.9706 3 21 7.02944 21 12C21 16.9706 16.9706 21 12 21">
										<animate attributeName="stroke-dashoffset" dur="0.6s" repeatCount="indefinite"
											values="6;0" />
									</path>
									<path stroke-dasharray="30" stroke-dashoffset="30"
										d="M12 21C7.02944 21 3 16.9706 3 12C3 7.02944 7.02944 3 12 3">
										<animate fill="freeze" attributeName="stroke-dashoffset" begin="0.1s" dur="0.3s"
											values="30;0" />
									</path>
									<path stroke-dasharray="10" stroke-dashoffset="10" d="M12 8v7.5">
										<animate fill="freeze" attributeName="stroke-dashoffset" begin="0.5s" dur="0.2s"
											values="10;0" />
									</path>
									<path stroke-dasharray="6" stroke-dashoffset="6"
										d="M12 15.5l3.5 -3.5M12 15.5l-3.5 -3.5">
										<animate fill="freeze" attributeName="stroke-dashoffset" begin="0.7s" dur="0.2s"
											values="6;0" />
									</path>
								</g>
							</svg>
						</a>
					</div>
				</div>
				<div v-else class="text-slate-500 flex justify-center items-center space-x-4 py-2">
					{{ $t('Content not available') }}
				</div>
				<div v-if="mediaCaption(meta.document?.caption)" style="overflow-wrap: break-word"
					class="max-w-[320px] whitespace-pre-wrap mt-2" v-html="linkifyText(mediaCaption(meta.document?.caption))"></div>
				<div v-if="meta?.buttons"
					class="mr-auto text-sm text-[#00a5f4] flex flex-col relative max-w-[25em]">
					<div v-for="(item, index) in meta?.buttons" :key="index"
						class="flex justify-center items-center space-x-2 rounded-lg bg-white h-10 my-[0.1em]">
						<span>
							<svg v-if="item.type === 'COPY_CODE'" xmlns="http://www.w3.org/2000/svg" width="18"
								height="18" viewBox="0 0 24 24">
								<path fill="currentColor"
									d="M19 21H8V7h11m0-2H8a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2m-3-4H4a2 2 0 0 0-2 2v14h2V3h12V1Z" />
							</svg>
							<svg v-else-if="item.type === 'PHONE_NUMBER'" xmlns="http://www.w3.org/2000/svg" width="18"
								height="18" viewBox="0 0 24 24">
								<g fill="none">
									<path fill="currentColor"
										d="M20 16v4c-2.758 0-5.07-.495-7-1.325c-3.841-1.652-6.176-4.63-7.5-7.675C4.4 8.472 4 5.898 4 4h4l1 4l-3.5 3c1.324 3.045 3.659 6.023 7.5 7.675L16 15l4 1z" />
									<path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
										stroke-width="2"
										d="M13 18.675c1.93.83 4.242 1.325 7 1.325v-4l-4-1l-3 3.675zm0 0C9.159 17.023 6.824 14.045 5.5 11m0 0C4.4 8.472 4 5.898 4 4h4l1 4l-3.5 3z" />
								</g>
							</svg>
							<img v-else-if="item.type === 'URL'" :src="'/images/icons/link.png'" class="h-4" />
							<img v-else :src="'/images/icons/reply.png'" class="h-4" />
						</span>
						<span>{{ item.text }}</span>
					</div>
				</div>
			</div>
			<!--Template formatting
            <div v-else-if="meta.type === 'template'">
                {{ meta }}
            </div>-->
			<!--Location formatting-->
			<!-- <div v-else-if="meta.type === 'location'">
                <GoogleMap :api-key="getValueByKey('google_maps_api_key')" style="width: 300px; height: 200px" :center="location()" :zoom="15">
                    <Marker :options="{ position: location() }" />
                </GoogleMap>
				<div>dd</div>
            </div> -->
			<div v-else-if="meta.type === 'location'">
				<GoogleMap :api-key="getValueByKey('google_maps_api_key')" style="width: 300px; height: 200px"
					:center="location()" :zoom="15">
					<Marker :options="{ position: location() }" />
				</GoogleMap>
				<!-- زر الاتجاهات -->
				<button @click="openInGoogleMaps()"
					class="w-full mt-2 bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 font-medium py-2.5 px-4 rounded-lg flex items-center justify-center gap-2 transition-colors cursor-pointer shadow-sm">
					<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24"
						fill="currentColor">
						<path
							d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5c-1.38 0-2.5-1.12-2.5-2.5s1.12-2.5 2.5-2.5 2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5z" />
					</svg>
					<span>
						{{ $t('Directions') }}
					</span>
				</button>
			</div>
			<!--Sticker formatting-->
			<div v-else-if="meta.type === 'sticker'">
				<img v-if="content.media != null && !isMediaUnavailable(content)" :src="content?.media?.path"
					alt="Image" class="mb-2 max-w-[100px] cursor-pointer" @click="openLightbox(content?.media?.path)"
					@error="markMediaUnavailable(content)" />
				<div v-else class="text-slate-500 flex justify-center items-center space-x-4">
					<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24">
						<g fill="none">
							<path
								d="M24 0v24H0V0h24ZM12.593 23.258l-.011.002l-.071.035l-.02.004l-.014-.004l-.071-.035c-.01-.004-.019-.001-.024.005l-.004.01l-.017.428l.005.02l.01.013l.104.074l.015.004l.012-.004l.104-.074l.012-.016l.004-.017l-.017-.427c-.002-.01-.009-.017-.017-.018Zm.265-.113l-.013.002l-.185.093l-.01.01l-.003.011l.018.43l.005.012l.008.007l.201.093c.012.004.023 0 .029-.008l.004-.014l-.034-.614c-.003-.012-.01-.02-.02-.022Zm-.715.002a.023.023 0 0 0-.027.006l-.006.014l-.034.614c0 .012.007.02.017.024l.015-.002l.201-.093l.01-.008l.004-.011l.017-.43l-.003-.012l-.01-.01l-.184-.092Z" />
							<path fill="currentColor"
								d="m13.299 3.148l8.634 14.954a1.5 1.5 0 0 1-1.299 2.25H3.366a1.5 1.5 0 0 1-1.299-2.25l8.634-14.954c.577-1 2.02-1 2.598 0ZM12 4.898L4.232 18.352h15.536L12 4.898ZM12 15a1 1 0 1 1 0 2a1 1 0 0 1 0-2Zm0-7a1 1 0 0 1 1 1v4a1 1 0 1 1-2 0V9a1 1 0 0 1 1-1Z" />
						</g>
					</svg>
					{{ $t('Content not available') }}
				</div>
			</div>
			<!--Contacts formatting-->
			<div v-else-if="meta.type === 'contacts'">
				<ContactCardBubble :contacts="meta.contacts || []" />
			</div>
			<!--Audio formatting-->
			<div v-else-if="meta.type === 'audio'">
				<audio v-if="content.media != null && !isMediaUnavailable(content)" controls
					@error="markMediaUnavailable(content)">
					<source :src="content?.media?.path" />
					{{ $t('Your browser does not support the audio element') }}
				</audio>
				<div v-else class="text-slate-500 flex justify-center items-center space-x-4">
					<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24">
						<g fill="none">
							<path
								d="M24 0v24H0V0h24ZM12.593 23.258l-.011.002l-.071.035l-.02.004l-.014-.004l-.071-.035c-.01-.004-.019-.001-.024.005l-.004.01l-.017.428l.005.02l.01.013l.104.074l.015.004l.012-.004l.104-.074l.012-.016l.004-.017l-.017-.427c-.002-.01-.009-.017-.017-.018Zm.265-.113l-.013.002l-.185.093l-.01.01l-.003.011l.018.43l.005.012l.008.007l.201.093c.012.004.023 0 .029-.008l.004-.014l-.034-.614c-.003-.012-.01-.02-.02-.022Zm-.715.002a.023.023 0 0 0-.027.006l-.006.014l-.034.614c0 .012.007.02.017.024l.015-.002l.201-.093l.01-.008l.004-.011l.017-.43l-.003-.012l-.01-.01l-.184-.092Z" />
							<path fill="currentColor"
								d="m13.299 3.148l8.634 14.954a1.5 1.5 0 0 1-1.299 2.25H3.366a1.5 1.5 0 0 1-1.299-2.25l8.634-14.954c.577-1 2.02-1 2.598 0ZM12 4.898L4.232 18.352h15.536L12 4.898ZM12 15a1 1 0 1 1 0 2a1 1 0 0 1 0-2Zm0-7a1 1 0 0 1 1 1v4a1 1 0 1 1-2 0V9a1 1 0 0 1 1-1Z" />
						</g>
					</svg>
					{{ $t('Content not available') }}
				</div>
			</div>
			<!--Video formatting-->
			<div v-else-if="meta.type === 'video'">
				<video v-if="content.media != null && !isMediaUnavailable(content)" controls width="300"
					class="max-h-[350px]" @error="markMediaUnavailable(content)">
					<source :src="content?.media?.path" type="video/mp4" />
					{{ $t('Your browser does not support the video element') }}
				</video>
				<div v-else class="text-slate-500 flex justify-center items-center space-x-4">
					<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24">
						<g fill="none">
							<path
								d="M24 0v24H0V0h24ZM12.593 23.258l-.011.002l-.071.035l-.02.004l-.014-.004l-.071-.035c-.01-.004-.019-.001-.024.005l-.004.01l-.017.428l.005.02l.01.013l.104.074l.015.004l.012-.004l.104-.074l.012-.016l.004-.017l-.017-.427c-.002-.01-.009-.017-.017-.018Zm.265-.113l-.013.002l-.185.093l-.01.01l-.003.011l.018.43l.005.012l.008.007l.201.093c.012.004.023 0 .029-.008l.004-.014l-.034-.614c-.003-.012-.01-.02-.02-.022Zm-.715.002a.023.023 0 0 0-.027.006l-.006.014l-.034.614c0 .012.007.02.017.024l.015-.002l.201-.093l.01-.008l.004-.011l.017-.43l-.003-.012l-.01-.01l-.184-.092Z" />
							<path fill="currentColor"
								d="m13.299 3.148l8.634 14.954a1.5 1.5 0 0 1-1.299 2.25H3.366a1.5 1.5 0 0 1-1.299-2.25l8.634-14.954c.577-1 2.02-1 2.598 0ZM12 4.898L4.232 18.352h15.536L12 4.898ZM12 15a1 1 0 1 1 0 2a1 1 0 0 1 0-2Zm0-7a1 1 0 0 1 1 1v4a1 1 0 1 1-2 0V9a1 1 0 0 1 1-1Z" />
						</g>
					</svg>
					{{ $t('Content not available') }}
				</div>
				<div v-if="mediaCaption(meta.video?.caption)" style="overflow-wrap: break-word"
					class="max-w-[320px] whitespace-pre-wrap" v-html="linkifyText(mediaCaption(meta.video?.caption))"></div>
				<div v-if="meta?.buttons"
					class="mr-auto text-sm text-[#00a5f4] flex flex-col relative max-w-[25em]">
					<div v-for="(item, index) in meta?.buttons" :key="index"
						class="flex justify-center items-center space-x-2 rounded-lg bg-white h-10 my-[0.1em]">
						<span>
							<svg v-if="item.type === 'COPY_CODE'" xmlns="http://www.w3.org/2000/svg" width="18"
								height="18" viewBox="0 0 24 24">
								<path fill="currentColor"
									d="M19 21H8V7h11m0-2H8a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h11a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2m-3-4H4a2 2 0 0 0-2 2v14h2V3h12V1Z" />
							</svg>
							<svg v-else-if="item.type === 'PHONE_NUMBER'" xmlns="http://www.w3.org/2000/svg" width="18"
								height="18" viewBox="0 0 24 24">
								<g fill="none">
									<path fill="currentColor"
										d="M20 16v4c-2.758 0-5.07-.495-7-1.325c-3.841-1.652-6.176-4.63-7.5-7.675C4.4 8.472 4 5.898 4 4h4l1 4l-3.5 3c1.324 3.045 3.659 6.023 7.5 7.675L16 15l4 1z" />
									<path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
										stroke-width="2"
										d="M13 18.675c1.93.83 4.242 1.325 7 1.325v-4l-4-1l-3 3.675zm0 0C9.159 17.023 6.824 14.045 5.5 11m0 0C4.4 8.472 4 5.898 4 4h4l1 4l-3.5 3z" />
								</g>
							</svg>
							<img v-else-if="item.type === 'URL'" :src="'/images/icons/link.png'" class="h-4" />
							<img v-else :src="'/images/icons/reply.png'" class="h-4" />
						</span>
						<span>{{ item.text }}</span>
					</div>
				</div>
			</div>
			<!--System: واتساب تُبلغ بتغيّر رقم العميل-->
			<div v-else-if="meta.type === 'system'"
				class="max-w-[320px] flex items-start gap-2 text-slate-600">
				<svg class="mt-[2px] shrink-0" xmlns="http://www.w3.org/2000/svg" width="16" height="16"
					viewBox="0 0 24 24">
					<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
						stroke-width="2" d="M12 11v5m0 5a9 9 0 1 1 0-18a9 9 0 0 1 0 18Zm.05-13v.1h-.1V8h.1Z" />
				</svg>
				<span class="text-xs whitespace-pre-wrap" dir="auto">
					{{ meta.system?.body || $t('Contact changed their number') }}
				</span>
			</div>
			<!--Edit: العميل عدّل رسالة أرسلها-->
			<div v-else-if="meta.type === 'edit'" style="overflow-wrap: break-word"
				class="max-w-[320px]">
				<p v-if="editedBody()" class="normal-case whitespace-pre-wrap"
					v-html="linkifyText(editedBody())"></p>
				<span class="mt-1 flex items-center gap-1 text-[11px] text-slate-500">
					<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24">
						<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
							stroke-width="2" d="M4 20h4L18.5 9.5a2.828 2.828 0 1 0-4-4L4 16v4m9.5-13.5l4 4" />
					</svg>
					{{ $t('Edited a message') }}
				</span>
			</div>
			<!--Revoke: حُذفت للجميع، فلا محتوى بعدها-->
			<div v-else-if="meta.type === 'revoke'"
				class="max-w-[320px] flex items-center gap-2 italic text-slate-500">
				<svg class="shrink-0" xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24">
					<g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
						<circle cx="12" cy="12" r="9" />
						<path d="M5.6 5.6l12.8 12.8" />
					</g>
				</svg>
				<span class="text-xs">{{ $t('This message was deleted') }}</span>
			</div>
			<!--نوع لا نعرف رسمه: أفضل من فقاعة فارغة بلا تفسير-->
			<div v-else-if="isUnrenderableType()"
				class="max-w-[320px] flex items-center gap-2 text-slate-500">
				<svg class="shrink-0" xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24">
					<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
						stroke-width="2" d="M12 11v5m0 5a9 9 0 1 1 0-18a9 9 0 0 1 0 18Zm.05-13v.1h-.1V8h.1Z" />
				</svg>
				<span class="text-xs">{{ $t('This message type cannot be displayed here.') }}</span>
			</div>
			<!--Timestamp-->
			<div v-if="props.type === 'outbound' && senderName(content.user)" class="mt-2 mb--2">
				<span class="text-gray-500 text-xs text-right leading-none">{{ $t('Sent By:') }}
					<u>{{ senderName(content.user) }}</u></span>
			</div>
			<div class="flex items-center justify-between space-x-4"
				:class="props.type === 'outbound' && content.user ? '' : 'mt-2'">
				<p class="text-gray-500 text-xs text-right leading-none">
					{{ content.created_at }}
				</p>
				<span class="relative group cursor-pointer"
					:class="status === 'read' ? 'text-blue-500' : 'text-gray-500'">
					<!-- Tooltip text -->
					<div
						class="absolute capitalize hidden group-hover:block bg-white text-gray-600 text-xs rounded-sm py-1 px-2 bottom-full mb-1 whitespace-no-wrap">
						{{ status }}
					</div>
					<svg v-if="status === 'sent'" xmlns="http://www.w3.org/2000/svg" width="16"
						height="16" viewBox="0 0 16 16">
						<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
							stroke-width="1.5" d="m2.75 8.75l3.5 3.5l7-7.5" />
					</svg>
					<svg v-if="status === 'delivered' || status === 'read'"
						xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 16 16">
						<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
							stroke-width="1.5" d="m1.75 9.75l2.5 2.5m3.5-4l2.5-2.5m-4.5 4l2.5 2.5l6-6.5" />
					</svg>
					<svg @click="isModalOpen = true" v-if="status === 'failed'" class="text-red-600"
						xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16">
						<g fill="currentColor">
							<path
								d="M2 2a2 2 0 0 0-2 2v8.01A2 2 0 0 0 2 14h5.5a.5.5 0 0 0 0-1H2a1 1 0 0 1-.966-.741l5.64-3.471L8 9.583l7-4.2V8.5a.5.5 0 0 0 1 0V4a2 2 0 0 0-2-2zm3.708 6.208L1 11.105V5.383zM1 4.217V4a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v.217l-7 4.2z" />
							<path
								d="M12.5 16a3.5 3.5 0 1 0 0-7a3.5 3.5 0 0 0 0 7m.5-5v1.5a.5.5 0 0 1-1 0V11a.5.5 0 0 1 1 0m0 3a.5.5 0 1 1-1 0a.5.5 0 0 1 1 0" />
						</g>
					</svg>
					<span v-if="status === 'retrying'" class="text-amber-600 text-xs" :title="$t('Retrying with compatible format')">↻</span>
				</span>
			</div>
		</div>
	</div>
	<Modal :label="$t('Message status: ') + status" :isOpen="isModalOpen" :closeBtn="true"
		@close="isModalOpen = false">
		<div>
			<div v-if="status === 'retrying'" class="bg-amber-50 rounded-md p-3 text-sm mt-4 text-amber-800">
				{{ $t('WhatsApp rejected the video format. Retrying with a compatible version...') }}
			</div>
			<div v-if="failureReason" class="bg-red-50 border border-red-200 rounded-md p-3 text-sm mt-4 text-red-800">
				<p class="font-medium">
					{{ failureReason.translatable ? $t(failureReason.explanation) : failureReason.explanation }}
				</p>
			</div>
			<div v-if="errors.length" class="bg-red-100 rounded-md p-3 text-sm mt-4">
				<p class="mb-2 text-xs text-slate-500">{{ $t('Technical details') }}</p>
				<div v-for="(error, index) in errors" :key="index">
					<div class="flex">
						<p class="truncate">{{ $t('Chat ID:') }} {{ JSON.parse(content.logs[0].metadata).id }}</p>
						<button @click="copyItem(JSON.parse(content.logs[0].metadata).id)"
							class="text-gray-600 hover:text-black transition">
							<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24">
								<g fill="none" stroke="currentColor" stroke-width="1.5">
									<path
										d="M6 11c0-2.828 0-4.243.879-5.121C7.757 5 9.172 5 12 5h3c2.828 0 4.243 0 5.121.879C21 6.757 21 8.172 21 11v5c0 2.828 0 4.243-.879 5.121C19.243 22 17.828 22 15 22h-3c-2.828 0-4.243 0-5.121-.879C6 20.243 6 18.828 6 16z" />
									<path
										d="M6 19a3 3 0 0 1-3-3v-6c0-3.771 0-5.657 1.172-6.828C5.343 2 7.229 2 11 2h4a3 3 0 0 1 3 3" />
								</g>
							</svg>
						</button>
					</div>
					<p>{{ $t('Error Code:') }} {{ error.code }}</p>
					<p>{{ $t('Title:') }} {{ error.title }}</p>
					<p>{{ $t('Message:') }} {{ error.message }}</p>
					<p>{{ $t('Error Details:') }} {{ error.error_data.details }}</p>
				</div>
			</div>
			<div class="mt-4 flex w-full">
				<button type="button" @click.self="isModalOpen = false"
					class="w-full justify-center rounded-md border border-transparent bg-slate-50 px-4 py-2 text-sm text-slate-500 hover:bg-slate-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2">
					{{ $t('Cancel') }}
				</button>
			</div>
		</div>
	</Modal>
	<ImageLightbox :isOpen="lightboxOpen" :src="lightboxSrc" @close="lightboxOpen = false" />
</template>

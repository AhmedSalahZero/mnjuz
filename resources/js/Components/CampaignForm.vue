<script setup>
import axios from "axios"
import ChannelIcon from '@/Components/ChannelIcon.vue'
import ChannelMessagePreview from '@/Components/ChannelMessagePreview.vue'
import EmailPreview from '@/Components/EmailBuilder/EmailPreview.vue'
import {
	acceptsMedia,
	fileProblem,
	findSavedTemplate,
	initialCampaignChannel,
	isSelectableChannel,
	mediaAccept,
	messageLimit,
	savedTemplateOptions,
} from '@/Composables/campaignChannels.js'
import FormInput from '@/Components/FormInput.vue'
import FormSelect from '@/Components/FormSelect.vue'
import WhatsappTemplate from '@/Components/WhatsappTemplate.vue'
import CarouselCardsParameters from '@/Components/CarouselCardsParameters.vue'
import CampaignContactPicker from '@/Components/CampaignContactPicker.vue'
import CampaignLumoraAudience from '@/Components/CampaignLumoraAudience.vue'
import { AUDIENCE_LUMORA, emptyFilters, lumoraRequestFields } from '@/Composables/lumoraAudience.js'
import { AUDIENCE_CONTACTS, AUDIENCE_GROUP, audienceRequestFields, groupOptions } from '@/Composables/campaignRecipients.js'
import CarouselCardsStrip from '@/Components/Template/CarouselCardsStrip.vue'
import { chosenHeaderPreviewSource } from '@/Composables/templateMediaPreview'
import { withContactFields } from '@/Composables/templateDynamicFields.js'
import {
	buildCarouselCardParameters,
	carouselPreviewCards,
	carouselRequestPayload,
	extractCarousel,
} from '@/Composables/carouselTemplate.js'
import {
	buildHeaderParameters,
	headerMediaLabel,
	isHistoryItemSelected,
	isTemplateMediaSelected,
	selectTemplateMedia,
} from '@/Composables/campaignHeaderParameters'
import { ref, computed, onMounted, watch } from 'vue'
import { Link, useForm } from "@inertiajs/vue3"
import 'vue3-toastify/dist/index.css'
import { useTrans } from '@/Composables/useTrans'
import { isLocationButton, locationButtonIndex } from '@/Composables/templateLocationButton.js'

const trans = useTrans()

const props = defineProps({
	templates: Object,
	contactGroups: Object,
	settings: Array,
	// القنوات المربوطة وقيود كل منها — يأتيان من الخادم لا من افتراض هنا.
	connectedChannels: {
		type: Array,
		default: () => [],
	},
	channelCapabilities: {
		type: Object,
		default: () => ({}),
	},
	// منتقي الحملة (CampaignChannels::options): القنوات الأربع بحالة ربطها
	// وما تقبله رسالتها. صفحتا المحادثة والإعدادات لا تُرسلانه.
	campaignChannels: {
		type: Array,
		default: () => [],
	},
	// القوالب المحفوظة لكل قناة بلا موافقة: {telegram: [...], email: [...]}.
	channelTemplates: {
		type: Object,
		default: () => ({}),
	},
	// معاينة قالب البريد المصمَّم: {organization_name} باسم المنشأة.
	organizationName: {
		type: String,
		default: '',
	},
	// أقصى عدد في «جهات اتصال محددة» (config campaigns.max_selected_contacts).
	// «عملاء لامورا»: null حين لا تُتاح للمنشأة.
	lumoraAudience: {
		type: Object,
		default: null,
	},
	maxSelectedContacts: {
		type: Number,
		default: 5000,
	},
	// حقول جهة الاتصال المخصّصة (TemplateDynamicFields::customFields):
	// [{id: 'field:<اسم الحقل>', label}] تُلحق بقائمة «ديناميكي».
	contactFieldOptions: {
		type: Array,
		default: () => [],
	},
	contact: {
		type: String,
		default: null
	},
	displayTitle: {
		type: Boolean,
		default: false
	},
	displayCancelBtn: {
		type: Boolean,
		default: true
	},
	isCampaignFlow: {
		type: Boolean,
		default: true
	},
	sendText: {
		type: String,
		default: 'Save'
	},
	// When false, the internal submit button and submit logic are disabled.
	submitEnabled: {
		type: Boolean,
		default: true
	},
	// Optional external selected template UUID (e.g. from settings page).
	initialTemplate: {
		type: String,
		default: null
	},
	// Hide the internal template selector when it's controlled externally.
	showTemplateSelector: {
		type: Boolean,
		default: true
	},
	// Optional pre-filled parameters (header/body/buttons) for a given template.
	initialParameters: {
		type: Object,
		default: null,
	},
})
const isLoading = ref(false)
const mediaHistory = ref([])
// رابط ملف القالب الجاهز للإرسال، أو null. لا يُملأ في صفحة الإعدادات
// (submitEnabled = false): هناك تُحفظ المعاملات ولا يُرسَل القالب.
const templateMediaUrl = ref(null)

/**
 * رابط المعاينة المؤقّت لآخر ملف رفعه العميل.
 *
 * نُبطله قبل إنشاء غيره كي لا تتراكم الملفات في ذاكرة المتصفّح.
 */
let objectUrl = null

const releaseObjectUrl = () => {
	if (objectUrl) {
		URL.revokeObjectURL(objectUrl)
		objectUrl = null
	}
}

/**
 * رابط الوسائط الذي ترسمه المعاينة — و'' حين لا يوجد ما يُعرض.
 *
 * كان WhatsappTemplate يُستدعى بلا placeholder فيبقى على قيمته الافتراضية
 * true، فترسم المعاينة العنصر النائب مهما اختار العميل. فلا شيء يتغيّر
 * أمامه حين ينجح اختياره — وهذا وحده ما جعل ميزة «الملفات المستخدمة
 * سابقاً» تبدو معطّلة.
 *
 * ونقتصر على ما سيُرسَل: رفعٌ أو ملف سابق أو ملف القالب (template). وحين لا
 * شيء مختار لا نعرض مثال القالب، فهو يوهم بأن الترويسة جاهزة.
 */
const headerPreview = computed(() => chosenHeaderPreviewSource(form.header))
const isHistoryLoading = ref(false)
// المجموعات وحدها: «كل جهات الاتصال» أُزيل من النموذج (الخادم ما زال
// يقبل all للصفحات المفتوحة قبل النشر ولتطبيق الجوال القديم).
const contactGroupOptions = ref([])
// «إرسال إلى» والمختارون خارج useForm: النموذج نفسه يرسل قالب المحادثة،
// فلا يُضاف إلى طلبها شيء. ويُرسَلان مع الحملة وحدها (transform).
const audience = ref(AUDIENCE_GROUP)
const selectedContacts = ref([])
const lumoraFilters = ref(emptyFilters())
const audienceOptions = computed(() => [
	{ value: AUDIENCE_GROUP, label: trans('Send to a group') },
	{ value: AUDIENCE_CONTACTS, label: trans('Send to specific contacts') },
	// أرقام لامورا تُرسل لها حملة واتساب وحدها.
	...(props.lumoraAudience && (form.channel ?? 'whatsapp') === 'whatsapp' ? [{ value: AUDIENCE_LUMORA, label: trans('Lumora customers') }] : []),
])
const templateOptions = ref([])
const config = ref(props.settings?.metadata)
const settings = ref(config.value ? JSON.parse(config.value) : null)

const variableOptions = ref([
	{ value: 'static', label: trans('Static') },
	{ value: 'dynamic', label: trans('Dynamic') }
])

// value هو ما يُحفظ في الحملة فلا يتغيّر. المفاتيح نفسها في dynamic_fields لتطبيق الجوال.
const dynamicOptions = ref([
	{ value: 'first name', label: trans('Contact first name') },
	{ value: 'last name', label: trans('Contact last name') },
	{ value: 'name', label: trans('Contact full name') },
	{ value: 'phone', label: trans('Contact phone') },
	{ value: 'email', label: trans('Contact email') },
])
// ما تعرضه قوائم «ديناميكي»: الأساسية ثم حقول المنشأة.
const dynamicFieldOptions = computed(() => withContactFields(dynamicOptions.value, props.contactFieldOptions))

const form = useForm({
	name: null,
	channel: 'whatsapp',
	template: null,
	message_text: '',
	message_media: null,
	// البريد: موضوع الرسالة. والقالب المحفوظ (تيليجرام والبريد) بدل الكتابة.
	subject: '',
	channel_template: '',
	contacts: null,
	time: null,
	skip_schedule: false,
	'header': {
		'format': null,
		'text': null,
		'parameters': []
	},
	'body': {
		'text': null,
		'parameters': []
	},
	'footer': {
		'text': null,
	},
	'buttons': [],
})

/**
 * قالب carousel: تعريفه وحالة بطاقاته خارج useForm، فحمولة القالب العادي
 * لا تتغيّر. ولا يظهر إلا حيث يُرسَل فعلاً (submitEnabled) — صفحة الإعدادات
 * تعرض القوالب للاختيار فقط.
 */
const carouselDefinition = ref(null)
const carouselState = ref(null)
// والقالب لواتساب وحدها: من غيّر القناة بعد اختيار carousel لا تُرسَل بطاقاته.
const isCarousel = computed(() => Boolean(carouselState.value) && props.submitEnabled && (form.channel ?? 'whatsapp') === 'whatsapp')
const carouselCards = computed(() => carouselPreviewCards(carouselDefinition.value, carouselState.value))

const resetCarousel = () => {
	carouselDefinition.value = null
	carouselState.value = null
}

/* ───────────────────────── القنوات ───────────────────────── */

const CHANNEL_LABELS = {
	whatsapp: 'WhatsApp',
	telegram: 'Telegram',
	messenger: 'Messenger',
	instagram: 'Instagram',
	tiktok: 'TikTok',
	email: 'Email',
	sms: 'SMS',
}

const channelLabel = (channel) => CHANNEL_LABELS[channel] || channel

/**
 * القنوات المتاحة للحملة.
 *
 * واتساب تُحسب من settings.whatsapp كما كان — مصدرها القديم لم يتغيّر —
 * والبقيّة من connectedChannels التي يُرسلها الخادم.
 *
 * settings هنا هو الـ metadata المُحلَّل لا props.settings: الأخير صفّ
 * المنشأة كما هو و metadata فيه نصّ JSON، فـ props.settings.whatsapp دائماً
 * undefined — وصفحتا المحادثة والإعدادات لا تُرسلان connectedChannels.
 */
const availableChannels = computed(() => {
	const fromServer = props.connectedChannels || []
	const list = fromServer.length ? [...fromServer] : []

	if (settings.value?.whatsapp && !list.includes('whatsapp')) {
		list.unshift('whatsapp')
	}

	return list
})

// منتقي الحملة الجديد (القنوات الأربع) — في نموذج الحملة وحده. صفحتا
// المحادثة والإعدادات تبقيان على ما كانتا عليه تماماً.
const usesCampaignPicker = computed(() => props.isCampaignFlow && (props.campaignChannels || []).length > 0)

const pickerOption = computed(() => (props.campaignChannels || []).find((o) => o.value === form.channel) || null)
const channelRules = computed(() => pickerOption.value?.rules || {})
const canSendOnChannel = computed(() => !usesCampaignPicker.value || isSelectableChannel(pickerOption.value))

// مع المنتقي يظهر النموذج دائماً: القنوات غير المربوطة معطّلة وفيها رابط ربطها.
const hasAnyChannel = computed(() => usesCampaignPicker.value || availableChannels.value.length > 0)

const isWhatsappCampaign = computed(() => form.channel === 'whatsapp')
const isEmailCampaign = computed(() => form.channel === 'email')

const activeCapabilities = computed(() => props.channelCapabilities?.[form.channel] || {})

// القوالب المحفوظة للقناة المختارة، والقالب المختار منها.
const savedTemplates = computed(() => savedTemplateOptions(props.channelTemplates, form.channel))
const chosenSavedTemplate = computed(() => findSavedTemplate(props.channelTemplates, form.channel, form.channel_template))
const emailDesign = computed(() => (isEmailCampaign.value && chosenSavedTemplate.value?.design?.blocks?.length
	? chosenSavedTemplate.value.design
	: null))

const textLimit = computed(() => messageLimit(channelRules.value, Boolean(form.message_media)))
const fileError = ref(null)

const onMessageMedia = (event) => {
	const file = event.target.files?.[0] || null
	const problem = fileProblem(channelRules.value, file)

	fileError.value = problem ? trans(problem.key).replace('{limit}', problem.params?.limit ?? '') : null
	form.message_media = problem ? null : file

	if (problem) event.target.value = ''
}

// ما تعرضه المعاينة لقناة غير واتساب: القالب المختار أو ما يُكتب الآن.
const channelPreview = computed(() => {
	const template = chosenSavedTemplate.value

	return {
		subject: template ? (template.subject || '') : form.subject,
		text: template ? template.body : form.message_text,
		media: template ? (template.media || null) : null,
	}
})

// القناة الافتراضية: واتساب إن كانت مربوطة، وإلّا أول قناة متاحة — فلا
// يفتح النموذج على قناة لا يملكها المستخدم.
watch(availableChannels, (channels) => {
	if (usesCampaignPicker.value) {
		return
	}
	if (channels.length && !channels.includes(form.channel)) {
		form.channel = channels[0]
	}
}, { immediate: true })

watch(() => props.campaignChannels, (options) => {
	if (usesCampaignPicker.value) {
		form.channel = initialCampaignChannel(options)
	}
}, { immediate: true })

// لكل قناة شكل رسالتها: تبديل القناة يبدأ الرسالة من جديد. والمختارون كذلك
// — جهة واتساب لا تصلها حملة تيليجرام — ولو بُدّلت القناة والمنتقي مخفيّ.
watch(() => form.channel, (channel) => {
	selectedContacts.value = []
	// «عملاء لامورا» لحملة واتساب وحدها.
	if (audience.value === AUDIENCE_LUMORA && (channel ?? 'whatsapp') !== 'whatsapp') {
		audience.value = AUDIENCE_GROUP
	}
	form.message_text = ''
	form.subject = ''
	form.message_media = null
	form.channel_template = ''
	fileError.value = null
})

const chooseChannel = (option) => {
	if (isSelectableChannel(option)) {
		form.channel = option.value
	}
}

const loadTemplate = async () => {
	try {
		const response = await axios.get('/templates/' + form.template)
		if (response) {
			const metadata = JSON.parse(response.data.metadata)
			form.header.format = extractComponent(metadata, 'HEADER', 'format')

			form.header.text = extractComponent(metadata, 'HEADER', 'text')

			// قالبٌ بلا example كان يُنتج قائمة فارغة، فلا يظهر زرّ اختيار
			// الوسائط ولا يعترض التحقّق — وتخرج الحملة بفيديو القالب القديم.
			releaseObjectUrl()
			templateMediaUrl.value = props.submitEnabled ? (response.data.template_media_url ?? null) : null
			form.header.parameters = buildHeaderParameters(
				form.header.format,
				extractComponent(metadata, 'HEADER', 'example'),
				templateMediaUrl.value,
			)


			form.body.text = extractComponent(metadata, 'BODY', 'text')
			const bodyExamples = extractComponent(metadata, 'BODY', 'example')
			if (bodyExamples) {
				form.body.parameters = bodyExamples.body_text[0].map(item => ({
					type: 'text',
					selection: 'static',
					value: item,
				}))
			} else {
				form.body.parameters = []
			}

			form.footer.text = extractComponent(metadata, 'FOOTER', 'text')

			const buttons = extractComponent(metadata, 'BUTTONS', 'buttons')
			// زرّ «طلب الموقع»: الـ payload يضعه الخادم عند الإرسال، فلا يُطلب.
			const locationIndex = locationButtonIndex(buttons, response.data.location_request)
			if (buttons) {
				form.buttons = buttons.map((item, buttonIndex) => buttonIndex === locationIndex
					? { type: item.type, text: item.text, value: null, parameters: [], location_request: true }
					: {
					type: item.type,
					text: item.text,
					value: item[item.type.toLowerCase()] ?? null,
					parameters: (item.type === 'QUICK_REPLY')
						? [{ type: 'static', value: null }]
						: (item.example
							? item.example.map(param => ({ type: 'static', value: param }))
							: []
						),
				})
			} else {
				form.buttons = []
			}

			// If we have saved parameters for this exact template, override defaults
			if (props.initialParameters && props.initialParameters.template === form.template) {
				if (props.initialParameters.header?.parameters) {
					form.header.parameters = JSON.parse(JSON.stringify(props.initialParameters.header.parameters))
				}
				if (props.initialParameters.body?.parameters) {
					form.body.parameters = JSON.parse(JSON.stringify(props.initialParameters.body.parameters))
				}
				if (Array.isArray(props.initialParameters.buttons)) {
					form.buttons = JSON.parse(JSON.stringify(props.initialParameters.buttons))
				}
			}

			// Emit the current parameters so parents (e.g. settings page) can persist them
			emit('update:parameters', {
				template: form.template,
				header: { parameters: form.header.parameters },
				body: { parameters: form.body.parameters },
				buttons: form.buttons,
			})

			resetCarousel()
			const carousel = props.submitEnabled ? extractCarousel(metadata) : null
			if (carousel) {
				// قوالب المزامنة بأحرف صغيرة لا يلتقطها extractComponent، فالمتن
				// يُقرأ من التعريف نفسه.
				form.body.text = carousel.body.text
				form.body.parameters = Array.from({ length: carousel.body.variables }, (_, k) => ({
					type: 'text',
					selection: 'static',
					value: carousel.body.examples[k] ?? '',
				}))
				carouselDefinition.value = carousel
				carouselState.value = buildCarouselCardParameters(carousel, response.data.carousel_media)
			}

			await loadMediaHistory()

		}
	} catch (error) {
		//console.error('Error fetching data:', error);
	}
}

const loadMediaHistory = async () => {
	const mediaType = form.header.parameters[0]?.type
	if (!mediaType || !['IMAGE', 'DOCUMENT', 'VIDEO'].includes(mediaType)) {
		mediaHistory.value = []
		return
	}

	isHistoryLoading.value = true
	try {
		const response = await axios.get('/campaigns/media-history', {
			params: { type: mediaType },
		})
		mediaHistory.value = response.data?.data ?? []
	} catch (error) {
		mediaHistory.value = []
	} finally {
		isHistoryLoading.value = false
	}
}

/**
 * اختيار ملف سبق استخدامه.
 *
 * نرسل uuid لا المسار: الخادم كان يبحث بمطابقة نصّية كاملة على الرابط،
 * فأيّ اختلاف حرف — ترميز، مسافة، تغيّر شكل رابط S3 — يُنتج «الملف لم يعد
 * متاحاً» على ملفٍ موجود. والـuuid معرّف ثابت وصلنا مع القائمة أصلاً.
 * url يبقى المسار لأنه ما تعرضه المعاينة.
 */
const selectHistoryItem = (item, index = 0) => {
	const parameter = form.header.parameters[index]

	if (!parameter) {
		return
	}

	releaseObjectUrl()
	parameter.selection = 'history'
	parameter.value = item.uuid
	parameter.url = item.path
}

const chooseTemplateMedia = (index = 0) => {
	const parameter = form.header.parameters[index]

	if (!parameter) {
		return
	}

	releaseObjectUrl()
	selectTemplateMedia(parameter, templateMediaUrl.value)
}

const isSelectedHistoryItem = (index, item) => isHistoryItemSelected(form.header.parameters[index], item)

const deleteHistoryItem = async (item) => {
	if (!window.confirm(trans('Remove this file from history?'))) {
		return
	}

	try {
		await axios.delete(`/campaigns/media-history/${item.uuid}`)

		// الملف المحذوف قد يكون هو المختار — نعود عنه إلى ملف القالب إن وُجد.
		form.header.parameters.forEach((parameter) => {
			if (isHistoryItemSelected(parameter, item)) {
				selectTemplateMedia(parameter, templateMediaUrl.value)
			}
		})
		await loadMediaHistory()
	} catch (error) {
		// رسالة الخادم أوّلاً: «Not found» تعني قائمة قديمة أو ضغطة مكرّرة،
		// والرسالة العامة وحدها كانت تُخفي ذلك عن العميل وعنّا معاً.
		alert(
			error?.response?.data?.message
			|| trans('Something went wrong. Refresh the page and try again')
		)
		await loadMediaHistory()
	}
}

const selectedMediaLabel = (index) => {
	const parameter = form.header.parameters[index]

	if (isTemplateMediaSelected(parameter)) {
		return trans('Template file')
	}

	// القيمة صارت uuid، وعرضه على العميل بلا معنى — نعود لاسم الملف.
	return headerMediaLabel(parameter, mediaHistory.value)
		?? (parameter?.selection === 'history' ? trans('Previously used file') : null)
}

const handleFileUpload = (event, index = 0) => {
	const parameter = form.header.parameters[index]

	if (!parameter) {
		return
	}

	const fileSizeLimit = getFileSizeLimit(parameter.type)
	const file = event.target.files[0]

	if (!file) {
		return
	}

	if (file.size > fileSizeLimit) {
		// Handle file size exceeding the limit
		alert(trans('file size exceeds the limit. Max allowed size:') + ' ' + fileSizeLimit + 'b')
		// Clear the file input
		event.target.value = null

		return
	}

	// createObjectURL لا FileReader: قراءة فيديو بحجم 16MB إلى data URL
	// تستغرق ثوانيَ تبقى المعاينة فيها على الملف السابق، ثم يُرسَل ذلك النصّ
	// الضخم مع النموذج بلا فائدة. الرابط هنا يجهز في الحال.
	releaseObjectUrl()
	objectUrl = URL.createObjectURL(file)

	parameter.selection = 'upload'
	parameter.value = file
	parameter.url = objectUrl

	// المتصفح لا يطلق change إذا اختير الملف نفسه الموجود في الحقل.
	// نفرّغ الحقل حتى يعمل اختيار الملف نفسه مرة ثانية بعد ملف آخر.
	event.target.value = ''
}

const getFileAcceptAttribute = (fileType) => {
	switch (fileType) {
		case 'IMAGE':
			return '.png, .jpg, .jpeg'
		case 'DOCUMENT':
			return '.pdf, .txt, .ppt, .doc, .xls, .docx, .pptx, .xlsx'
		case 'VIDEO':
			return '.mp4'
		default:
			return ''
	}
}

const getFileSizeLimit = (fileType) => {
	switch (fileType) {
		case 'IMAGE':
			return 5 * 1024 * 1024 // 5MB
		case 'DOCUMENT':
			return 100 * 1024 * 1024 // 100MB
		case 'VIDEO':
			return 16 * 1024 * 1024 // 16MB
		default:
			return Infinity
	}
}

const extractComponent = (data, type, customProperty) => {
	const component = data.components.find(
		(c) => c.type === type
	)

	return component ? component[customProperty] : null
}

const transformOptions = (options) => {
	return options.map((option) => {
		// Full template object as used in chat (uuid, name, language)
		if (option.uuid) {
			return {
				value: option.uuid,
				label: option.language ? option.name + ' [' + option.language + ']' : option.name,
			}
		}

		// Generic value/label pair as used in settings page
		if (option.value !== undefined && option.label !== undefined) {
			return {
				value: option.value,
				label: option.label,
			}
		}

		// Fallback to something sensible
		return {
			value: option.value ?? option.uuid ?? option.name,
			label: option.label ?? option.name ?? '',
		}
	})
}

// «إرسال إلى» يُضاف إلى طلب الحملة وحده؛ نموذج المحادثة يمرّ كما هو.
const withAudience = (data) => {
	if (!props.isCampaignFlow) return data
	return audience.value === AUDIENCE_LUMORA
		? { ...data, ...lumoraRequestFields(lumoraFilters.value) }
		: { ...data, ...audienceRequestFields(audience.value, form.contacts, selectedContacts.value) }
}

const submitForm = () => {
	isLoading.value = true
	// البطاقات تُضاف إلى الطلب وقت الإرسال فقط، وللقالب العادي يمرّ كما هو.
	form.transform((data) => withAudience(isCarousel.value
		? { ...data, carousel: carouselRequestPayload(carouselState.value) }
		: data))
	form.post(props.isCampaignFlow ? '/campaigns' : '/chat/' + props.contact + '/send/template', {
		onFinish: () => {
			isLoading.value = false
			// الأخطاء (البطاقات، ملف القالب) تظهر في النموذج نفسه؛ إغلاقه كان سيُخفيها.
			if (!props.isCampaignFlow && Object.keys(form.errors).length === 0) {
				emit('viewTemplate', false)
			}
		},
	})
}

const emit = defineEmits(['viewTemplate', 'update:parameters'])

const viewTemplate = () => {
	emit('viewTemplate', false)
}

const handleSubmit = () => {
	if (!props.submitEnabled) {
		return
	}
	submitForm()
}

onMounted(() => {
	templateOptions.value = transformOptions(props.templates)
	contactGroupOptions.value = groupOptions(props.contactGroups)

	// If an external initial template is provided (e.g. auth template in settings),
	// keep the internal form.template in sync and load its structure.
	if (props.initialTemplate) {
		form.template = props.initialTemplate
		loadTemplate()
	}
})

watch(
	() => props.initialTemplate,
	(newValue, oldValue) => {
		if (newValue === oldValue) return

		// Update the selected template when controlled from outside
		form.template = newValue

		if (newValue) {
			loadTemplate()
		} else {
			// Clear template-related fields when no template is selected
			form.header.format = null
			form.header.text = null
			form.header.parameters = []
			form.body.text = null
			form.body.parameters = []
			form.footer.text = null
			form.buttons = []
			resetCarousel()
		}
	},
)

// Whenever parameters or template change, notify parent with the latest snapshot.
watch(
	() => ({
		template: form.template,
		header: { parameters: form.header.parameters },
		body: { parameters: form.body.parameters },
		buttons: form.buttons,
	}),
	(value) => {
		emit('update:parameters', value)
	},
	{ deep: true },
)
</script>
<template>
	<div :class="'md:flex md:flex-grow-1'">
		<div v-if="!hasAnyChannel" class="md:w-[50%] p-4 md:p-8 overflow-y-auto h-[90vh]">
			<div class="bg-slate-50 border border-primary shadow rounded-md p-4 py-8">
				<div class="flex justify-center mb-4">
					<svg xmlns="http://www.w3.org/2000/svg" width="72" height="72" viewBox="0 0 48 48">
						<path fill="black"
							d="M43.634 4.366a1.25 1.25 0 0 1 0 1.768l-4.913 4.913a9.253 9.253 0 0 1-.744 12.244l-3.343 3.343a1.25 1.25 0 0 1-1.768 0l-11.5-11.5a1.25 1.25 0 0 1 0-1.768l3.343-3.343a9.25 9.25 0 0 1 12.244-.743l4.913-4.914a1.25 1.25 0 0 1 1.768 0m-7.611 7.425a6.75 6.75 0 0 0-9.546 0l-2.46 2.459l9.733 9.732l2.46-2.459a6.75 6.75 0 0 0 0-9.546zM9.28 36.953l-4.914 4.913a1.25 1.25 0 0 0 1.768 1.768l4.913-4.913a9.253 9.253 0 0 0 12.244-.744l3.343-3.343a1.25 1.25 0 0 0 0-1.768L25.268 31.5l3.366-3.366a1.25 1.25 0 0 0-1.768-1.768L23.5 29.732L18.268 24.5l3.366-3.366a1.25 1.25 0 0 0-1.768-1.768L16.5 22.732l-1.366-1.366a1.25 1.25 0 0 0-1.768 0l-3.343 3.343a9.25 9.25 0 0 0-.743 12.244m2.51-10.476l2.46-2.46l9.732 9.733l-2.459 2.46a6.75 6.75 0 0 1-9.546 0l-.186-.187a6.75 6.75 0 0 1 0-9.546" />
					</svg>
				</div>
				<h3 class="text-center text-lg font-medium mb-4">{{ $t('Connect your whatsapp account') }}</h3>
				<h4 class="text-center mb-4">
					{{ $t('You need to connect your WhatsApp account first before you can send out campaigns.') }}
				</h4>
				<div class="flex justify-center">
					<Link href="/settings/whatsapp"
						class="rounded-md px-3 py-2 text-sm hover:shadow-md text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 bg-primary"
						:disabled="isLoading">
						<span v-if="!isLoading">{{ $t('Connect Whatsapp account') }}</span>
					</Link>
				</div>
			</div>
		</div>
		<form v-else @submit.prevent="handleSubmit" class="overflow-y-auto md:w-[50%]"
			:class="isCampaignFlow ? 'p-4 md:p-8 h-[90vh]' : ' h-full'">
			<div v-if="displayTitle"
				class="m-1 rounded px-3 pt-3 pb-3 bg-slate-100 flex items-center justify-between mb-4">
				<h3 class="text-[15px]">{{ $t('Send Template Message') }}</h3>
				<button @click="viewTemplate()"
					class="text-sm md:inline-flex hidden justify-center rounded-md border border-transparent bg-red-800 px-4 py-1 text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2">Cancel</button>
			</div>
			<div class="grid gap-x-6 gap-y-4 mb-8" :class="isCampaignFlow ? 'sm:grid-cols-6' : 'p-3 md:p-3'">
				<FormInput v-if="isCampaignFlow" v-model="form.name" :name="$t('Campaign name')" :type="'text'"
					:error="form.errors.name" :required="true" :class="'sm:col-span-6'" />
				<!--
					منتقي القناة: لا يظهر مع قناة واحدة — خيارٌ واحد يشغل
					مساحة ولا يُقرّر شيئاً.
				-->
				<!-- منتقي الحملة: القنوات الأربع، اختيار واحد. -->
				<div v-if="usesCampaignPicker" class="sm:col-span-6">
					<label class="block text-sm mb-2">{{ $t('Channel') }}</label>
					<div class="grid grid-cols-2 md:grid-cols-4 gap-2" role="radiogroup">
						<div v-for="option in campaignChannels" :key="option.value"
							class="rounded-lg border px-3 py-2 text-sm transition-colors"
							:class="form.channel === option.value
								? 'bg-slate-800 text-white border-slate-800'
								: (isSelectableChannel(option) ? 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50 cursor-pointer' : 'bg-slate-50 text-slate-400 border-slate-200')"
							role="radio" :aria-checked="form.channel === option.value"
							:aria-disabled="!isSelectableChannel(option)"
							:tabindex="isSelectableChannel(option) ? 0 : -1"
							@click="chooseChannel(option)" @keydown.enter.prevent="chooseChannel(option)"
							@keydown.space.prevent="chooseChannel(option)">
							<div class="flex items-center gap-2">
								<ChannelIcon :channel="option.value" :size="18" :filled="form.channel === option.value" />
								<span>{{ option.label }}</span>
							</div>
							<div v-if="option.coming_soon" class="text-[11px] mt-1">{{ $t('Coming soon') }}</div>
							<!-- الحالة والرابط عنصران متجاوران بلا مسافة نصّية: gap وفاصلٌ ظاهر
							     يمنعان أن يُقرآ كلمةً واحدة («غير متصلربط»). -->
							<div v-else-if="option.available === false" class="text-[11px] mt-1 flex flex-wrap items-center gap-x-1">
								<span>{{ $t('Not in your plan') }}</span>
								<!-- رابط الربط للمدير وحده، وكذلك الترقية. -->
								<template v-if="option.connect_url">
									<span aria-hidden="true">·</span>
									<Link href="/subscription" class="underline" @click.stop>
										{{ $t('Upgrade plan') }}
									</Link>
								</template>
							</div>
							<div v-else-if="!option.connected" class="text-[11px] mt-1 flex flex-wrap items-center gap-x-1">
								<span>{{ $t('Not connected') }}</span>
								<template v-if="option.connect_url">
									<span aria-hidden="true">·</span>
									<Link :href="option.connect_url" class="underline" @click.stop>
										{{ $t('Connect') }}
									</Link>
								</template>
							</div>
						</div>
					</div>
					<p v-if="form.errors.channel" class="text-xs text-red-600 mt-1">{{ form.errors.channel }}</p>
				</div>

				<div v-if="!usesCampaignPicker && isCampaignFlow && availableChannels.length > 1" class="sm:col-span-6">
					<label class="block text-sm mb-2">{{ $t('Channel') }}</label>
					<div class="flex gap-1.5 flex-wrap">
						<button v-for="channel in availableChannels" :key="channel" type="button"
							class="flex items-center gap-2 px-3 py-2 rounded-lg border text-sm transition-colors"
							:class="form.channel === channel
								? 'bg-slate-800 text-white border-slate-800'
								: 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'"
							@click="form.channel = channel">
							<ChannelIcon :channel="channel" :size="18" :filled="form.channel === channel" />
							<span>{{ channelLabel(channel) }}</span>
						</button>
					</div>
					<p v-if="activeCapabilities.window_hours" class="text-xs text-slate-500 mt-2">
						{{ $t('Only contacts who messaged you in the last {hours} hours will receive this campaign.', { hours: activeCapabilities.window_hours }) }}
					</p>
				</div>

				<!-- القالب لواتساب وحدها -->
				<FormSelect v-if="showTemplateSelector && isWhatsappCampaign" v-model="form.template"
					@update:modelValue="loadTemplate"
					:options="templateOptions" :required="true" :error="form.errors.template" :name="$t('Template')"
					:class="'sm:col-span-3'" :placeholder="$t('Select template')" />

				<!-- الرسالة لبقيّة القنوات: قالب محفوظ أو تُكتب هنا -->
				<div v-if="isCampaignFlow && !isWhatsappCampaign" class="sm:col-span-6 space-y-3">
					<div v-if="usesCampaignPicker">
						<label class="block text-sm mb-2">{{ $t('Saved template') }}</label>
						<select v-model="form.channel_template"
							class="w-full text-sm border border-slate-200 rounded-lg px-3 py-2 focus:outline-none focus:ring-1 focus:ring-slate-400">
							<option value="">{{ $t('Write a new message') }}</option>
							<option v-for="template in savedTemplates" :key="template.value" :value="template.value">
								{{ template.label }}
							</option>
						</select>
						<p v-if="form.errors.channel_template" class="text-xs text-red-600 mt-1">{{ form.errors.channel_template }}</p>
						<p v-if="!savedTemplates.length" class="text-xs text-slate-400 mt-1">
							{{ $t('No saved templates for this channel yet.') }}
							<Link :href="'/templates/channel/' + form.channel + '/create'" class="underline">{{ $t('Create one') }}</Link>
						</p>
					</div>

					<template v-if="!form.channel_template">
						<div v-if="isEmailCampaign">
							<label class="block text-sm mb-2">{{ $t('Subject') }}</label>
							<input v-model="form.subject" type="text" :maxlength="channelRules.subject_max || 200" dir="auto"
								class="w-full text-sm border border-slate-200 rounded-lg px-3 py-2 focus:outline-none focus:ring-1 focus:ring-slate-400" />
							<p v-if="form.errors.subject" class="text-xs text-red-600 mt-1">{{ form.errors.subject }}</p>
						</div>

						<div>
							<label class="block text-sm mb-2">{{ $t('Message') }}</label>
							<textarea v-model="form.message_text" rows="6" dir="auto" :maxlength="textLimit || undefined"
								class="w-full text-sm border border-slate-200 rounded-lg px-3 py-2 focus:outline-none focus:ring-1 focus:ring-slate-400"
								:placeholder="$t('Write the message your customers will receive…')"></textarea>
							<div class="flex justify-between gap-2">
								<p v-if="form.errors.message_text" class="text-xs text-red-600 mt-1">{{ form.errors.message_text }}</p>
								<p v-if="textLimit" class="text-xs text-slate-400 mt-1 ms-auto">
									{{ $t('{count} / {max} characters', { count: (form.message_text || '').length, max: textLimit }) }}
								</p>
							</div>
							<p class="text-xs text-slate-400 mt-1">
								{{ $t('You can use variables like {example}', { example: '{first_name}' }) }}
							</p>
						</div>

						<div v-if="!usesCampaignPicker || acceptsMedia(channelRules)">
							<label class="block text-xs text-slate-600 mb-1">{{ $t('Attachment (optional)') }}</label>
							<input type="file" :accept="mediaAccept(channelRules) || undefined" @change="onMessageMedia"
								class="text-xs" />
							<p v-if="fileError" class="text-xs text-red-600 mt-1">{{ fileError }}</p>
							<p v-if="form.errors.message_media" class="text-xs text-red-600 mt-1">{{ form.errors.message_media }}</p>
							<p v-if="form.channel === 'telegram' && channelRules.caption_max" class="text-xs text-slate-400 mt-1">
								{{ $t('With an attachment Telegram allows up to {max} characters.', { max: channelRules.caption_max }) }}
							</p>
							<p v-if="!usesCampaignPicker && !activeCapabilities.text_with_media" class="text-xs text-amber-600 mt-1">
								{{ $t('This channel sends the text as a separate message after the attachment.') }}
							</p>
						</div>
					</template>

					<p v-if="isEmailCampaign" class="text-xs text-slate-500">
						{{ $t('An unsubscribe link is added to every email automatically.') }}
					</p>
				</div>
				<!-- إرسال إلى: مجموعة، أو جهات اتصال محددة بالبحث -->
				<div v-if="isCampaignFlow" class="sm:col-span-6 space-y-3" data-test="campaign-audience">
					<label class="block text-sm">{{ $t('Send to') }}</label>
					<div class="flex flex-wrap gap-2" role="radiogroup" :aria-label="$t('Send to')">
						<label v-for="option in audienceOptions" :key="option.value"
							class="flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm transition-colors focus-within:ring-2 focus-within:ring-slate-400"
							:class="audience === option.value ? 'bg-slate-800 text-white border-slate-800' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'">
							<input v-model="audience" type="radio" name="campaign-audience" :value="option.value" class="sr-only">
							<span>{{ option.label }}</span>
						</label>
					</div>
					<p v-if="form.errors.audience" class="text-xs text-red-600">{{ form.errors.audience }}</p>

					<FormSelect v-if="audience === AUDIENCE_GROUP" v-model="form.contacts" :options="contactGroupOptions"
						:required="true" :placeholder="$t('Select group')" :error="form.errors.contacts" />

					<CampaignLumoraAudience v-else-if="audience === AUDIENCE_LUMORA" v-model="lumoraFilters" :error="form.errors.lumora_audience" />

					<CampaignContactPicker v-else v-model="selectedContacts" :channel="form.channel"
						:limit="maxSelectedContacts" :error="form.errors.contact_uuids" />
				</div>
				<FormInput v-if="isCampaignFlow && !form.skip_schedule" v-model="form.time" :name="$t('Scheduled time')"
					:type="'datetime-local'" :error="form.errors.time" :required="true" :class="'sm:col-span-6'" />
				<div v-if="isCampaignFlow" class="relative flex gap-x-3 sm:col-span-6">
					<div class="flex h-6 items-center">
						<input v-model="form.skip_schedule" id="skip-schedule" name="skip-schedule" type="checkbox"
							class="h-4 w-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-600">
					</div>
					<div class="text-sm leading-6">
						<label for="skip-schedule"
							class="font-medium text-gray-900">{{ $t('Skip scheduling & send immediately') }}</label>
					</div>
				</div>
			</div>
			<div :class="isCampaignFlow ? '' : 'px-3 md:px-3'">
				<div v-if="form.header.parameters.length > 0" class="bg-slate-100 p-3 mt-4 text-sm">
					<h2 class="flex items-center justify-between space-x-2 pb-2 border-b">
						<div class="flex items-center space-x-2">
							<span>{{ $t('Header variables') }}</span>
							<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 1024 1024">
								<path fill="currentColor"
									d="M512 64a448 448 0 1 1 0 896.064A448 448 0 0 1 512 64zm67.2 275.072c33.28 0 60.288-23.104 60.288-57.344s-27.072-57.344-60.288-57.344c-33.28 0-60.16 23.104-60.16 57.344s26.88 57.344 60.16 57.344zM590.912 699.2c0-6.848 2.368-24.64 1.024-34.752l-52.608 60.544c-10.88 11.456-24.512 19.392-30.912 17.28a12.992 12.992 0 0 1-8.256-14.72l87.68-276.992c7.168-35.136-12.544-67.2-54.336-71.296c-44.096 0-108.992 44.736-148.48 101.504c0 6.784-1.28 23.68.064 33.792l52.544-60.608c10.88-11.328 23.552-19.328 29.952-17.152a12.8 12.8 0 0 1 7.808 16.128L388.48 728.576c-10.048 32.256 8.96 63.872 55.04 71.04c67.84 0 107.904-43.648 147.456-100.416z" />
							</svg>
						</div>
						<span>
							<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24">
								<path fill="currentColor"
									d="M6.102 16.98c-1.074 0-1.648-1.264-.94-2.073l5.521-6.31a1.75 1.75 0 0 1 2.634 0l5.522 6.31c.707.809.133 2.073-.94 2.073H6.101Z" />
							</svg>
						</span>
					</h2>
					<div v-for="(item, index) in form.header.parameters" :key="index"
						class="mt-2 flex items-center space-x-4">
						<div v-if="form.header.parameters[index].type === 'text'" class="w-full">
							<FormSelect v-model="form.header.parameters[index].selection" :name="$t('Content type')"
								:options="variableOptions" :class="'sm:col-span-6'" />
						</div>
						<div v-if="form.header.parameters[index].type === 'text'" class="w-full">
							<FormInput v-if="form.header.parameters[index].selection === 'static'" :name="$t('Value')"
								:required="true" :error="form.errors['header.parameters.0.value']"
								v-model="form.header.parameters[index].value" :type="'text'" :class="'sm:col-span-6'" />
							<FormSelect v-if="form.header.parameters[index].selection === 'dynamic'" :name="$t('Value')"
								:required="true" :error="form.errors['header.parameters.' + index + '.value']" :options="dynamicFieldOptions"
								v-model="form.header.parameters[index].value"
								:class="'sm:col-span-6'" />
						</div>
						<div v-if="['IMAGE', 'DOCUMENT', 'VIDEO'].includes(form.header.parameters[index].type)"
							class="w-full mt-3">
							<div>
								<div class="flex items-center space-x-4">
									<label
										class="cursor-pointer flex justify-center px-2 py-2 w-[30%] bg-slate-200 shadow-sm rounded-lg border"
										:class="form.errors['header.parameters.0.value'] ? 'border border-red-700' : ''"
										:for="'file-upload-' + index">
										{{ $t('Upload') }}
									</label>
									<input type="file" class="sr-only"
										:accept="getFileAcceptAttribute(form.header.parameters[index].type)"
										ref="fileInput" :id="'file-upload-' + index"
										@change="(event) => handleFileUpload(event, index)" />
									<div v-if="form.header.parameters[index].value || isTemplateMediaSelected(form.header.parameters[index])"
										class="w-[20em] truncate" data-test="header-media-label">
										{{ selectedMediaLabel(index) }}
									</div>
									<span v-else data-test="header-media-label">{{ $t('No file chosen') }}</span>
								</div>
								<!-- ملف القالب: مختار من البداية، ويعود إليه من رفع غيره ثم عدل. -->
								<div v-if="templateMediaUrl" data-test="template-media"
									class="mt-3 flex items-center rounded-md border bg-white p-1.5"
									:class="isTemplateMediaSelected(form.header.parameters[index]) ? 'border-primary ring-1 ring-primary bg-primary/5' : 'border-slate-200'">
									<button type="button" class="flex flex-1 items-center gap-2 text-start min-w-0"
										@click="chooseTemplateMedia(index)">
										<img v-if="form.header.parameters[index].type === 'IMAGE'" :src="templateMediaUrl" alt=""
											class="h-10 w-10 shrink-0 rounded object-cover border border-slate-200 bg-slate-50" />
										<span v-else
											class="flex h-10 w-10 shrink-0 items-center justify-center rounded border border-slate-200 bg-slate-50 text-[10px] text-slate-500">
											{{ form.header.parameters[index].type === 'VIDEO' ? 'MP4' : 'DOC' }}
										</span>
										<span class="min-w-0 flex-1">
											<span class="block text-xs truncate">{{ $t('Template file') }}</span>
											<span v-if="isTemplateMediaSelected(form.header.parameters[index])"
												class="block text-[11px] font-medium text-primary">
												✓ {{ $t('Selected') }}
											</span>
											<span v-else class="block text-[11px] text-slate-400">
												{{ $t('Click to use this file') }}
											</span>
										</span>
									</button>
								</div>
								<div
									v-if="isCampaignFlow && ['IMAGE', 'DOCUMENT', 'VIDEO'].includes(form.header.parameters[index].type)
										&& (isHistoryLoading || mediaHistory.length > 0 || !templateMediaUrl)"
									class="mt-3 border-t border-slate-200 pt-3"
								>
									<p class="text-xs font-medium text-gray-700 mb-2">
										{{ $t('Previously used files') }}
									</p>
									<p v-if="isHistoryLoading" class="text-xs text-gray-500">{{ $t('Loading...') }}</p>
									<p v-else-if="mediaHistory.length === 0" class="text-xs text-gray-500">
										{{ $t('No previous files for this media type') }}
									</p>
									<ul v-else class="space-y-2 max-h-52 overflow-y-auto">
										<li
											v-for="item in mediaHistory"
											:key="item.uuid"
											class="flex items-center gap-2 rounded-md border bg-white p-1.5"
											:class="isSelectedHistoryItem(index, item) ? 'border-primary ring-1 ring-primary bg-primary/5' : 'border-slate-200'"
										>
											<!--
												الصفّ كلّه زرّ الاختيار: الاسم وحده كان هدفاً ضيّقاً لا يبدو
												قابلاً للضغط، وبجواره «حذف» أحمر يبدو زرّاً أكثر منه — فمن
												أراد الاختيار ضغط الحذف.
											-->
											<button
												type="button"
												class="flex flex-1 items-center gap-2 text-left min-w-0"
												:title="item.name"
												@click="selectHistoryItem(item, index)"
											>
												<img
													v-if="item.media_type === 'IMAGE'"
													:src="item.path"
													alt=""
													class="h-10 w-10 shrink-0 rounded object-cover border border-slate-200 bg-slate-50"
												/>
												<span
													v-else
													class="flex h-10 w-10 shrink-0 items-center justify-center rounded border border-slate-200 bg-slate-50 text-[10px] text-slate-500"
												>
													{{ item.media_type === 'VIDEO' ? 'MP4' : 'DOC' }}
												</span>
												<span class="min-w-0 flex-1">
													<span class="block text-xs truncate">{{ item.name }}</span>
													<span
														v-if="isSelectedHistoryItem(index, item)"
														class="block text-[11px] font-medium text-primary"
													>
														✓ {{ $t('Selected') }}
													</span>
													<span v-else class="block text-[11px] text-slate-400">
														{{ $t('Click to use this file') }}
													</span>
												</span>
											</button>
											<button
												type="button"
												class="shrink-0 rounded p-1.5 text-slate-400 hover:bg-red-50 hover:text-red-600"
												:title="$t('Delete')"
												:aria-label="$t('Delete')"
												@click.stop="deleteHistoryItem(item)"
											>
												<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24">
													<path fill="none" stroke="currentColor" stroke-linecap="round" stroke-width="2"
														d="M4 7h16M10 11v6m4-6v6M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2l1-12M9 7V4h6v3" />
												</svg>
											</button>
										</li>
									</ul>
								</div>
								<p v-if="form.header.parameters[index].type === 'IMAGE'" class="text-left text-xs mt-2">
									{{ $t('Max file upload size is') }} <b>5MB</b> <br>
									{{ $t('Supported file extensions') }}: .png, .jpg, .jpeg
								</p>
								<p v-if="form.header.parameters[index].type === 'DOCUMENT'"
									class="text-left text-xs mt-2">{{ $t('Max file upload size is') }} <b>100MB</b> <br>
									{{ $t('Supported file extensions') }}: .pdf, .txt, .ppt, .doc, .xls, .docx, .pptx,
									.xlsx
								</p>
								<p v-if="form.header.parameters[index].type === 'VIDEO'" class="text-left text-xs mt-2">
									{{ $t('Max file upload size is') }} <b>16MB</b> <br>
									{{ $t('Supported file extensions') }}: .mp4
								</p>
							</div>
							<div v-if="form.errors['header.parameters.0.value']" dir="auto"
								class="form-error text-[#b91c1c] text-xs">{{ form.errors['header.parameters.0.value'] }}
							</div>
						</div>
					</div>
				</div>
				<div v-if="form.body.parameters.length > 0" class="bg-slate-100 p-3 mt-1 text-sm">
					<h2 class="flex items-center justify-between space-x-2 pb-2 border-b">
						<div class="flex items-center space-x-2">
							<span>{{ $t('Body variables') }}</span>
							<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 1024 1024">
								<path fill="currentColor"
									d="M512 64a448 448 0 1 1 0 896.064A448 448 0 0 1 512 64zm67.2 275.072c33.28 0 60.288-23.104 60.288-57.344s-27.072-57.344-60.288-57.344c-33.28 0-60.16 23.104-60.16 57.344s26.88 57.344 60.16 57.344zM590.912 699.2c0-6.848 2.368-24.64 1.024-34.752l-52.608 60.544c-10.88 11.456-24.512 19.392-30.912 17.28a12.992 12.992 0 0 1-8.256-14.72l87.68-276.992c7.168-35.136-12.544-67.2-54.336-71.296c-44.096 0-108.992 44.736-148.48 101.504c0 6.784-1.28 23.68.064 33.792l52.544-60.608c10.88-11.328 23.552-19.328 29.952-17.152a12.8 12.8 0 0 1 7.808 16.128L388.48 728.576c-10.048 32.256 8.96 63.872 55.04 71.04c67.84 0 107.904-43.648 147.456-100.416z" />
							</svg>
						</div>
						<span>
							<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24">
								<path fill="currentColor"
									d="M6.102 16.98c-1.074 0-1.648-1.264-.94-2.073l5.521-6.31a1.75 1.75 0 0 1 2.634 0l5.522 6.31c.707.809.133 2.073-.94 2.073H6.101Z" />
							</svg>
						</span>
					</h2>
					<div v-for="(item, index) in form.body.parameters" :key="index"
						class="mt-2 flex items-center space-x-4">
						<div class="w-[30%]">
							<span v-text="'{{' + (index + 1) + '}}'"></span>
						</div>
						<div class="w-full">
							<FormSelect v-model="form.body.parameters[index].selection" :options="variableOptions"
								:class="'sm:col-span-6'" />
						</div>
						<div class="w-full">
							<FormInput v-if="form.body.parameters[index].selection === 'static'"
								v-model="form.body.parameters[index].value" :required="true"
								:error="form.errors['body.parameters.0.value']" :type="'text'"
								:class="'sm:col-span-6'" />
							<FormSelect v-if="form.body.parameters[index].selection === 'dynamic'"
								v-model="form.body.parameters[index].value" :required="true"
								:error="form.errors['body.parameters.' + index + '.value']" :options="dynamicFieldOptions"
								:class="'sm:col-span-6'" />
						</div>
					</div>
				</div>
				<CarouselCardsParameters v-if="isCarousel" :state="carouselState" :definition="carouselDefinition"
					:errors="form.errors" :variable-options="variableOptions" :dynamic-options="dynamicFieldOptions" />
				<div v-if="form.buttons.length > 0" class="bg-slate-100 p-3 mt-1 text-sm">
					<h2 class="flex items-center justify-between space-x-2 pb-2 border-b">
						<div class="flex items-center space-x-2">
							<span>{{ $t('Button variables') }}</span>
							<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 1024 1024">
								<path fill="currentColor"
									d="M512 64a448 448 0 1 1 0 896.064A448 448 0 0 1 512 64zm67.2 275.072c33.28 0 60.288-23.104 60.288-57.344s-27.072-57.344-60.288-57.344c-33.28 0-60.16 23.104-60.16 57.344s26.88 57.344 60.16 57.344zM590.912 699.2c0-6.848 2.368-24.64 1.024-34.752l-52.608 60.544c-10.88 11.456-24.512 19.392-30.912 17.28a12.992 12.992 0 0 1-8.256-14.72l87.68-276.992c7.168-35.136-12.544-67.2-54.336-71.296c-44.096 0-108.992 44.736-148.48 101.504c0 6.784-1.28 23.68.064 33.792l52.544-60.608c10.88-11.328 23.552-19.328 29.952-17.152a12.8 12.8 0 0 1 7.808 16.128L388.48 728.576c-10.048 32.256 8.96 63.872 55.04 71.04c67.84 0 107.904-43.648 147.456-100.416z" />
							</svg>
						</div>
						<span>
							<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24">
								<path fill="currentColor"
									d="M6.102 16.98c-1.074 0-1.648-1.264-.94-2.073l5.521-6.31a1.75 1.75 0 0 1 2.634 0l5.522 6.31c.707.809.133 2.073-.94 2.073H6.101Z" />
							</svg>
						</span>
					</h2>
					<div class="min-h-[300px]" v-for="(item, index) in form.buttons" :key="index">
						<div v-if="isLocationButton(item)" class="mt-4 bg-slate-50 p-3">
							<div class="w-[100%] mb-1">
								<span>📍 {{ $t('Label') }}: {{ item.text }}</span>
							</div>
							<p class="text-xs text-slate-500">{{ $t('Sent automatically: the customer is asked to share their location.') }}</p>
						</div>
						<div v-else-if="item.parameters.length > 0" class="mt-4 bg-slate-50 p-3">
							<div class="w-[100%] mb-1">
								<span>{{ $t('Label') }}: {{ item.text }}</span>
							</div>
							<div v-for="(value, key) in item.parameters" :key="key" class="flex items-center space-x-4">
								<div class="w-full">
									<FormSelect v-model="value.type" :name="$t('Button type')"
										:options="variableOptions" :class="'sm:col-span-6'" />
								</div>
								<div class="w-full">
									<FormInput v-if="value.type === 'static'" v-model="value.value" :name="$t('Value')"
										:required="true"
										:error="form.errors['buttons.' + index + '.parameters.0.value']" :type="'text'"
										:class="'sm:col-span-6'" />
									<FormSelect v-if="value.type === 'dynamic'" v-model="value.value"
										:name="$t('Value')" :required="true"
										:error="form.errors['buttons.' + index + '.parameters.0.value']"
										:options="dynamicFieldOptions" :class="'sm:col-span-6'" />
								</div>
							</div>
						</div>
					</div>
				</div>
				<div v-if="submitEnabled" class="flex items-center justify-end space-x-3 mt-3">
					<div v-if="displayCancelBtn">
						<Link href="/campaigns"
							class="block rounded-md px-3 py-2 text-sm text-gray-600 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 bg-slate-200">
							{{ $t('Cancel') }}
						</Link>
					</div>
					<div>
						<button type="submit"
							class="rounded-md px-3 py-2 text-sm text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 bg-primary disabled:opacity-50"
							:disabled="isLoading || !canSendOnChannel">
							<span v-if="!isLoading">{{ sendText ? sendText : $t('Save') }}</span>
							<svg v-else xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24">
								<path fill="currentColor"
									d="M12 2A10 10 0 1 0 22 12A10 10 0 0 0 12 2Zm0 18a8 8 0 1 1 8-8A8 8 0 0 1 12 20Z"
									opacity=".5" />
								<path fill="currentColor" d="M20 12h2A10 10 0 0 0 12 2V4A8 8 0 0 1 20 12Z">
									<animateTransform attributeName="transform" dur="1s" from="0 12 12"
										repeatCount="indefinite" to="360 12 12" type="rotate" />
								</path>
							</svg>
						</button>
					</div>
				</div>
			</div>
		</form>
		<div class="md:w-[50%] py-20 flex justify-center chat-bg" :class="emailDesign ? 'px-6' : (isCampaignFlow ? 'px-20' : 'px-10')">
			<div :class="{ 'w-full': emailDesign }">
				<WhatsappTemplate v-if="isWhatsappCampaign || !isCampaignFlow" :parameters="form" :visible="form.template ? true : false"
					:placeholder="!headerPreview" />
				<!-- قالب بريد مصمَّم: المعاينة كما سيصل (للعرض فقط). -->
				<EmailPreview v-else-if="emailDesign" :design="emailDesign" :subject="chosenSavedTemplate?.subject || ''"
					:organization-name="organizationName" />
				<ChannelMessagePreview v-else :channel="form.channel" :label="channelLabel(form.channel)"
					:subject="channelPreview.subject" :text="channelPreview.text" :media="channelPreview.media" />
				<div v-if="isCarousel && form.template" class="max-w-[25em]">
					<CarouselCardsStrip :format="carouselState.format" :cards="carouselCards" />
				</div>
			</div>
		</div>
	</div>
</template>

<template>
	<AppLayout>
		<div class="p-4 md:p-8 rounded-[5px] h-full overflow-y-auto">
			<div class="flex justify-between capitalize">
				<div>
					<h2 class="text-xl mb-1">{{ $t('Campaign details') }}</h2>
					<p class="mb-6 flex items-center text-sm leading-6">
						<span class="ml-1 mt-1">{{ $t('Ref') }}: {{ props.campaign.uuid }}</span>
					</p>
				</div>
				<div class="space-x-2">
					<!-- إعادة الإرسال لهذه الحملة وحدها. الزر يعرض العدد ويطلب
						 تأكيداً صريحاً — الصيغة السابقة كانت رابطاً واحداً يُعيد
						 إرسال فشل كل الحملات بضغطة بلا تأكيد. -->
					<button v-if="props.resendableCount > 0" type="button" @click="resendFailed()"
						:disabled="isResending"
						class="rounded-md bg-secondary px-3 py-2 text-sm text-white shadow-sm disabled:opacity-60">
						{{ $t('Resend failed messages') }} ({{ props.resendableCount }})
					</button>
					<a :href="'/campaigns/export/' + props.campaign.uuid"
						class="rounded-md bg-secondary px-3 py-2 text-sm text-white shadow-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600">
						{{ $t('Export as CSV') }}
					</a>
					<Link href="/campaigns"
						class="rounded-md bg-primary px-3 py-2 text-sm text-white shadow-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600">
						{{ $t('Back') }}
					</Link>
				</div>
			</div>
			<div class="md:flex md:space-x-4">
				<div class="md:w-[70%] capitalize">
					<div class="flex w-[100%] mb-8 rounded-lg">
						<div class="w-full rounded-tl-lg rounded-bl-lg text-center bg-white py-8 border">
							<h2 class="text-xl">{{ props.campaign.total_message_count }}</h2>
							<h4 class="text-sm">{{ $t('Messages') }}</h4>
						</div>
						<div class="w-full text-center bg-white py-8 border">
							<h2 class="text-xl">{{ props.campaign.total_sent_count }}</h2>
							<h4 class="text-sm">{{ $t('Sent') }}</h4>
						</div>
						<div class="w-full text-center bg-white py-8 border">
							<h2 class="text-xl">{{ deliveryTracked ? props.campaign.total_delivered_count : '—' }}</h2>
							<h4 class="text-sm">{{ $t('Delivered') }}</h4>
						</div>
						<div class="w-full bg-white text-center py-8 border">
							<h2 class="text-xl">{{ deliveryTracked ? props.campaign.total_read_count : '—' }}</h2>
							<h4 class="text-sm">{{ deliveryTracked ? $t('Read') : $t('Not tracked') }}</h4>
						</div>
						<div class="w-full rounded-tr-lg rounded-br-lg bg-white text-center py-8 border">
							<h2 class="text-xl">{{ props.campaign.total_failed_count }}</h2>
							<h4 class="text-sm">{{ $t('Failed') }}</h4>
						</div>
					</div>
					<!-- Table Component-->
					<CampaignLogTable :rows="props.rows" :filters="props.filters" :uuid="props.campaign.uuid"
						:channel="campaignChannel" :showEmail="props.showRecipientEmail !== false" />
				</div>
				<div class="md:w-[30%]">
					<div class="w-full rounded-lg bg-white pt-4 pb-8 border px-4 space-y-1 capitalize">
						<h2 class="mb-2">{{ $t('Campaign details') }}</h2>
						<div class="text-sm bg-slate-100 p-3 rounded-lg">
							<h3>{{ $t('Campaign name') }}</h3>
							<p>{{ props.campaign?.name }}</p>
						</div>
						<div class="text-sm bg-slate-100 p-3 rounded-lg">
							<h3>{{ $t('Channel') }}</h3>
							<p class="flex items-center gap-1.5">
								<ChannelIcon :channel="campaignChannel" :size="14" filled />
								<span>{{ $t(channelName) }}</span>
							</p>
						</div>
						<div class="text-sm bg-slate-100 p-3 rounded-lg">
							<h3>{{ $t('Template') }}</h3>
							<p>{{ campaignTemplateLabel(props.campaign, '—') }}</p>
						</div>
						<div class="text-sm bg-slate-100 p-3 rounded-lg">
							<h3>{{ $t('Recipients') }}</h3>
							<p>{{ recipientsLabel }}</p>
							<div v-if="lumoraAudience" class="mt-1 text-xs text-slate-500">
								<p>{{ $t('Lumora customers') }}</p>
								<p v-for="[key, params] in audienceSummary(lumoraAudience, trans)" :key="key">{{ $t(key, params) }}</p>
							</div>
						</div>
						<div class="text-sm bg-slate-100 p-3 rounded-lg">
							<h3>{{ $t('Time scheduled') }}</h3>
							<p>{{ props.campaign.scheduled_at }}</p>
						</div>
					</div>
					<div class="w-full rounded-lg p-5 mt-5 border chat-bg">
						<WhatsappTemplate v-if="isWhatsapp" :parameters="templateParameters" :placeholder="false"
							:visible="true" />
						<!-- بريد من قالب مصمَّم: المعاينة كما وصل (للعرض فقط). -->
						<EmailPreview v-else-if="emailDesign" :design="emailDesign" :subject="message.subject"
							:organization-name="props.organizationName || ''" />
						<!-- حملة تيليجرام أو بريد: رسالتها كما كُتبت، نصّاً لا HTML. -->
						<ChannelMessagePreview v-else :channel="campaignChannel" :label="$t(channelName)"
							:subject="message.subject" :text="message.text" :media="message.media" />
						<div v-if="campaignCarousel" class="max-w-[25em]">
							<CarouselCardsStrip :format="campaignCarousel.format" :cards="campaignCarousel.cards" />
						</div>
					</div>
				</div>
			</div>
		</div>
	</AppLayout>
</template>
<script setup>
import AppLayout from "./../Layout/App.vue"
import CampaignLogTable from '@/Components/Tables/CampaignLogTable.vue'
import WhatsappTemplate from '@/Components/WhatsappTemplate.vue'
import CarouselCardsStrip from '@/Components/Template/CarouselCardsStrip.vue'
import ChannelIcon from '@/Components/ChannelIcon.vue'
import ChannelMessagePreview from '@/Components/ChannelMessagePreview.vue'
import { campaignRecipients, campaignTemplateLabel, isWhatsappCampaign, parseMessageDesign, parseMessagePayload, parseTemplateMetadata, tracksDelivery } from '@/Composables/campaignDisplay.js'
import EmailPreview from '@/Components/EmailBuilder/EmailPreview.vue'
import { audienceSummary } from '@/Composables/lumoraAudience.js'
import { substituteVariables } from '@/Composables/carouselTemplate.js'
import { Link, router } from "@inertiajs/vue3"
import { computed, ref } from 'vue'
import { useTrans } from '@/Composables/useTrans'

const trans = useTrans()

const props = defineProps(['campaign', 'rows', 'filters', 'resendableCount', 'showRecipientEmail', 'organizationName', 'lumoraAudience'])

// حملة بلا قالب واتساب (تيليجرام، البريد) لها رسالة حرّة بدل القالب. كانت
// الصفحة تمرّر metadata "[]" لمعاينة واتساب فتسقط.
const CHANNEL_NAMES = { whatsapp: 'WhatsApp', telegram: 'Telegram', email: 'Email', sms: 'SMS', messenger: 'Messenger', instagram: 'Instagram', tiktok: 'TikTok' }
const campaignChannel = computed(() => props.campaign?.channel || 'whatsapp')
const channelName = computed(() => CHANNEL_NAMES[campaignChannel.value] || campaignChannel.value)
const isWhatsapp = computed(() => isWhatsappCampaign(props.campaign?.channel))
const templateParameters = computed(() => parseTemplateMetadata(props.campaign?.metadata))
const message = computed(() => parseMessagePayload(props.campaign?.message_payload))
const emailDesign = computed(() => (campaignChannel.value === 'email' ? parseMessageDesign(props.campaign?.message_payload) : null))
// تيليجرام لا يُبلغ البوت بالتسليم ولا القراءة، والبريد لا نتتبّع فتحه.
const deliveryTracked = computed(() => tracksDelivery(campaignChannel.value))

const recipientsLabel = computed(() => {
	const recipients = campaignRecipients(props.campaign)

	if (recipients.kind === 'all') return trans('All contacts')
	if (recipients.kind === 'contacts') return trans('Specific contacts ({count})', { count: recipients.count })

	return recipients.name || '—'
})

// بطاقات حملة الـ carousel كما حُفظت: الوسائط المختارة، والمتغيّر الثابت بقيمته.
const campaignCarousel = computed(() => {
	let carousel = null
	try {
		carousel = JSON.parse(props.campaign.metadata)?.carousel ?? null
	} catch (e) {
		return null
	}

	if (!Array.isArray(carousel?.cards) || carousel.cards.length === 0) {
		return null
	}

	return {
		format: carousel.format,
		cards: carousel.cards.map((card) => ({
			media: card.header?.value ?? null,
			body: card.body?.text
				? substituteVariables(card.body.text, (card.body.parameters ?? []).map((p) => (p.selection === 'static' ? p.value : `[${p.value}]`)))
				: null,
			buttons: (card.buttons ?? []).map((button) => ({ type: button.type, text: button.text })),
		})),
	}
})

const isResending = ref(false)

/**
 * إعادة إرسال فشل هذه الحملة فقط، بعد تأكيد يذكر العدد والاسم صراحةً —
 * إعادة الإرسال تستهلك رصيد إرسال وتؤثّر على تقييم جودة الرقم.
 */
const resendFailed = () => {
	const message = trans('Resend :count failed message(s) for this campaign?')
		.replace(':count', props.resendableCount)

	if (!confirm(message)) {
		return
	}

	isResending.value = true
	router.post(`/campaigns/${props.campaign.uuid}/resend-failed`, {}, {
		preserveScroll: true,
		onFinish: () => { isResending.value = false },
	})
}
</script>

<script setup>
/**
 * صفحة قنوات التواصل — بطاقة لكل منصّة بالشكل نفسه.
 *
 * كانت واتساب والمحادثة المباشرة بطاقتين تفتحان صفحتيهما، والباقي تبويبات
 * تحتها نموذج الربط. الآن كلّها بطاقات: أيقونة، اسم، سطر حالة، و«إدارة»
 * تفتح صفحة القناة (Settings/Channel.vue) حيث الربط والفصل والقيود.
 *
 * القناة خارج الباقة تبقى ظاهرة ومعها «ترقية الباقة». وإن كانت مربوطة فمعها
 * «فصل الحساب»: رسائلها الواردة تُحسب من حدّ الشهر، والتاجر قد لا يريدها.
 */
import { computed, ref } from 'vue'
import { Link, router } from '@inertiajs/vue3'
import SettingLayout from './Layout.vue'
import AlertModal from '@/Components/AlertModal.vue'
import ChannelIcon from '@/Components/ChannelIcon.vue'
import { channelCardStatus, emailStatus, inPlanStatus, webChatStatus, whatsappStatus, toneDotClass } from '@/Composables/channelStatus.js'
import { useTrans } from '@/Composables/useTrans'

const props = defineProps({
    channels: { type: Array, default: () => [] },
    whatsappConnected: { type: Boolean, default: false },
    webChat: { type: Object, default: () => ({ exists: false, enabled: false }) },
    emailChannel: { type: Object, default: () => ({ connected: false, needs_attention: false, from_address: null }) },
    closedChannels: { type: Array, default: () => [] },
    webChatOnPlatform: { type: Boolean, default: false },
    modules: { type: Array, default: () => [] },
})

const trans = useTrans()

const inPlan = (channel) => !props.closedChannels.includes(channel)

const DISCONNECT_TEXT = 'Messages will stop arriving from this account. Past conversations are kept.'

/** كل البطاقات بشكل واحد. off = ما يوقف القناة وهي خارج الباقة. */
const cards = computed(() => [
    {
        channel: 'whatsapp',
        label: trans('WhatsApp'),
        status: whatsappStatus(props.whatsappConnected),
        href: '/settings/whatsapp',
        off: props.whatsappConnected
            ? { label: 'Disconnect account', text: DISCONNECT_TEXT, method: 'delete', url: '/settings/whatsapp/business-profile' }
            : null,
    },
    // إضافة المحادثة المباشرة موقوفة على المنصّة كلها: لا بطاقة ولا ترقية.
    ...(props.webChatOnPlatform ? [{
        channel: 'webchat',
        label: trans('Web Chat'),
        status: webChatStatus(props.webChat),
        note: trans('A chat window on your website.'),
        href: '/settings/webchat',
        off: props.webChat.enabled
            ? {
                label: 'Turn off the window',
                text: 'The window disappears from your website. You can turn it on again after you upgrade your plan.',
                method: 'post',
                url: '/settings/webchat/stop',
            }
            : null,
    }] : []),
    {
        channel: 'email',
        label: trans('Email'),
        status: emailStatus(props.emailChannel),
        note: trans('For email campaigns, through your own mail server.'),
        href: '/settings/channels/email',
        off: props.emailChannel.uuid
            ? { label: 'Disconnect account', text: 'Email campaigns stop until you connect again.', method: 'delete', url: `/settings/channels/${props.emailChannel.uuid}` }
            : null,
    },
    ...props.channels.map((card) => ({
        channel: card.channel,
        label: card.label,
        status: channelCardStatus(card),
        href: `/settings/channels/${card.channel}`,
        off: card.account
            ? { label: 'Disconnect account', text: DISCONNECT_TEXT, method: 'delete', url: `/settings/channels/${card.account.uuid}` }
            : null,
    })),
].map((card) => ({ ...card, available: inPlan(card.channel), status: inPlanStatus(card.status, inPlan(card.channel)) })))

const turningOff = ref(null)
const showTurnOff = ref(false)

const askTurnOff = (card) => {
    turningOff.value = card
    showTurnOff.value = true
}

const turnOff = () => {
    showTurnOff.value = false
    router.visit(turningOff.value.off.url, { method: turningOff.value.off.method, preserveScroll: true, preserveState: true })
}
</script>

<template>
    <SettingLayout :modules="props.modules">
        <div class="md:h-[90vh] overflow-y-auto">
            <div class="flex justify-center">
                <div class="w-full md:w-[60em] pb-10">
                    <div class="mb-4">
                        <h2 class="text-xl mb-1">{{ $t('Channels') }}</h2>
                        <p class="text-sm text-slate-500">
                            {{ $t('Connect the platforms your customers message you on. Their conversations arrive in the same inbox.') }}
                        </p>
                    </div>

                    <div v-for="card in cards" :key="card.channel" :data-channel="card.channel"
                         class="bg-white border border-slate-200 rounded-lg p-4 mb-4 flex items-center gap-3 flex-wrap">
                        <ChannelIcon :channel="card.channel" :size="32" filled />
                        <div class="min-w-0 flex-1 basis-40">
                            <div class="text-sm font-medium">{{ card.label }}</div>
                            <div class="text-xs text-slate-500 flex items-center gap-1.5 min-w-0">
                                <span class="w-1.5 h-1.5 rounded-full shrink-0" :class="toneDotClass(card.status.tone)" />
                                <span class="shrink-0">{{ $t(card.status.key) }}</span>
                                <span v-if="card.status.detail" class="text-slate-400 truncate" dir="auto">· {{ card.status.detail }}</span>
                                <span v-else-if="card.note && card.available" class="text-slate-400 truncate">· {{ card.note }}</span>
                            </div>
                        </div>
                        <Link v-if="card.available" :href="card.href"
                              class="text-sm px-3 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 shrink-0">
                            {{ $t('Manage') }}
                        </Link>
                        <div v-else class="flex items-center gap-2 flex-wrap">
                            <button v-if="card.off" type="button" @click="askTurnOff(card)"
                                class="text-sm px-3 py-1.5 rounded-lg border border-red-200 text-red-600 hover:bg-red-50">
                                {{ $t(card.off.label) }}
                            </button>
                            <Link href="/subscription" class="text-sm px-3 py-1.5 rounded-lg bg-primary text-white">
                                {{ $t('Upgrade plan') }}
                            </Link>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <AlertModal v-model="showTurnOff"
            :label="turningOff ? `${$t(turningOff.off.label)}: ${turningOff.label}` : ''"
            :description="turningOff ? $t(turningOff.off.text) : ''"
            @confirm="turnOff" />
    </SettingLayout>
</template>

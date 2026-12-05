<script setup>
/**
 * ملف العميل من لامورا: الرقم ← الملف ← حجز موعد.
 *
 * كل طلب مربوط بمحادثته: رد محادثة أُغلقت يُرمى، والنافذة تُقفل مع الانتقال.
 */
import { computed, ref, watch } from 'vue'
import axios from 'axios'
import { useI18n } from 'vue-i18n'
import Modal from '@/Components/Modal.vue'
import LumoraFile from './LumoraFile.vue'
import LumoraBooking from './LumoraBooking.vue'
import LumoraCancel from './LumoraCancel.vue'
import LumoraNewClient from './LumoraNewClient.vue'
import { readError, readState } from '@/Composables/lumora'
import { useRtl } from '@/Composables/useRtl'

const props = defineProps({
    isOpen: Boolean,
    contact: { type: Object, required: true },
})
const emit = defineEmits(['close'])
const { t } = useI18n()
// النافذة تُرسم خارج AppLayout، فلا ترث اتجاهه.
const { isRtl } = useRtl()

const step = ref('intro')
const loading = ref(false)
const file = ref(null)
// نتيجة «تأكد الآن»: تبقى ظاهرة بعد إعادة قراءة الملف.
const notice = ref('')
// الحجز الذي يُغيَّر موعده أو يُلغى.
const target = ref(null)
let request = 0

const base = computed(() => `/chats/${props.contact.uuid}/lumora`)

const reset = () => {
    request++
    step.value = 'intro'
    loading.value = false
    file.value = null
    notice.value = ''
    target.value = null
}

const close = () => {
    reset()
    emit('close')
}

watch(() => props.contact.uuid, close)
watch(() => props.isOpen, (open) => {
    if (open) reset()
})

const load = async ({ refresh = false, branch = null } = {}) => {
    const mine = ++request
    loading.value = true
    step.value = 'file'

    let answer
    try {
        const params = { ...(refresh ? { refresh: 1 } : {}), ...(branch ? { branch } : {}) }
        answer = readState((await axios.get(base.value, { params })).data)
    } catch (error) {
        answer = readError(error)
    }

    if (mine !== request) return
    file.value = answer
    loading.value = false
}

const reload = () => {
    notice.value = ''
    target.value = null
    load({ refresh: true, branch: file.value?.branch?.id ?? null })
}

const change = (kind, booking) => {
    target.value = booking
    step.value = kind
}

// العميل أُضيف: يفتح ملفه في الفرع الذي أُضيف فيه.
const created = (branch) => {
    notice.value = t('The customer was added to Lumora.')
    load({ refresh: true, branch })
}

const settled = (message) => {
    reload()
    notice.value = message
}

const messages = {
    not_connected: 'Lumora is not connected.',
    unsupported_channel: 'Lumora works with WhatsApp conversations only.',
    no_message: 'The Lumora file opens after the customer sends a first message.',
    unsupported_phone: 'The number must be saved in international format.',
    ambiguous: 'More than one Lumora customer has this number. Review them in Lumora.',
    branch_unavailable: 'The branch is not available to the Lumora app now.',
    reconnect: 'The Lumora connection needs to be renewed by the owner or a manager in Plugins.',
    lumora_plan: 'The Lumora plan does not include the API.',
    missing_scope: 'The Lumora app does not have the needed permission.',
    busy: 'Lumora is busy. Try again in a minute.',
    forbidden: 'You are not allowed to access this conversation.',
    gone: 'This is no longer available.',
}
const message = computed(() => t(messages[file.value?.state] ?? 'Lumora is not available now. Try again later.'))
const canRefresh = computed(() => !['unsupported_channel', 'not_connected', 'reconnect', 'forbidden', 'gone'].includes(file.value?.state))
</script>

<template>
    <Modal :isOpen="isOpen" :label="$t('Lumora')" :closeBtn="true" :maxWidth="step === 'intro' || step === 'new_client' || (file && file.state !== 'ok') ? 'max-w-md' : 'max-w-4xl'" @close="close">
        <div class="pt-4 text-start" :dir="isRtl ? 'rtl' : 'ltr'" :data-lumora-step="step">
            <p v-if="notice" class="mb-4 rounded-lg bg-slate-100 p-3 text-sm" role="status">{{ notice }}</p>

            <!-- الرقم -->
            <div v-if="step === 'intro'" class="text-center space-y-4 py-2">
                <img :src="'/images/lumora.png'" alt="Lumora" class="w-12 h-12 mx-auto" />
                <p class="text-sm text-slate-600">{{ $t('Look up this customer in Lumora to see the profile, appointments and bookings.') }}</p>
                <div class="text-sm font-medium" dir="ltr">{{ contact.formatted_phone_number }}</div>
                <button type="button" class="w-full rounded-full bg-primary text-white text-sm py-2" @click="load()">{{ $t('View customer file') }}</button>
            </div>

            <div v-else-if="loading" class="py-16 text-center text-sm text-slate-500" role="status">{{ $t('Loading') }}…</div>

            <LumoraNewClient v-else-if="step === 'new_client' && file?.state === 'not_found'" :base="base" :branches="file.branches" :contact="contact"
                @back="step = 'file'" @created="created" />

            <!-- غير مسجّل -->
            <div v-else-if="file?.state === 'not_found'" class="text-center space-y-4 py-4">
                <h3 class="text-lg font-semibold">{{ $t('Sorry') }}</h3>
                <p class="text-sm text-slate-600">{{ file.can_create_client ? $t('This number is not registered in Lumora yet.') : $t('This number is not registered in Lumora yet. Add the customer in Lumora, then manage the file from here.') }}</p>
                <div class="flex flex-wrap justify-center gap-2">
                    <button type="button" class="rounded-full border border-primary text-primary text-sm px-8 py-2" @click="reload">{{ $t('Refresh') }}</button>
                    <button v-if="file.can_create_client" type="button" class="rounded-full bg-primary text-white text-sm px-6 py-2" @click="step = 'new_client'">+ {{ $t('Add the customer to Lumora') }}</button>
                </div>
            </div>

            <div v-else-if="file?.state !== 'ok'" class="text-center space-y-4 py-4" role="alert">
                <p class="text-sm text-slate-600">{{ message }}</p>
                <button v-if="canRefresh" type="button" class="rounded-full border border-primary text-primary text-sm px-8 py-2" @click="reload">{{ $t('Refresh') }}</button>
            </div>

            <LumoraBooking v-else-if="step === 'reschedule' && target" :key="`move-${target.id}`" :base="base" :branch="file.branch" :booking="target"
                @back="step = 'file'; target = null" @booked="reload" @openAttempt="reload" />

            <LumoraCancel v-else-if="step === 'cancel' && target" :key="`cancel-${target.id}`" :base="base" :branch="file.branch" :booking="target"
                @back="step = 'file'; target = null" @done="reload" />

            <LumoraBooking v-else-if="step === 'book'" :key="`${contact.uuid}-${file.branch.id}`" :base="base" :branch="file.branch"
                @back="step = 'file'" @booked="reload" @openAttempt="reload" />

            <LumoraFile v-else :key="`${contact.uuid}-${file.branch.id}`" :file="file" :base="base"
                @refresh="reload" @settled="settled" @book="step = 'book'" @branch="(id) => load({ branch: id })"
                @reschedule="(booking) => change('reschedule', booking)" @cancel="(booking) => change('cancel', booking)" />
        </div>
    </Modal>
</template>

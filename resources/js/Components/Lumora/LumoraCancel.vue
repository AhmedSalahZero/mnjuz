<script setup>
/**
 * إلغاء حجز بسبب من أسباب المنشأة في لامورا.
 *
 * form_key واحد للنموذج: الضغطة الثانية، أو الإعادة بعد انقطاع، لا تلغي مرّتين.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import { useI18n } from 'vue-i18n'
import { bookingError, bookingMessages, bookingState, branchTime, changeMessages, needsNewKey, readError, readState } from '@/Composables/lumora'
import { newRequestKey } from '@/Composables/platformAnnouncements'

const props = defineProps({
    base: { type: String, required: true },
    branch: { type: Object, required: true },
    booking: { type: Object, required: true },
})
const emit = defineEmits(['back', 'done'])
const { t, locale } = useI18n()

let alive = true
onBeforeUnmount(() => { alive = false })

const reasons = ref([])
const reasonsState = ref('loading')
const reason = ref('')
const note = ref('')
const confirming = ref(false)
const sending = ref(false)
const result = ref(null)
const errors = ref({})
let formKey = newRequestKey()

const loadReasons = async () => {
    reasonsState.value = 'loading'
    let answer
    try {
        answer = readState((await axios.get(`${props.base}/cancellation-reasons`, { params: { branch: props.branch.id } })).data)
    } catch (error) {
        answer = readError(error)
    }
    if (!alive) return
    reasonsState.value = answer.state
    reasons.value = answer.reasons ?? []
}
onMounted(loadReasons)

const send = async () => {
    if (sending.value) return
    sending.value = true
    errors.value = {}
    let answer
    try {
        answer = bookingState((await axios.post(`${props.base}/bookings/${props.booking.id}/cancel`, {
            form_key: formKey,
            branch: props.branch.id,
            reason: reason.value,
            note: note.value.trim() || null,
        })).data)
    } catch (error) {
        answer = bookingError(error)
    }
    if (!alive) return
    sending.value = false
    if (needsNewKey(answer.state)) formKey = newRequestKey()

    if (answer.state === 'invalid') {
        errors.value = answer.errors
        confirming.value = false

        return
    }
    result.value = answer
}

const text = (state) => t(changeMessages[state] ?? bookingMessages[state] ?? 'Lumora is not available now. Try again later.')
const errorList = computed(() => Object.values(errors.value).flat())
// النتيجة معروفة أو لا تُعاد من هنا: الرجوع إلى الملف فقط.
const finished = computed(() => ['cancelled', 'unknown', 'booking_not_found', 'not_changeable'].includes(result.value?.state))
</script>

<template>
    <div class="space-y-4 text-sm">
        <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold">{{ $t('Cancel the booking') }}</h3>
            <button v-if="!sending && !finished" type="button" class="text-slate-500 underline" @click="emit('back')">{{ $t('Back') }}</button>
        </div>

        <p class="rounded-lg bg-slate-50 p-3">{{ booking.services.join('، ') }} ، {{ branchTime(booking.start_at, branch.timezone, locale) }}
            <span v-if="booking.reference" class="text-slate-500" dir="ltr">({{ booking.reference }})</span></p>

        <div v-if="result?.state === 'cancelled'" class="text-center space-y-3 py-4" role="status">
            <p class="text-green-700 font-semibold">{{ $t('The booking was cancelled.') }}</p>
            <button type="button" class="rounded-full bg-primary text-white px-8 py-2" @click="emit('done')">{{ $t('Back to the customer file') }}</button>
        </div>

        <div v-else-if="finished" class="text-center space-y-3 py-4" role="alert">
            <p class="text-amber-800">{{ text(result.state) }}</p>
            <button type="button" class="rounded-full bg-primary text-white px-8 py-2" @click="emit('done')">{{ $t('Back to the customer file') }}</button>
        </div>

        <p v-else-if="reasonsState === 'loading'" class="py-6 text-center text-slate-500" role="status">{{ $t('Loading') }}…</p>
        <div v-else-if="reasonsState !== 'ok'" class="text-center space-y-3 py-4" role="alert">
            <p>{{ text(reasonsState) }}</p>
            <button type="button" class="text-primary underline" @click="loadReasons">{{ $t('Try again') }}</button>
        </div>
        <p v-else-if="reasons.length === 0" class="py-4 text-center" role="alert">{{ $t('There are no cancellation reasons for staff in Lumora. Add one in Lumora first.') }}</p>

        <template v-else>
            <p v-if="result" class="text-red-600" role="alert">{{ text(result.state) }}</p>
            <ul v-if="errorList.length" class="text-red-600 list-disc ps-5" role="alert"><li v-for="error in errorList" :key="error">{{ error }}</li></ul>

            <label class="block">
                <span class="font-medium block mb-1">{{ $t('Cancellation reason') }}</span>
                <select v-model="reason" :disabled="confirming" class="w-full rounded-lg border px-3 py-2">
                    <option value="" disabled>{{ $t('Choose a reason') }}</option>
                    <option v-for="item in reasons" :key="item.id" :value="item.id">{{ item.label }}</option>
                </select>
            </label>
            <label class="block">
                <span class="block mb-1">{{ $t('Note (optional)') }}</span>
                <textarea v-model="note" :disabled="confirming" rows="2" maxlength="500" class="w-full rounded-lg border px-3 py-2"></textarea>
            </label>

            <div v-if="confirming" class="rounded-lg border border-red-200 bg-red-50 p-3 space-y-3" role="alert">
                <p>{{ $t('The booking will be cancelled in Lumora. Continue?') }}</p>
                <div class="flex gap-2 justify-center">
                    <button type="button" :disabled="sending" class="rounded-full border px-6 py-2 disabled:opacity-50" @click="confirming = false">{{ $t('No') }}</button>
                    <button type="button" :disabled="sending" class="rounded-full bg-red-600 text-white px-8 py-2 disabled:opacity-50" @click="send">{{ sending ? $t('Sending…') : $t('Yes, cancel it') }}</button>
                </div>
            </div>
            <button v-else type="button" :disabled="!reason" class="block mx-auto w-full md:w-1/2 rounded-full bg-red-600 text-white py-2 disabled:opacity-40" @click="confirming = true; result = null">{{ $t('Cancel the booking') }}</button>
        </template>
    </div>
</template>

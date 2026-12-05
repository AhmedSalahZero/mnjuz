<script setup>
/**
 * حجز موعد: الخدمات ← الموظف ← اليوم ← الوقت ← مراجعة ← تأكيد.
 *
 * form_key واحد لكل محاولة: الضغطة الثانية، أو الإعادة بعد انقطاع، تُرجع نتيجة
 * الأولى ولا تحجز مرّتين.
 *
 * مع booking: تغيير موعد حجز قائم. خدماته ثابتة، ولا حقول ولا ملاحظات.
 */
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import axios from 'axios'
import { useI18n } from 'vue-i18n'
import { bookingError, bookingMessages, bookingState, branchTime, changeMessages, employeesFor, needsNewKey, plainDay, readError, readState, shiftDay } from '@/Composables/lumora'
import { newRequestKey } from '@/Composables/platformAnnouncements'

const props = defineProps({
    base: { type: String, required: true },
    branch: { type: Object, required: true },
    booking: { type: Object, default: null },
})
const emit = defineEmits(['back', 'booked', 'openAttempt'])
const moving = computed(() => Boolean(props.booking))
const { t, locale } = useI18n()

let alive = true
onBeforeUnmount(() => { alive = false })

const options = ref(null)
const optionsState = ref('loading')
const chosen = ref(props.booking ? [...props.booking.service_ids] : [])
const employee = ref('')
const days = ref([])
const daysState = ref('')
const day = ref('')
const times = ref([])
const timesState = ref('')
const slot = ref(null)
const fields = reactive({})
const notes = ref('')
const review = ref(false)
const sending = ref(false)
const errors = ref({})
const result = ref(null)
let formKey = newRequestKey()
let daysRequest = 0
let timesRequest = 0

const get = async (path, params) => {
    try {
        return readState((await axios.get(`${props.base}/${path}`, { params })).data)
    } catch (error) {
        return readError(error)
    }
}

const loadOptions = async () => {
    optionsState.value = 'loading'
    const answer = await get('booking-options', { branch: props.branch.id })
    if (!alive) return
    optionsState.value = answer.state
    options.value = answer.state === 'ok' ? answer : null
    if (moving.value && options.value) loadDays()
}
onMounted(loadOptions)

const able = computed(() => (options.value ? employeesFor(options.value.employees, options.value.services, chosen.value) : []))
const picked = computed(() => chosen.value.map((id) => options.value.services.find((s) => s.id === id)).filter(Boolean))
const price = computed(() => picked.value.reduce((sum, s) => sum + Number(s.price ?? 0), 0))
const duration = computed(() => picked.value.reduce((sum, s) => sum + s.duration_min, 0))
const employeeName = computed(() => able.value.find((e) => e.id === employee.value)?.name ?? t('Any available employee'))

const selection = () => ({ branch: props.branch.id, services: chosen.value, ...(employee.value ? { employee: employee.value } : {}) })

const loadDays = async (from = null) => {
    const mine = ++daysRequest
    timesRequest++
    day.value = ''
    times.value = []
    timesState.value = ''
    slot.value = null
    if (chosen.value.length === 0 || able.value.length === 0) {
        days.value = []
        daysState.value = ''

        return
    }
    daysState.value = 'loading'
    const answer = await get('days', { ...selection(), ...(from ? { from } : {}) })
    if (!alive || mine !== daysRequest) return
    daysState.value = answer.state
    days.value = answer.days ?? []
    if (days.value.length && !firstDay.value) firstDay.value = days.value[0].date
}
const firstDay = ref('')

const loadTimes = async (date) => {
    const mine = ++timesRequest
    day.value = date
    slot.value = null
    times.value = []
    timesState.value = 'loading'
    const answer = await get('times', { ...selection(), date })
    if (!alive || mine !== timesRequest) return
    timesState.value = answer.state
    times.value = answer.times ?? []
}

// تغيّرت الخدمات أو الموظف: الأيام والأوقات السابقة لم تعد صحيحة.
watch(chosen, () => {
    if (employee.value && !able.value.some((e) => e.id === employee.value)) employee.value = ''
    loadDays()
})
watch(employee, () => loadDays())

const canGoBack = computed(() => days.value.length && firstDay.value && days.value[0].date > firstDay.value)
const previousWeek = () => loadDays(shiftDay(days.value[0].date, -7) < firstDay.value ? firstDay.value : shiftDay(days.value[0].date, -7))
const nextWeek = () => loadDays(shiftDay(days.value[0].date, 7))

const fieldMissing = (field) => field.type !== 'checkbox' && !String(fields[field.id] ?? '').trim()
const ready = computed(() => Boolean(slot.value) && options.value && (moving.value || (!options.value.blocked && !options.value.fields.some(fieldMissing))))
// خدمة الحجز لم تعد تُحجز في الفرع (أُوقفت مثلاً): يُغيَّر من لامورا.
const cannotMove = computed(() => moving.value && options.value && picked.value.length !== props.booking.service_ids.length)
const inputType = { text: 'text', url: 'url', email: 'email', phone: 'tel', date: 'date', time: 'time', datetime: 'datetime-local' }
const fieldValue = (field) => (field.type === 'checkbox' ? Boolean(fields[field.id]) : field.type === 'datetime' ? String(fields[field.id] ?? '').replace('T', ' ') : fields[field.id])

const move = async () => {
    if (sending.value) return
    sending.value = true
    errors.value = {}
    result.value = null

    let answer
    try {
        answer = bookingState((await axios.post(`${props.base}/bookings/${props.booking.id}/reschedule`, {
            branch: props.branch.id,
            start_at: slot.value.start_at,
            ...(employee.value ? { employee: employee.value } : {}),
        })).data)
    } catch (error) {
        answer = bookingError(error)
    }
    if (!alive) return
    sending.value = false

    if (answer.state === 'invalid') {
        errors.value = answer.errors
        review.value = false

        return
    }
    result.value = answer
    if (answer.state === 'slot_taken') {
        review.value = false
        loadTimes(day.value)
    }
}

const send = async (confirmOverlap = false) => {
    if (moving.value) return move()
    if (sending.value) return
    sending.value = true
    errors.value = {}
    const keepResult = result.value?.state === 'unknown'
    if (!keepResult) result.value = null

    let answer
    try {
        answer = bookingState((await axios.post(`${props.base}/bookings`, {
            form_key: formKey,
            ...selection(),
            start_at: slot.value.start_at,
            notes: notes.value || null,
            custom_fields: Object.fromEntries(options.value.fields.map((f) => [f.id, fieldValue(f)])),
            confirm_overlap: confirmOverlap,
        })).data)
    } catch (error) {
        answer = bookingError(error)
    }
    if (!alive) return
    sending.value = false

    if (answer.state === 'invalid') {
        errors.value = answer.errors
        review.value = false

        return
    }
    result.value = answer
    if (needsNewKey(answer.state)) formKey = newRequestKey()
    if (answer.state === 'slot_taken') {
        review.value = false
        loadTimes(day.value)
    }
}

const edit = () => {
    review.value = false
    result.value = null
}
// النتيجة غير معروفة: لا رجوع إلى النموذج، بل إلى الملف حيث تظهر المحاولة.
const locked = computed(() => ['unknown', 'sending', 'attempt_open', 'changed', 'booking_not_found', 'not_changeable'].includes(result.value?.state))

const text = (state) => t((moving.value ? changeMessages[state] : null) ?? bookingMessages[state] ?? 'Lumora is not available now. Try again later.')
const refusal = computed(() => text(result.value?.state))
const errorList = computed(() => Object.values(errors.value).flat())
const statuses = { pending: 'Booking pending', confirmed: 'Confirmed' }
</script>

<template>
    <div class="space-y-4 text-sm">
        <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold">{{ moving ? $t('Change the appointment') : $t('New appointment') }} <span v-if="branch.name" class="text-slate-500 font-normal">({{ branch.name }})</span></h3>
            <button v-if="!sending && !locked && !['booked', 'rescheduled'].includes(result?.state)" type="button" class="text-slate-500 underline" @click="emit('back')">{{ $t('Back') }}</button>
        </div>

        <!-- تمّ -->
        <div v-if="result?.state === 'booked'" class="text-center space-y-3 py-6" role="status">
            <p class="text-green-700 font-semibold">{{ $t('The appointment is booked.') }}</p>
            <p>{{ $t('Booking number') }}: <span dir="ltr">{{ result.booking.reference }}</span></p>
            <p>{{ branchTime(result.booking.start_at, branch.timezone, locale) }}</p>
            <p>{{ $t('Status') }}: {{ statuses[result.booking.status] ? $t(statuses[result.booking.status]) : result.booking.status }}</p>
            <p v-if="result.booking.total !== null">{{ $t('Total') }}: <span dir="ltr">{{ result.booking.total }}</span></p>
            <button type="button" class="rounded-full bg-primary text-white px-8 py-2" @click="emit('booked')">{{ $t('Back to the customer file') }}</button>
        </div>

        <!-- تغيّر الموعد -->
        <div v-else-if="result?.state === 'rescheduled'" class="text-center space-y-3 py-6" role="status">
            <p class="text-green-700 font-semibold">{{ $t('The appointment was changed.') }}</p>
            <p>{{ $t('Booking number') }}: <span dir="ltr">{{ result.booking.reference }}</span></p>
            <p>{{ branchTime(result.booking.start_at, branch.timezone, locale) }}</p>
            <button type="button" class="rounded-full bg-primary text-white px-8 py-2" @click="emit('booked')">{{ $t('Back to the customer file') }}</button>
        </div>

        <!-- لا نعرف -->
        <div v-else-if="locked" class="text-center space-y-4 py-6" role="alert">
            <p class="text-amber-800">{{ text(result.state) }}</p>
            <button type="button" :disabled="sending" class="rounded-full bg-primary text-white px-8 py-2 disabled:opacity-50" @click="emit('openAttempt')">{{ $t('Back to the customer file') }}</button>
        </div>

        <p v-else-if="optionsState === 'loading'" class="py-10 text-center text-slate-500" role="status">{{ $t('Loading') }}…</p>
        <div v-else-if="!options" class="text-center space-y-3 py-6" role="alert">
            <p>{{ text(optionsState) }}</p>
            <button type="button" class="text-primary underline" @click="loadOptions">{{ $t('Try again') }}</button>
        </div>
        <p v-else-if="cannotMove" class="py-6 text-center" role="alert">{{ $t('This booking has a service that cannot be booked here now. Change it from Lumora.') }}</p>
        <p v-else-if="!moving && options.blocked" class="py-6 text-center" role="alert">{{ text('fields_blocked') }}</p>

        <!-- المراجعة -->
        <div v-else-if="review" class="space-y-4">
            <dl v-if="moving" class="rounded-lg bg-slate-50 p-4 space-y-2">
                <div class="flex gap-2"><dt class="font-medium">{{ $t('Services') }}:</dt><dd>{{ booking.services.join('، ') }}</dd></div>
                <div class="flex gap-2"><dt class="font-medium">{{ $t('Employee') }}:</dt><dd>{{ employee ? employeeName : $t('Same employee, or another if busy') }}</dd></div>
                <div class="flex gap-2"><dt class="font-medium">{{ $t('From') }}:</dt><dd>{{ branchTime(booking.start_at, branch.timezone, locale, { dateStyle: 'full', timeStyle: 'short' }) }}</dd></div>
                <div class="flex gap-2"><dt class="font-medium">{{ $t('To') }}:</dt><dd>{{ branchTime(slot.start_at, branch.timezone, locale, { dateStyle: 'full', timeStyle: 'short' }) }}</dd></div>
            </dl>
            <dl v-else class="rounded-lg bg-slate-50 p-4 space-y-2">
                <div class="flex gap-2"><dt class="font-medium">{{ $t('Services') }}:</dt><dd>{{ picked.map((s) => s.name).join('، ') }}</dd></div>
                <div class="flex gap-2"><dt class="font-medium">{{ $t('Employee') }}:</dt><dd>{{ employeeName }}</dd></div>
                <div class="flex gap-2"><dt class="font-medium">{{ $t('Date') }}:</dt><dd>{{ branchTime(slot.start_at, branch.timezone, locale, { dateStyle: 'full', timeStyle: 'short' }) }}</dd></div>
                <div class="flex gap-2"><dt class="font-medium">{{ $t('Duration') }}:</dt><dd>{{ $t('{count} minutes', { count: duration }) }}</dd></div>
                <div class="flex gap-2"><dt class="font-medium">{{ $t('Price before tax') }}:</dt><dd dir="ltr">{{ price }}</dd></div>
            </dl>
            <div v-if="result?.state === 'overlap'" class="rounded-lg border border-amber-300 bg-amber-50 p-3 space-y-2" role="alert">
                <p>{{ $t('The customer already has a booking at this time:') }}</p>
                <ul class="list-disc ps-5"><li v-for="b in result.overlap" :key="b.id">{{ b.services.join('، ') }} — {{ branchTime(b.start_at, branch.timezone, locale) }}</li></ul>
                <button type="button" :disabled="sending" class="rounded-full border border-amber-500 px-5 py-1.5 disabled:opacity-50" @click="send(true)">{{ $t('Book anyway') }}</button>
            </div>
            <p v-else-if="result" class="text-red-600" role="alert">{{ refusal }}</p>
            <div class="flex gap-2 justify-center">
                <button type="button" :disabled="sending" class="rounded-full border px-6 py-2 disabled:opacity-50" @click="edit">{{ $t('Edit') }}</button>
                <button v-if="result?.state !== 'overlap'" type="button" :disabled="sending" class="rounded-full bg-primary text-white px-8 py-2 disabled:opacity-50" @click="send()">
                    {{ sending ? $t('Sending…') : moving ? $t('Confirm the change') : $t('Confirm booking') }}
                </button>
            </div>
        </div>

        <!-- الاختيار -->
        <template v-else>
            <p v-if="result" class="text-red-600" role="alert">{{ refusal }}</p>
            <ul v-if="errorList.length" class="text-red-600 list-disc ps-5" role="alert"><li v-for="error in errorList" :key="error">{{ error }}</li></ul>
            <p v-if="options.incomplete" class="text-amber-700">{{ $t('The list is too long and some items are not shown.') }}</p>

            <p v-if="moving" class="rounded-lg bg-slate-50 p-3">{{ $t('Current appointment') }}: {{ booking.services.join('، ') }} ، {{ branchTime(booking.start_at, branch.timezone, locale) }}</p>
            <fieldset v-else>
                <legend class="font-medium mb-2">{{ $t('Choose the services') }}</legend>
                <p v-if="options.services.length === 0" class="text-slate-500">{{ $t('This branch has no services to book.') }}</p>
                <div class="max-h-44 overflow-y-auto rounded-lg border divide-y">
                    <label v-for="service in options.services" :key="service.id" class="flex items-center gap-3 px-3 py-2 cursor-pointer">
                        <input v-model="chosen" type="checkbox" :value="service.id" />
                        <span class="flex-1">{{ service.name }}</span>
                        <span class="text-slate-500">{{ $t('{count} minutes', { count: service.duration_min }) }}</span>
                        <span dir="ltr">{{ service.price }}</span>
                    </label>
                </div>
            </fieldset>

            <template v-if="chosen.length">
                <p v-if="able.length === 0" class="text-red-600" role="alert">{{ $t('No employee offers all the chosen services.') }}</p>
                <label v-else class="block">
                    <span class="font-medium block mb-2">{{ $t('Choose the employee') }}</span>
                    <select v-model="employee" class="w-full rounded-lg border px-3 py-2">
                        <option value="">{{ moving ? $t('Same employee, or another if busy') : $t('Any available employee') }}</option>
                        <option v-for="person in able" :key="person.id" :value="person.id">{{ person.name }}</option>
                    </select>
                </label>
            </template>

            <div v-if="daysState" class="space-y-3">
                <p v-if="daysState === 'loading'" class="text-slate-500" role="status">{{ $t('Loading') }}…</p>
                <p v-else-if="daysState !== 'ok'" class="text-red-600" role="alert">{{ text(daysState) }}</p>
                <template v-else>
                    <div class="flex items-center justify-between">
                        <button type="button" :disabled="!canGoBack" class="underline disabled:opacity-30" @click="previousWeek">{{ $t('Previous week') }}</button>
                        <span v-if="days.length" class="text-slate-500">{{ plainDay(days[0].date, locale, { month: 'long', year: 'numeric' }) }}</span>
                        <button type="button" :disabled="!days.length" class="underline disabled:opacity-30" @click="nextWeek">{{ $t('Next week') }}</button>
                    </div>
                    <p v-if="days.length === 0" class="text-slate-500">{{ $t('No days to book.') }}</p>
                    <div class="grid grid-cols-4 md:grid-cols-7 gap-2">
                        <button v-for="d in days" :key="d.date" type="button" :disabled="d.disabled" :aria-pressed="day === d.date"
                            class="rounded-lg border p-2 text-center disabled:opacity-40 disabled:cursor-not-allowed" :class="day === d.date ? 'border-primary ring-1 ring-primary' : 'border-slate-200'"
                            @click="loadTimes(d.date)">
                            <span class="block text-xs">{{ plainDay(d.date, locale, { weekday: 'long' }) }}</span>
                            <span class="block font-semibold">{{ plainDay(d.date, locale, { day: 'numeric', month: 'short' }) }}</span>
                        </button>
                    </div>
                </template>
            </div>

            <div v-if="timesState">
                <p v-if="timesState === 'loading'" class="text-slate-500" role="status">{{ $t('Loading') }}…</p>
                <p v-else-if="timesState !== 'ok'" class="text-red-600" role="alert">{{ text(timesState) }}</p>
                <p v-else-if="times.length === 0" class="text-slate-500">{{ $t('No times left on this day.') }}</p>
                <div v-else class="grid grid-cols-3 md:grid-cols-8 gap-2">
                    <button v-for="time in times" :key="time.start_at" type="button" :aria-pressed="slot?.start_at === time.start_at"
                        class="rounded-lg border py-1.5" :class="slot?.start_at === time.start_at ? 'bg-primary text-white border-primary' : 'border-slate-200'"
                        @click="slot = time">{{ branchTime(time.start_at, branch.timezone, locale, { hour: 'numeric', minute: '2-digit' }) }}</button>
                </div>
            </div>

            <template v-if="slot && !moving">
                <label v-for="field in options.fields" :key="field.id" class="block">
                    <span class="block mb-1">{{ field.name }} <span class="text-red-600" aria-hidden="true">*</span></span>
                    <textarea v-if="field.type === 'textarea'" v-model="fields[field.id]" rows="2" class="w-full rounded-lg border px-3 py-2"></textarea>
                    <select v-else-if="['select', 'radio'].includes(field.type)" v-model="fields[field.id]" class="w-full rounded-lg border px-3 py-2">
                        <option v-for="option in field.options" :key="option.value" :value="option.value">{{ option.label }}</option>
                    </select>
                    <input v-else-if="field.type === 'checkbox'" v-model="fields[field.id]" type="checkbox" />
                    <input v-else v-model="fields[field.id]" :type="inputType[field.type] ?? 'text'" class="w-full rounded-lg border px-3 py-2" />
                    <span v-if="field.help_text" class="text-xs text-slate-500">{{ field.help_text }}</span>
                </label>
                <label class="block">
                    <span class="block mb-1">{{ $t('Notes (optional)') }}</span>
                    <textarea v-model="notes" rows="2" maxlength="2000" class="w-full rounded-lg border px-3 py-2"></textarea>
                </label>
            </template>

            <button type="button" :disabled="!ready" class="block mx-auto w-full md:w-1/2 rounded-full bg-primary text-white py-2 disabled:opacity-40" @click="review = true; result = null">{{ moving ? $t('Review the change') : $t('Review the booking') }}</button>
        </template>
    </div>
</template>

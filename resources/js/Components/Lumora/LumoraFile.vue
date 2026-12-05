<script setup>
import { computed, onBeforeUnmount, ref } from 'vue'
import axios from 'axios'
import { useI18n } from 'vue-i18n'
import { bookingError, bookingState, branchTime, plainDay, readError, readState, servicesLabel } from '@/Composables/lumora'

const props = defineProps({
    file: { type: Object, required: true },
    base: { type: String, required: true },
})
const emit = defineEmits(['refresh', 'settled', 'book', 'branch', 'reschedule', 'cancel'])
const { t, locale } = useI18n()

const tab = ref('summary')
const customer = computed(() => props.file.customer)
const zone = computed(() => props.file.branch.timezone)
let alive = true

// ملف آخر = مكوّن جديد (key)، والصحي لا يبقى في الذاكرة بعد الخروج منه.
onBeforeUnmount(() => {
    alive = false
    health.value = null
})

const tabs = computed(() => [
    ['summary', 'Summary'],
    ['bookings', 'Bookings'],
    ['addresses', 'Addresses'],
    ['emergency', 'Emergency contacts'],
    ...(props.file.can_view_health ? [['health', 'Health file']] : []),
])

// ───── الحجوزات
const items = ref([...props.file.bookings.items])
const cursor = ref(props.file.bookings.next_cursor)
const loadingMore = ref(false)
const moreFailed = ref(false)

const more = async () => {
    loadingMore.value = true
    moreFailed.value = false
    try {
        const data = readState((await axios.get(`${props.base}/bookings`, { params: { branch: props.file.branch.id, cursor: cursor.value } })).data)
        if (data.state !== 'ok') throw new Error(data.state)
        items.value.push(...data.items)
        cursor.value = data.next_cursor
    } catch {
        moreFailed.value = true
    }
    loadingMore.value = false
}

const statuses = {
    pending: ['Booking pending', 'text-amber-600'],
    confirmed: ['Confirmed', 'text-blue-600'],
    in_progress: ['In progress', 'text-blue-600'],
    completed: ['Completed', 'text-green-600'],
    cancelled: ['Cancelled', 'text-red-600'],
    no_show: ['No show', 'text-red-600'],
}
const statusLabel = (status) => (statuses[status] ? t(statuses[status][0]) : status)
const hasActions = computed(() => items.value.some((booking) => booking.can_reschedule || booking.reschedule_note || booking.can_cancel))

// ───── الملف الصحي
const health = ref(null)
const healthState = ref(null)

const open = async (name) => {
    tab.value = name
    health.value = null
    healthState.value = null
    if (name !== 'health') return

    healthState.value = 'loading'
    let answer
    try {
        answer = readState((await axios.get(`${props.base}/health`, { params: { branch: props.file.branch.id } })).data)
    } catch (error) {
        answer = readError(error)
    }
    if (!alive || tab.value !== 'health') return
    healthState.value = answer.state
    health.value = answer.state === 'ok' ? answer.health : null
}

const healthRows = computed(() => {
    const h = health.value ?? {}
    const yes = (value) => (value === true ? t('Yes') : value === false ? t('No') : null)

    return [
        ['Allergies', (h.allergies ?? []).join('، ')],
        ['Pregnant', yes(h.is_pregnant)],
        ['Pregnancy month', h.pregnancy_month],
        ['Surgeries', yes(h.has_surgeries)],
        ['Surgery notes', h.surgery_notes],
        ['Smoker', yes(h.is_smoker)],
        ['Private doctor', yes(h.has_private_doctor)],
        ['Doctor name', h.doctor_name],
        ['Doctor phone', h.doctor_phone],
        ['Hospital', h.hospital_name],
    ].filter(([, value]) => value !== null && value !== undefined && value !== '')
})

// ───── محاولة حجز لم تُعرف نتيجتها
const attempt = ref(props.file.open_attempt)
const attemptBusy = ref(false)
const attemptNote = ref('')
const notes = {
    booked: 'The appointment is booked.',
    slot_taken: 'The appointment was not booked: the time is no longer available.',
    refused: 'The appointment was not booked: Lumora refused it.',
    sending: 'The booking is still being sent. Try again in a minute.',
    expired: 'This attempt can no longer be repeated safely. Review the bookings, then close it.',
    closed: 'The attempt was closed.',
    reconnect: 'The Lumora connection needs to be renewed by the owner or a manager in Plugins.',
    forbidden: 'You are not allowed to access this conversation.',
    busy: 'Lumora is busy. Try again in a minute.',
}

const act = async (action) => {
    attemptBusy.value = true
    let answer
    try {
        answer = bookingState((await axios.post(`${props.base}/bookings/${attempt.value.uuid}/${action}`)).data)
    } catch (error) {
        answer = bookingError(error)
    }
    if (!alive) return
    attemptBusy.value = false
    attemptNote.value = t(notes[answer.state] ?? 'We still do not know whether it was booked. Try again in a minute.')
    if (['booked', 'slot_taken', 'refused', 'closed'].includes(answer.state)) {
        attempt.value = null
        emit('settled', attemptNote.value)
    }
}

// ───── الملخص
const text = (value) => (value === null || value === undefined || value === '' ? '—' : value)
const genders = { male: 'Male', female: 'Female' }
const languages = { ar: 'العربية', en: 'English' }
const country = computed(() => {
    if (!customer.value.country) return '—'
    try {
        return new Intl.DisplayNames([locale.value], { type: 'region' }).of(customer.value.country)
    } catch {
        return customer.value.country
    }
})
const addressLine = (a) => [a.address_line, a.building, a.apartment, a.street, a.district, a.city, a.region, a.postal_code, a.country].filter(Boolean).join('، ')

const summary = computed(() => [
    ['Gender', genders[customer.value.gender] ? t(genders[customer.value.gender]) : '—'],
    ['Date of birth', plainDay(customer.value.date_of_birth, locale.value)],
    ['Country', country.value],
    ['Preferred language', languages[customer.value.preferred_language] ?? text(customer.value.preferred_language)],
    ['Invitation code', text(customer.value.referral_code)],
])
const cards = computed(() => [
    ['Total bookings', text(customer.value.total_bookings)],
    ['Total spent', customer.value.total_spent === null ? '—' : Number(customer.value.total_spent).toLocaleString('en-US')],
    ['Last visit', branchTime(customer.value.last_visit_at, zone.value, locale.value, { dateStyle: 'long' })],
    ['Favorite branch', text(customer.value.favorite_branch)],
])
</script>

<template>
    <div class="space-y-4 text-sm">
        <div v-if="attempt" class="rounded-lg border border-amber-300 bg-amber-50 text-amber-900 p-3 space-y-2" role="alert">
            <p>{{ $t('We do not know whether the last booking went through. Check it before booking again.') }}
                <span dir="ltr">{{ branchTime(attempt.start_at, zone, locale) }}</span></p>
            <p v-if="attemptNote">{{ attemptNote }}</p>
            <button v-if="attempt.can_retry" type="button" :disabled="attemptBusy" class="rounded-full bg-primary text-white px-5 py-1.5 disabled:opacity-50" @click="act('retry')">{{ $t('Check now') }}</button>
            <button v-else-if="attempt.can_close" type="button" :disabled="attemptBusy" class="rounded-full border border-amber-400 px-5 py-1.5 disabled:opacity-50" @click="act('close')">{{ $t('I reviewed the bookings, close it') }}</button>
            <p v-else>{{ $t('Open the conversation it was booked from to check it.') }}</p>
        </div>

        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="flex items-center gap-3 min-w-0">
                <img v-if="customer.avatar_url" :src="customer.avatar_url" alt="" referrerpolicy="no-referrer" class="w-14 h-14 rounded-full object-cover shrink-0" />
                <div v-else class="w-14 h-14 rounded-full bg-slate-200 flex items-center justify-center text-lg shrink-0">{{ (customer.name || '?').slice(0, 1) }}</div>
                <div class="min-w-0">
                    <div class="font-semibold break-words">{{ customer.name }}</div>
                    <div class="text-slate-500" dir="ltr">{{ customer.phone }}</div>
                    <div v-if="customer.email" class="text-slate-500 break-all" dir="ltr">{{ customer.email }}</div>
                    <div class="flex flex-wrap gap-1 mt-1">
                        <span v-for="group in customer.groups" :key="`g-${group.name}`" class="rounded-full bg-red-100 text-red-900 px-2 py-0.5 text-xs">{{ group.name }}</span>
                        <span v-for="tag in customer.tags" :key="`t-${tag.name}`" class="rounded-full bg-green-100 text-green-900 px-2 py-0.5 text-xs">{{ tag.name }}</span>
                    </div>
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <select v-if="file.branches.length > 1" :value="file.branch.id" :aria-label="$t('Branch')" class="rounded-full border border-slate-300 ps-3 pe-8 py-1.5 text-sm" @change="emit('branch', $event.target.value)">
                    <option v-for="branch in file.branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option>
                </select>
                <button type="button" class="rounded-full border border-primary text-primary px-5 py-1.5" @click="emit('refresh')">{{ $t('Refresh') }}</button>
                <button v-if="file.can_book" type="button" :disabled="Boolean(attempt)" class="rounded-full bg-primary text-white px-5 py-1.5 disabled:opacity-50" @click="emit('book')">+ {{ $t('Book an appointment') }}</button>
            </div>
        </div>

        <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
            <div v-for="[label, value] in cards" :key="label" class="rounded-lg bg-slate-50 p-3">
                <div class="text-slate-500 text-xs">{{ $t(label) }}</div>
                <div class="font-semibold mt-1 break-words">{{ value }}</div>
            </div>
        </div>

        <div>
            <div class="flex gap-4 border-b overflow-x-auto" role="tablist">
                <button v-for="[name, label] in tabs" :key="name" type="button" role="tab" :aria-selected="tab === name"
                    class="pb-2 whitespace-nowrap border-b-2" :class="tab === name ? 'border-primary text-primary font-medium' : 'border-transparent text-slate-500'"
                    @click="open(name)">{{ $t(label) }}</button>
            </div>

            <div class="pt-4 min-h-[10rem]">
                <div v-if="tab === 'summary'" class="grid md:grid-cols-2 gap-6">
                    <dl class="space-y-2">
                        <div v-for="[label, value] in summary" :key="label" class="flex gap-2">
                            <dt class="font-medium">{{ $t(label) }}:</dt><dd>{{ value }}</dd>
                        </div>
                    </dl>
                    <div>
                        <div class="font-medium mb-2">{{ $t('Customer notes') }}:</div>
                        <p class="whitespace-pre-wrap break-words">{{ text(customer.notes) }}</p>
                    </div>
                </div>

                <template v-else-if="tab === 'bookings'">
                    <p v-if="items.length === 0" class="text-slate-500">{{ $t('No bookings yet.') }}</p>
                    <div v-else class="overflow-x-auto">
                        <table class="w-full min-w-[34rem] text-start">
                            <thead><tr class="border-b">
                                <th v-for="label in ['Service', 'Date', 'Branch', 'Employee', 'Status', 'Total']" :key="label" class="py-2 pe-3 text-start font-medium">{{ $t(label) }}</th>
                                <th v-if="hasActions" class="py-2 text-start font-medium"><span class="sr-only">{{ $t('Actions') }}</span></th>
                            </tr></thead>
                            <tbody>
                                <tr v-for="booking in items" :key="booking.id" class="border-b last:border-0">
                                    <td class="py-2 pe-3" :title="booking.services.join('، ')">{{ servicesLabel(booking.services) }}</td>
                                    <td class="py-2 pe-3">{{ branchTime(booking.start_at, zone, locale) }}</td>
                                    <td class="py-2 pe-3">{{ file.branch.name }}</td>
                                    <td class="py-2 pe-3">{{ booking.employees.join('، ') || '—' }}</td>
                                    <td class="py-2 pe-3" :class="statuses[booking.status]?.[1]">{{ statusLabel(booking.status) }}</td>
                                    <td class="py-2 pe-3"><span dir="ltr">{{ text(booking.total) }}</span></td>
                                    <td v-if="hasActions" class="py-2 whitespace-nowrap">
                                        <button v-if="booking.can_reschedule" type="button" :disabled="Boolean(attempt)" class="text-primary underline me-3 disabled:opacity-40" @click="emit('reschedule', booking)">{{ $t('Change time') }}</button>
                                        <span v-else-if="booking.reschedule_note === 'multi_employee'" class="block text-slate-500 text-xs mb-1 whitespace-normal">{{ $t('This booking has more than one employee. Change its time in Lumora.') }}</span>
                                        <button v-if="booking.can_cancel" type="button" class="text-red-600 underline" @click="emit('cancel', booking)">{{ $t('Cancel') }}</button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-if="moreFailed" class="text-red-600 mt-2" role="alert">{{ $t('Lumora is not available now. Try again later.') }}</p>
                    <button v-if="cursor" type="button" :disabled="loadingMore" class="mt-3 text-primary underline disabled:opacity-50" @click="more">{{ $t('Show more') }}</button>
                </template>

                <template v-else-if="tab === 'addresses'">
                    <p v-if="customer.addresses.length === 0" class="text-slate-500">{{ $t('No addresses.') }}</p>
                    <ul class="space-y-2">
                        <li v-for="(address, i) in customer.addresses" :key="i" class="rounded-lg bg-slate-50 p-3">
                            <div class="font-medium">{{ address.label || address.type }}</div>
                            <div class="text-slate-600">{{ addressLine(address) }}</div>
                            <div v-if="address.additional_info" class="text-slate-500">{{ address.additional_info }}</div>
                        </li>
                    </ul>
                </template>

                <template v-else-if="tab === 'emergency'">
                    <p v-if="customer.emergency_contacts.length === 0" class="text-slate-500">{{ $t('No emergency contacts.') }}</p>
                    <ul class="space-y-2">
                        <li v-for="(person, i) in customer.emergency_contacts" :key="i" class="rounded-lg bg-slate-50 p-3">
                            <div class="font-medium">{{ person.name }} <span v-if="person.relation" class="text-slate-500">({{ person.relation }})</span></div>
                            <div class="text-slate-600" dir="ltr">{{ person.phone }}</div>
                        </li>
                    </ul>
                </template>

                <template v-else-if="tab === 'health'">
                    <p v-if="healthState === 'loading'" class="text-slate-500" role="status">{{ $t('Loading') }}…</p>
                    <p v-else-if="healthState !== 'ok'" class="text-red-600" role="alert">{{ $t('The health file could not be opened.') }}</p>
                    <p v-else-if="healthRows.length === 0" class="text-slate-500">{{ $t('The health file is empty.') }}</p>
                    <dl v-else class="space-y-2">
                        <div v-for="[label, value] in healthRows" :key="label" class="flex gap-2"><dt class="font-medium">{{ $t(label) }}:</dt><dd class="break-words">{{ value }}</dd></div>
                    </dl>
                </template>
            </div>
        </div>
    </div>
</template>

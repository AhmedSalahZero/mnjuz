<script setup>
/**
 * إضافة جهة الاتصال إلى عملاء لامورا. الرقم يأخذه الخادم من جهة الاتصال،
 * والنموذج لا يرسله.
 */
import { computed, onBeforeUnmount, ref } from 'vue'
import axios from 'axios'
import { useI18n } from 'vue-i18n'
import { bookingError, bookingMessages, bookingState } from '@/Composables/lumora'

const props = defineProps({
    base: { type: String, required: true },
    branches: { type: Array, required: true },
    contact: { type: Object, required: true },
})
const emit = defineEmits(['back', 'created'])
const { t } = useI18n()

let alive = true
onBeforeUnmount(() => { alive = false })

const name = ref([props.contact.first_name, props.contact.last_name].filter(Boolean).join(' ').trim())
const gender = ref('')
const language = ref('')
const branch = ref(props.branches[0]?.id ?? '')
const sending = ref(false)
const result = ref(null)
const errors = ref({})

const send = async () => {
    if (sending.value) return
    sending.value = true
    errors.value = {}
    result.value = null
    let answer
    try {
        answer = bookingState((await axios.post(`${props.base}/clients`, {
            branch: branch.value,
            name: name.value.trim(),
            gender: gender.value || null,
            language: language.value || null,
        })).data)
    } catch (error) {
        answer = bookingError(error)
    }
    if (!alive) return
    sending.value = false

    if (answer.state === 'invalid') {
        errors.value = answer.errors

        return
    }
    if (answer.state === 'created') {
        emit('created', branch.value)

        return
    }
    result.value = answer
}

const messages = {
    unknown: 'We do not know whether the customer was added. Refresh the file in a minute before adding again.',
    refused: 'Lumora refused the customer details. Check them and try again.',
}
const refusal = computed(() => (result.value ? t(messages[result.value.state] ?? bookingMessages[result.value.state] ?? 'Lumora is not available now. Try again later.') : ''))
const errorList = computed(() => Object.values(errors.value).flat())
</script>

<template>
    <div class="space-y-4 text-sm text-start">
        <div class="flex items-center justify-between">
            <h3 class="text-base font-semibold">{{ $t('Add the customer to Lumora') }}</h3>
            <button v-if="!sending" type="button" class="text-slate-500 underline" @click="emit('back')">{{ $t('Back') }}</button>
        </div>

        <p v-if="refusal" class="text-red-600" role="alert">{{ refusal }}</p>
        <ul v-if="errorList.length" class="text-red-600 list-disc ps-5" role="alert"><li v-for="error in errorList" :key="error">{{ error }}</li></ul>

        <label class="block">
            <span class="font-medium block mb-1">{{ $t('Name') }}</span>
            <input v-model="name" type="text" maxlength="150" class="w-full rounded-lg border px-3 py-2" />
        </label>
        <div class="block">
            <span class="font-medium block mb-1">{{ $t('Phone') }}</span>
            <div class="rounded-lg bg-slate-50 px-3 py-2" dir="ltr">{{ contact.formatted_phone_number }}</div>
        </div>
        <label v-if="branches.length > 1" class="block">
            <span class="font-medium block mb-1">{{ $t('Branch') }}</span>
            <select v-model="branch" class="w-full rounded-lg border px-3 py-2">
                <option v-for="item in branches" :key="item.id" :value="item.id">{{ item.name }}</option>
            </select>
        </label>
        <div class="grid grid-cols-2 gap-3">
            <label class="block">
                <span class="block mb-1">{{ $t('Gender') }}</span>
                <select v-model="gender" class="w-full rounded-lg border px-3 py-2">
                    <option value="">{{ $t('Not set') }}</option>
                    <option value="female">{{ $t('Female') }}</option>
                    <option value="male">{{ $t('Male') }}</option>
                </select>
            </label>
            <label class="block">
                <span class="block mb-1">{{ $t('Preferred language') }}</span>
                <select v-model="language" class="w-full rounded-lg border px-3 py-2">
                    <option value="">{{ $t('Not set') }}</option>
                    <option value="ar">العربية</option>
                    <option value="en">English</option>
                </select>
            </label>
        </div>

        <button type="button" :disabled="sending || !name.trim() || !branch" class="block mx-auto w-full md:w-1/2 rounded-full bg-primary text-white py-2 disabled:opacity-40" @click="send">
            {{ sending ? $t('Sending…') : $t('Add to Lumora') }}
        </button>
    </div>
</template>

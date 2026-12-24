<script setup>
/** قواعد سلة: حدث في المتجر ← قالب واتساب بعد مدة، وزرا تأكيد الدفع عند الاستلام. */
import { computed, nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Link, router, useForm } from '@inertiajs/vue3'
import SettingLayout from './Layout.vue'
import AlertModal from '@/Components/AlertModal.vue'
import { localTime } from '@/Composables/lumora'
import { delayMinutes, delayParts, delayText, runStatuses as statusLabels } from '@/Composables/lumoraRules'
import { buttonActions, buttonsFor, buttonTexts, eventLabels, fieldLabels, keepKnownFields, money, runReason, waitsForMorning } from '@/Composables/salla'

const props = defineProps({
    rules: { type: Array, default: () => [] },
    templates: { type: Array, default: () => [] },
    events: { type: Array, default: () => [] },
    contactFields: { type: Array, default: () => [] },
    // الحدث ← قيمه المتاحة للقالب.
    fields: { type: Object, default: () => ({}) },
    report: { type: Object, default: null },
    maxDelay: { type: Number, default: 10080 },
    runs: { type: Array, default: () => [] },
    modules: { type: Array, default: () => [] },
})

const editing = ref(null) // null | 'new' | uuid
const removing = ref(null)
const delay = ref({ amount: 0, unit: 'minutes' })
const formBox = ref(null)
const nameInput = ref(null)

const blank = () => ({
    name: '', event: 'cod_confirm', template_id: null, variables: [], buttons: {}, button_texts: {},
    delay_minutes: 0, notify_phone: '', is_active: true,
})
const form = useForm(blank())
const fields = computed(() => props.fields[form.event] ?? [])

const template = computed(() => props.templates.find((t) => t.id === form.template_id) ?? null)
const templateName = (id) => props.templates.find((t) => t.id === id)?.name ?? null

const pickTemplate = () => {
    const count = template.value?.variables ?? 0
    form.variables = Array.from({ length: count }, (_, i) => form.variables[i] ?? { source: 'salla', value: fields.value[i] ?? 'customer' })
    resetButtons()
}

const resetButtons = () => {
    form.buttons = buttonsFor(template.value?.buttons)
    form.button_texts = buttonTexts(template.value?.buttons)
}

const eventChanged = () => {
    form.variables = keepKnownFields(form.variables, fields.value)
}

const sourceChanged = (variable) => {
    variable.value = variable.source === 'contact' ? (props.contactFields[0]?.id ?? '') : variable.source === 'salla' ? 'customer' : ''
}

const open = (rule = null) => {
    form.clearErrors()
    if (rule) {
        form.defaults({ ...rule, buttons: buttonsFor(props.templates.find((t) => t.id === rule.template_id)?.buttons, rule.event === 'cod_confirm' ? rule.buttons : null), button_texts: buttonTexts(props.templates.find((t) => t.id === rule.template_id)?.buttons), variables: rule.variables.map((v) => ({ ...v })), notify_phone: rule.notify_phone ?? '' })
        form.reset()
        delay.value = delayParts(rule.delay_minutes)
        editing.value = rule.uuid
    } else {
        form.defaults(blank())
        form.reset()
        delay.value = { amount: 0, unit: 'minutes' }
        editing.value = 'new'
    }
    // الفورم تحت القائمة: مع قواعد كثيرة كان يفتح خارج الشاشة.
    nextTick(() => {
        formBox.value?.scrollIntoView({ block: 'start' })
        nameInput.value?.focus({ preventScroll: true })
    })
}

// القالب تغيّر والصفحة مفتوحة: الاختيار القديم لا يخص الأزرار الجديدة.
const buttonsMoved = () => {
    if (JSON.stringify(form.button_texts) !== JSON.stringify(buttonTexts(template.value?.buttons))) resetButtons()
}

const save = () => {
    form.delay_minutes = delayMinutes(delay.value)
    const options = { preserveScroll: true, onSuccess: () => { editing.value = null }, onError: buttonsMoved }
    editing.value === 'new'
        ? form.post('/settings/plugins/salla/automations', options)
        : form.put(`/settings/plugins/salla/automations/${editing.value}`, options)
}

const remove = () => {
    const uuid = removing.value
    router.delete(`/settings/plugins/salla/automations/${uuid}`, { preserveScroll: true, onSuccess: () => { if (editing.value === uuid) editing.value = null }, onFinish: () => { removing.value = null } })
}

const { locale: i18nLocale } = useI18n()
const language = computed(() => String(i18nLocale.value).slice(0, 2))
const when = (value) => value ? localTime(value, language.value) : '—'
</script>

<template>
    <SettingLayout :modules="props.modules">
        <div class="md:min-h-[90vh]">
            <div class="flex justify-center items-start">
                <div class="md:w-[60em] w-full space-y-4 mb-8 text-sm">
                    <Link href="/settings/plugins/salla" class="inline-flex items-center gap-1 text-slate-500 hover:text-slate-700">
                        <span aria-hidden="true">‹</span><span>{{ $t('Salla') }}</span>
                    </Link>

                    <section class="bg-white border border-slate-200 rounded-lg p-4 space-y-3">
                        <div class="flex items-center gap-3 flex-wrap">
                            <div class="min-w-0 flex-1">
                                <h4 class="text-[16px]">{{ $t('Salla rules') }}</h4>
                                <p class="text-slate-500 mt-0.5">{{ $t('When something happens in your Salla store, send a WhatsApp template.') }}</p>
                            </div>
                            <button v-if="editing === null" type="button" class="bg-primary text-white px-4 py-2 rounded-lg shrink-0" :disabled="!templates.length" @click="open()">{{ $t('Add rule') }}</button>
                        </div>
                        <p class="text-xs bg-amber-50 text-amber-800 border border-amber-200 rounded-md px-3 py-2">{{ $t('If Salla already sends your customers these updates, turn them off in Salla so the customer does not get the same message twice.') }}</p>
                        <p v-if="!templates.length" class="text-xs text-amber-700">{{ $t('No template can be used yet. A rule needs an approved template without a media header or variable buttons.') }}</p>

                        <ul v-if="rules.length" class="divide-y divide-slate-100 border-t border-slate-100">
                            <li v-for="rule in rules" :key="rule.uuid" class="py-3 flex items-center gap-3 flex-wrap">
                                <div class="min-w-0 flex-1">
                                    <p class="truncate">{{ rule.name }}</p>
                                    <p class="text-xs text-slate-500 mt-0.5">
                                        {{ $t(eventLabels[rule.event]) }} · {{ $t(delayText(rule.delay_minutes), { n: delayParts(rule.delay_minutes).amount }) }} · <span v-if="templateName(rule.template_id)" dir="ltr">{{ templateName(rule.template_id) }}</span><span v-else class="text-amber-700">{{ $t('The template is no longer available.') }}</span>
                                    </p>
                                </div>
                                <span class="text-xs px-2 py-1 rounded-full shrink-0" :class="rule.is_active ? 'bg-green-50 text-green-700' : 'bg-slate-100 text-slate-500'">{{ rule.is_active ? $t('Active') : $t('Inactive') }}</span>
                                <button type="button" class="text-xs px-3 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 shrink-0" @click="open(rule)">{{ $t('Edit') }}</button>
                                <button type="button" class="text-xs px-3 py-1.5 rounded-lg border border-red-200 text-red-600 hover:bg-red-50 shrink-0" @click="removing = rule.uuid">{{ $t('Delete') }}</button>
                            </li>
                        </ul>
                        <p v-else-if="editing === null" class="text-slate-500">{{ $t('No rules yet.') }}</p>
                    </section>

                    <form v-if="editing !== null" ref="formBox" class="scroll-mt-4 bg-white border border-slate-200 rounded-lg p-4 space-y-4" @submit.prevent="save">
                        <h4 class="text-[15px]">{{ editing === 'new' ? $t('Add rule') : $t('Edit rule') }}</h4>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <label class="block">
                                <span class="block text-xs text-slate-600 mb-1">{{ $t('Name') }}</span>
                                <input ref="nameInput" v-model="form.name" type="text" maxlength="100" class="w-full border border-slate-200 rounded-lg px-3 py-2" />
                                <span v-if="form.errors.name" class="text-xs text-red-600 mt-1 block" role="alert">{{ form.errors.name }}</span>
                            </label>
                            <label class="block">
                                <span class="block text-xs text-slate-600 mb-1">{{ $t('When') }}</span>
                                <select v-model="form.event" class="w-full border border-slate-200 rounded-lg px-3 py-2" @change="eventChanged">
                                    <option v-for="event in events" :key="event" :value="event">{{ $t(eventLabels[event]) }}</option>
                                </select>
                                <span v-if="form.errors.event" class="text-xs text-red-600 mt-1 block" role="alert">{{ form.errors.event }}</span>
                            </label>
                        </div>

                        <label v-if="form.event === 'new_order'" class="block">
                            <span class="block text-xs text-slate-600 mb-1">{{ $t('Send the message to this number') }}</span>
                            <input v-model="form.notify_phone" type="tel" dir="ltr" maxlength="32" placeholder="9665XXXXXXXX" class="w-full border border-slate-200 rounded-lg px-3 py-2" />
                            <span v-if="form.errors.notify_phone" class="text-xs text-red-600 mt-1 block" role="alert">{{ form.errors.notify_phone }}</span>
                        </label>

                        <div class="space-y-1">
                            <span class="block text-xs text-slate-600">{{ $t('Send') }}</span>
                            <div class="flex items-center gap-2 flex-wrap">
                                <input v-model.number="delay.amount" type="number" min="0" :aria-label="$t('Delay')" class="w-24 border border-slate-200 rounded-lg px-3 py-2" />
                                <select v-model="delay.unit" :aria-label="$t('Unit')" class="border border-slate-200 rounded-lg px-3 py-2">
                                    <option value="minutes">{{ $t('minutes') }}</option>
                                    <option value="hours">{{ $t('hours') }}</option>
                                    <option value="days">{{ $t('days') }}</option>
                                </select>
                                <span class="text-slate-500">{{ $t('after that (0 = right away, up to 7 days)') }}</span>
                            </div>
                            <span v-if="waitsForMorning(form.event)" class="text-xs text-slate-500 block">{{ $t('A message due between 10 pm and 9 am waits until 9 am.') }}</span>
                            <span v-if="form.errors.delay_minutes" class="text-xs text-red-600 block" role="alert">{{ form.errors.delay_minutes }}</span>
                        </div>

                        <label class="block">
                            <span class="block text-xs text-slate-600 mb-1">{{ $t('Template') }}</span>
                            <select v-model="form.template_id" class="w-full border border-slate-200 rounded-lg px-3 py-2" @change="pickTemplate">
                                <option :value="null" disabled>{{ $t('Choose a template') }}</option>
                                <option v-for="item in templates" :key="item.id" :value="item.id">{{ item.name }} ({{ item.language }})</option>
                            </select>
                            <span v-if="form.errors.template_id" class="text-xs text-red-600 mt-1 block" role="alert">{{ form.errors.template_id }}</span>
                        </label>
                        <p v-if="template" class="text-xs bg-slate-50 border border-slate-100 rounded-md px-3 py-2 whitespace-pre-line break-words" dir="auto">{{ template.body }}</p>

                        <div v-if="form.variables.length" class="space-y-2">
                            <span class="block text-xs text-slate-600">{{ $t('Template variables') }}</span>
                            <div v-for="(variable, i) in form.variables" :key="i" class="flex items-center gap-2 flex-wrap">
                                <span class="w-10 text-slate-500 shrink-0" dir="ltr">{{ '{' + '{' + (i + 1) + '}' + '}' }}</span>
                                <select v-model="variable.source" :aria-label="$t('Source')" class="border border-slate-200 rounded-lg px-3 py-2" @change="sourceChanged(variable)">
                                    <option value="salla">{{ $t('Salla') }}</option>
                                    <option value="contact">{{ $t('Contact') }}</option>
                                    <option value="text">{{ $t('Fixed text') }}</option>
                                </select>
                                <select v-if="variable.source === 'salla'" v-model="variable.value" :aria-label="$t('Value')" class="min-w-0 flex-1 border border-slate-200 rounded-lg px-3 py-2">
                                    <option v-for="field in fields" :key="field" :value="field">{{ $t(fieldLabels[field]) }}</option>
                                </select>
                                <select v-else-if="variable.source === 'contact'" v-model="variable.value" :aria-label="$t('Value')" class="min-w-0 flex-1 border border-slate-200 rounded-lg px-3 py-2">
                                    <option v-for="field in contactFields" :key="field.id" :value="field.id">{{ field.label }}</option>
                                </select>
                                <input v-else v-model="variable.value" type="text" maxlength="200" :aria-label="$t('Value')" class="min-w-0 flex-1 border border-slate-200 rounded-lg px-3 py-2" />
                                <span v-if="form.errors[`variables.${i}.value`]" class="text-xs text-red-600 basis-full" role="alert">{{ form.errors[`variables.${i}.value`] }}</span>
                            </div>
                            <span v-if="form.errors.variables" class="text-xs text-red-600 block" role="alert">{{ form.errors.variables }}</span>
                        </div>

                        <div v-if="form.event === 'cod_confirm' && template" class="space-y-2">
                            <span class="block text-xs text-slate-600">{{ $t('What each template button does') }}</span>
                            <p v-if="!template.buttons.length" class="text-xs text-amber-700">{{ $t('This template has no quick reply buttons. Choose one with a confirm button.') }}</p>
                            <div v-for="button in template.buttons" :key="button.index" class="flex items-center gap-2 flex-wrap">
                                <span class="min-w-0 flex-1 truncate" dir="auto">{{ button.text }}</span>
                                <select v-model="form.buttons[button.index]" :aria-label="button.text" class="min-w-0 flex-1 border border-slate-200 rounded-lg px-3 py-2">
                                    <option :value="null">{{ $t('Nothing') }}</option>
                                    <option v-for="(label, action) in buttonActions" :key="action" :value="action">{{ $t(label) }}</option>
                                </select>
                                <span v-if="form.errors[`buttons.${button.index}`]" class="text-xs text-red-600 basis-full" role="alert">{{ form.errors[`buttons.${button.index}`] }}</span>
                            </div>
                            <span v-if="form.errors.buttons" class="text-xs text-red-600 block" role="alert">{{ form.errors.buttons }}</span>
                            <p class="text-xs text-slate-500">{{ $t('Confirm moves the order to "In progress" in Salla. Cancel only tells your team in the conversation.') }}</p>
                        </div>

                        <label class="flex items-center gap-2">
                            <input v-model="form.is_active" type="checkbox" />
                            <span>{{ $t('Active') }}</span>
                        </label>

                        <div class="flex items-center gap-2">
                            <button type="submit" :disabled="form.processing || !form.template_id" class="bg-primary text-white px-4 py-2 rounded-lg disabled:opacity-50">{{ $t('Save') }}</button>
                            <button type="button" class="px-4 py-2 rounded-lg border border-slate-200" @click="editing = null">{{ $t('Cancel') }}</button>
                        </div>
                    </form>

                    <section v-if="report" class="bg-white border border-slate-200 rounded-lg p-4 space-y-3">
                        <h4 class="text-[15px]">{{ $t('Abandoned carts in the last {days} days', { days: report.days }) }}</h4>
                        <dl class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div class="bg-slate-50 rounded-lg p-3"><dt class="text-xs text-slate-500">{{ $t('Carts messaged') }}</dt><dd class="text-lg mt-1">{{ report.sent }}</dd></div>
                            <div class="bg-slate-50 rounded-lg p-3"><dt class="text-xs text-slate-500">{{ $t('Became an order after the message') }}</dt><dd class="text-lg mt-1">{{ report.purchased }}</dd></div>
                            <div class="bg-slate-50 rounded-lg p-3">
                                <dt class="text-xs text-slate-500">{{ $t('Order value') }}</dt>
                                <dd v-for="total in report.totals" :key="total.currency" class="text-lg mt-1">{{ money(total, language) }}</dd>
                                <dd v-if="!report.totals.length" class="text-lg mt-1">—</dd>
                            </div>
                        </dl>
                        <p class="text-xs text-slate-500">{{ $t('Counts carts bought within 3 days of the message. An order cancelled later is still counted.') }}</p>
                    </section>

                    <section class="bg-white border border-slate-200 rounded-lg p-4 space-y-3">
                        <h4 class="text-[15px]">{{ $t('Last messages') }}</h4>
                        <p v-if="!runs.length" class="text-slate-500">{{ $t('Nothing yet.') }}</p>
                        <div v-else class="overflow-x-auto">
                            <table class="w-full text-xs">
                                <thead class="text-slate-500 text-start">
                                    <tr>
                                        <th class="text-start font-normal py-2 pe-3">{{ $t('Rule') }}</th>
                                        <th class="text-start font-normal py-2 pe-3">{{ $t('Order') }}</th>
                                        <th class="text-start font-normal py-2 pe-3">{{ $t('Status') }}</th>
                                        <th class="text-start font-normal py-2">{{ $t('Time') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    <tr v-for="run in runs" :key="run.id">
                                        <td class="py-2 pe-3">{{ run.rule ?? '—' }}</td>
                                        <td class="py-2 pe-3" ><bdi>{{ run.reference ?? run.customer ?? '—' }}</bdi></td>
                                        <td class="py-2 pe-3">
                                            <span class="px-2 py-0.5 rounded-full" :class="statusLabels[run.status]?.[1]">{{ $t(statusLabels[run.status]?.[0] ?? run.status) }}</span>
                                            <span v-if="run.reason" class="block text-slate-500 mt-1">{{ $t(runReason(run.status, run.reason)) }}</span>
                                        </td>
                                        <td class="py-2 whitespace-nowrap">{{ when(run.sent_at ?? run.due_at) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            </div>
        </div>

        <AlertModal :modelValue="removing !== null" :label="$t('Delete')" :description="$t('Delete this rule? Messages still waiting will not be sent.')" @update:modelValue="(v) => { if (!v) removing = null }" @confirm="remove" />
    </SettingLayout>
</template>

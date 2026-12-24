<script setup>
/**
 * طلبات العميل من سلة. تُقرأ عند الفتح، والشحنات عند فتح الطلب.
 *
 * كل طلب مربوط بمحادثته: رد محادثة أُغلقت يُرمى، والنافذة تُقفل مع الانتقال.
 */
import { ref, watch } from 'vue'
import axios from 'axios'
import { useI18n } from 'vue-i18n'
import Modal from '@/Components/Modal.vue'
import { localTime, readError, readState } from '@/Composables/lumora'
import { canRetry, money, orderMessage, shipmentMessage, statusTone } from '@/Composables/salla'
import { useRtl } from '@/Composables/useRtl'

const props = defineProps({
    isOpen: Boolean,
    contact: { type: Object, required: true },
})
const emit = defineEmits(['close'])
const { locale } = useI18n()
// النافذة تُرسم خارج AppLayout، فلا ترث اتجاهه.
const { isRtl } = useRtl()
const language = () => String(locale.value).slice(0, 2)

const loading = ref(false)
const answer = ref(null)
const opened = ref(null)
// رقم الطلب ← رد شحناته، أو null وهو يُقرأ.
const shipments = ref({})
let request = 0

const reset = () => {
    request++
    loading.value = false
    answer.value = null
    opened.value = null
    shipments.value = {}
}

const read = async (path) => {
    try {
        return readState((await axios.get(`/chats/${props.contact.uuid}/salla/orders${path}`)).data)
    } catch (error) {
        return readError(error)
    }
}

const load = async () => {
    reset()
    const mine = request
    loading.value = true
    const result = await read('')
    if (mine !== request) return
    answer.value = result
    loading.value = false
}

const readShipments = async (id) => {
    const mine = request
    shipments.value[id] = null
    const result = await read(`/${id}`)
    if (mine === request) shipments.value[id] = result
}

const toggle = (id) => {
    opened.value = opened.value === id ? null : id
    if (opened.value !== null && !(id in shipments.value)) readShipments(id)
}

watch(() => props.contact.uuid, () => { reset(); emit('close') })
watch(() => props.isOpen, (open) => { open ? load() : reset() }, { immediate: true })
</script>

<template>
    <Modal :isOpen="isOpen" :label="$t('Salla orders')" :closeBtn="true" maxWidth="max-w-2xl" @close="emit('close')">
        <div class="pt-4 text-start text-sm" :dir="isRtl ? 'rtl' : 'ltr'" data-salla-orders>
            <div v-if="loading" class="py-16 text-center text-slate-500" role="status">{{ $t('Loading') }}…</div>

            <div v-else-if="answer && answer.state !== 'ok'" class="text-center space-y-4 py-6" role="alert">
                <p class="text-slate-600">{{ $t(orderMessage(answer.state)) }}</p>
                <button v-if="canRetry(answer.state)" type="button" class="rounded-lg border border-slate-200 hover:bg-slate-50 px-6 py-2" @click="load">{{ $t('Refresh') }}</button>
            </div>

            <p v-else-if="answer && !answer.orders.length" class="py-10 text-center text-slate-500">{{ $t('This customer has no orders in Salla yet.') }}</p>

            <template v-else-if="answer">
                <p class="text-xs text-slate-500 mb-3">{{ $t('The last {count} orders at most.', { count: 10 }) }}</p>
                <ul class="space-y-3 max-h-[65vh] overflow-y-auto p-1">
                    <li v-for="order in answer.orders" :key="order.id" class="border border-slate-200 rounded-lg p-3 space-y-2">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="font-medium"><bdi>#{{ order.reference }}</bdi></span>
                            <span class="text-xs px-2 py-0.5 rounded-full" :class="statusTone(order.slug)">{{ order.status }}</span>
                            <span class="ms-auto font-medium">{{ money(order.total, language()) }}</span>
                        </div>
                        <p class="text-xs text-slate-500">{{ localTime(order.date, language()) }}</p>
                        <p class="text-slate-700 break-words"><template v-for="(item, i) in order.items" :key="i"><template v-if="i">{{ language() === 'ar' ? '، ' : ', ' }}</template><bdi>{{ item.name }}</bdi><template v-if="item.quantity > 1"> × {{ item.quantity }}</template></template></p>
                        <div class="flex items-center gap-2 flex-wrap">
                            <button type="button" class="text-xs px-3 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50" :aria-expanded="opened === order.id" @click="toggle(order.id)">{{ $t('Shipping') }}</button>
                            <a v-if="order.url" :href="order.url" target="_blank" rel="noopener noreferrer" class="text-xs px-3 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50">{{ $t('Open in Salla') }}</a>
                        </div>
                        <div v-if="opened === order.id" class="border-t border-slate-100 pt-2 text-xs">
                            <p v-if="!shipments[order.id]" class="text-slate-500" role="status">{{ $t('Loading') }}…</p>
                            <p v-else-if="shipments[order.id].state !== 'ok'" class="text-slate-600" role="alert">
                                {{ $t(shipmentMessage(shipments[order.id].state)) }}
                                <button type="button" class="underline ms-1" @click="readShipments(order.id)">{{ $t('Refresh') }}</button>
                            </p>
                            <p v-else-if="!shipments[order.id].shipments.length" class="text-slate-500">{{ $t('No shipment yet.') }}</p>
                            <ul v-else class="space-y-1">
                                <li v-for="shipment in shipments[order.id].shipments" :key="shipment.id" class="flex items-center gap-2 flex-wrap">
                                    <span>{{ shipment.courier ?? $t('Shipment') }}</span>
                                    <bdi v-if="shipment.number" class="text-slate-500">{{ shipment.number }}</bdi>
                                    <a v-if="shipment.url" :href="shipment.url" target="_blank" rel="noopener noreferrer" class="text-primary underline">{{ $t('Track the shipment') }}</a>
                                    <span v-else class="text-slate-500">{{ $t('No tracking link yet.') }}</span>
                                </li>
                            </ul>
                        </div>
                    </li>
                </ul>
            </template>
        </div>
    </Modal>
</template>

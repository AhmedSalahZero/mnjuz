<script lang="ts" setup>
import { computed, ref, watch } from 'vue'
import { Handle, Position, useNode } from '@vue-flow/core'
import FormInput from '@/Components/FormInput.vue';
import FormSelect from '@/Components/FormSelect.vue';
import FormTextArea from '@/Components/FormTextArea.vue';
import ChannelPicker from '@/Components/ChannelPicker.vue';
import type { NodeProps } from '@vue-flow/core'
import { usePage } from '@inertiajs/vue3'
import { useTrans } from '@/Composables/useTrans'
import { DEFAULT_RERUN, rerunFromMinutes, rerunToMinutes } from '../flowRerun.js'

const trans = useTrans()

const props = defineProps<NodeProps>()
const input1 = ref(props.data.metadata?.fields["type"] || '')
const input2 = ref(props.data.metadata?.fields["keywords"] || '')
// «إعادة تشغيل المسار لجهة الاتصال»: من يراسل بعد انقطاع بهذه المدة يبدأ
// المسار له من جديد. تخصّ المحفّزين اللذين يشتغلان مرّة واحدة؛ keywords يعيد
// نفسه بالكلمة أصلاً. المحفوظ fields.timeout بالدقائق كما كان (flowRerun.js)،
// والعرض بالساعات.
const savedRerun = rerunFromMinutes(props.data.metadata?.fields?.timeout)
const rerunEnabled = ref(savedRerun.enabled)
const rerunAmount = ref<number | string>(savedRerun.amount)
const rerunUnit = ref<string>(savedRerun.unit)
const rerunMinutes = () => rerunToMinutes({ enabled: rerunEnabled.value, amount: rerunAmount.value, unit: rerunUnit.value })

// القنوات التي يبدأ عليها الـ flow (واتساب، تيليجرام، المحادثة المباشرة).
// المسار المحفوظ قبل اختيارها لا يحملها في العقدة، فتُقرأ من عمود الـ flow،
// وإلا فكل القنوات.
const page = usePage()
const channelOptions = computed(() => (page.props.automationChannels as Array<{ value: string, label: string }>) || [])
const initialChannels = () => {
  const available = channelOptions.value.map((c) => c.value)
  const saved = props.data.metadata?.fields?.channels ?? (page.props.flow as any)?.channels

  return Array.isArray(saved) ? available.filter((c) => saved.includes(c)) : available
}
const input4 = ref<string[]>(initialChannels())

const timeoutTriggers = ['first_message', 'new_contact']
const supportsTimeout = computed(() => timeoutTriggers.includes(input1.value))
// مفعّل بلا مدة صالحة: لا يُحفظ شيء، فيُنبَّه كبقية الحقول الناقصة.
const rerunIncomplete = computed(() => supportsTimeout.value && rerunEnabled.value && rerunMinutes() === null)
const rerunCheckboxId = `flow-rerun-${props.id}`

const writeFields = () => {
  node.node.data.metadata.fields = {
    ...node.node.data.metadata.fields,
    type: input1.value,
    keywords: input1.value === 'keywords' ? input2.value : null,
    timeout: supportsTimeout.value ? rerunMinutes() : null,
    channels: input4.value,
  }
}

watch(input1, () => {
  // تغيير المحفّز يُسقط ما لا يخصّه، وإلا بقيت مهلة محفوظة على flow صار
  // بالكلمات المفتاحية فتعمل من حيث لا يراها أحد.
  if (input1.value !== 'keywords') input2.value = ''
  if (!supportsTimeout.value) rerunEnabled.value = false
  writeFields()
})

watch(input2, writeFields)
watch(rerunEnabled, (enabled) => {
  // التفعيل بعد مسح المدة يعيد الاقتراح بدل حقلٍ فارغ.
  if (enabled && rerunMinutes() === null) {
    rerunAmount.value = DEFAULT_RERUN.amount
    rerunUnit.value = DEFAULT_RERUN.unit
  }
  writeFields()
})
watch([rerunAmount, rerunUnit], writeFields)
watch(input4, writeFields)
const options = ref([
  { value: 'new_contact', label: trans('New contact') },
  { value: 'first_message', label: trans('First-Time Message Only') },
  { value: 'keywords', label: trans('Text contains specific keywords') }
]);
const rerunUnitOptions = [
  { value: 'hours', label: trans('Hours') },
  { value: 'minutes', label: trans('Minutes') },
]



const handleConnectable: HandleConnectableFunc = (node, connectedEdges) => {
  // only allow connections if the node has 0 connections
  return connectedEdges.length <= 0
}

const node = useNode()
</script>

<template>
  <div class="max-w-[520px] rounded-sm border border-gray-200 bg-white p-3 shadow-md">
    <div class="flex flex-col gap-y-4">
      <div class="flex justify-between">
        <div class="flex items-center gap-x-2">
          <img src="~@/assets/images/icon_Start.png" class="h-4 w-4" alt="" />
          <div class="flex flex-col gap-y-1">
            <p class="text-sm text-gray-500">{{ $t('Trigger') }}</p>
          </div>
        </div>
      </div>

      <!-- بلا محفّز كان المسار يُنشر ولا يعمل أبدًا -->
      <div v-if="!input1 || (input1 === 'keywords' && input2 == '') || input4.length === 0 || rerunIncomplete" class="flex items-center gap-x-2 bg-red-500 text-white rounded-md px-2 py-2">
        <span>
          <svg xmlns="http://www.w3.org/2000/svg" width="1em" height="1em" viewBox="0 0 24 24"><g fill="none"><path d="m12.593 23.258l-.011.002l-.071.035l-.02.004l-.014-.004l-.071-.035q-.016-.005-.024.005l-.004.01l-.017.428l.005.02l.01.013l.104.074l.015.004l.012-.004l.104-.074l.012-.016l.004-.017l-.017-.427q-.004-.016-.017-.018m.265-.113l-.013.002l-.185.093l-.01.01l-.003.011l.018.43l.005.012l.008.007l.201.093q.019.005.029-.008l.004-.014l-.034-.614q-.005-.018-.02-.022m-.715.002a.02.02 0 0 0-.027.006l-.006.014l-.034.614q.001.018.017.024l.015-.002l.201-.093l.01-.008l.004-.011l.017-.43l-.003-.012l-.01-.01z"/><path fill="currentColor" d="m13.299 3.148l8.634 14.954a1.5 1.5 0 0 1-1.299 2.25H3.366a1.5 1.5 0 0 1-1.299-2.25l8.634-14.954c.577-1 2.02-1 2.598 0M12 15a1 1 0 1 0 0 2a1 1 0 0 0 0-2m0-7a1 1 0 0 0-.993.883L11 9v4a1 1 0 0 0 1.993.117L13 13V9a1 1 0 0 0-1-1"/></g></svg>
        </span>
        <span class="text-sm">{{ $t('Please fill all the required fields') }}</span>
      </div>

      <span class="text-sm text-gray-500">{{ $t('Define the input parameters to trigger the workflow, to ensure that') }} <br> {{ $t('accurate information is captured in the conversation flow.') }}</span>

      <div class="rounded-md bg-muted">
        <div class="mb-4">
          <label class="text-sm mb-2">{{ $t('Starting Step') }}</label>
          <FormSelect v-model="input1" :name="''" :type="'text'" :optionClassName="'h-32'"  :options="options" :class="'col-span-4'"/>
        </div>
        <div v-if="input1 === 'keywords'">
          <label class="text-sm mb-2"><span class="text-red-500">*</span> {{ $t('Trigger keywords') }}</label>
          <FormTextArea v-model="input2" :name="''" :placeholder="$t('Enter keywords separated by a comma')" :type="'text'" :class="'col-span-4'"/>
        </div>
        <div :class="input1 === 'keywords' ? 'mt-4' : ''">
          <label class="text-sm mb-2"><span class="text-red-500">*</span> {{ $t('Channels') }}</label>
          <ChannelPicker v-model="input4" :options="channelOptions" class="mt-1" />
          <p class="mt-1 text-xs text-gray-500">{{ $t('The flow starts only for customers who write on these channels') }}</p>
        </div>
        <div v-if="supportsTimeout" class="mt-4">
          <div class="flex items-center gap-x-2">
            <input :id="rerunCheckboxId" v-model="rerunEnabled" type="checkbox" class="nodrag h-4 w-4 rounded border-gray-300 text-primary focus:ring-primary" />
            <label :for="rerunCheckboxId" class="text-sm">{{ $t('Re-run the flow for the contact') }}</label>
          </div>
          <div v-if="rerunEnabled" class="mt-2 grid grid-cols-2 gap-x-2">
            <FormInput v-model="rerunAmount" :name="''" :type="'number'" :min="1" :required="true" />
            <FormSelect v-model="rerunUnit" :name="''" :options="rerunUnitOptions" :optionClassName="'h-24'" />
          </div>
          <p class="mt-1 text-xs text-gray-500">
            <template v-if="rerunEnabled">{{ $t('When the contact writes after this much silence, the flow starts again from the beginning, even if it had ended or stopped (for example after a transfer to an agent).') }}</template>
            <template v-else>{{ $t('Off: the flow runs once per contact.') }}</template>
          </p>
        </div>
        <p v-else-if="input1 === 'keywords'" class="mt-4 text-xs text-gray-500">
          {{ $t('Keyword flows start again every time the contact sends one of the keywords.') }}
        </p>
      </div>
    </div>
    <Handle type="source" :position="Position.Right" :connectable="handleConnectable" />
  </div>
</template>

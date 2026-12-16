<template>
  <div class="lumora-node">
    <Handle
      type="target"
      :position="Position.Top"
      class="w-3 h-3 !bg-violet-500"
    />

    <div class="bg-white border-2 border-violet-200 rounded-lg p-4 shadow-sm w-[400px]" style="min-width: 400px;">
      <div class="flex items-center mb-3">
        <div class="flex items-center gap-2 flex-1">
          <div class="w-8 h-8 bg-slate-50 rounded-lg flex items-center justify-center">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="text-violet-600">
              <rect x="3" y="4" width="18" height="18" rx="2"/>
              <path d="M16 2v4M8 2v4M3 10h18"/>
              <path d="m9 16 2 2 4-4"/>
            </svg>
          </div>
          <h3 class="font-medium text-gray-900 text-sm">{{ $t('Lumora') }}: {{ $t(modeLabel) }}</h3>
        </div>
        <div class="flex items-center gap-1 ms-auto">
          <button @click="toggleEdit" class="p-1 text-gray-400 hover:text-gray-600 rounded" :title="$t('Edit Action')">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/>
              <path d="m18.5 2.5 3 3L12 15l-4 1 1-4 9.5-9.5z"/>
            </svg>
          </button>
          <button @click="deleteNode" class="p-1 text-red-400 hover:text-red-600 rounded" :title="$t('Delete Action')">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <path d="M3 6h18"/>
              <path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/>
              <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>
            </svg>
          </button>
        </div>
      </div>

      <div class="text-xs text-gray-600 mb-1">
        <span class="font-medium">{{ $t('Branch') }}:</span> {{ branchName || '-' }}
      </div>
      <div v-if="config.mode === 'book'" class="text-xs text-gray-600 mb-2">
        <span class="font-medium">{{ $t('Services') }}:</span> {{ (config.service_ids || []).length }}
      </div>

      <div v-for="warning in warnings" :key="warning" class="mb-2 text-xs bg-amber-50 text-amber-800 border border-amber-200 rounded-md px-2 py-1.5">
        {{ $t(warning, { max: LUMORA_MAX_SERVICES }) }}
      </div>

      <!-- المخرجان: «تم» بعد الكتابة في لامورا، و«تعذّر» لكل ما عداها -->
      <div class="mb-3">
        <div class="relative border-b border-gray-200 pt-2">
          <div class="flex items-center gap-2 py-2">
            <span class="w-2 h-2 rounded-full bg-green-500 shrink-0" />
            <span class="text-xs text-gray-700">{{ $t('Done') }}</span>
          </div>
          <Handle type="source" :position="Position.Right" id="done" style="right: -17px" />
        </div>
        <div class="relative border-b border-gray-200 pt-2">
          <div class="flex items-center gap-2 py-2">
            <span class="w-2 h-2 rounded-full bg-red-400 shrink-0" />
            <span class="text-xs text-gray-700">{{ $t('Failed') }}</span>
          </div>
          <Handle type="source" :position="Position.Right" id="failed" style="right: -17px" />
        </div>
      </div>

      <div class="flex items-center justify-between text-xs">
        <span class="text-gray-500">{{ $t('Action') }}</span>
        <span :class="isActive ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-800'" class="px-2 py-1 rounded-full text-xs">
          {{ isActive ? $t('Active') : $t('Inactive') }}
        </span>
      </div>
    </div>

    <NodeEditModal :open="showEditModal" @close="closeEditModal">
      <div class="px-6 py-4 border-b border-gray-200">
        <h3 class="text-lg font-semibold text-gray-900">{{ $t('Edit Lumora step') }}</h3>
      </div>

      <form @submit.prevent="saveAction" class="p-6">
        <div class="space-y-4">
          <FormSelect
            v-model="editForm.config.mode"
            :label="$t('What the step does')"
            :options="LUMORA_MODES.map((mode) => ({ value: mode, label: $t(lumoraModeLabels[mode]) }))"
          />

          <FormSelect
            v-model="editForm.config.branch_id"
            :label="$t('Branch')"
            :options="branches.map((branch) => ({ value: String(branch.id), label: branch.name }))"
            @update:modelValue="loadServices"
          />

          <div v-if="editForm.config.mode === 'book'">
            <label class="block text-sm font-medium text-gray-700 mb-2">{{ $t('Services the customer chooses from') }}</label>
            <p v-if="servicesState === 'loading'" class="text-xs text-gray-500">{{ $t('Loading...') }}</p>
            <p v-else-if="servicesState === 'error'" class="text-xs text-red-600">{{ $t('Lumora is not available now. Try again later.') }}</p>
            <template v-else>
              <ChannelPicker v-model="editForm.config.service_ids" :options="services" name="service_ids" />
              <p class="text-xs mt-1" :class="tooMany ? 'text-red-600' : 'text-gray-500'">
                {{ $t('Choose 1 to {max} services for the booking.', { max: LUMORA_MAX_SERVICES }) }}
              </p>
              <p v-if="requiredFields" class="mt-2 text-xs bg-amber-50 text-amber-800 border border-amber-200 rounded-md px-2 py-1.5">
                {{ $t('This branch has required booking fields that cannot be asked on WhatsApp (a file, a location, several choices, or a list of more than 10 options), so bookings from this flow go to Failed.') }}
              </p>
            </template>

            <div class="mt-3">
              <FormCheckbox v-model="editForm.config.choose_employee" :name="ids.chooseEmployee" :label="$t('The customer chooses the employee')" />
            </div>
          </div>

          <FormTextArea
            v-model="editForm.config.intro"
            :name="$t('Intro text (optional)')"
            :placeholder="$t('Shown above the first question.')"
            :rows="2"
          />

          <FormSelect
            v-model="editForm.config.language"
            :label="$t('Language of the questions')"
            :options="[
              { value: '', label: $t('The owner language') },
              { value: 'ar', label: 'العربية' },
              { value: 'en', label: 'English' },
            ]"
          />

          <div class="bg-gray-50 border border-blue-200 rounded-lg p-3 space-y-1">
            <p class="text-xs text-gray-600">{{ $t('Works for WhatsApp customers only. Other channels go to Failed.') }}</p>
            <p class="text-xs text-gray-600">{{ $t('After Done, these values can be used in your messages:') }}</p>
            <p class="text-xs text-gray-600 font-mono" dir="ltr">{{ placeholders }}</p>
          </div>

          <FormCheckbox v-model="editForm.is_active" :name="ids.active" :label="$t('Active')" />
        </div>

        <div class="flex justify-end gap-3 mt-6">
          <button type="button" @click="closeEditModal" class="px-4 py-2 text-gray-700 bg-gray-100 rounded-lg hover:bg-gray-200 transition-colors">
            {{ $t('Cancel') }}
          </button>
          <button type="submit" :disabled="tooMany" class="px-4 py-2 bg-violet-600 text-white rounded-lg hover:bg-violet-700 transition-colors disabled:opacity-50">
            {{ $t('Save Changes') }}
          </button>
        </div>
      </form>
    </NodeEditModal>
  </div>
</template>

<script setup>
/**
 * خطوة لامورا: حجز، أو تغيير موعد، أو إلغاء، أو عرض الحجوزات، بمخرجين
 * «تم» و«تعذّر». الخادم (LumoraFlowAction) يسأل العميل ويكتب في لامورا.
 */
import axios from 'axios'
import { ref, reactive, computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { Handle, Position, useVueFlow, useNode } from '@vue-flow/core'
import { useTrans } from '@/Composables/useTrans'
import NodeEditModal from './NodeEditModal.vue'
import FormCheckbox from '../../../../../../../../resources/js/Components/FormCheckbox.vue'
import FormSelect from '../../../../../../../../resources/js/Components/FormSelect.vue'
import FormTextArea from '../../../../../../../../resources/js/Components/FormTextArea.vue'
import ChannelPicker from '../../../../../../../../resources/js/Components/ChannelPicker.vue'
import { LUMORA_MODES, LUMORA_MAX_SERVICES, lumoraModeLabels, emptyLumoraConfig, cleanLumoraConfig, lumoraWarnings } from '../../lumoraStep.js'

// معرّفا الخانتين: الضغط على النص يعلّمهما.
const ids = { chooseEmployee: 'lumora_choose_employee', active: 'lumora_active' }

const props = defineProps({
  id: String,
  data: Object,
  selected: Boolean,
})

const trans = useTrans()
const page = usePage()
const { removeNodes } = useVueFlow()
const node = useNode()

const lumora = computed(() => page.props.lumora || null)
const branches = computed(() => lumora.value?.branches || [])
const config = computed(() => ({ ...emptyLumoraConfig(branches.value), ...(props.data?.config || {}) }))
const isActive = computed(() => props.data?.is_active !== false)
const modeLabel = computed(() => lumoraModeLabels[config.value.mode] || lumoraModeLabels.book)
const branchName = computed(() => branches.value.find((b) => String(b.id) === String(config.value.branch_id))?.name || '')
const warnings = computed(() => lumoraWarnings(config.value, lumora.value))

const showEditModal = ref(false)
const services = ref([])
const servicesState = ref('idle')
const requiredFields = ref(false)
const editForm = reactive({ config: emptyLumoraConfig(), is_active: true })
// خارج $t: الأقواس عند vue-i18n متغيّرات.
const placeholders = ['reference', 'date', 'time', 'service', 'total'].map((key) => `{lumora_${key}}`).join('  ')
const tooMany = computed(() => (editForm.config.service_ids || []).length > LUMORA_MAX_SERVICES)

// تغيير الفرع مرتين بسرعة: ردّ الفرع الأول المتأخر لا يكتب فوق الثاني.
let servicesRequest = 0

const loadServices = async () => {
  const mine = ++servicesRequest
  services.value = []
  requiredFields.value = false
  if (!editForm.config.branch_id) {
    servicesState.value = 'idle'
    return
  }

  servicesState.value = 'loading'
  try {
    const { data } = await axios.get('/automation/flows/lumora/services', { params: { branch_id: editForm.config.branch_id } })
    if (mine !== servicesRequest) {
      return
    }
    services.value = data.services.map((s) => ({ value: s.id, label: s.name }))
    requiredFields.value = Boolean(data.required_fields)
    // خدمة أُوقفت في لامورا بعد الحفظ لا تبقى مختارة.
    editForm.config.service_ids = editForm.config.service_ids.filter((id) => services.value.some((s) => s.value === id))
    servicesState.value = 'ready'
  } catch {
    if (mine === servicesRequest) {
      servicesState.value = 'error'
    }
  }
}

const toggleEdit = () => {
  editForm.config = { ...config.value, service_ids: [...(config.value.service_ids || [])] }
  editForm.is_active = isActive.value
  showEditModal.value = true
  loadServices()
}

const closeEditModal = () => {
  showEditModal.value = false
}

const saveAction = () => {
  node.node.data = {
    ...node.node.data,
    actionType: 'lumora',
    config: cleanLumoraConfig(editForm.config),
    is_active: editForm.is_active,
  }

  closeEditModal()
}

const deleteNode = () => {
  if (confirm(trans('Are you sure you want to delete this action?'))) {
    removeNodes([props.id])
  }
}
</script>

<style scoped>
.lumora-node {
  position: relative;
}

.lumora-node:hover {
  z-index: 10;
}
</style>

<script setup>
/**
 * حقول زرّ «طلب الموقع» في محرّر القوالب (الإنشاء والتعديل).
 *
 * الزرّ يصل Meta QUICK_REPLY عادياً بنصّه، ونصّ الرسالة يبقى عندنا: حين
 * يضغطه العميل يُرسل النظام له رسالة طلب الموقع بهذا النصّ.
 */
import FormInput from '@/Components/FormInput.vue'
import FormTextArea from '@/Components/FormTextArea.vue'
import { LOCATION_BODY_MAX, LOCATION_LABEL_MAX } from '@/Composables/templateLocationButton.js'
import { computed } from 'vue'

const props = defineProps({
  label: { type: String, default: '' },
  body: { type: String, default: '' },
  errors: { type: Array, default: () => [] },
})

const emit = defineEmits(['update:label', 'update:body'])

const labelLength = computed(() => [...String(props.label ?? '')].length)
const bodyLength = computed(() => [...String(props.body ?? '')].length)

const messages = {
  label_required: 'The location request button text is required.',
  label_too_long: 'The location request button text is too long.',
  label_duplicate: 'The location request button text must differ from the other quick reply buttons.',
  body_required: 'The location request message is required.',
  body_too_long: 'The location request message is too long.',
}
</script>

<template>
  <div class="w-full space-y-2">
    <FormInput
      :modelValue="label"
      @update:modelValue="emit('update:label', $event)"
      :name="$t('Button text')"
      :type="'text'"
      :class="'w-full'"
      :labelClass="'mb-0'" />
    <span class="text-xs">{{ $t('Characters') }}: {{ labelLength }}/{{ LOCATION_LABEL_MAX }}</span>

    <FormTextArea
      :modelValue="body"
      @update:modelValue="emit('update:body', $event)"
      :name="$t('Location request message')"
      :type="'text'"
      :textAreaRows="3"
      :class="'w-full'" />
    <span class="text-xs">{{ $t('Characters') }}: {{ bodyLength }}/{{ LOCATION_BODY_MAX }}</span>

    <p class="text-xs text-slate-500">
      {{ $t('When the customer taps this button, we send them this message with a “Send location” button.') }}
    </p>

    <p
      v-for="error in errors"
      :key="error"
      class="text-xs text-red-600">
      {{ $t(messages[error] ?? error) }}
    </p>
  </div>
</template>

<script setup lang="ts">
/**
 * خطوة «طلب الموقع»: رسالة يظهر تحتها زرّ «إرسال الموقع» في واتساب
 * (location_request_message)، ثم ينتظر المسار حتى يشارك العميل موقعه.
 *
 * الحقول {type: 'location request', body} — النوع نفسه الذي يقرؤه المنفّذ
 * (WhatsappService::TYPE_LOCATION_REQUEST)، والمتن بحدّ واتساب 1024.
 */
import { ref, watch, inject } from 'vue'
import { MoreHorizontalIcon } from 'lucide-vue-next'
import { Handle, Position, useVueFlow, useNode } from '@vue-flow/core'

import { Menubar, MenubarMenu, MenubarTrigger, MenubarContent, MenubarItem } from '@modules/FlowBuilder/Pages/User/Components/ui/menubar'

import FormInput from '@/Components/FormInput.vue'
import { useTrans } from '@/Composables/useTrans'
import { nextNodeId } from '@modules/FlowBuilder/Pages/User/Components/vue-flow/flowNodes.js'
import type { NodeProps } from '@vue-flow/core'

const props = defineProps<NodeProps>()
const trans = useTrans()

const LOCATION_BODY_MAX = 1024
const FIELD_TYPE = 'location request'

const nextFlowNodeId = inject<(() => string) | null>('nextFlowNodeId', null)

const textAreaRef = ref(null)
// المسحوبة من القائمة تُحفظ بنوعها عنواناً: يُعرض اسمها المترجم.
const title = ref(props.data.title && props.data.title !== 'location_request' ? props.data.title : trans('Request customer location'))
const textInput = ref(props.data.metadata?.fields?.['body'] || '')
const isEditTitle = ref(false)

const node = useNode()
const { removeNodes, nodes, addNodes, removeEdges, edges } = useVueFlow()

function finishRename() {
  isEditTitle.value = false
  node.node.data = { ...node.node.data, title: title.value }
}

watch(textInput, (newValue) => {
  // حدّ واتساب: ما يتجاوزه لا يُكتب أصلاً.
  if ([...newValue].length > LOCATION_BODY_MAX) {
    textInput.value = [...newValue].slice(0, LOCATION_BODY_MAX).join('')
    return
  }

  node.node.data.metadata.fields = {
    ...node.node.data.metadata.fields,
    type: FIELD_TYPE,
    body: newValue,
  }
})

function handleClickDeleteBtn() {
  edges.value
    .filter(edge => edge.source === node.id || edge.target === node.id)
    .forEach(edge => removeEdges(edge.id))

  removeNodes(node.id)
}

function handleClickDuplicateBtn() {
  const { type, position, label, data } = node.node
  addNodes({
    id: nextFlowNodeId ? nextFlowNodeId() : nextNodeId(nodes.value),
    type,
    position: { x: position.x + 100, y: position.y + 100 },
    label,
    data: {
      ...data,
      metadata: { fields: { type: FIELD_TYPE, body: props.data.metadata?.fields?.['body'] || '' } },
    },
  })
}

const addVariable = (variable) => {
  const textarea = textAreaRef.value

  if (textarea) {
    const start = textarea.selectionStart
    const end = textarea.selectionEnd

    textInput.value = textInput.value.slice(0, start) + variable + textInput.value.slice(end)

    setTimeout(() => {
      textarea.setSelectionRange(start + variable.length, start + variable.length)
      textarea.focus()
    }, 0)
  }
}

const handleConnectable = (node, connectedEdges) => connectedEdges.length <= 100
</script>

<template>
  <div class="rounded-sm border border-gray-200 bg-white p-3 shadow-md max-w-[22rem]">
    <Handle type="target" :position="Position.Left" :connectable="handleConnectable"/>
    <div class="flex flex-col gap-y-2">
      <div class="flex justify-between items-center">
        <div class="flex gap-x-2 items-center">
          <span class="text-base">📍</span>
          <FormInput v-if="isEditTitle" v-model="title" :name="''" :type="'text'" :class="'col-span-4'" @focusout="finishRename" @keyup.enter="finishRename"/>
          <h3 class="text-base" v-else>{{ title }}</h3>
        </div>

        <Menubar class="border-none">
          <menubar-menu>
            <menubar-trigger>
              <more-horizontal-icon />
            </menubar-trigger>
            <menubar-content>
              <menubar-item @click="handleClickDuplicateBtn"> {{ $t('Duplicated') }} </menubar-item>
              <menubar-item @click="handleClickDeleteBtn"> {{ $t('Delete') }} </menubar-item>
              <menubar-item @click="isEditTitle = true"> {{ $t('Rename') }} </menubar-item>
            </menubar-content>
          </menubar-menu>
        </Menubar>
      </div>

      <div v-if="textInput == null || textInput == ''" class="flex items-center gap-x-2 bg-red-500 text-white rounded-md px-2 py-2">
        <span class="text-sm">{{ $t('Please fill all the required fields') }}</span>
      </div>

      <span class="text-sm text-gray-500">
        <span class="text-red-500">*</span>
        {{ $t('WhatsApp shows a “Send location” button under this text.') }}
      </span>

      <textarea
        ref="textAreaRef"
        class="block w-full rounded-md border-0 py-1.5 px-4 text-gray-900 shadow-sm outline-none ring-1 ring-inset placeholder:text-gray-400 sm:text-sm sm:leading-6 ring-gray-300"
        v-model="textInput"
        :rows="'4'"
        :placeholder="$t('Please share your location so we can reach you accurately.')"
      ></textarea>

      <div class="flex items-center justify-between">
        <span class="text-xs">{{ $t('Characters') }}: {{ [...textInput].length + '/' + LOCATION_BODY_MAX }}</span>
        <Menubar class="border-none">
          <menubar-menu>
            <menubar-trigger>
              <button type="button" class="hover:bg-slate-100 rounded p-1 text-sm">{{ $t('Add variable') }}</button>
            </menubar-trigger>
            <menubar-content>
              <menubar-item @click="addVariable('{first_name}')"> {first_name} </menubar-item>
              <menubar-item @click="addVariable('{last_name}')"> {last_name} </menubar-item>
              <menubar-item @click="addVariable('{full_name}')"> {full_name} </menubar-item>
            </menubar-content>
          </menubar-menu>
        </Menubar>
      </div>

      <p class="text-xs text-gray-500">{{ $t('The flow continues when the customer shares their location.') }}</p>
      <p class="text-xs text-gray-400">{{ $t('On other channels the request is sent as text, and the flow continues with any reply.') }}</p>
    </div>
    <Handle type="source" :position="Position.Right" :connectable="handleConnectable"/>
  </div>
</template>

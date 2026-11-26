<script setup>
import Dropdown from '@/Components/Dropdown.vue'
import DropdownItem from '@/Components/DropdownItem.vue'
import DropdownItemGroup from '@/Components/DropdownItemGroup.vue'
import { Link, router, useForm } from '@inertiajs/vue3'
import { useTrans } from '@/Composables/useTrans'
import { googleMapsUrl, normalizeContactLocation } from '@/Composables/contactLocation.js'
import { computed, ref, watchEffect } from 'vue'

const trans = useTrans()
const props = defineProps(['contact', 'fields', 'locationSettings'])

// آخر موقع شاركه العميل على واتساب (contacts.location).
const sharedLocation = computed(() => normalizeContactLocation(props.contact?.location))
const contact = ref(props.contact)
const metadata =
  props.contact.metadata !== null && props.contact.metadata !== ''
    ? JSON.parse(props.contact.metadata)
    : {}

watchEffect(() => {
  contact.value = props.contact
})

const favorite = async () => {
  contact.value.is_favorite = !contact.value.is_favorite

  router.put('/contacts/favorite/' + contact.value.uuid, { favorite: contact.value.is_favorite })
}

const form = useForm({ test: null })

const deleteRow = async () => {
  router.visit('/contacts', {
    method: 'delete',
    data: { uuids: [contact.value.uuid] },
    preserveState: true,
  })
}

const getAddressDetail = (value, key) => {
  const address = JSON.parse(value)
  return address?.[key] && address?.[key] != 'Not Set' ? address?.[key] : trans('not set')
}
</script>
<template>
  <div class="px-20 overflow-y-scroll h-screen">
    <div class="flex justify-center space-x-8 items-center pb-6 pr-20 border-gray-300 border-b">
      <div>
        <div class="rounded-full p-1">
          <img
            v-if="contact.avatar"
            class="rounded-full w-40 h-40"
            :src="contact.avatar" />
          <div
            v-else
            class="rounded-full w-40 h-40">
            <svg
              class="text-gray-300"
              viewBox="0 0 24 24"
              fill="currentColor"
              aria-hidden="true">
              <path
                fill-rule="evenodd"
                d="M18.685 19.097A9.723 9.723 0 0021.75 12c0-5.385-4.365-9.75-9.75-9.75S2.25 6.615 2.25 12a9.723 9.723 0 003.065 7.097A9.716 9.716 0 0012 21.75a9.716 9.716 0 006.685-2.653zm-12.54-1.285A7.486 7.486 0 0112 15a7.486 7.486 0 015.855 2.812A8.224 8.224 0 0112 20.25a8.224 8.224 0 01-5.855-2.438zM15.75 9a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z"
                clip-rule="evenodd" />
            </svg>
          </div>
        </div>
      </div>
      <div>
        <h1 class="text-3xl">{{ contact.full_name }}</h1>
        <div class="text-slate-500 truncate flex items-center">
          <span class="text-sm">{{ contact.formatted_phone_number }}</span>
        </div>
        <div class="flex space-x-3 mt-4">
          <button class="bg-gray-200 h-9 px-4 rounded-md flex items-center">
            <Link
              :href="'/contacts/' + contact.uuid + '?edit=true'"
              class="text-[14px]"
              >{{ $t('Edit') }}</Link
            >
          </button>
          <button class="bg-gray-200 h-9 px-4 rounded-md flex items-center">
            <Link
              :href="'/chats/' + contact.uuid"
              class="text-[14px]">
              <svg
                xmlns="http://www.w3.org/2000/svg"
                width="22"
                height="22"
                viewBox="0 0 256 256">
                <path
                  fill="currentColor"
                  d="M216 80h-32V48a16 16 0 0 0-16-16H40a16 16 0 0 0-16 16v128a8 8 0 0 0 13 6.22L72 154v30a16 16 0 0 0 16 16h93.59L219 230.22a8 8 0 0 0 5 1.78a8 8 0 0 0 8-8V96a16 16 0 0 0-16-16M66.55 137.78L40 159.25V48h128v88H71.58a8 8 0 0 0-5.03 1.78M216 207.25l-26.55-21.47a8 8 0 0 0-5-1.78H88v-32h80a16 16 0 0 0 16-16V96h32Z"></path>
              </svg>
            </Link>
          </button>
          <button
            @click="favorite()"
            class="bg-gray-200 h-9 px-4 rounded-md">
            <svg
              v-if="contact.is_favorite === 0 || contact.is_favorite === false"
              xmlns="http://www.w3.org/2000/svg"
              width="20"
              height="20"
              viewBox="0 0 24 24">
              <path
                fill="none"
                stroke="currentColor"
                stroke-width="1.5"
                d="M9.153 5.408C10.42 3.136 11.053 2 12 2c.947 0 1.58 1.136 2.847 3.408l.328.588c.36.646.54.969.82 1.182c.28.213.63.292 1.33.45l.636.144c2.46.557 3.689.835 3.982 1.776c.292.94-.546 1.921-2.223 3.882l-.434.507c-.476.557-.715.836-.822 1.18c-.107.345-.071.717.001 1.46l.066.677c.253 2.617.38 3.925-.386 4.506c-.766.582-1.918.051-4.22-1.009l-.597-.274c-.654-.302-.981-.452-1.328-.452c-.347 0-.674.15-1.329.452l-.595.274c-2.303 1.06-3.455 1.59-4.22 1.01c-.767-.582-.64-1.89-.387-4.507l.066-.676c.072-.744.108-1.116 0-1.46c-.106-.345-.345-.624-.821-1.18l-.434-.508c-1.677-1.96-2.515-2.941-2.223-3.882c.293-.941 1.523-1.22 3.983-1.776l.636-.144c.699-.158 1.048-.237 1.329-.45c.28-.213.46-.536.82-1.182l.328-.588Z" />
            </svg>
            <svg
              v-else
              xmlns="http://www.w3.org/2000/svg"
              width="20"
              height="20"
              viewBox="0 0 24 24">
              <path
                fill="#031b4d"
                stroke="#031b4d"
                stroke-width="1.5"
                d="M9.153 5.408C10.42 3.136 11.053 2 12 2c.947 0 1.58 1.136 2.847 3.408l.328.588c.36.646.54.969.82 1.182c.28.213.63.292 1.33.45l.636.144c2.46.557 3.689.835 3.982 1.776c.292.94-.546 1.921-2.223 3.882l-.434.507c-.476.557-.715.836-.822 1.18c-.107.345-.071.717.001 1.46l.066.677c.253 2.617.38 3.925-.386 4.506c-.766.582-1.918.051-4.22-1.009l-.597-.274c-.654-.302-.981-.452-1.328-.452c-.347 0-.674.15-1.329.452l-.595.274c-2.303 1.06-3.455 1.59-4.22 1.01c-.767-.582-.64-1.89-.387-4.507l.066-.676c.072-.744.108-1.116 0-1.46c-.106-.345-.345-.624-.821-1.18l-.434-.508c-1.677-1.96-2.515-2.941-2.223-3.882c.293-.941 1.523-1.22 3.983-1.776l.636-.144c.699-.158 1.048-.237 1.329-.45c.28-.213.46-.536.82-1.182l.328-.588Z" />
            </svg>
          </button>
          <Dropdown
            class="h-100"
            :align="'right'">
            <button class="h-9 bg-gray-200 py-2 px-3 rounded-md flex items-center">
              <span class="">
                <svg
                  xmlns="http://www.w3.org/2000/svg"
                  width="15"
                  height="15"
                  viewBox="0 0 16 16">
                  <path
                    fill="currentColor"
                    d="M4 8a2 2 0 1 1-4 0a2 2 0 0 1 4 0Zm6 0a2 2 0 1 1-4 0a2 2 0 0 1 4 0Zm4 2a2 2 0 1 0 0-4a2 2 0 0 0 0 4Z" />
                </svg>
              </span>
            </button>
            <template #items>
              <DropdownItemGroup>
                <!--<DropdownItem as="button" @click="openModal('edit')">Edit Contact</DropdownItem>-->
                <DropdownItem
                  as="button"
                  @click="deleteRow()"
                  >{{ $t('Delete') }}</DropdownItem
                >
              </DropdownItemGroup>
            </template>
          </Dropdown>
        </div>
      </div>
    </div>
    <div class="pr-20 border-gray-300 border-b py-4">
      <div class="grid grid-cols-2 space-x-8 text-[14px]">
        <div class="text-right text-slate-500 pb-2">
          <span>{{ $t('Full name') }}</span>
        </div>
        <div>
          <span>{{ contact.full_name }}</span>
        </div>
        <div class="text-right text-slate-500 pb-2">
          <span>{{ $t('Group') }}</span>
        </div>
        <div>
          <span class="">
            {{
              contact.contact_groups?.length
                ? contact.contact_groups.map((group) => group.name).join(', ')
                : $t('not set')
            }}
          </span>
        </div>
        <div class="text-right text-slate-500 pb-2">
          <span>{{ $t('Email') }}</span>
        </div>
        <div>
          <span>{{ contact.email ?? $t('not set') }}</span>
        </div>
        <div class="text-right text-slate-500 pb-2">
          <span>{{ $t('Contact') }}</span>
        </div>
        <div>
          <span dir="ltr">{{ contact.formatted_phone_number }}</span>
        </div>
      </div>
    </div>
    <!-- زائر المحادثة المباشرة: من أين جاء وبماذا يتصفّح -->
    <div v-if="contact.webchat_visitor" class="pr-20 border-gray-300 border-b py-4">
      <div class="grid grid-cols-2 space-x-8 text-[14px]">
        <div class="text-right text-slate-500 pb-2"><span>{{ $t('Visitor') }}</span></div>
        <div><span>{{ $t('Web Chat') }}</span></div>
        <template v-if="contact.webchat_visitor.last_page_url">
          <div class="text-right text-slate-500 pb-2"><span>{{ $t('Current page') }}</span></div>
          <div class="min-w-0">
            <a :href="contact.webchat_visitor.last_page_url" target="_blank" rel="noopener noreferrer"
               class="text-primary underline break-all" dir="ltr">{{ contact.webchat_visitor.last_page_url }}</a>
          </div>
        </template>
        <template v-if="contact.webchat_visitor.first_page_url && contact.webchat_visitor.first_page_url !== contact.webchat_visitor.last_page_url">
          <div class="text-right text-slate-500 pb-2"><span>{{ $t('First page') }}</span></div>
          <div class="min-w-0"><span class="break-all" dir="ltr">{{ contact.webchat_visitor.first_page_url }}</span></div>
        </template>
        <template v-if="contact.webchat_visitor.referrer">
          <div class="text-right text-slate-500 pb-2"><span>{{ $t('Came from') }}</span></div>
          <div class="min-w-0"><span class="break-all" dir="ltr">{{ contact.webchat_visitor.referrer }}</span></div>
        </template>
        <template v-if="contact.webchat_visitor.browser">
          <div class="text-right text-slate-500 pb-2"><span>{{ $t('Browser') }}</span></div>
          <div><span dir="ltr">{{ contact.webchat_visitor.browser }}</span></div>
        </template>
        <template v-if="contact.webchat_visitor.country">
          <div class="text-right text-slate-500 pb-2"><span>{{ $t('Country') }}</span></div>
          <div><span>{{ contact.webchat_visitor.country }}</span></div>
        </template>
        <template v-if="contact.webchat_visitor.last_seen_at">
          <div class="text-right text-slate-500 pb-2"><span>{{ $t('Last seen') }}</span></div>
          <div><span dir="ltr">{{ new Date(contact.webchat_visitor.last_seen_at).toLocaleString() }}</span></div>
        </template>
        <template v-if="contact.webchat_visitor.locale === 'ar' || contact.webchat_visitor.locale === 'en'">
          <div class="text-right text-slate-500 pb-2"><span>{{ $t('Language') }}</span></div>
          <div><span>{{ contact.webchat_visitor.locale === 'ar' ? 'العربية' : 'English' }}</span></div>
        </template>
        <!-- ما فعله قبل أن يكتب: القائمة والأسئلة الشائعة (WebChatLeads::recordJourney) -->
        <template v-if="contact.webchat_visitor.journey?.menu">
          <div class="text-right text-slate-500 pb-2"><span>{{ $t('Started with') }}</span></div>
          <div><span>{{ contact.webchat_visitor.journey.menu === 'question' ? $t('I have a question') : $t('I have a problem') }}</span></div>
        </template>
        <template v-if="contact.webchat_visitor.journey?.faqs_viewed?.length">
          <div class="text-right text-slate-500 pb-2"><span>{{ $t('FAQs read') }}</span></div>
          <ul class="min-w-0 list-disc ps-4">
            <li v-for="faq in contact.webchat_visitor.journey.faqs_viewed" :key="faq.id" class="break-words">{{ faq.question }}</li>
          </ul>
        </template>
        <template v-if="contact.webchat_visitor.journey?.faq_not_found">
          <div class="text-right text-slate-500 pb-2"><span>{{ $t('FAQs') }}</span></div>
          <div><span class="text-amber-700">{{ $t("Didn't find the answer") }}</span></div>
        </template>
      </div>
    </div>
    <div
      v-if="locationSettings === 'before' && fields.length > 0"
      class="pr-20 border-gray-300 border-b py-4">
      <div
        v-for="(input, index) in props.fields"
        :key="index"
        class="grid grid-cols-2 space-x-8 text-[14px]">
        <div class="text-right text-slate-500 pb-2">
          <span>{{ $t(input.name) }}</span>
        </div>
        <div>
          <span v-if="metadata && metadata[input.name] != null">{{ metadata[input.name] }}</span>
          <span
            v-else
            class="p-1 bg-slate-100 text-xs rounded-md text-gray-600"
            >{{ $t('not set') }}</span
          >
        </div>
      </div>
    </div>
    <div class="pr-20 py-4">
      <div class="grid grid-cols-2 space-x-8 text-[14px]">
        <div class="text-right text-slate-500 pb-2">
          <span>{{ $t('Street') }}</span>
        </div>
        <div>
          <span>{{ getAddressDetail(contact.address, 'street') }}</span>
        </div>
        <div class="text-right text-slate-500 pb-2">
          <span>{{ $t('City') }}</span>
        </div>
        <div>
          <span>{{ getAddressDetail(contact.address, 'city') }}</span>
        </div>
        <div class="text-right text-slate-500 pb-2">
          <span>{{ $t('State') }}</span>
        </div>
        <div>
          <span>{{ getAddressDetail(contact.address, 'state') }}</span>
        </div>
        <div class="text-right text-slate-500 pb-2">
          <span>{{ $t('Zip code') }}</span>
        </div>
        <div>
          <span>{{ getAddressDetail(contact.address, 'zip') }}</span>
        </div>
        <div class="text-right text-slate-500 pb-2">
          <span>{{ $t('Country') }}</span>
        </div>
        <div>
          <span>{{ getAddressDetail(contact.address, 'country') }}</span>
        </div>
        <template v-if="sharedLocation">
          <div class="text-right text-slate-500 pb-2">
            <span>{{ $t('Last shared location') }}</span>
          </div>
          <div class="flex flex-col pb-2">
            <span v-if="sharedLocation.name || sharedLocation.address">{{ [sharedLocation.name, sharedLocation.address].filter(Boolean).join(' — ') }}</span>
            <a :href="googleMapsUrl(sharedLocation)" target="_blank" rel="noopener noreferrer" class="text-indigo-600 hover:underline">📍 {{ $t('Directions') }}</a>
          </div>
        </template>
      </div>
    </div>
    <div
      v-if="locationSettings === 'after' && fields.length > 0"
      class="pr-20 border-gray-300 border-t py-4">
      <div
        v-for="(input, index) in props.fields"
        class="grid grid-cols-2 space-x-8 text-[14px]">
        <div class="text-right text-slate-500 pb-2">
          <span>{{ $t(input.name) }}</span>
        </div>
        <div>
          <span v-if="metadata && metadata[input.name] != null">{{ metadata[input.name] }}</span>
          <span
            v-else
            class="p-1 bg-slate-100 text-xs rounded-md text-gray-600"
            >{{ $t('not set') }}</span
          >
        </div>
      </div>
    </div>
  </div>
</template>

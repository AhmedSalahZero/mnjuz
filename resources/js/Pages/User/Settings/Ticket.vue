<template>
  <SettingLayout :modules="props.modules">
    <div class="md:h-[90vh]">
      <div class="flex justify-center items-center">
        <div class="md:w-[60em]">
          <div class="bg-white border border-slate-200 rounded-lg pt-2 text-sm mb-4 px-4 mb-20">
            <div class="w-full py-2 mb-4 mt-2">
              <div class="flex w-full">
                <div class="text-md">
                  <h4 class="text-[16px]">{{ $t('Enable ticketing') }}</h4>
                  <div class="mb-1 text-slate-500">
                    {{ $t('Activate ticketing workflow in your conversations') }}
                  </div>
                </div>
                <div class="ml-auto">
                  <div
                    class="w-12 h-6 flex items-center bg-gray-300 rounded-full p-1"
                    :class="{ 'bg-primary': form.active }"
                    @click="toggleState1(active)">
                    <div
                      class="bg-white w-4 h-4 rounded-full shadow-md transform duration-300 ease-in-out"
                      :class="{ 'translate-x-6': form.active }"></div>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div
            v-if="form.active"
            class="bg-white border border-slate-200 rounded-lg py-2 text-sm mb-4 pb-4 px-4 mb-20">
            <div class="w-full py-2 mb-2 mt-2">
              <div class="flex w-full mb-4">
                <div class="text-md">
                  <h4 class="text-[16px]">{{ $t('Auto assignment') }}</h4>
                  <span class="flex items-center mt-1 text-slate-500">
                    {{
                      $t(
                        'Use auto-assignment rules to evenly distribute chats among agents automatically.',
                      )
                    }}
                  </span>
                </div>
              </div>
              <div class="w-5/5">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                  <div
                    v-for="mode in assignmentModes"
                    :key="mode.value"
                    class="border rounded-xl p-4 cursor-pointer"
                    :class="form.assignment_mode === mode.value ? 'border-black' : ''"
                    @click="selectAssignmentMode(mode.value)">
                    <div class="flex space-x-2">
                      <div>
                        <div class="flex mt-[1px]">
                          <div
                            class="w-4 h-4 border border-gray-400 rounded-md flex items-center justify-center"
                            :class="form.assignment_mode === mode.value ? 'bg-[#000]' : ''">
                            <svg
                              v-if="form.assignment_mode === mode.value"
                              class="w-4 h-4 text-white"
                              fill="none"
                              stroke="currentColor"
                              viewBox="0 0 24 24"
                              xmlns="http://www.w3.org/2000/svg">
                              <path
                                stroke-linecap="round"
                                stroke-linejoin="round"
                                stroke-width="2"
                                d="M5 13l4 4L19 7"></path>
                            </svg>
                          </div>
                        </div>
                      </div>
                      <div>
                        <div>{{ $t(mode.label) }}</div>
                        <div class="text-slate-500">{{ $t(mode.description) }}</div>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div
            v-if="form.active"
            class="bg-white border border-slate-200 rounded-lg pt-2 text-sm mb-4 px-4 mb-20">
            <div class="w-full py-2 mb-4 mt-2">
              <div class="flex w-full">
                <div class="w-3/4 text-md">
                  <h4 class="text-[16px]">{{ $t('Reassign chats that have been reopened') }}</h4>
                  <div class="mb-1 text-slate-500">
                    {{
                      $t(
                        'Enable this option to reassign chats when a contact re-opens a closed conversation. If disabled, reopened chats will either return to the previous agent or remain unassigned, based on auto-assignment settings.',
                      )
                    }}
                  </div>
                </div>
                <div class="w-1/4">
                  <div
                    class="ml-auto w-12 h-6 flex items-center bg-gray-300 rounded-full p-1"
                    :class="{ 'bg-primary': form.reassign_reopened_chats }"
                    @click="toggleState2()">
                    <div
                      class="bg-white w-4 h-4 rounded-full shadow-md transform duration-300 ease-in-out"
                      :class="{ 'translate-x-6': form.reassign_reopened_chats }"></div>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div
            v-if="form.active"
            class="bg-white border border-slate-200 rounded-lg pt-2 text-sm mb-4 px-4 mb-20">
            <div class="w-full py-2 mb-4 mt-2">
              <div class="flex w-full">
                <div class="w-3/4 text-md">
                  <h4 class="text-[16px]">
                    {{ $t('Grant agents access to view all chats not assigned to them') }}
                  </h4>
                  <div class="mb-1 text-slate-500">
                    {{
                      $t(
                        'Disable this option, if you want live chat agents to have access only to new conversations and conversations that are assigned to them.',
                      )
                    }}
                  </div>
                </div>
                <div class="w-1/4">
                  <div
                    class="ml-auto w-12 h-6 flex items-center bg-gray-300 rounded-full p-1"
                    :class="{ 'bg-primary': form.allow_agents_to_view_all_chats }"
                    @click="toggleState3()">
                    <div
                      class="bg-white w-4 h-4 rounded-full shadow-md transform duration-300 ease-in-out"
                      :class="{ 'translate-x-6': form.allow_agents_to_view_all_chats }"></div>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <div
            v-if="form.active"
            class="bg-white border border-slate-200 rounded-lg pt-2 text-sm px-4 mb-20">
            <div class="w-full py-2 mb-4 mt-2">
              <div class="flex w-full">
                <div class="w-3/4 text-md">
                  <h4 class="text-[16px]">{{ $t('Encrypt Contact Numbers For Agents ?') }}</h4>
                  <div class="mb-1 text-slate-500">
                    {{
                      $t(
                        'Enable this option, if you want to encrypt Contact Numbers For Agents For Example The Contact Number Will Be Displayed As 123******.',
                      )
                    }}
                  </div>
                </div>
                <div class="w-1/4">
                  <div
                    class="ml-auto w-12 h-6 flex items-center bg-gray-300 rounded-full p-1"
                    :class="{ 'bg-primary': form.encrypt_contacts_for_agents }"
                    @click="toggleState4()">
                    <div
                      class="bg-white w-4 h-4 rounded-full shadow-md transform duration-300 ease-in-out"
                      :class="{ 'translate-x-6': form.encrypt_contacts_for_agents }"></div>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- «كل الموظفين مشغولون»: مطفأة افتراضياً. تعتمد على التذاكر (الإسناد
               والحضور)، فتظهر معها فقط. -->
          <div
            v-if="form.active"
            data-test="busy-notice-card"
            class="bg-white border border-slate-200 rounded-lg pt-2 text-sm px-4 mb-20">
            <div class="w-full py-2 mb-4 mt-2">
              <div class="flex w-full">
                <div class="w-3/4 text-md">
                  <h4 class="text-[16px]">{{ $t('Send a message when all employees are busy') }}</h4>
                  <div class="mb-1 text-slate-500">
                    {{ $t('When a customer starts talking (a new conversation, or a message after more than an hour of silence) and every online employee already has the set number of active conversations, or nobody is online, the customer receives this message.') }}
                  </div>
                </div>
                <div class="w-1/4">
                  <button
                    type="button"
                    role="switch"
                    :aria-checked="form.busy_notice_active"
                    :aria-label="$t('Send a message when all employees are busy')"
                    class="ml-auto w-12 h-6 flex items-center bg-gray-300 rounded-full p-1"
                    :class="{ 'bg-primary': form.busy_notice_active }"
                    @click="toggleBusyNotice()">
                    <div
                      class="bg-white w-4 h-4 rounded-full shadow-md transform duration-300 ease-in-out"
                      :class="{ 'translate-x-6': form.busy_notice_active }"></div>
                  </button>
                </div>
              </div>

              <!-- خارج الجزء الذي يُطوى: خطأٌ يمنع الحفظ يظهر ولو أُطفئ المفتاح. -->
              <div v-if="form.errors.busy_notice_message" class="text-xs text-[#b91c1c] mt-2">{{ form.errors.busy_notice_message }}</div>
              <div v-if="form.errors.busy_notice_max_open" class="text-xs text-[#b91c1c] mt-2">{{ form.errors.busy_notice_max_open }}</div>

              <div v-if="form.busy_notice_active" class="mt-4">
                <label for="busy-notice-message" class="block text-sm text-gray-900 mb-1">{{ $t('Message text') }}</label>
                <textarea
                  id="busy-notice-message"
                  v-model="form.busy_notice_message"
                  rows="3"
                  maxlength="4096"
                  :placeholder="props.busyNotice?.default_message"
                  class="block w-full rounded-md border-0 py-1.5 px-3 text-gray-900 shadow-sm outline-none ring-1 ring-inset ring-gray-300 text-sm"></textarea>
                <div class="text-xs text-slate-500 mt-1">
                  {{ $t('Contact fields work in the text, for example') }} <code dir="ltr">{first_name}</code>.
                  {{ $t('Leave it empty to send the default text.') }}
                </div>

                <label for="busy-notice-max-open" class="block text-sm text-gray-900 mt-4 mb-1">{{ $t('Active conversations per employee') }}</label>
                <input
                  id="busy-notice-max-open"
                  v-model.number="form.busy_notice_max_open"
                  type="number"
                  min="1"
                  :max="busyNoticeMaxOpenLimit"
                  class="block w-full sm:w-40 rounded-md border-0 py-1.5 px-3 text-gray-900 shadow-sm outline-none ring-1 ring-inset ring-gray-300 text-sm" />
                <div class="text-xs text-slate-500 mt-1">
                  {{ $t('An active conversation is open, assigned to the employee, and the customer wrote in it during the last {minutes} minutes. Offline employees are not counted.', { minutes: busyNoticeWindowMinutes }) }}
                </div>
                <div class="text-xs text-slate-500">
                  {{ $t('Only conversations assigned to the employee count. Replying without assigning does not, so in the Off and All employees modes the message is sent only when nobody is online.') }}
                </div>
                <div class="text-xs text-slate-500">
                  {{ $t('If a flow has a Transfer to an employee step with its own message, the customer may receive both.') }}
                </div>
                <button
                  type="button"
                  class="mt-3 rounded-md bg-black px-3 py-2 text-sm text-white"
                  @click="submitForm()">
                  {{ $t('Save') }}
                </button>
              </div>
            </div>
          </div>

          <!-- الرد الآلي يعلّم المحادثة مقروءة افتراضياً (كما كان)، ومن أراد إبقاءها في
               «غير مقروء» يُطفئه. ظاهر دائماً: الردود الآلية تعمل والتذاكر مُطفأة أيضاً. -->
          <div class="bg-white border border-slate-200 rounded-lg pt-2 text-sm px-4 mb-20">
            <div class="w-full py-2 mb-4 mt-2">
              <div class="flex w-full">
                <div class="w-3/4 text-md">
                  <h4 class="text-[16px]">{{ $t('Mark the conversation as read after an automated reply') }}</h4>
                  <div class="mb-1 text-slate-500">
                    {{ $t('When off, the conversation stays in Unread until an employee opens it, even if an auto reply, an automated flow or the AI assistant answered the customer.') }}
                  </div>
                </div>
                <div class="w-1/4">
                  <button
                    type="button"
                    role="switch"
                    :aria-checked="form.mark_read_after_auto_reply"
                    :aria-label="$t('Mark the conversation as read after an automated reply')"
                    class="ml-auto w-12 h-6 flex items-center bg-gray-300 rounded-full p-1"
                    :class="{ 'bg-primary': form.mark_read_after_auto_reply }"
                    @click="toggleMarkReadAfterAutoReply()">
                    <div
                      class="bg-white w-4 h-4 rounded-full shadow-md transform duration-300 ease-in-out"
                      :class="{ 'translate-x-6': form.mark_read_after_auto_reply }"></div>
                  </button>
                </div>
              </div>
            </div>
          </div>

          <!-- صندوق الكتابة الكبير دائماً: مطفأ افتراضياً فيبقى كما كان (صغير بلا AI
               وكبير معه)، ومن أراد الكبير لكل الموظفين يفعّله. -->
          <div class="bg-white border border-slate-200 rounded-lg pt-2 text-sm px-4 mb-20">
            <div class="w-full py-2 mb-4 mt-2">
              <div class="flex w-full">
                <div class="w-3/4 text-md">
                  <h4 class="text-[16px]">{{ $t('Always show the large message box') }}</h4>
                  <div class="mb-1 text-slate-500">
                    {{ $t('Shows the large message box with its toolbar in conversations even when the AI suggestion button is off. When off, the large box appears only with the AI suggestion button.') }}
                  </div>
                </div>
                <div class="w-1/4">
                  <button
                    type="button"
                    role="switch"
                    :aria-checked="form.always_wide_composer"
                    :aria-label="$t('Always show the large message box')"
                    class="ml-auto w-12 h-6 flex items-center bg-gray-300 rounded-full p-1"
                    :class="{ 'bg-primary': form.always_wide_composer }"
                    @click="toggleAlwaysWideComposer()">
                    <div
                      class="bg-white w-4 h-4 rounded-full shadow-md transform duration-300 ease-in-out"
                      :class="{ 'translate-x-6': form.always_wide_composer }"></div>
                  </button>
                </div>
              </div>
            </div>
          </div>

          <!-- استبيان رضا العميل بعد إغلاق المحادثة -->
          <div class="bg-white border border-slate-200 rounded-lg pt-2 text-sm px-4 mb-20">
            <div class="w-full py-2 mb-4 mt-2">
              <div class="flex w-full">
                <div class="w-3/4 text-md">
                  <h4 class="text-[16px]">{{ $t('Ask for a rating after closing a conversation') }}</h4>
                  <div class="mb-1 text-slate-500">
                    {{ $t('When a conversation is marked as closed, the customer receives a message with a rating link.') }}
                  </div>
                </div>
                <div class="w-1/4">
                  <div
                    class="ml-auto w-12 h-6 flex items-center bg-gray-300 rounded-full p-1"
                    :class="{ 'bg-primary': form.rating_survey_active }"
                    @click="toggleRatingSurvey()">
                    <div
                      class="bg-white w-4 h-4 rounded-full shadow-md transform duration-300 ease-in-out"
                      :class="{ 'translate-x-6': form.rating_survey_active }"></div>
                  </div>
                </div>
              </div>

              <div v-if="form.rating_survey_active" class="mt-4">
                <label class="block text-sm text-gray-900 mb-1">{{ $t('Message text') }}</label>
                <textarea
                  v-model="form.rating_survey_message"
                  rows="3"
                  class="block w-full rounded-md border-0 py-1.5 px-3 text-gray-900 shadow-sm outline-none ring-1 ring-inset ring-gray-300 text-sm"></textarea>
                <div class="text-xs text-slate-500 mt-1">
                  {{ $t('The link is sent as a button, so {rating_link} is not needed in the text. Contact fields such as {first_name} work.') }}
                </div>
                <div class="text-xs text-slate-500">
                  {{ $t('The link works once and expires after {days} days.', { days: props.ratingLinkValidDays }) }}
                </div>

                <label class="block text-sm text-gray-900 mt-4 mb-1">{{ $t('Button text') }}</label>
                <input
                  v-model="form.rating_survey_button_label"
                  type="text"
                  :maxlength="props.ratingButtonLabelMax"
                  :placeholder="props.ratingSurvey?.button_label"
                  class="block w-full sm:w-72 rounded-md border-0 py-1.5 px-3 text-gray-900 shadow-sm outline-none ring-1 ring-inset ring-gray-300 text-sm" />
                <div class="text-xs text-slate-500 mt-1">
                  {{ $t('WhatsApp allows :max characters at most.').replace(':max', props.ratingButtonLabelMax) }}
                </div>

                <label class="block text-sm text-gray-900 mt-4 mb-1">{{ $t('Days before the same customer is asked again') }}</label>
                <input
                  v-model.number="form.rating_survey_cooldown_days"
                  type="number"
                  min="0"
                  :max="props.ratingMaxCooldownDays"
                  class="block w-full sm:w-40 rounded-md border-0 py-1.5 px-3 text-gray-900 shadow-sm outline-none ring-1 ring-inset ring-gray-300 text-sm" />
                <div class="text-xs text-slate-500 mt-1">
                  {{ $t('A rating is requested once per conversation. This is the minimum gap between two requests to the same customer. Use 0 for no gap.') }}
                </div>
                <button
                  type="button"
                  class="mt-3 rounded-md bg-black px-3 py-2 text-sm text-white"
                  @click="submitForm()">
                  {{ $t('Save') }}
                </button>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </SettingLayout>
</template>
<script setup>
import SettingLayout from './Layout.vue'
import { ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import { useTrans } from '@/Composables/useTrans'

const trans = useTrans()

const props = defineProps(['rows', 'filters', 'settings', 'modules', 'ratingSurvey', 'ratingLinkValidDays', 'ratingMaxCooldownDays', 'ratingButtonLabelMax', 'markReadAfterAutoReply', 'alwaysWideComposer', 'busyNotice'])
const config = ref(props.settings.metadata)
const settings = ref(config.value ? JSON.parse(config.value) : null)

// وضع الإسناد: يدوي | تلقائي (توزيع على موظف واحد) | مشترك (يظهر للجميع)
// نستنتج القيمة الافتراضية من الإعداد القديم auto_assignment لضمان التوافق.
const initialMode =
  settings.value?.tickets?.assignment_mode ??
  (settings.value?.tickets?.auto_assignment ? 'auto' : 'manual')

const assignmentModes = [
  {
    value: 'manual',
    label: 'Off',
    description: 'Team members pick conversations manually from Unassigned folder.',
  },
  {
    value: 'auto',
    label: 'Auto',
    description: 'Distribute conversations among online team members. If no one is online, they wait in Unassigned.',
  },
  {
    value: 'round_robin',
    label: 'Round robin',
    description: 'Assign conversations in order to online agents only: agent 1, then 2, then 3, then back to 1.',
  },
  {
    value: 'shared',
    label: 'All employees',
    description: 'Show every conversation to all employees so anyone can reply.',
  },
]

const form = useForm({
  active: settings.value?.tickets?.active ?? false,
  assignment_mode: initialMode,
  auto_assignment: ['auto', 'round_robin'].includes(initialMode),
  reassign_reopened_chats: settings.value?.tickets?.reassign_reopened_chats ?? false,
  allow_agents_to_view_all_chats: settings.value?.tickets?.allow_agents_to_view_all_chats ?? false,
  encrypt_contacts_for_agents: settings.value?.tickets?.encrypt_contacts_for_agents ?? false,
  rating_survey_active: props.ratingSurvey?.active ?? false,
  rating_survey_message: props.ratingSurvey?.message ?? '',
  rating_survey_button_label: props.ratingSurvey?.button_label ?? '',
  rating_survey_cooldown_days: props.ratingSurvey?.cooldown_days ?? 30,
  mark_read_after_auto_reply: props.markReadAfterAutoReply ?? true,
  always_wide_composer: props.alwaysWideComposer ?? false,
  busy_notice_active: props.busyNotice?.active ?? false,
  busy_notice_message: props.busyNotice?.message ?? '',
  busy_notice_max_open: props.busyNotice?.max_open ?? 1,
})

// حدود «كل الموظفين مشغولون» من الخادم (AgentsBusyNotice)، فلا تُكرَّر هنا.
const busyNoticeMaxOpenLimit = props.busyNotice?.max_open_limit ?? 50
const busyNoticeWindowMinutes = props.busyNotice?.window_minutes ?? 60

const toggleBusyNotice = () => {
  form.busy_notice_active = !form.busy_notice_active
  submitForm()
}

// الصفحة ترسل كل الحقول مع أي مفتاح: خانة فارغة أو خارج الحدود كانت تُرجع 422
// فلا يُحفظ شيء (ولا إيقاف الخاصية نفسها). الفارغ يعود إلى المحفوظ، والباقي
// يُقرَّب إلى أقرب عدد صحيح داخل الحدود.
const normalizeBusyNoticeMaxOpen = () => {
  const raw = form.busy_notice_max_open
  const value = Number(raw)
  if (raw === '' || raw === null || raw === undefined || !Number.isFinite(value)) {
    form.busy_notice_max_open = props.busyNotice?.max_open ?? 1
    return
  }
  form.busy_notice_max_open = Math.min(Math.max(Math.round(value), 1), busyNoticeMaxOpenLimit)
}

const toggleState1 = () => {
  form.active = !form.active
  submitForm()
}

const toggleState2 = () => {
  form.reassign_reopened_chats = !form.reassign_reopened_chats
  submitForm()
}

const toggleState3 = () => {
  form.allow_agents_to_view_all_chats = !form.allow_agents_to_view_all_chats
  submitForm()
}
const toggleState4 = () => {
  form.encrypt_contacts_for_agents = !form.encrypt_contacts_for_agents
  submitForm()
}

const toggleRatingSurvey = () => {
  form.rating_survey_active = !form.rating_survey_active
  submitForm()
}

const toggleMarkReadAfterAutoReply = () => {
  form.mark_read_after_auto_reply = !form.mark_read_after_auto_reply
  submitForm()
}

const toggleAlwaysWideComposer = () => {
  form.always_wide_composer = !form.always_wide_composer
  submitForm()
}

const selectAssignmentMode = (mode) => {
  form.assignment_mode = mode
  // نبقي auto_assignment متزامناً مع أوضاع الإسناد التلقائي (auto + round_robin).
  form.auto_assignment = ['auto', 'round_robin'].includes(mode)
  submitForm()
}

const submitForm = async () => {
  normalizeBusyNoticeMaxOpen()
  form.post('/settings/tickets', {
    preserveScroll: true,
  })
}
</script>

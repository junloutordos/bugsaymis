<script setup>
import AppButton from '@/Components/AppButton.vue'
/* Contract: prop `group`; emits `saved` with the server's fresh group (PUT /admin/settings/holiday). */
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import PersonPicker from '@/Components/Access/PersonPicker.vue'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import { inputCls, toLocalInput, fromLocalInput, useGroupSave } from '@/Components/Settings/useGroupSave'

const props = defineProps({ group: { type: Object, required: true } })
const emit = defineEmits(['saved'])

const { errors, saving, save: put } = useGroupSave(() => props.group.key, emit)

const MESSAGE_MAX = 200
const value = (key) => props.group.settings.find((s) => s.key === key)?.value

const draft = ref({})
const users = ref([])
const confirming = ref(false)
watch(() => props.group, () => {
  draft.value = {
    message: value('holiday.message') ?? '',
    starts: toLocalInput(value('holiday.starts_at')),
    ends: toLocalInput(value('holiday.ends_at')),
  }
  users.value = (props.group.bypass_users || []).map((u) => ({ id: u.id, name: u.name }))
  confirming.value = false
}, { immediate: true })

const now = ref(Date.now())
const timer = setInterval(() => { now.value = Date.now() }, 15000)
onBeforeUnmount(() => clearInterval(timer))

const when = (v) => new Date(v).toLocaleString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' })

// Mirrors App\Services\HolidayBreak::active() on the saved values.
const state = computed(() => {
  const starts = value('holiday.starts_at')
  const ends = value('holiday.ends_at')
  if (!value('holiday.enabled')) return { key: 'off', title: 'Holiday break is off', note: 'Everyone can use Atlas.' }
  if (now.value >= new Date(ends).getTime()) return { key: 'over', title: 'Holiday break is over', note: `It ended ${when(ends)}. Everyone can use Atlas.` }
  if (starts && now.value < new Date(starts).getTime()) return { key: 'scheduled', title: 'Holiday break is scheduled', note: `It starts ${when(starts)} and ends ${when(ends)}.` }
  return { key: 'on', title: 'Holiday break is on', note: `Staff and students see the greeting until ${when(ends)}.` }
})
const running = computed(() => ['on', 'scheduled'].includes(state.value.key))

const endMs = computed(() => (draft.value.ends ? new Date(draft.value.ends).getTime() : 0))
const dateProblem = computed(() => {
  if (!draft.value.ends || endMs.value <= now.value) return 'Choose a reopening time that is still to come.'
  if (draft.value.starts && new Date(draft.value.starts).getTime() >= endMs.value) return 'The start must be before the reopening time.'
  return ''
})
const remaining = computed(() => MESSAGE_MAX - draft.value.message.length)

const addUser = (u) => { if (u && !users.value.some((x) => x.id === u.id)) users.value.push({ id: u.id, name: u.name }) }
const removeUser = (id) => { users.value = users.value.filter((u) => u.id !== id) }

const details = () => ({
  'holiday.message': draft.value.message,
  'holiday.starts_at': fromLocalInput(draft.value.starts),
  'holiday.ends_at': fromLocalInput(draft.value.ends),
  'holiday.bypass_user_ids': users.value.map((u) => u.id),
})
const save = () => put(details())
const turnOn = () => put({ ...details(), 'holiday.enabled': true })
const cancelSchedule = () => put({ 'holiday.enabled': false })
// Moves the end to now instead of switching off, so DTR auto-lock still waits for the first working day after it.
const endNow = () => put({ 'holiday.ends_at': new Date().toISOString() })
</script>

<template>
  <form class="space-y-6" @submit.prevent="save">
    <div :class="['flex flex-wrap items-center justify-between gap-3 rounded-lg border px-4 py-3', running ? 'border-emerald-200 bg-emerald-50' : 'border-slate-200 bg-slate-50']" role="status">
      <div class="min-w-0">
        <p :class="['text-base font-semibold', running ? 'text-emerald-900' : 'text-slate-700']">{{ state.title }}</p>
        <p :class="['mt-0.5 text-sm', running ? 'text-emerald-800' : 'text-slate-500']">{{ state.note }}</p>
      </div>
      <button v-if="state.key === 'on'" type="button" :disabled="saving" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60" @click="endNow">End the break now</button>
      <button v-else-if="state.key === 'scheduled'" type="button" :disabled="saving" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60" @click="cancelSchedule">Cancel the break</button>
      <AppButton v-else type="button" :disabled="saving || !!dateProblem" @click="confirming = true">Turn on</AppButton>
    </div>

    <div v-if="confirming" class="rounded-lg border border-amber-200 bg-amber-50 p-4" role="alertdialog" aria-labelledby="holiday-confirm-title">
      <p id="holiday-confirm-title" class="text-sm font-semibold text-amber-900">Turn on the holiday break?</p>
      <p class="mt-1 text-sm text-amber-800">
        {{ draft.starts ? `From ${when(draft.starts)}` : 'Right away' }}, staff and Student Portal users see only the greeting, and unsaved work on open pages is lost. Atlas opens again {{ when(draft.ends) }}.
      </p>
      <div class="mt-3 flex flex-wrap gap-2">
        <AppButton type="button" :disabled="saving" @click="turnOn">{{ saving ? 'Saving…' : 'Turn on the break' }}</AppButton>
        <button type="button" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="confirming = false">Cancel</button>
      </div>
    </div>

    <div>
      <div class="grid gap-4 sm:grid-cols-2">
        <div>
          <label for="holiday-starts" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Starts at (optional)</label>
          <input id="holiday-starts" v-model="draft.starts" type="datetime-local" :class="inputCls" />
          <p v-if="errors['holiday.starts_at']" class="mt-1 text-xs text-red-600">{{ errors['holiday.starts_at'] }}</p>
        </div>
        <div>
          <label for="holiday-ends" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Atlas opens again at</label>
          <input id="holiday-ends" v-model="draft.ends" type="datetime-local" required :class="inputCls" />
          <p v-if="errors['holiday.ends_at']" class="mt-1 text-xs text-red-600">{{ errors['holiday.ends_at'] }}</p>
        </div>
      </div>
      <p v-if="dateProblem && state.key !== 'over'" class="mt-2 text-xs text-red-600">{{ dateProblem }}</p>
      <p v-else class="mt-2 text-xs text-slate-500">Leave the start empty to begin as soon as you turn it on.</p>
    </div>

    <div>
      <label for="holiday-message" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Message under the greeting</label>
      <textarea id="holiday-message" v-model="draft.message" rows="2" :maxlength="MESSAGE_MAX" :class="inputCls" />
      <p class="mt-1 text-xs text-slate-500">{{ remaining }} characters left</p>
      <p v-if="errors['holiday.message']" class="mt-1 text-xs text-red-600">{{ errors['holiday.message'] }}</p>
    </div>

    <div>
      <p class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Users who can continue to Atlas</p>
      <ul v-if="users.length" class="mb-2 flex flex-wrap gap-2">
        <li v-for="u in users" :key="u.id" class="inline-flex max-w-full items-center gap-1 rounded-full border border-slate-200 bg-slate-50 py-1 pl-3 pr-1 text-sm text-slate-800">
          <span class="truncate">{{ u.name }}</span>
          <button type="button" class="rounded-full p-1 text-slate-400 hover:bg-slate-200 hover:text-slate-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" :aria-label="`Remove ${u.name}`" @click="removeUser(u.id)">
            <XMarkIcon class="h-4 w-4" aria-hidden="true" />
          </button>
        </li>
      </ul>
      <p v-else class="mb-2 text-sm text-slate-500">Administrators only. Add people who must keep working, such as the nurse or residence hall staff.</p>
      <PersonPicker id="holiday-bypass-user" label="Add a user" hint="Search by name; pick to add." :error="errors['holiday.bypass_user_ids'] || ''" :model-value="null" @update:model-value="addUser" />
    </div>

    <p class="rounded-lg bg-slate-50 px-4 py-3 text-sm text-slate-600">
      Always available: AtlasGo, SOS, kiosks, biometrics and public pages. Work reminders, digests and DTR auto-lock wait until the break is over.
    </p>

    <div class="flex justify-end">
      <AppButton type="submit" :disabled="saving || (running && !!dateProblem)">{{ saving ? 'Saving…' : 'Save changes' }}</AppButton>
    </div>
  </form>
</template>

<script setup>
import { computed, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'

const props = defineProps({
  rows: { type: Array, required: true },
})

const STATES = {
  open: ['amber', 'Waiting'],
  rated: ['green', 'Rated'],
  na_pending: ['amber', 'N/A to confirm'],
  not_applicable: ['slate', 'Not applicable'],
}

const done = computed(() => props.rows.filter((r) => ['rated', 'not_applicable'].includes(r.state)).length)
const busy = ref(false)
// A refused "Submit to PMT" or signature lands here, next to the rows that caused it.
const refusal = computed(() => usePage().props.errors?.status ?? usePage().props.errors?.remind ?? null)

// Reassigning opens under its row; the list of people is fetched when first needed.
const moving = ref(null)
const people = ref([])
const target = ref('')
const reason = ref('')
// Held here rather than read from the page, so a refusal does not stay behind for the next row opened.
const moveErrors = ref({})
const listFailure = ref('')
const failure = computed(() => listFailure.value || moveErrors.value.user_id || moveErrors.value.reason || null)
const keyOf = (row) => `${row.type}-${row.id}`

const startMove = async (row) => {
  moving.value = keyOf(row)
  target.value = ''
  reason.value = ''
  moveErrors.value = {}
  listFailure.value = ''
  people.value = []
  try {
    const { data } = await axios.get(route('ipcr-v2.rating.raters', [row.type, row.id]))
    people.value = data
  } catch (error) {
    listFailure.value = error.response?.data?.message || 'Could not load the list of people. Close this and try again.'
  }
}

const move = (row) => router.post(route('ipcr-v2.rating.reassign', [row.type, row.id]), { user_id: target.value, reason: reason.value }, {
  preserveScroll: true,
  onStart: () => { busy.value = true },
  onSuccess: () => { moving.value = null },
  onError: (errors) => { moveErrors.value = errors },
  onFinish: () => { busy.value = false },
})

const remind = (row) => router.post(route('ipcr-v2.rating.remind', [row.type, row.id]), {}, {
  preserveScroll: true,
  onStart: () => { busy.value = true },
  onFinish: () => { busy.value = false },
})

const sendingBack = ref(false)
const backReason = ref('')
const backFailure = ref('')
const canSendBack = computed(() => !!props.rows[0]?.can_send_back)

const openSendBack = () => { backFailure.value = ''; sendingBack.value = true }

const sendBack = () => router.post(route('ipcr-v2.rating.send-back', props.rows[0].record_id), { reason: backReason.value }, {
  preserveScroll: true,
  onStart: () => { busy.value = true },
  onSuccess: () => { sendingBack.value = false; backReason.value = ''; backFailure.value = '' },
  onError: (errors) => { backFailure.value = errors.reason ?? '' },
  onFinish: () => { busy.value = false },
})

const confirmNa = (row) => router.post(route('ipcr-v2.rating.na.confirm', [row.type, row.id]), {}, {
  preserveScroll: true,
  onStart: () => { busy.value = true },
  onFinish: () => { busy.value = false },
})
</script>

<template>
  <section class="rounded-xl border border-slate-200 bg-white">
    <header class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 px-4 py-3">
      <h2 class="text-sm font-semibold text-slate-900">Who rates this IPCR</h2>
      <span class="flex flex-wrap items-center gap-3">
        <span class="text-xs text-slate-500">{{ done }} of {{ rows.length }} rows done</span>
        <AppButton v-if="canSendBack && !sendingBack" variant="secondary" @click="openSendBack">Send back to employee</AppButton>
      </span>
    </header>
    <form v-if="canSendBack && sendingBack" class="space-y-2 border-b border-slate-200 bg-slate-50 px-4 py-3" @submit.prevent="sendBack">
      <label class="block text-xs text-slate-600" for="send-back-reason">What should the employee fix? Scores already given are kept, except on rows they change.</label>
      <textarea id="send-back-reason" v-model="backReason" required maxlength="1000" rows="2" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"></textarea>
      <p v-if="backFailure" role="alert" class="text-xs text-red-600">{{ backFailure }}</p>
      <div class="flex justify-end gap-2">
        <AppButton variant="secondary" type="button" @click="sendingBack = false">Cancel</AppButton>
        <AppButton type="submit" :disabled="busy">Send back</AppButton>
      </div>
    </form>
    <p v-if="refusal" role="alert" class="border-b border-slate-200 bg-red-50 px-4 py-2 text-sm text-red-700">{{ refusal }}</p>
    <ul class="divide-y divide-slate-100">
      <li v-for="row in rows" :key="`${row.type}-${row.id}`" class="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:flex-wrap sm:items-start sm:justify-between">
        <div class="min-w-0 sm:flex-1">
          <p class="break-words text-sm font-medium text-slate-900">{{ row.target ?? row.label }}</p>
          <p class="break-words text-xs text-slate-500">
            {{ row.label }} · <template v-if="row.rater">{{ row.rater }} ({{ row.reason }})</template>
            <span v-else class="font-medium text-red-600">No rater: check the rating chain</span>
          </p>
          <p v-if="row.na_reason" class="mt-1 break-words text-xs text-slate-600">Not applicable because: {{ row.na_reason }}</p>
        </div>
        <span class="flex items-center gap-2">
          <AppBadge :color="STATES[row.state][0]">{{ STATES[row.state][1] }}</AppBadge>
          <AppButton v-if="row.can_confirm" variant="secondary" :disabled="busy" @click="confirmNa(row)">Confirm N/A</AppButton>
          <AppButton v-if="row.can_reassign && row.rater && row.state === 'open'" variant="ghost" :disabled="busy" @click="remind(row)">Remind</AppButton>
          <AppButton v-if="row.can_reassign && moving !== keyOf(row)" variant="secondary" @click="startMove(row)">Reassign</AppButton>
        </span>
        <form v-if="row.can_reassign && moving === keyOf(row)" class="w-full space-y-2 rounded-lg bg-slate-50 p-3" @submit.prevent="move(row)">
          <select v-model="target" required aria-label="New rater" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <option value="" disabled>Choose the new rater</option>
            <option v-for="person in people" :key="person.id" :value="person.id">{{ person.name }}</option>
          </select>
          <input v-model="reason" required maxlength="500" placeholder="Why is this row moving?" aria-label="Reason" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          <p v-if="failure" role="alert" class="text-xs text-red-600">{{ failure }}</p>
          <div class="flex justify-end gap-2">
            <AppButton variant="secondary" type="button" @click="moving = null">Cancel</AppButton>
            <AppButton type="submit" :disabled="busy">Reassign row</AppButton>
          </div>
        </form>
      </li>
    </ul>
  </section>
</template>

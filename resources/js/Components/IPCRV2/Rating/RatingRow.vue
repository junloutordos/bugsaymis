<script setup>
import { computed, ref, shallowRef, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'
import { confirmThen } from '@/Composables/useConfirm.js'
import AppBadge from '@/Components/AppBadge.vue'
import IpcrV2EvidenceList from '@/Components/IPCRV2/IpcrV2EvidenceList.vue'
import ScoreButtons from '@/Components/IPCRV2/Rating/ScoreButtons.vue'
import { draftFor, previewAverage } from '@/Utils/rowRating.js'

const props = defineProps({
  row: { type: Object, required: true },
  allowNa: { type: Boolean, default: true },
  showPerson: { type: Boolean, default: false },
  drafts: { type: Object, required: true },
})

const errors = ref({})
const saving = ref(false)

// The server's values changing starts the draft over; saving one row must not wipe what is being typed in another.
const draft = shallowRef()
watch(
  () => JSON.stringify([props.row.columns.map((c) => c.score), props.row.na_columns, props.row.remarks]),
  () => { draft.value = draftFor(props.drafts, props.row) },
  { immediate: true },
)

const notApplicable = computed(() => ['na_pending', 'not_applicable'].includes(props.row.state))
const isOff = (key) => props.row.plan_off.includes(key) || draft.value.naColumns.includes(key)
const average = computed(() => previewAverage(props.row, draft.value.scores, draft.value.naColumns))

const STATES = {
  open: ['amber', 'To rate'],
  rated: ['green', 'Rated'],
  na_pending: ['amber', 'N/A, waiting for confirmation'],
  not_applicable: ['slate', 'Not applicable'],
}

const options = () => ({
  preserveScroll: true,
  preserveState: true,
  onStart: () => { saving.value = true },
  onFinish: () => { saving.value = false },
  onSuccess: () => { errors.value = {}; draft.value.askingNa = false; draft.value.naReason = '' },
  onError: (e) => { errors.value = e },
})
const params = computed(() => [props.row.type, props.row.id])

const save = () => {
  const { naColumns, remarks, scores } = draft.value
  const data = { na_columns: naColumns, remarks }
  for (const column of props.row.columns) {
    if (!isOff(column.key)) data[`${column.key}_rating`] = scores[column.key]
  }
  router.put(route('ipcr-v2.rating.rate', params.value), data, options())
}
const markNa = () => router.post(route('ipcr-v2.rating.na', params.value), { reason: draft.value.naReason }, options())
const withdrawNa = () => confirmThen(
  { title: 'Score this row after all?', text: 'The not applicable mark is removed. A confirmed mark would need confirming again.', confirmText: 'Withdraw N/A' },
  () => router.delete(route('ipcr-v2.rating.na.withdraw', params.value), options()),
)
</script>

<template>
  <article class="rounded-xl border border-slate-200 bg-white p-4">
    <header class="flex flex-wrap items-start justify-between gap-2">
      <div class="min-w-0">
        <h3 class="break-words text-sm font-semibold text-slate-900">{{ showPerson ? row.person.name : (row.target ?? row.label) }}</h3>
        <p class="mt-0.5 break-words text-xs text-slate-500">{{ row.label }} · {{ row.period }} · You rate this as: {{ row.reason ?? 'assigned rater' }}</p>
      </div>
      <AppBadge :color="STATES[row.state][0]">{{ STATES[row.state][1] }}</AppBadge>
    </header>

    <div class="mt-3 grid gap-4 lg:grid-cols-2">
      <div class="min-w-0 space-y-2 text-sm">
        <p v-if="row.planned" class="break-words text-slate-600"><span class="font-medium text-slate-800">Target:</span> {{ row.planned }}</p>
        <p class="whitespace-pre-line break-words text-slate-700">{{ row.accomplishment || 'No accomplishment written.' }}</p>
        <a v-if="row.mov_link" :href="row.mov_link" target="_blank" rel="noopener noreferrer" class="inline-block text-indigo-600 hover:underline">Open means of verification</a>
        <IpcrV2EvidenceList compact :entries="row.evidence" />
      </div>

      <div v-if="notApplicable" class="rounded-lg border border-slate-200 p-3 text-sm">
        <p class="break-words text-slate-700"><span class="font-medium">Reason:</span> {{ row.na_reason }}</p>
        <AppButton class="mt-3" variant="secondary" :disabled="saving" @click="withdrawNa">Withdraw and score it</AppButton>
      </div>

      <div v-else class="space-y-3">
        <div v-for="column in row.columns" :key="column.key">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-sm font-medium text-slate-800">
              {{ column.label }}<span v-if="column.weight > 1" class="font-normal text-slate-500"> · {{ column.weight }}%</span>
              <span v-if="column.self" class="ml-1 text-xs font-normal text-slate-500">(self {{ column.self }})</span>
            </span>
            <span v-if="row.plan_off.includes(column.key)" class="text-xs text-slate-500">N/A, set by the work plan</span>
            <span v-else-if="column.key === 'quality' && row.student_eval" class="text-sm text-slate-700">
              {{ row.student_eval.value === null ? 'Waiting for the student evaluation' : `${row.student_eval.value} from the student evaluation` }}
            </span>
            <span v-else class="flex items-center gap-2">
              <ScoreButtons v-model="draft.scores[column.key]" :label="`${column.label} for ${row.person.name}`" :disabled="draft.naColumns.includes(column.key)" />
              <label v-if="allowNa && row.tickable.includes(column.key)" class="flex items-center gap-1 text-xs text-slate-600">
                <input v-model="draft.naColumns" type="checkbox" :value="column.key" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" /> N/A
              </label>
            </span>
          </div>
          <p v-if="errors[`${column.key}_rating`]" class="mt-1 text-xs text-red-600">{{ errors[`${column.key}_rating`] }}</p>
        </div>
        <p v-if="errors.na_columns" class="text-xs text-red-600">{{ errors.na_columns }}</p>

        <textarea v-model="draft.remarks" rows="2" maxlength="1000" placeholder="Remarks (optional)" :aria-label="`Remarks for ${row.person.name}`" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />

        <div class="flex flex-wrap items-center justify-between gap-2">
          <span class="text-sm text-slate-600">Row rating: <strong class="tabular-nums text-slate-900">{{ average === null ? '—' : average.toFixed(2) }}</strong></span>
          <span class="flex items-center gap-2">
            <button v-if="allowNa && !draft.askingNa" type="button" class="text-sm text-slate-500 hover:text-slate-800 hover:underline" @click="draft.askingNa = true">Row does not apply</button>
            <AppButton :disabled="saving" @click="save">Save rating</AppButton>
          </span>
        </div>

        <div v-if="draft.askingNa" class="rounded-lg border border-slate-200 p-3">
          <textarea v-model="draft.naReason" rows="2" maxlength="1000" placeholder="Why does this row not apply? The Division Chief will confirm." aria-label="Reason the row does not apply" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          <p v-if="errors.reason" class="mt-1 text-xs text-red-600">{{ errors.reason }}</p>
          <div class="mt-2 flex justify-end gap-2">
            <AppButton variant="secondary" @click="draft.askingNa = false">Cancel</AppButton>
            <AppButton :disabled="saving" @click="markNa">Mark not applicable</AppButton>
          </div>
        </div>
      </div>
    </div>
  </article>
</template>

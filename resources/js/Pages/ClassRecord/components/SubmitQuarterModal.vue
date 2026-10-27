<script setup>
import { computed, ref, watch } from 'vue'
import { ExclamationTriangleIcon, LockClosedIcon } from '@heroicons/vue/24/outline'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import ApprovalPinField from './ApprovalPinField.vue'

const props = defineProps({
  show: Boolean,
  quarter: { type: Number, required: true },
  stats: { type: Object, default: () => ({}) },
  hasPin: Boolean,
  busy: Boolean,
  error: { type: String, default: '' },
  canBypass: Boolean,   // Administrator may submit past the Character Rating gate
  signingFor: { type: String, default: null },   // set when the viewer only covers the record's teacher (Access Control → Delegations)
})
const emit = defineEmits(['close', 'confirm'])

const pin = ref('')
watch(() => props.show, (v) => { if (!v) pin.value = '' })

// Warnings only — a teacher may still submit with blanks (the approvers decide).
const warnings = computed(() => {
  const s = props.stats ?? {}
  const list = []
  if (!s.enrolled) list.push('No students are on this quarter\'s roster.')
  if (!s.assessments) list.push('No graded assessments have been plotted.')
  else if (s.expected_scores && s.entered_scores < s.expected_scores) {
    list.push(`${s.expected_scores - s.entered_scores} of ${s.expected_scores} scores are still blank.`)
  }
  return list
})

const pinOk = computed(() => !props.hasPin || /^\d{6}$/.test(pin.value))
// CIM 4.6 §3.4.2.3 hard gate — every teacher on the record must have completed the Character Rating.
const characterPending = computed(() => props.stats?.character_pending ?? [])
const blocked = computed(() => characterPending.value.length > 0 && !props.canBypass)
</script>

<template>
  <AppModal :show="show" :title="`Submit Quarter ${quarter} for approval`" size="md" @close="emit('close')">
    <div class="space-y-4">
      <dl class="grid grid-cols-3 gap-3 rounded-lg border border-slate-200 bg-slate-50/70 p-3 text-center">
        <div><dt class="text-xs text-slate-500">Students</dt><dd class="text-lg font-semibold text-slate-900">{{ stats.enrolled ?? 0 }}</dd></div>
        <div><dt class="text-xs text-slate-500">Assessments</dt><dd class="text-lg font-semibold text-slate-900">{{ stats.assessments ?? 0 }}</dd></div>
        <div><dt class="text-xs text-slate-500">Scores entered</dt><dd class="text-lg font-semibold text-slate-900">{{ stats.completeness_pct == null ? '—' : stats.completeness_pct + '%' }}</dd></div>
      </dl>

      <div v-if="characterPending.length" class="rounded-lg border border-danger-200 bg-danger-50 p-3 text-sm text-danger-700">
        <p class="flex items-start gap-2 font-medium">
          <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
          Character Rating must be completed before this quarter can be submitted.
        </p>
        <p class="mt-1 pl-6 text-xs">Still pending: {{ characterPending.join(', ') }}. Each teacher marks it complete in the Character Rating tab.</p>
      </div>

      <ul v-if="warnings.length" class="space-y-1.5 rounded-lg border border-warning-200 bg-warning-50 p-3">
        <li v-for="w in warnings" :key="w" class="flex items-start gap-2 text-sm text-warning-700">
          <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" /> {{ w }}
        </li>
      </ul>

      <p class="flex items-start gap-2 text-sm text-slate-600">
        <LockClosedIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
        Submitting signs this quarter and locks it for editing. It then goes to the Academic Unit Head, the
        Assistant CID Chief for Academic Affairs (when assigned) and the CID Chief. Only an approved unlock request can reopen it.
      </p>

      <p v-if="signingFor" class="rounded-lg border border-indigo-100 bg-indigo-50 p-3 text-sm text-indigo-800">
        You're submitting <strong>for {{ signingFor }}</strong>. The signature is <strong>yours</strong> — your own PIN and signature,
        printed as “Subject Teacher — for {{ signingFor }}”.
        <template v-if="!hasPin"> You haven't set a digital signature PIN yet — set one in your Profile first.</template>
      </p>

      <ApprovalPinField v-if="hasPin" v-model="pin" :error="error" />
      <p v-else-if="error" class="text-sm text-danger-600">{{ error }}</p>
    </div>

    <template #footer>
      <AppButton variant="secondary" :disabled="busy" @click="emit('close')">Cancel</AppButton>
      <AppButton :disabled="busy || !pinOk || blocked" @click="emit('confirm', hasPin ? pin : null)">
        {{ busy ? 'Submitting…' : `Sign and submit Q${quarter}` }}
      </AppButton>
    </template>
  </AppModal>
</template>

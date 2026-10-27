<script setup>
// Teacher asks to move one plotted assessment to a LATER date. The date only changes once the Homeroom
// Coordinator accepts; students are told right away that the move is pending approval.
import { ref, computed, watch } from 'vue'
import axios from 'axios'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import { ExclamationTriangleIcon, InformationCircleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  show:    { type: Boolean, default: false },
  item:    { type: Object, default: null },    // WAT item: assessment_id, title, subject_name, date, section_name, grade
  reasons: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['close', 'submitted'])

const toDate = ref('')
const reasonCode = ref('')
const note = ref('')
const impact = ref(null)
const problem = ref('')
const checking = ref(false)
const saving = ref(false)

const fmt = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })
const minDate = computed(() => {
  if (!props.item) return ''
  const d = new Date(props.item.date + 'T00:00:00')
  d.setDate(d.getDate() + 1)
  return d.toISOString().slice(0, 10)
})

watch(() => props.show, open => {
  if (open) { toDate.value = ''; reasonCode.value = ''; note.value = ''; impact.value = null; problem.value = '' }
})

let timer = null
watch(toDate, value => {
  impact.value = null
  problem.value = ''
  clearTimeout(timer)
  if (!value || !props.item) return
  if (value < minDate.value) { problem.value = 'Pick a date after the current one.'; return }
  const day = new Date(value + 'T00:00:00').getDay()
  if (day === 0 || day === 6) { problem.value = 'Pick a weekday (Monday to Friday).'; return }
  checking.value = true
  timer = setTimeout(async () => {
    try {
      const { data } = await axios.get(route('class-records.wat.reschedules.preview'), {
        params: { assessment_id: props.item.assessment_id, from_date: props.item.date, to_date: value },
      })
      if (toDate.value === value) impact.value = data
    } catch (e) {
      if (toDate.value === value) problem.value = e.response?.data?.message || 'This date cannot be used.'
    } finally {
      checking.value = false
    }
  }, 350)
})

const needsNote = computed(() => reasonCode.value === 'other')
const canSubmit = computed(() => toDate.value && reasonCode.value && !problem.value && !checking.value && impact.value && (!needsNote.value || note.value.trim()))

async function submit() {
  if (!canSubmit.value || saving.value) return
  saving.value = true
  try {
    await axios.post(route('class-records.wat.reschedules.store'), {
      assessment_id: props.item.assessment_id,
      from_date: props.item.date,
      to_date: toDate.value,
      reason_code: reasonCode.value,
      reason_note: note.value.trim() || null,
    })
    emit('submitted')
  } catch (e) {
    problem.value = e.response?.data?.message || 'Could not send the request.'
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <AppModal :show="show" title="Reschedule assessment" subtitle="The date changes only after the Homeroom Coordinator accepts." size="lg" @close="emit('close')">
    <div v-if="item" class="space-y-4">
      <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2.5">
        <p class="text-sm font-semibold text-slate-800">{{ item.title }}</p>
        <p class="text-xs text-slate-500">{{ item.subject_name }} · Grade {{ item.grade }} — {{ item.section_name }}</p>
        <p class="mt-1 text-xs text-slate-600">Currently on <strong>{{ fmt(item.date) }}</strong></p>
      </div>

      <div>
        <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">New date (later than the current one)</label>
        <input v-model="toDate" type="date" :min="minDate"
          class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </div>

      <div>
        <label class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Reason</label>
        <select v-model="reasonCode"
          class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option value="" disabled>Select a reason</option>
          <option v-for="(label, code) in reasons" :key="code" :value="code">{{ label }}</option>
        </select>
        <textarea v-model="note" rows="2" maxlength="500"
          :placeholder="needsNote ? 'Describe the reason (required)' : 'Add detail for the coordinator (optional — not shown to students)'"
          class="mt-2 w-full resize-none rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      </div>

      <div v-if="problem" class="flex items-start gap-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
        <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" /> <span>{{ problem }}</span>
      </div>
      <p v-else-if="checking" class="text-xs text-slate-400">Checking the date…</p>
      <div v-else-if="impact" class="space-y-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2.5 text-xs text-slate-600">
        <p class="flex items-start gap-2">
          <InformationCircleIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
          <span v-if="impact.announced">{{ impact.students }} student{{ impact.students === 1 ? '' : 's' }} will be told right away that the move is pending approval, and again once it is confirmed.</span>
          <span v-else>Students have not been sent this week's schedule yet, so they will see the final date in the normal approval email.</span>
        </p>
        <p v-if="impact.weeks.length" class="pl-6">
          If accepted, the coordinator must regenerate and re-sign: <strong>{{ impact.weeks.map(w => w.label).join('; ') }}</strong>.
        </p>
      </div>

      <div class="flex justify-end gap-2 pt-1">
        <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
        <AppButton :disabled="!canSubmit" :loading="saving" @click="submit">Send request</AppButton>
      </div>
    </div>
  </AppModal>
</template>

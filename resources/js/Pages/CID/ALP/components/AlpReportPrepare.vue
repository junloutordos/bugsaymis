<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { computed, ref, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import { LockClosedIcon, PlusIcon } from '@heroicons/vue/24/outline'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AlpRichField from '../Partials/AlpRichField.vue'

const props = defineProps({
  cycleId: { type: Number, required: true },
  schoolYear: { type: String, default: '' },
  periods: { type: Object, default: () => ({}) },
  remarkOptions: { type: Array, default: () => [] },
  hasLedger: Boolean,
  isAdviser: Boolean,
  // Changes whenever a saved report changes, so the form reloads after a signature or a return.
  stamp: { type: String, default: '' },
})
const emit = defineEmits(['sign'])

const TITLES = { accomplishment: 'Accomplishment Report', attendance_summary: 'Attendance Summary Report', coordinator: 'Coordinator Accomplishment Report', financial: 'Financial Report' }
// Report types whose signing chain starts with the adviser, so Submit is also their signature.
const ADVISER_SIGNS_FIRST = ['accomplishment', 'attendance_summary', 'attendance_infractions']

const emptyRow = () => ({ strength: '', weakness: '', gap: '', recommendation: '' })
// The field must not be called "data": useForm has a data() method of that name, and overwriting it stops every post.
const form = useForm({ report_type: 'accomplishment', period: 'Year-end', details: { assessment: [emptyRow()], remarks: {}, narrative: '' }, status: 'draft', not_applicable: false })

const preview = ref(null)
const loading = ref(false)
const loadError = ref('')
const remarkError = ref('')

const periodOptions = computed(() => props.periods[form.report_type] || [])
const isAssessment = computed(() => ['accomplishment', 'coordinator'].includes(form.report_type))
const isAutomatic = computed(() => ['financial', 'attendance_summary', 'attendance_infractions'].includes(form.report_type))
const existing = computed(() => preview.value?.existing || null)
const locked = computed(() => !!existing.value?.locked)
const activities = computed(() => preview.value?.activities || [])
const members = computed(() => preview.value?.rows || [])
const showsForm = computed(() => ['accomplishment', 'attendance_summary'].includes(form.report_type))
const unanswered = computed(() => activities.value.filter(row => !form.details.remarks[row.activity_id]).length)

const day = value => value ? new Date(`${value}T00:00:00`).toLocaleDateString('en-PH', { month: 'long', day: 'numeric', year: 'numeric' }) : null
const coverage = computed(() => {
  const from = day(preview.value?.from)
  const to = day(preview.value?.to)
  if (from && to) return `${from} to ${to}`
  if (to) return `Up to ${to}`
  if (from) return `From ${from}`
  return 'The whole school year'
})

let request = 0
const load = async () => {
  const current = ++request
  loading.value = true
  loadError.value = ''
  remarkError.value = ''
  try {
    const { data } = await axios.get(route('alp.reports.preview', [props.cycleId]), { params: { report_type: form.report_type, period: form.period } })
    if (current !== request) return
    preview.value = data
    const saved = data.existing
    form.details = {
      assessment: saved?.assessment?.length ? saved.assessment.map(row => ({ ...emptyRow(), ...row })) : [emptyRow()],
      remarks: { ...(saved?.remarks || {}) },
      narrative: saved?.narrative || '',
    }
    form.not_applicable = !!saved?.not_applicable
  } catch (error) {
    if (current !== request) return
    preview.value = null
    loadError.value = error.response?.data?.errors?.period?.[0] || 'The report could not be loaded. Check your connection, then pick the period again.'
  } finally {
    if (current === request) loading.value = false
  }
}
watch(() => [form.report_type, form.period, props.stamp], load, { immediate: true })

const onTypeChange = () => {
  if (!periodOptions.value.includes(form.period)) form.period = 'Year-end'
}

const payload = () => ({ report_type: form.report_type, period: form.period, status: form.status, not_applicable: form.not_applicable, data: JSON.parse(JSON.stringify(form.details)) })

const save = (status) => {
  remarkError.value = ''
  form.clearErrors()
  if (status === 'submitted' && form.report_type === 'accomplishment' && unanswered.value) {
    remarkError.value = `Choose a remark for every activity before submitting (${unanswered.value} left).`
    return
  }
  form.status = status
  const url = route('alp.reports.store', props.cycleId)
  if (status === 'submitted' && props.isAdviser && ADVISER_SIGNS_FIRST.includes(form.report_type)) {
    emit('sign', { label: 'Sign and submit report', url, data: payload(), done: load })
    return
  }
  form.transform(payload).post(url, { preserveScroll: true, onSuccess: load })
}
</script>

<template>
  <AppCard title="Prepare report">
    <div class="grid gap-3 md:grid-cols-2">
      <AppSelect v-model="form.report_type" label="Report type" :show-blank="false" @update:model-value="onTypeChange">
        <option value="accomplishment">Accomplishment</option>
        <option value="attendance_summary">Attendance summary</option>
        <option value="attendance_infractions">Attendance infractions</option>
        <option value="financial">Financial</option>
        <option value="coordinator">Coordinator</option>
        <option value="adviser_evaluation">Adviser evaluation</option>
      </AppSelect>
      <div>
        <AppSelect v-model="form.period" label="Period" :show-blank="false">
          <option v-for="option in periodOptions" :key="option" :value="option">{{ option }}</option>
        </AppSelect>
        <p v-if="form.errors.period" class="mt-1 text-xs text-danger-600">{{ form.errors.period }}</p>
      </div>
    </div>

    <p v-if="loadError" class="mt-3 rounded-lg bg-warning-50 px-3 py-2 text-xs text-warning-800" role="alert">{{ loadError }}</p>
    <SkeletonRows v-else-if="loading" :rows="4" height="h-10" class="mt-3" label="Loading the report" />

    <template v-else-if="preview">
      <p v-if="locked" class="mt-3 flex items-start gap-2 rounded-lg bg-slate-100 px-3 py-2 text-xs text-slate-700">
        <LockClosedIcon class="h-4 w-4 shrink-0" />
        This report is {{ existing.status === 'approved' ? 'approved' : 'signed by the Coordinator' }} and can no longer be changed. Open its PDF below.
      </p>
      <p v-else-if="existing" class="mt-3 rounded-lg bg-indigo-50 px-3 py-2 text-xs text-indigo-700">
        {{ existing.status === 'submitted' ? 'Already submitted. Submitting again replaces it and you will sign it again if anything changed.' : existing.status === 'returned' ? 'Returned to you. Revise it, then submit again.' : 'Your saved draft is loaded below.' }}
      </p>

      <section v-if="showsForm" class="mt-4 overflow-hidden rounded-xl ring-1 ring-slate-200">
        <header class="flex flex-wrap items-start justify-between gap-2 border-b border-slate-200 bg-slate-50 px-4 py-3">
          <div>
            <h3 class="font-heading text-sm font-semibold text-slate-800">{{ TITLES[form.report_type] }}, {{ form.period }}</h3>
            <p class="text-xs text-slate-500">S.Y. {{ schoolYear }} · {{ coverage }}</p>
          </div>
          <AppBadge color="slate">{{ preview.form_code }}</AppBadge>
        </header>

        <template v-if="form.report_type === 'accomplishment'">
          <p v-if="!activities.length" class="px-4 py-6 text-center text-sm text-slate-500">No activities are planned for this period. Add them in the Activities tab.</p>
          <ul v-else class="divide-y divide-slate-100">
            <li v-for="row in activities" :key="row.activity_id ?? row.title" class="grid gap-3 px-4 py-3 lg:grid-cols-[1fr_18rem]">
              <div class="min-w-0">
                <p class="text-sm font-medium text-slate-800">{{ row.title }}</p>
                <p class="text-xs text-slate-500">{{ row.date }}<template v-if="row.venue"> · {{ row.venue }}</template></p>
                <dl class="mt-2 grid gap-2 text-xs sm:grid-cols-2">
                  <div><dt class="font-medium text-slate-500">Learning outcome/s</dt><dd class="whitespace-pre-line text-slate-700">{{ row.learning_outcomes || '—' }}</dd></div>
                  <div><dt class="font-medium text-slate-500">Participants</dt><dd class="whitespace-pre-line text-slate-700">{{ row.participants || '—' }}</dd></div>
                </dl>
              </div>
              <p v-if="locked" class="text-sm text-slate-700"><span class="block text-xs font-medium text-slate-500">Remark/s</span>{{ row.remarks || '—' }}</p>
              <AppSelect v-else v-model="form.details.remarks[row.activity_id]" label="Remark/s" placeholder="Choose a remark">
                <option v-for="option in remarkOptions" :key="option" :value="option">{{ option }}</option>
              </AppSelect>
            </li>
          </ul>
        </template>

        <template v-else>
          <p v-if="!members.length" class="px-4 py-6 text-center text-sm text-slate-500">This ALP has no members yet.</p>
          <div v-else class="max-h-96 overflow-auto">
            <table class="w-full text-sm">
              <thead class="sticky top-0 bg-white text-xs font-semibold text-slate-500">
                <tr class="border-b border-slate-200">
                  <th class="px-3 py-2 text-left sm:px-4">Name</th>
                  <th class="px-1.5 py-2 text-right sm:px-2"><span class="sm:hidden" aria-hidden="true">Pres.</span><span class="sr-only sm:not-sr-only">Present</span></th>
                  <th class="px-1.5 py-2 text-right sm:px-2"><span class="sm:hidden" aria-hidden="true">Abs.</span><span class="sr-only sm:not-sr-only">Absences</span></th>
                  <th class="px-1.5 py-2 text-right sm:px-2"><span class="sm:hidden" aria-hidden="true">Late</span><span class="sr-only sm:not-sr-only">Tardiness</span></th>
                  <th class="px-1.5 py-2 text-right sm:px-2"><span class="sm:hidden" aria-hidden="true">Cut</span><span class="sr-only sm:not-sr-only">Cutting</span></th>
                  <th class="hidden px-4 py-2 text-left sm:table-cell">Other remarks</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100 tabular-nums">
                <tr v-for="(row, index) in members" :key="row.membership_id">
                  <td class="px-3 py-2 text-slate-800 sm:px-4">{{ index + 1 }}. {{ row.name }}</td>
                  <td class="px-1.5 py-2 text-right sm:px-2">{{ row.present }}</td>
                  <td class="px-1.5 py-2 text-right sm:px-2">{{ row.absent }}</td>
                  <td class="px-1.5 py-2 text-right sm:px-2">{{ row.tardy }}</td>
                  <td class="px-1.5 py-2 text-right sm:px-2">{{ row.cutting }}</td>
                  <td class="hidden px-4 py-2 text-xs text-slate-500 sm:table-cell">{{ row.excused ? `${row.excused} excused` : '' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <p class="border-t border-slate-100 px-4 py-2 text-xs text-slate-500">Counted from the Attendance tab ({{ members[0]?.sessions ?? 0 }} session{{ members[0]?.sessions === 1 ? '' : 's' }} in this period).</p>
        </template>
      </section>
    </template>

    <template v-if="!locked && !loading && !loadError">
      <label v-if="form.report_type === 'financial' && !hasLedger" class="mt-3 flex cursor-pointer items-start gap-3 rounded-xl bg-slate-50 p-3">
        <input v-model="form.not_applicable" type="checkbox" class="mt-0.5 rounded border-slate-300 text-indigo-600" />
        <span><span class="block text-sm font-medium text-slate-800">Not Applicable</span><span class="block text-xs text-slate-500">This ALP has no money to account for. The same form is produced with every blank filled “N/A”, and still goes to the signatories.</span></span>
      </label>
      <p v-if="form.errors.not_applicable" class="mt-1 text-xs text-danger-600">{{ form.errors.not_applicable }}</p>

      <p v-if="isAutomatic && !showsForm" class="mt-3 rounded-lg bg-indigo-50 px-3 py-2 text-xs text-indigo-700">This report is generated automatically from this ALP's Finance/Attendance records. Save it, then open its PDF to see the computed figures.</p>

      <div v-if="isAssessment" class="mt-4 space-y-2">
        <p class="text-xs font-medium text-slate-600">Assessment of ALP implementation</p>
        <div v-for="(row, index) in form.details.assessment" :key="index" class="grid gap-2 rounded-xl bg-slate-50/80 p-3 ring-1 ring-slate-200/70 sm:grid-cols-2">
          <div><p class="mb-1 text-xs font-medium text-slate-600">Strength</p><AlpRichField v-model="row.strength" compact /></div>
          <div><p class="mb-1 text-xs font-medium text-slate-600">Weakness</p><AlpRichField v-model="row.weakness" compact /></div>
          <div><p class="mb-1 text-xs font-medium text-slate-600">Gap</p><AlpRichField v-model="row.gap" compact /></div>
          <div class="flex gap-2">
            <div class="min-w-0 flex-1"><p class="mb-1 text-xs font-medium text-slate-600">Recommendation</p><AlpRichField v-model="row.recommendation" compact /></div>
            <AppIconButton v-if="form.details.assessment.length > 1" intent="remove" label="Remove row" class="self-end" @click="form.details.assessment.splice(index, 1)" />
          </div>
        </div>
        <AppButton type="button" variant="ghost" size="sm" @click="form.details.assessment.push(emptyRow())"><PlusIcon class="h-4 w-4" /> Add row</AppButton>
      </div>

      <AppTextarea v-else-if="!isAutomatic" v-model="form.details.narrative" label="Narrative / summary" :rows="6" class="mt-3" />

      <p v-if="remarkError || form.errors['data.remarks']" class="mt-3 text-xs text-danger-600" role="alert">{{ remarkError || form.errors['data.remarks'] }}</p>
      <div class="mt-3 flex flex-wrap items-center gap-2">
        <AppButton variant="secondary" :loading="form.processing" @click="save('draft')">Save draft</AppButton>
        <AppButton :loading="form.processing" @click="save('submitted')">Submit report</AppButton>
        <p v-if="isAdviser && ADVISER_SIGNS_FIRST.includes(form.report_type)" class="text-xs text-slate-500">Submitting signs it as ALP Adviser and sends it to the Coordinator.</p>
      </div>
    </template>
  </AppCard>
</template>

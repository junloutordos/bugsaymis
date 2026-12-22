<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { ref, computed, onMounted, watch } from 'vue'
import axios from 'axios'
import Swal from 'sweetalert2'
import AppButton from '@/Components/AppButton.vue'
import { BellAlertIcon } from '@heroicons/vue/24/outline'
import { useErrorHandler } from '@/Composables/useErrorHandler'

const { showError } = useErrorHandler()

// Subject × school-day matrix for one section: did each subject teacher log
// Class Record attendance on the days their class met? Rows Homeroom pre-filled
// from the adviser's own save don't count (server side).
const props = defineProps({
  sectionId:   { type: [Number, String], required: true },
  quarter:     { type: [Number, String], required: true },
  allowRemind: { type: Boolean, default: true },
})
const emit = defineEmits(['loaded'])

const loading = ref(true)
const matrix = ref(null)
const reminding = ref(null) // teacher_id being reminded

async function load() {
  loading.value = true
  try {
    const { data } = await axios.get(route('homeroom-attendance.compliance.matrix'), {
      params: { section: props.sectionId, quarter: props.quarter },
    })
    matrix.value = data
    emit('loaded', data)
  } catch (err) {
    showError(err, { fallback: 'Failed to load subject attendance.' })
  } finally {
    loading.value = false
  }
}
onMounted(load)
watch(() => [props.sectionId, props.quarter], load)

const dates = computed(() => matrix.value?.dates ?? [])
const subjects = computed(() => matrix.value?.subjects ?? [])
const summary = computed(() => matrix.value?.summary ?? null)

const dayNum = d => new Date(d + 'T00:00:00').getDate()
const weekdayInitial = d => new Date(d + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'narrow' })
const longDate = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short', year: 'numeric', month: 'long', day: 'numeric' })
const monthGroups = computed(() => {
  const groups = []
  for (const d of dates.value) {
    const label = new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', year: '2-digit' })
    const last = groups[groups.length - 1]
    if (last && last.label === label) last.span++
    else groups.push({ label, span: 1 })
  }
  return groups
})

const CELL = {
  logged:  { sym: '✓', cls: 'bg-emerald-100 text-emerald-700', label: 'Logged' },
  missing: { sym: '✗', cls: 'bg-red-100 text-red-600', label: 'Not logged' },
  pending: { sym: '○', cls: 'bg-slate-100 text-slate-400', label: 'Today — not logged yet' },
  waived:  { sym: '–', cls: 'bg-sky-100 text-sky-700', label: 'Excused' },
}

const reminderLabel = row => {
  const at = matrix.value?.lastReminded?.[row.teacher_id]
  if (!at) return null
  const when = new Date(at)
  const sameDay = when.toDateString() === new Date().toDateString()
  return { sameDay, text: sameDay ? `Reminded ${when.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })}` : `Last reminded ${when.toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })}` }
}

async function remind(row) {
  reminding.value = row.teacher_id
  try {
    await axios.post(route('homeroom-attendance.compliance.remind'), {
      teacher_id: row.teacher_id, section_id: Number(props.sectionId), quarter: Number(props.quarter),
    })
    await load()
    await Swal.fire({ icon: 'success', title: 'Reminder sent', text: `${row.teacher_name} was notified.`, timer: 1500, showConfirmButton: false })
  } catch (err) {
    showError(err, { fallback: 'Failed to send the reminder.' })
  } finally {
    reminding.value = null
  }
}

defineExpose({ reload: load })
</script>

<template>
  <div>
    <SkeletonRows v-if="loading && !matrix" :rows="5" height="h-9" label="Loading subject attendance" />

    <template v-else-if="matrix">
      <div v-if="!subjects.length" class="rounded-xl border border-dashed border-slate-200 py-10 text-center text-sm text-slate-400">
        No active class schedule found for this section, so there is nothing to check yet.
      </div>

      <template v-else>
        <div class="mb-3 flex flex-wrap items-center gap-x-5 gap-y-1 text-xs text-slate-500">
          <span v-if="summary.rate !== null">
            <span class="text-base font-semibold" :class="summary.rate >= 90 ? 'text-emerald-600' : summary.rate >= 70 ? 'text-amber-600' : 'text-red-600'">{{ summary.rate }}%</span>
            of class meetings logged
          </span>
          <span><span class="font-semibold text-slate-700">{{ summary.logged }}</span> logged</span>
          <span><span class="font-semibold" :class="summary.missing ? 'text-red-600' : 'text-slate-700'">{{ summary.missing }}</span> not logged</span>
          <span v-if="summary.pending"><span class="font-semibold text-slate-700">{{ summary.pending }}</span> due today</span>
        </div>

        <div v-if="matrix.noneLoggedDays.length" class="mb-3 rounded-xl bg-red-50 px-4 py-2.5 text-xs text-red-800 ring-1 ring-red-200">
          <strong>{{ matrix.noneLoggedDays.length }} school day{{ matrix.noneLoggedDays.length === 1 ? '' : 's' }}</strong>
          had classes but <strong>no teacher logged attendance at all</strong> —
          {{ matrix.noneLoggedDays.slice(0, 8).map(d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })).join(', ') }}<template v-if="matrix.noneLoggedDays.length > 8"> and {{ matrix.noneLoggedDays.length - 8 }} more</template>.
          These days don't appear as columns on the Daily grid.
        </div>

        <div v-if="matrix.unscheduledShared?.length" class="mb-3 rounded-xl bg-slate-50 px-4 py-2.5 text-xs text-slate-600 ring-1 ring-slate-200">
          <strong>Can't be checked (no active schedule found):</strong>
          <span v-for="(c, i) in matrix.unscheduledShared" :key="i">
            {{ i ? '; ' : ' ' }}{{ c.subject_name }} ({{ c.class_label }}, {{ c.members }} of your student{{ c.members === 1 ? '' : 's' }})
          </span>
        </div>

        <div class="overflow-x-auto rounded-xl border border-slate-100">
          <table class="min-w-full text-xs border-collapse">
            <thead class="bg-slate-50/80">
              <tr>
                <th rowspan="2" class="sticky left-0 z-10 bg-slate-50 px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide min-w-[230px] border-r border-slate-200">Subject · Teacher</th>
                <th v-for="g in monthGroups" :key="g.label" :colspan="g.span"
                  class="px-1 py-1 text-center text-[11px] font-semibold text-slate-400 uppercase border-r border-slate-200">{{ g.label }}</th>
                <th rowspan="2" class="px-3 py-2 text-center text-xs font-semibold text-slate-500 uppercase tracking-wide w-24">Logged</th>
              </tr>
              <tr>
                <th v-for="d in dates" :key="d" class="px-0 py-1 text-center text-[10px] font-medium text-slate-500 border-r border-slate-100 min-w-[26px]" :title="longDate(d)"
                  :class="matrix.noneLoggedDays.includes(d) ? 'bg-red-50 text-red-600' : ''">
                  <div>{{ dayNum(d) }}</div>
                  <div class="text-[11px] text-slate-400">{{ weekdayInitial(d) }}</div>
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in subjects" :key="row.key" class="border-t border-slate-100">
                <td class="sticky left-0 z-10 bg-white px-4 py-2 border-r border-slate-200">
                  <div class="flex items-center justify-between gap-3">
                    <div class="min-w-0">
                      <div class="flex items-center gap-1.5">
                        <span class="font-medium text-slate-700 truncate">{{ row.subject_name }}</span>
                        <span v-if="row.shared" class="shrink-0 rounded-md bg-indigo-50 px-1.5 py-0.5 text-[11px] font-semibold text-indigo-700"
                          :title="`${row.class_label} classes run under their own section and mix students from several homerooms. Judged on this homeroom's students only.`">
                          {{ row.class_label }}
                        </span>
                      </div>
                      <div class="text-[11px] text-slate-400 truncate">
                        {{ row.teacher_name }}<template v-if="row.shared"> · {{ row.members }} of your student{{ row.members === 1 ? '' : 's' }}</template>
                      </div>
                    </div>
                    <div v-if="allowRemind && row.missing > 0" class="shrink-0 text-right">
                      <AppButton size="sm" variant="secondary" :disabled="reminding === row.teacher_id || reminderLabel(row)?.sameDay" @click="remind(row)">
                        <BellAlertIcon class="h-3.5 w-3.5" /> Remind
                      </AppButton>
                      <div v-if="reminderLabel(row)" class="mt-0.5 text-[11px] text-slate-400">{{ reminderLabel(row).text }}</div>
                    </div>
                  </div>
                </td>
                <td v-for="d in dates" :key="d" class="px-0.5 py-1 text-center border-r border-slate-100">
                  <span v-if="matrix.cells[row.key]?.[d]"
                    class="inline-flex h-5 w-5 items-center justify-center rounded text-[11px] font-bold"
                    :class="CELL[matrix.cells[row.key][d]].cls"
                    :title="`${longDate(d)} — ${CELL[matrix.cells[row.key][d]].label}`">{{ CELL[matrix.cells[row.key][d]].sym }}</span>
                </td>
                <td class="px-3 py-2 text-center font-mono">
                  <span class="font-semibold" :class="row.rate === null ? 'text-slate-300' : row.rate >= 90 ? 'text-emerald-600' : row.rate >= 70 ? 'text-amber-600' : 'text-red-600'">
                    {{ row.logged }}/{{ row.expected - row.pending }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <p class="mt-2 text-xs text-slate-400">
          A class counts as logged when the subject teacher created the date or marked a cell on Class Record Attendance.
          Entries Homeroom pre-fills when the adviser saves the day don't count. Based on the active weekly schedule.
          Science Core and elective classes are included for every homeroom that has students in them, and are judged on this homeroom's students only.
        </p>
      </template>
    </template>
  </div>
</template>

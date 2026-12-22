<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { ref, computed, onMounted } from 'vue'
import StudentSortToggle from '@/Components/StudentSortToggle.vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppButton from '@/Components/AppButton.vue'
import AppTabs from '@/Components/AppTabs.vue'
import { PlusIcon, PrinterIcon, PencilSquareIcon } from '@heroicons/vue/24/outline'
import { useErrorHandler } from '@/Composables/useErrorHandler'

const { showError } = useErrorHandler()

const props = defineProps({
  sections: { type: Array, required: true },
  sectionId: { type: [Number, String], required: true },
  schoolYear: { type: Object, required: true },
})

const sectionModel = ref(String(props.sectionId))
const data = ref(null)
const quarter = ref(null)
const loading = ref(true)

const tabs = computed(() => (data.value?.tabs ?? []).map(t => ({ key: String(t.quarter), label: t.label })))
const activities = computed(() => data.value?.activities ?? [])
const students = computed(() => data.value?.students ?? [])

async function load(q = null) {
  loading.value = true
  try {
    const params = { section: props.sectionId }
    if (q !== null) params.quarter = q
    const { data: payload } = await axios.get(route('homeroom-attendance.activities.grid'), { params })
    data.value = payload
    quarter.value = String(payload.quarter)
  } catch (err) {
    showError(err, { fallback: 'Failed to load activities.' })
  } finally {
    loading.value = false
  }
}
onMounted(() => load())

function goto() {
  router.get(route('homeroom-attendance.activities.index'), { section: sectionModel.value }, { preserveState: false })
}

function printQuarter() {
  window.open(route('homeroom-attendance.activities.print', { section: props.sectionId, quarter: quarter.value }), '_blank', 'noopener')
}

const shortDate = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
// Hover text for an activity cell: the adviser's remark plus where the Class Admission Slip stands.
const slipText = c => {
  if (!c) return ''
  const missed = c.am === 'absent' || c.pm === 'absent'
  const slip = !missed ? '' : c.excused === 'excused' ? 'Excused (slip issued)' : c.excused === 'unexcused' ? 'Unexcused (slip issued)' : 'Needs a Class Admission Slip from the Registrar'
  return [c.remarks, slip].filter(Boolean).join(' — ')
}
const SESSION = {
  present: { code: 'P', cls: 'bg-emerald-100 text-emerald-700' },
  absent: { code: 'A', cls: 'bg-red-100 text-red-700' },
}
</script>

<template>
  <Head title="Activity Attendance" />
  <AdminLayout title="Activity Attendance">
    <div class="mb-3 flex justify-end"><StudentSortToggle default-mode="sex" /></div>
    <AppPageHeader title="Attendance During Activities"
      :subtitle="`School Year ${schoolYear.name} — school-organized activities and off-campus events, by quarter`">
      <template #actions>
        <AppButton :as="'link'" :href="route('homeroom-attendance.activities.create', { section: sectionId })" size="sm">
          <PlusIcon class="h-4 w-4" /> Log New Activity
        </AppButton>
      </template>
    </AppPageHeader>

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4 mb-4">
      <div class="max-w-sm">
        <AppSelect v-model="sectionModel" label="Section" :show-blank="false" @update:modelValue="goto">
          <option v-for="s in sections" :key="s.id" :value="String(s.id)">Grade {{ s.level }} - {{ s.name }}</option>
        </AppSelect>
      </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4">
      <SkeletonRows v-if="loading && !data" :rows="5" label="Loading activities" />

      <template v-else-if="data">
        <div v-if="!data.hasCalendar" class="mb-4 rounded-xl bg-amber-50 ring-1 ring-amber-200 px-4 py-3 text-sm text-amber-800">
          No Quarter Calendar is set for this school year yet, so every activity is listed under <strong>Unassigned</strong>.
        </div>

        <AppTabs :tabs="tabs" :model-value="quarter" @update:model-value="load" />

        <div class="flex items-center justify-between gap-3 mt-1 mb-4">
          <p class="text-xs text-slate-500">Each activity is split into AM and PM sessions. Log one with “Log New Activity”; use Edit above an activity to correct it.</p>
          <AppButton variant="secondary" size="sm" :disabled="!activities.length" @click="printQuarter">
            <PrinterIcon class="h-3.5 w-3.5" /> Print PDF
          </AppButton>
        </div>

        <div v-if="!activities.length" class="flex items-center justify-center py-14 text-slate-400 text-sm rounded-xl border border-dashed border-slate-200">
          No activities logged in this quarter yet.
        </div>

        <div v-else class="overflow-x-auto rounded-xl border border-slate-100">
          <table class="min-w-full text-xs border-collapse">
            <thead class="bg-slate-50/80">
              <tr>
                <th rowspan="2" class="sticky left-0 z-10 bg-slate-50 px-3 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide w-8 border-r border-slate-100">#</th>
                <th rowspan="2" class="sticky left-8 z-10 bg-slate-50 px-4 py-2.5 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide min-w-[180px] border-r border-slate-200">Student</th>
                <th v-for="a in activities" :key="a.id" colspan="2"
                  class="px-2 py-2 text-center text-xs font-semibold text-slate-600 border-r border-slate-200 min-w-[88px]">
                  <div class="truncate max-w-[130px] mx-auto" :title="a.title">{{ a.title }}</div>
                  <div class="text-[11px] font-normal text-slate-400">
                    {{ shortDate(a.date) }}<template v-if="a.session !== 'whole'"> · {{ a.session.toUpperCase() }} only</template><template v-if="a.is_off_campus"> · off-campus</template>
                  </div>
                  <div v-if="a.is_leap" class="mt-0.5 text-[11px] font-medium text-slate-400" title="Recorded by the LeAP adviser">LeAP · view only</div>
                  <Link v-else :href="route('homeroom-attendance.activities.edit', a.id)" class="inline-flex items-center gap-0.5 mt-0.5 text-[11px] font-medium text-indigo-600 hover:text-indigo-800">
                    <PencilSquareIcon class="h-3 w-3" /> Edit
                  </Link>
                </th>
                <th rowspan="2" class="px-3 py-2.5 text-center text-xs font-semibold text-emerald-600 uppercase tracking-wide w-16 border-r border-slate-100">Attended</th>
                <th rowspan="2" class="px-3 py-2.5 text-center text-xs font-semibold text-red-400 uppercase tracking-wide w-16">Missed</th>
              </tr>
              <tr>
                <template v-for="a in activities" :key="`s${a.id}`">
                  <th class="px-1 py-1 text-center text-[11px] font-semibold text-slate-400 border-r border-slate-100">AM</th>
                  <th class="px-1 py-1 text-center text-[11px] font-semibold text-slate-400 border-r border-slate-200">PM</th>
                </template>
              </tr>
            </thead>
            <tbody>
              <template v-for="(s, idx) in students" :key="s.student_id">
                <tr class="border-b border-slate-100" :class="idx % 2 === 0 ? 'bg-white' : 'bg-slate-50'">
                  <td class="sticky left-0 z-10 px-3 py-2 text-slate-400 text-center border-r border-slate-100" :class="idx % 2 === 0 ? 'bg-white' : 'bg-slate-50'">{{ idx + 1 }}</td>
                  <td class="sticky left-8 z-10 px-4 py-2 font-medium text-slate-700 border-r border-slate-200 whitespace-nowrap shadow-[1px_0_0_0_#e2e8f0]" :class="idx % 2 === 0 ? 'bg-white' : 'bg-slate-50'">{{ s.name }}</td>
                  <template v-for="a in activities" :key="`c${a.id}`">
                    <template v-if="s.cells[a.id]">
                      <td class="px-0.5 py-1.5 text-center border-r border-slate-100">
                        <span v-if="s.cells[a.id].am" class="inline-block min-w-[26px] rounded-md px-1 py-0.5 text-[11px] font-bold" :class="SESSION[s.cells[a.id].am].cls" :title="slipText(s.cells[a.id])">{{ SESSION[s.cells[a.id].am].code }}</span>
                        <span v-else class="text-slate-300" title="Not part of this activity">–</span>
                      </td>
                      <td class="px-0.5 py-1.5 text-center border-r border-slate-200">
                        <span v-if="s.cells[a.id].pm" class="inline-block min-w-[26px] rounded-md px-1 py-0.5 text-[11px] font-bold" :class="SESSION[s.cells[a.id].pm].cls"
                          :title="slipText(s.cells[a.id])">{{ SESSION[s.cells[a.id].pm].code }}</span>
                        <span v-else class="text-slate-300" title="Not part of this activity">–</span>
                      </td>
                    </template>
                    <td v-else colspan="2" class="px-1 py-1.5 text-center text-slate-300 border-r border-slate-200" title="Not logged for this student">–</td>
                  </template>
                  <td class="px-3 py-2 text-center border-r border-slate-100 font-mono text-emerald-600 font-semibold">{{ s.totals.attended }}</td>
                  <td class="px-3 py-2 text-center font-mono" :class="s.totals.missed ? 'text-red-600 font-semibold' : 'text-slate-300'">{{ s.totals.missed || '—' }}</td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </template>
    </div>
  </AdminLayout>
</template>

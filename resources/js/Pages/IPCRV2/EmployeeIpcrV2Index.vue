<script setup>
import { computed, ref, watch } from "vue"
import { Head, router } from "@inertiajs/vue3"
import AdminLayout from "@/Layouts/AdminLayout.vue"
import AppPageHeader from "@/Components/AppPageHeader.vue"
import AppFilterBar from "@/Components/AppFilterBar.vue"
import AppInput from "@/Components/AppInput.vue"
import AppSelect from "@/Components/AppSelect.vue"
import AppIconButton from "@/Components/AppIconButton.vue"
import AppTable from "@/Components/AppTable.vue"
import EmptyState from "@/Components/EmptyState.vue"
import PaginationControl from "@/Components/PaginationControl.vue"
import { useSubmit } from "@/Composables/useSubmit"
import { confirmAction, confirmDelete } from '@/Composables/useConfirm.js'
import { ipcrStatusClass } from "@/Composables/ipcrStatusClass"
import AppActionCell from '@/Components/AppActionCell.vue'
import IpcrV2CurrentPeriodCard from "@/Components/IPCRV2/IpcrV2CurrentPeriodCard.vue"
import { pickPeriodId, canDelete, lastUpdate } from "@/Utils/ipcrIndex.js"

const props = defineProps({
  records: Array,
  openPeriods: Array,
  readiness: Object,
  supervisorName: String,
})

const { isSubmitting, submit } = useSubmit()
const selectedPeriodId = ref(pickPeriodId(props.openPeriods))
const searchQuery = ref("")
const currentPage = ref(1)
const PER_PAGE = ref(15)

// AppSelect hands back a string, so compare as numbers.
const selectedPeriod = computed(() => props.openPeriods.find((p) => p.id === Number(selectedPeriodId.value)) ?? null)
const selectedRecord = computed(() => props.records.find((r) => r.period?.id === selectedPeriod.value?.id) ?? null)

const filteredRecords = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  if (!q) return props.records
  return props.records.filter(r =>
    (r.period?.label ?? "").toLowerCase().includes(q) || (r.status ?? "").toLowerCase().includes(q)
  )
})
const totalPages = computed(() => Math.max(1, Math.ceil(filteredRecords.value.length / PER_PAGE.value)))
const displayedRecords = computed(() => {
  const start = (currentPage.value - 1) * PER_PAGE.value
  return filteredRecords.value.slice(start, start + PER_PAGE.value)
})

watch(searchQuery, () => { currentPage.value = 1 })

const shortDate = (d) => (d ? new Date(d).toLocaleDateString("en-PH", { year: "numeric", month: "short", day: "numeric" }) : "—")

async function generateTargets() {
  if (!(await confirmAction({ title: 'Generate targets?', text: 'Targets will be generated for the selected rating period.', confirmText: 'Generate' }))) return
  submit((opts) => router.post(route("employee-ipcr-v2.generateTargets"), { rating_period_id: selectedPeriod.value.id }, opts))
}

function viewRecord(record) {
  router.get(route("employee-ipcr-v2.show", record.id))
}

async function destroyRecord(record) {
  const text = `Your IPCR for ${record.period?.label}, including the targets you wrote, will be permanently deleted.`
  if (!(await confirmDelete(text, { title: "Delete this IPCR?" }))) return
  submit((opts) => router.delete(route("employee-ipcr-v2.destroy", record.id), opts))
}
</script>

<template>
  <Head title="My IPCR" />
  <AdminLayout title="My IPCR">
    <div class="space-y-6">
      <AppPageHeader title="My IPCR" subtitle="Your performance targets and ratings for each rating period">
        <template v-if="openPeriods.length > 1" #actions>
          <AppSelect v-model="selectedPeriodId" :show-blank="false" class="w-56" aria-label="Rating period" data-help="ipcr-period">
            <option v-for="p in openPeriods" :key="p.id" :value="p.id">{{ p.label }}</option>
          </AppSelect>
        </template>
      </AppPageHeader>

      <IpcrV2CurrentPeriodCard
        :period="selectedPeriod"
        :record="selectedRecord"
        :readiness="selectedPeriod ? readiness[selectedPeriod.id] ?? null : null"
        :supervisor-name="supervisorName"
        :busy="isSubmitting"
        @generate="generateTargets"
        @open="viewRecord"
      />

      <section aria-labelledby="ipcr-history">
        <h2 id="ipcr-history" class="mb-2 text-sm font-semibold text-indigo-900">All your IPCRs</h2>

        <AppFilterBar v-if="records.length > 10">
          <AppInput v-model="searchQuery" data-help="ipcr-search" placeholder="Search by period or status..." class="min-w-[180px] flex-1 sm:flex-none sm:w-64" />
        </AppFilterBar>

        <AppTable :is-empty="!displayedRecords.length" :skeleton-cols="5">
          <template #head>
            <tr>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Period</th>
              <th data-help="ipcr-status" class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Status</th>
              <th data-help="ipcr-rating" class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Final rating</th>
              <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Last update</th>
              <th class="px-4 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Actions</th>
            </tr>
          </template>

          <tr v-for="record in displayedRecords" :key="record.id" class="hover:bg-indigo-50/40">
            <td class="px-4 py-3 text-sm font-medium text-indigo-900">{{ record.period?.label }}</td>
            <td class="px-4 py-3">
              <span class="inline-flex whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-medium" :class="ipcrStatusClass(record.status)">{{ record.status }}</span>
              <p v-if="record.remarks" class="mt-1 max-w-xs whitespace-pre-line break-words text-xs text-slate-600">{{ record.remarks }}</p>
            </td>
            <td class="px-4 py-3 text-sm text-slate-700">
              <template v-if="record.final_numeric_rating">
                <span class="tabular-nums">{{ record.final_numeric_rating }}</span>
                <span v-if="record.final_adjectival_rating" class="block text-xs text-slate-500">{{ record.final_adjectival_rating }}</span>
              </template>
              <span v-else class="text-slate-500">Not yet rated</span>
            </td>
            <td class="whitespace-nowrap px-4 py-3 text-sm text-slate-600">{{ shortDate(lastUpdate(record)) }}</td>
            <td class="px-4 py-3">
              <AppActionCell>
                <AppIconButton intent="view" @click="viewRecord(record)" />
                <AppIconButton intent="delete" v-if="canDelete(record)" :disabled="isSubmitting" @click="destroyRecord(record)" />
              </AppActionCell>
            </td>
          </tr>

          <template #mobileCard>
            <div v-for="record in displayedRecords" :key="'m-' + record.id" class="space-y-2 p-4">
              <div class="flex items-start justify-between gap-2">
                <p class="min-w-0 text-sm font-medium text-indigo-900">{{ record.period?.label }}</p>
                <span class="inline-flex shrink-0 rounded-full px-2 py-0.5 text-[11px] font-medium" :class="ipcrStatusClass(record.status)">{{ record.status }}</span>
              </div>
              <p class="text-xs text-slate-600">
                Final rating: {{ record.final_numeric_rating ?? "not yet rated" }}<template v-if="record.final_adjectival_rating"> ({{ record.final_adjectival_rating }})</template>
              </p>
              <p class="text-xs text-slate-500">Last update: {{ shortDate(lastUpdate(record)) }}</p>
              <p v-if="record.remarks" class="whitespace-pre-line break-words text-xs text-slate-600">{{ record.remarks }}</p>
              <div class="flex items-center gap-1">
                <AppIconButton intent="view" @click="viewRecord(record)" />
                <AppIconButton intent="delete" v-if="canDelete(record)" :disabled="isSubmitting" @click="destroyRecord(record)" />
              </div>
            </div>
          </template>

          <template #empty>
            <EmptyState :title="records.length ? 'No IPCR matches your search.' : 'You have no IPCR yet.'" />
          </template>

          <template #footer>
            <PaginationControl
              :current-page="currentPage"
              :total-pages="totalPages"
              @prev="currentPage--"
              @next="currentPage++"
              @page="currentPage = $event" :per-page="PER_PAGE" :total="filteredRecords.length" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; currentPage = 1"
            />
          </template>
        </AppTable>
      </section>
    </div>
  </AdminLayout>
</template>

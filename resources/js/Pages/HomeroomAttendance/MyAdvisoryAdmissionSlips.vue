<script setup>
import { ref, computed, watch } from 'vue'
import { Head } from '@inertiajs/vue3'
import { PrinterIcon, PaperClipIcon } from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppTable from '@/Components/AppTable.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppBadge from '@/Components/AppBadge.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import AppActionCell from '@/Components/AppActionCell.vue'

const props = defineProps({
  sections: { type: Array, required: true },
  issued: { type: Array, default: () => [] },
  requests: { type: Array, default: () => [] },
  schoolYear: { type: Object, required: true },
})

const activeSectionId = ref(String(props.sections[0]?.id ?? ''))
const search = ref('')
const statusFilter = ref('')

function formatDate(d) {
  return d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : '—'
}

const sectionRequests = computed(() =>
  props.requests.filter((r) => String(r.section_id) === activeSectionId.value)
)

const filteredIssued = computed(() => {
  const q = search.value.trim().toLowerCase()
  return props.issued.filter((s) => {
    if (String(s.section_id) !== activeSectionId.value) return false
    if (statusFilter.value && s.excused_status !== statusFilter.value) return false
    if (!q) return true
    return s.student_name.toLowerCase().includes(q) || s.infraction_type_label.toLowerCase().includes(q)
  })
})

const PER_PAGE = ref(15)
const currentPage = ref(1)
const totalPages = computed(() => Math.max(1, Math.ceil(filteredIssued.value.length / PER_PAGE.value)))
const displayed = computed(() => {
  const start = (currentPage.value - 1) * PER_PAGE.value
  return filteredIssued.value.slice(start, start + PER_PAGE.value)
})
watch([activeSectionId, search, statusFilter], () => { currentPage.value = 1 })

function open(url) {
  window.open(url, '_blank')
}
</script>

<template>
  <Head title="Admission Slips" />
  <AdminLayout title="Admission Slips">
    <AppPageHeader
      title="Admission Slips"
      :subtitle="`School Year ${schoolYear.name} — Class Admission Slips for your advisory section (read-only)`"
    />

    <div v-if="sections.length > 1" class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4 mb-4">
      <AppSelect v-model="activeSectionId" label="Section" :show-blank="false">
        <option v-for="s in sections" :key="s.id" :value="String(s.id)">Grade {{ s.level }} - {{ s.name }}</option>
      </AppSelect>
    </div>

    <template v-if="sectionRequests.length">
      <h2 class="text-sm font-semibold text-slate-600 uppercase tracking-wide mb-2">Awaiting Registrar</h2>
      <AppTable class="mb-6" :skeleton-cols="4">
        <template #head>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Student</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Requested</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Items</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Reason</th>
          </tr>
        </template>
        <tr v-for="r in sectionRequests" :key="r.id" class="hover:bg-slate-50">
          <td class="px-4 py-3 text-slate-700">{{ r.student_name }}</td>
          <td class="px-4 py-3 text-slate-500">{{ formatDate(r.created_at) }}</td>
          <td class="px-4 py-3 text-slate-500 text-xs">
            <div v-for="(i, idx) in r.items" :key="idx">{{ formatDate(i.date) }} — {{ i.label }}</div>
          </td>
          <td class="px-4 py-3 text-slate-500 text-xs">
            {{ r.reason || '—' }}
            <span v-if="r.attachment_type_label" class="ml-1 text-slate-400">({{ r.attachment_type_label }})</span>
          </td>
        </tr>
      </AppTable>
    </template>

    <h2 class="text-sm font-semibold text-slate-600 uppercase tracking-wide mb-2">Issued Slips</h2>
    <AppFilterBar class="mb-2">
      <input v-model="search" type="text" placeholder="Search student or infraction..."
        class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm w-64 focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      <select v-model="statusFilter"
        class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
        <option value="">All statuses</option>
        <option value="excused">Excused</option>
        <option value="unexcused">Unexcused</option>
      </select>
    </AppFilterBar>

    <AppTable :is-empty="!displayed.length" :skeleton-cols="7">
      <template #head>
        <tr>
          <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Student</th>
          <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Date</th>
          <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Type</th>
          <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Status</th>
          <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Subjects</th>
          <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Issued</th>
          <th class="px-4 py-3 text-right text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Actions</th>
        </tr>
      </template>
      <tr v-for="slip in displayed" :key="slip.id" class="hover:bg-slate-50">
        <td class="px-4 py-3 text-slate-700">{{ slip.student_name }}</td>
        <td class="px-4 py-3 text-slate-500">{{ formatDate(slip.infraction_date) }}</td>
        <td class="px-4 py-3 text-slate-500">
          {{ slip.infraction_type_label }}
          <span v-if="slip.offense_count" class="text-xs text-slate-400">· {{ slip.offense_count }} {{ slip.offense_unit_label }}</span>
          <div v-if="slip.reason" class="text-xs text-slate-400">{{ slip.reason }}</div>
        </td>
        <td class="px-4 py-3">
          <AppBadge :color="slip.excused_status === 'excused' ? 'green' : 'red'">{{ slip.excused_status }}</AppBadge>
          <div v-if="slip.unexcused_reason_label" class="text-xs text-slate-400 mt-0.5">{{ slip.unexcused_reason_label }}</div>
        </td>
        <td class="px-4 py-3 text-slate-500 text-xs">{{ slip.subjects?.length ? slip.subjects.join(', ') : '—' }}</td>
        <td class="px-4 py-3 text-slate-500 text-xs">
          {{ formatDate(slip.issued_at) }}
          <div v-if="slip.issued_by" class="text-slate-400">{{ slip.issued_by }}</div>
          <div v-if="slip.corrected_at" class="mt-0.5 inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700 ring-1 ring-inset ring-amber-600/20">Corrected {{ formatDate(slip.corrected_at) }}</div>
        </td>
        <td class="px-4 py-3 text-right">
          <AppActionCell>
            <AppIconButton intent="print" @click="open(slip.print_url)" />
            <AppIconButton v-if="slip.document_url" :label="slip.attachment_type_label ? `View ${slip.attachment_type_label}` : 'View Document'"
              @click="open(slip.document_url)">
              <PaperClipIcon class="h-4 w-4" />
            </AppIconButton>
          </AppActionCell>
        </td>
      </tr>
      <template #footer>
        <PaginationControl :current-page="currentPage" :total-pages="totalPages" :total="filteredIssued.length"
          @prev="currentPage--" @next="currentPage++" @page="currentPage = $event" :per-page="PER_PAGE" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; currentPage = 1" />
      </template>
    </AppTable>

    <p class="mt-3 text-xs text-slate-400">
      Read-only. Excused/Unexcused is decided by the Registrar when a Class Admission Slip is issued.
    </p>
  </AdminLayout>
</template>

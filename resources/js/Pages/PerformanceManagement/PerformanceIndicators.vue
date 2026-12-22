<script setup>
import { Head } from "@inertiajs/vue3"
import AdminLayout from "@/Layouts/AdminLayout.vue"
import AppPageHeader from "@/Components/AppPageHeader.vue"
import AppFilterBar from "@/Components/AppFilterBar.vue"
import AppInput from "@/Components/AppInput.vue"
import AppSelect from "@/Components/AppSelect.vue"
import AppTextarea from "@/Components/AppTextarea.vue"
import AppTable from "@/Components/AppTable.vue"
import AppButton from "@/Components/AppButton.vue"
import AppIconButton from "@/Components/AppIconButton.vue"
import AppModal from "@/Components/AppModal.vue"
import EmptyState from "@/Components/EmptyState.vue"
import PaginationControl from "@/Components/PaginationControl.vue"
import { EyeIcon, PencilSquareIcon, TrashIcon, PlusIcon } from "@heroicons/vue/24/outline"
import FiscalYearFilter from "@/Components/FiscalYearFilter.vue"
import { usePerformanceIndicators } from "@/Composables/usePerformanceIndicators.js"
import Multiselect from "vue-multiselect"
import "vue-multiselect/dist/vue-multiselect.css"
import AppActionCell from '@/Components/AppActionCell.vue'

// Props from backend (PerformanceIndicatorController@index)
const props = defineProps({
  canDelete: { type: Boolean, default: false },
  indicators: Array,
  divisions: Array,
  outcomes: Array,
  fiscalYears: { type: Array, default: () => [] },
  selectedFiscalYear: { type: [String, Number], default: "" },
  currentFiscalYear: { type: Number, default: null },
})

const {
  indicatorsList,
  showModal,
  modalMode,
  selectedIndicator,
  searchQuery,
  currentPage,
  perPage,
  totalPages,
  filteredIndicators,
  form,
  openModal,
  closeModal,
  submitIndicator,
  deleteIndicator,
} = usePerformanceIndicators(props)

const outcomeLabel = (indicator) => {
  const aoo = indicator.agency_outcome
  if (!aoo) return "—"
  const parentLabel = aoo.parent?.outcome ?? aoo.outcome
  return aoo.sub_outcome ? `${parentLabel} — ${aoo.sub_outcome}` : parentLabel
}
</script>

<template>
  <Head title="Performance Indicators" />
  <AdminLayout title="Performance Indicator Management">
    <div class="space-y-6">

      <AppPageHeader title="Performance Indicators" subtitle="Manage performance indicators and their targets.">
        <template #actions>
          <AppButton @click="openModal('create')">
            <PlusIcon class="w-4 h-4" /> New Indicator
          </AppButton>
        </template>
      </AppPageHeader>

      <!-- Search -->
      <AppFilterBar>
        <AppInput v-model="searchQuery" placeholder="Search indicators..." class="w-full sm:w-72" />
        <FiscalYearFilter :fiscal-years="fiscalYears" :selected="selectedFiscalYear" route-name="performanceindicator.index" />
      </AppFilterBar>

      <!-- Table -->
      <AppTable :is-empty="filteredIndicators.length === 0" :skeleton-cols="8">
        <template #head>
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">#</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Description</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Outcome</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Target</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Division</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Budget</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Created At</th>
            <th class="px-4 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap">Action</th>
          </tr>
        </template>

        <tr v-for="indicator in filteredIndicators" :key="indicator.id" class="hover:bg-indigo-50/40">
          <td class="px-4 py-3 text-sm text-slate-700">{{ indicator.id }}</td>
          <td class="px-4 py-3 text-sm text-slate-700">{{ indicator.description }}</td>
          <td class="px-4 py-3 text-sm text-slate-700">{{ outcomeLabel(indicator) }}</td>
          <td class="px-4 py-3 text-sm text-slate-700">{{ indicator.target ?? '—' }}</td>
          <td class="px-4 py-3 text-sm text-slate-700">
            <span v-if="indicator.divisions?.length">
              {{ indicator.divisions.map(d => d.division_name).join(', ') }}
            </span>
            <span v-else class="text-slate-400">—</span>
          </td>
          <td class="px-4 py-3 text-sm text-slate-700">₱{{ indicator.budget?.toLocaleString() ?? '—' }}</td>
          <td class="px-4 py-3 text-sm text-slate-700">{{ new Date(indicator.created_at).toLocaleDateString() }}</td>
          <td class="px-4 py-3 text-center">
            <AppActionCell>
              <AppIconButton intent="view" @click="openModal('view', indicator)" />
              <AppIconButton intent="edit" @click="openModal('edit', indicator)" />
              <AppIconButton v-if="props.canDelete" intent="delete" @click="deleteIndicator(indicator)" />
            </AppActionCell>
          </td>
        </tr>

        <template #empty>
          <EmptyState title="No indicators found" />
        </template>

        <template #footer>
          <PaginationControl :per-page="perPage" :page-sizes="[10, 15, 25, 50, 100]" @per-page="perPage = $event; currentPage = 1"
            :current-page="currentPage"
            :total-pages="totalPages"
            @prev="currentPage--"
            @next="currentPage++"
            @page="currentPage = $event"
          />
        </template>
      </AppTable>

      <!-- Modal -->
      <AppModal
        :show="showModal"
        :title="modalMode==='create' ? 'New Indicator' : modalMode==='edit' ? 'Edit Indicator' : 'View Indicator'"
        size="lg"
        @close="closeModal"
      >
        <!-- VIEW MODE -->
        <div v-if="modalMode==='view' && selectedIndicator" class="space-y-3 text-sm">
          <p><span class="font-medium text-slate-700">Description:</span> <span class="text-slate-600">{{ selectedIndicator.description ?? '—' }}</span></p>
          <p><span class="font-medium text-slate-700">Target:</span> <span class="text-slate-600">{{ selectedIndicator.target ?? '—' }}</span></p>
          <p><span class="font-medium text-slate-700">Outcome:</span> <span class="text-slate-600">{{ outcomeLabel(selectedIndicator) }}</span></p>
          <p><span class="font-medium text-slate-700">Division:</span>
            <span class="text-slate-600" v-if="selectedIndicator.divisions?.length">
              {{ selectedIndicator.divisions.map(d => d.division_name).join(', ') }}
            </span>
            <span v-else class="text-slate-400">—</span>
          </p>
          <p><span class="font-medium text-slate-700">Budget:</span> <span class="text-slate-600">₱{{ selectedIndicator.budget?.toLocaleString() ?? '—' }}</span></p>
          <p><span class="font-medium text-slate-700">Created At:</span> <span class="text-slate-600">{{ new Date(selectedIndicator.created_at).toLocaleString() }}</span></p>
        </div>

        <!-- CREATE / EDIT FORM -->
        <form v-else id="indicator-form" @submit.prevent="submitIndicator" class="space-y-4">
          <AppSelect v-model="form.agency_outcome_id" label="Outcome" required placeholder="-- Select Outcome --">
            <optgroup v-for="parent in props.outcomes" :key="parent.id" :label="parent.outcome">
              <option
                v-for="leaf in (parent.children?.length ? parent.children : [parent])"
                :key="leaf.id"
                :value="leaf.id"
              >
                {{ leaf.sub_outcome ?? parent.outcome }}
              </option>
            </optgroup>
          </AppSelect>

          <AppTextarea v-model="form.description" label="Description" :rows="3" />

          <AppInput v-model="form.target" label="Target" type="text" required />

          <div>
            <label class="app-label">Division(s)</label>
            <Multiselect
              v-model="form.divisions"
              :options="props.divisions"
              :multiple="true"
              :close-on-select="false"
              :clear-on-select="false"
              :preserve-search="true"
              placeholder="Select one or more divisions"
              label="division_name"
              track-by="id"
              class="mt-1 block w-full rounded-lg border-slate-200"
            />
          </div>

          <AppInput v-model="form.budget" label="Budget" type="number" min="0" step="0.01" required />

          <AppSelect v-model="form.fiscal_year" label="Fiscal Year">
            <option :value="null">All years (unscoped)</option>
            <option v-for="y in fiscalYears" :key="y" :value="y">FY {{ y }}</option>
          </AppSelect>
        </form>

        <template #footer>
          <template v-if="modalMode==='view'">
            <AppButton variant="secondary" @click="closeModal">Close</AppButton>
          </template>
          <template v-else>
            <AppButton variant="secondary" @click="closeModal">Cancel</AppButton>
            <AppButton type="submit" form="indicator-form">Save</AppButton>
          </template>
        </template>
      </AppModal>

    </div>
  </AdminLayout>
</template>

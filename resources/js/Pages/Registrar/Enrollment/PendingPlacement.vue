<script setup>
import { ref } from 'vue'
import StudentSortToggle from '@/Components/StudentSortToggle.vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppTable from '@/Components/AppTable.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { ArrowLeftIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  schoolYearId: Number,
  schoolYearName: String,
  students: Array,
})

const selectedIds = ref(new Set())

function toggleAll() {
  selectedIds.value = selectedIds.value.size === props.students.length
    ? new Set()
    : new Set(props.students.map(s => s.enrollment_id))
}
function toggleOne(id) {
  const next = new Set(selectedIds.value)
  next.has(id) ? next.delete(id) : next.add(id)
  selectedIds.value = next
}

const showWithdrawModal = ref(false)
const withdrawForm = useForm({ enrollment_ids: [], reason: '' })

function openWithdrawModal() {
  withdrawForm.enrollment_ids = Array.from(selectedIds.value)
  withdrawForm.reason = ''
  showWithdrawModal.value = true
}

function confirmWithdraw() {
  withdrawForm.post(route('registrar.enrollment.mark-withdrawn'), {
    preserveScroll: true,
    onSuccess: () => {
      showWithdrawModal.value = false
      selectedIds.value = new Set()
    },
  })
}

function goAssignSection(student) {
  router.get(route('registrar.enrollment.index'), {
    school_year_id: props.schoolYearId,
    grade_level: student.grade_level,
  })
}
</script>

<template>
  <Head title="Pending Section Placement" />
  <AdminLayout title="Pending Section Placement">
    <div class="mb-3 flex justify-end"><StudentSortToggle default-mode="alpha" /></div>
    <div class="space-y-5">
      <AppPageHeader
        title="Pending Section Placement"
        :subtitle="`Students enrolled but not yet assigned a section — ${schoolYearName ?? ''}`"
      >
        <template #actions>
          <a :href="route('registrar.enrollment.index')" class="inline-flex items-center gap-1.5 text-sm text-indigo-600 hover:underline">
            <ArrowLeftIcon class="w-4 h-4" /> Back to Enrollment
          </a>
        </template>
      </AppPageHeader>

      <div v-if="selectedIds.size > 0" class="flex items-center justify-between rounded-lg bg-indigo-50 px-4 py-2.5">
        <span class="text-sm text-indigo-700 font-medium">{{ selectedIds.size }} selected</span>
        <AppButton size="sm" variant="danger" @click="openWithdrawModal">Mark as Withdrawn</AppButton>
      </div>

      <AppTable :is-empty="students.length === 0" :skeleton-cols="7">
        <template #head>
          <tr>
            <th class="px-4 py-3">
              <input type="checkbox" :checked="selectedIds.size === students.length && students.length > 0" @change="toggleAll" />
            </th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Name</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Grade</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">LRN</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Sex</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Enrollment Type</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Actions</th>
          </tr>
        </template>
        <tr v-for="s in students" :key="s.enrollment_id" class="hover:bg-indigo-50/40">
          <td class="px-4 py-3">
            <input type="checkbox" :checked="selectedIds.has(s.enrollment_id)" @change="toggleOne(s.enrollment_id)" />
          </td>
          <td class="px-4 py-3 text-sm font-medium text-slate-800">{{ s.full_name }}</td>
          <td class="px-4 py-3 text-sm text-slate-600">Grade {{ s.grade_level }}</td>
          <td class="px-4 py-3 text-sm text-slate-600">{{ s.lrn ?? '—' }}</td>
          <td class="px-4 py-3 text-sm text-slate-600">{{ s.sex ?? '—' }}</td>
          <td class="px-4 py-3 text-sm text-slate-600 capitalize">{{ s.enrollment_type }}</td>
          <td class="px-4 py-3">
            <AppButton size="sm" variant="secondary" @click="goAssignSection(s)">Assign Section</AppButton>
          </td>
        </tr>
        <template #empty>
          <EmptyState title="No students pending section placement" description="Everyone enrolled this school year has been assigned a section." />
        </template>
      </AppTable>

      <AppModal :show="showWithdrawModal" title="Mark as Withdrawn" @close="showWithdrawModal = false">
        <p class="text-sm text-slate-600 mb-3">
          {{ withdrawForm.enrollment_ids.length }} student(s) will be marked as Withdrawn. This means they enrolled but never continued studying at PSHS-CRC.
        </p>
        <AppTextarea v-model="withdrawForm.reason" placeholder="Reason (optional)" :rows="3" />
        <template #footer>
          <AppButton variant="secondary" @click="showWithdrawModal = false">Cancel</AppButton>
          <AppButton variant="danger" :disabled="withdrawForm.processing" @click="confirmWithdraw">Confirm Withdrawal</AppButton>
        </template>
      </AppModal>
    </div>
  </AdminLayout>
</template>

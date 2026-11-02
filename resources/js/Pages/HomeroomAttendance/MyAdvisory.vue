<script setup>
import { ref, computed } from 'vue'
import StudentSortToggle from '@/Components/StudentSortToggle.vue'
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import StudentProfileModal from '@/Components/StudentProfileModal.vue'
import { UserCircleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  sections: { type: Array, required: true },
  roster: { type: Array, required: true },
  schoolYear: { type: Object, required: true },
})

const activeSectionId = ref(String(props.sections[0]?.id ?? ''))

const activeGroup = computed(() =>
  props.roster.find(g => String(g.section.id) === activeSectionId.value) ?? props.roster[0]
)

const selectedStudent = ref(null)

function viewStudent(student) {
  selectedStudent.value = student
}
</script>

<template>
  <Head title="My Advisory" />
  <AdminLayout title="My Advisory">
    <div class="mb-3 flex justify-end"><StudentSortToggle default-mode="sex" /></div>
    <AppPageHeader
      title="My Advisory"
      :subtitle="`School Year ${schoolYear.name} — read-only roster for your advisory section`"
    />

    <div v-if="sections.length > 1" class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4 mb-4">
      <AppSelect v-model="activeSectionId" label="Section" :show-blank="false">
        <option v-for="s in sections" :key="s.id" :value="String(s.id)">Grade {{ s.level }} - {{ s.name }}</option>
      </AppSelect>
    </div>

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 overflow-hidden">
      <div class="max-sm:overflow-x-auto"><table v-stack-table class="min-w-full text-sm">
        <thead class="bg-slate-50/80">
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Student</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">LRN</th>
            <th class="px-4 py-3 text-center text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Sex</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Birthday</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="student in activeGroup?.students ?? []" :key="student.student_id"
            class="cursor-pointer hover:bg-slate-50" @click="viewStudent(student)">
            <td class="px-4 py-3 text-slate-700">
              <div class="flex items-center gap-2.5">
                <img v-if="student.photo_url" :src="student.photo_url" class="h-8 w-8 rounded-full object-cover ring-1 ring-slate-200" />
                <UserCircleIcon v-else class="h-8 w-8 text-slate-300" />
                {{ student.name }}
              </div>
            </td>
            <td class="px-4 py-3 text-slate-500">{{ student.lrn ?? '—' }}</td>
            <td class="px-4 py-3 text-center text-slate-500">{{ student.sex ?? '—' }}</td>
            <td class="px-4 py-3 text-slate-500">{{ student.birthday ?? '—' }}</td>
          </tr>
          <tr v-if="!activeGroup?.students?.length">
            <td colspan="4" class="px-4 py-6 text-center text-sm text-slate-400">No students enrolled in this section yet.</td>
          </tr>
        </tbody>
      </table></div>
    </div>

    <p class="mt-3 text-xs text-slate-400">
      Read-only. To take or edit attendance, use Daily Attendance instead.
      Issued Class Admission Slips are under
      <Link :href="route('homeroom-attendance.my-advisory.admission-slips')" class="text-indigo-600 hover:underline">Admission Slips</Link>.
    </p>

    <StudentProfileModal :show="!!selectedStudent" :student="selectedStudent" @close="selectedStudent = null" />
  </AdminLayout>
</template>

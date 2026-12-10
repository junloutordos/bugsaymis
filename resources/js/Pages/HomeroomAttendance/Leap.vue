<script setup>
import { computed, ref } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppBadge from '@/Components/AppBadge.vue'
import { TrashIcon } from '@heroicons/vue/24/outline'
import { confirmDelete } from '@/Composables/useConfirm.js'

const props = defineProps({
  sections: { type: Array, required: true },
  sectionId: { type: Number, required: true },
  date: { type: String, required: true },
  today: { type: String, required: true },
  logId: { type: Number, default: null },
  students: { type: Array, required: true },
  history: { type: Array, default: () => [] },
})

const section = computed(() => props.sections.find(s => s.id === props.sectionId))
const sectionModel = ref(String(props.sectionId))
const dateModel = ref(props.date)

const form = useForm({
  section_id: props.sectionId,
  date: props.date,
  rows: props.students.map(s => ({ student_id: s.student_id, status: s.status, remarks: s.remarks })),
})
const absentCount = computed(() => form.rows.filter(r => r.status === 'absent').length)

function open (sectionId, date) {
  router.get(route('homeroom-attendance.leap.index'), { section: sectionId, ...(date ? { date } : {}) }, { preserveState: false })
}

function save () {
  form.post(route('homeroom-attendance.leap.store'), { preserveScroll: true, preserveState: false })
}

async function remove () {
  if (!(await confirmDelete('The LeAP attendance for this date will be removed.', { title: 'Remove this entry?', confirmText: 'Remove' }))) return
  router.delete(route('homeroom-attendance.leap.destroy', props.logId), { preserveState: false })
}

const longDate = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })
</script>

<template>
  <Head title="LeAP Attendance" />
  <AdminLayout title="LeAP Attendance">
    <AppPageHeader title="LeAP Advising Attendance" :subtitle="`Grade ${section.level} ${section.name} · ${section.day}s ${section.start}–${section.end}`" />

    <AppCard class="mb-4">
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 sm:max-w-xl">
        <AppSelect v-model="sectionModel" label="Section" :show-blank="false" @update:model-value="v => open(v)">
          <option v-for="s in sections" :key="s.id" :value="String(s.id)">Grade {{ s.level }} - {{ s.name }}</option>
        </AppSelect>
        <AppInput v-model="dateModel" type="date" label="Date" :max="today" :error="form.errors.date" @change="dateModel && open(sectionId, dateModel)" />
      </div>
    </AppCard>

    <AppCard :title="longDate(date)" class="mb-4">
      <template #header>
        <AppBadge :color="logId ? 'green' : 'slate'">{{ logId ? 'Recorded' : 'Not yet recorded' }}</AppBadge>
      </template>

      <p class="mb-3 text-xs text-slate-500">
        Everyone starts as present. Tap the students who were absent, then save. An absence needs a Class Admission Slip from the Registrar.
      </p>

      <p v-if="!students.length" class="py-6 text-center text-sm text-slate-400">No students are enrolled in this section.</p>

      <ul class="divide-y divide-slate-100">
        <li v-for="(s, i) in students" :key="s.student_id" class="py-2">
          <div class="flex items-center justify-between gap-3">
            <span class="min-w-0 text-sm text-slate-700">{{ i + 1 }}. {{ s.name }}</span>
            <button
              type="button"
              class="w-24 shrink-0 rounded-lg px-3 py-1.5 text-xs font-semibold disabled:cursor-not-allowed disabled:opacity-60"
              :class="form.rows[i].status === 'absent' ? 'bg-red-100 text-red-700' : 'bg-emerald-100 text-emerald-700'"
              :disabled="s.resolved"
              :aria-pressed="form.rows[i].status === 'absent'"
              @click="form.rows[i].status = form.rows[i].status === 'absent' ? 'present' : 'absent'"
            >
              {{ form.rows[i].status === 'absent' ? 'Absent' : 'Present' }}
            </button>
          </div>
          <input
            v-if="form.rows[i].status === 'absent'"
            v-model="form.rows[i].remarks"
            maxlength="255"
            placeholder="Remarks (optional)"
            :disabled="s.resolved"
            class="mt-2 w-full rounded-lg border border-slate-200 px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
          />
          <p v-if="s.resolved" class="mt-1 text-[11px] text-slate-400">A Class Admission Slip was issued, so this can no longer be changed.</p>
        </li>
      </ul>

      <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
        <span class="text-sm text-slate-500">{{ absentCount }} absent</span>
        <div class="flex gap-2">
          <AppButton v-if="logId" variant="secondary" @click="remove"><TrashIcon class="h-4 w-4" /> Remove</AppButton>
          <AppButton :loading="form.processing" :disabled="form.processing || !students.length" @click="save">Save attendance</AppButton>
        </div>
      </div>
    </AppCard>

    <AppCard title="Recorded dates">
      <p v-if="!history.length" class="py-4 text-center text-sm text-slate-400">Nothing recorded yet this school year.</p>
      <ul class="divide-y divide-slate-100">
        <li v-for="h in history" :key="h.id">
          <button type="button" class="flex w-full items-center justify-between py-2 text-left text-sm hover:text-indigo-600" @click="open(sectionId, h.date)">
            <span>{{ longDate(h.date) }}</span>
            <span :class="h.absent ? 'font-semibold text-red-600' : 'text-slate-400'">{{ h.absent }} absent</span>
          </button>
        </li>
      </ul>
    </AppCard>
  </AdminLayout>
</template>

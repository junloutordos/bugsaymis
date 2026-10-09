<script setup>
import AppInput from '@/Components/AppInput.vue'
import AppButton from '@/Components/AppButton.vue'

// `form` is the parent's Inertia useForm: { title, activity_date, is_off_campus, session, rows[] }.
// Each row: { student_id, am_status, pm_status, remarks, included? }. `included` only exists when
// editing — a student without a record yet shows "Not logged" until the adviser marks them.
const props = defineProps({
  form: { type: Object, required: true },
  students: { type: Array, required: true },
  submitLabel: { type: String, default: 'Save Activity Attendance' },
})
defineEmits(['submit'])

const SESSIONS = [
  { value: 'whole', label: 'Whole day' },
  { value: 'am', label: 'AM only' },
  { value: 'pm', label: 'PM only' },
]

const holds = half => props.form.session === 'whole' || props.form.session === half
const editing = () => props.form.rows.some(r => 'included' in r)

function toggle(row, half) {
  const key = `${half}_status`
  row[key] = row[key] === 'present' ? 'absent' : 'present'
}

function markAllPresent() {
  props.form.rows.forEach(r => {
    if ('included' in r) r.included = true
    r.am_status = 'present'
    r.pm_status = 'present'
  })
}
</script>

<template>
  <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4 mb-4 grid grid-cols-1 sm:grid-cols-3 gap-3">
    <AppInput v-model="form.title" label="Title of Activity" required :error="form.errors.title" />
    <div>
      <label class="block text-xs font-medium text-slate-600 mb-1">Date of Activity</label>
      <input type="date" v-model="form.activity_date"
        class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      <p v-if="form.errors.activity_date" class="mt-1 text-xs text-red-600">{{ form.errors.activity_date }}</p>
    </div>
    <div>
      <label class="block text-xs font-medium text-slate-600 mb-1">Activity covers</label>
      <div class="inline-flex rounded-lg ring-1 ring-slate-200 overflow-hidden">
        <button v-for="o in SESSIONS" :key="o.value" type="button" @click="form.session = o.value"
          :class="form.session === o.value ? 'bg-indigo-600 text-white' : 'bg-white text-slate-600 hover:bg-slate-50'"
          class="px-3 py-2 text-sm font-medium">{{ o.label }}</button>
      </div>
    </div>
    <label class="flex items-center gap-2 text-sm text-slate-600 sm:col-span-3">
      <input type="checkbox" v-model="form.is_off_campus" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
      Off-campus activity
    </label>
  </div>

  <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 overflow-hidden">
    <div class="flex justify-between items-center px-4 py-2 border-b border-slate-100">
      <span class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Name of Students</span>
      <AppButton variant="secondary" size="sm" @click="markAllPresent">Mark All Present</AppButton>
    </div>
    <table class="min-w-full text-sm">
      <thead class="bg-slate-50">
        <tr>
          <th class="px-4 py-2 text-left text-xs font-semibold text-slate-500 uppercase tracking-wide">Student</th>
          <th class="px-4 py-2 text-center text-xs font-semibold text-slate-500 uppercase tracking-wide">AM</th>
          <th class="px-4 py-2 text-center text-xs font-semibold text-slate-500 uppercase tracking-wide">PM</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100">
        <tr v-for="(row, i) in form.rows" :key="row.student_id" :class="'included' in row && !row.included ? 'bg-slate-50/60' : ''">
          <td class="px-4 py-2 text-slate-700">
            <label v-if="'included' in row" class="flex items-center gap-2">
              <input type="checkbox" v-model="row.included" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
              <span :class="row.included ? '' : 'text-slate-400'">{{ students[i]?.name }}</span>
              <span v-if="!row.included" class="text-[10px] uppercase tracking-wide text-slate-400">Not logged</span>
            </label>
            <template v-else>{{ students[i]?.name }}</template>
          </td>
          <template v-for="half in ['am', 'pm']" :key="half">
            <td class="px-4 py-2 text-center">
              <span v-if="!holds(half)" class="text-slate-300" title="Not part of this activity">–</span>
              <button v-else type="button" :disabled="'included' in row && !row.included" @click="toggle(row, half)"
                :class="[row[`${half}_status`] === 'present' ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700', 'included' in row && !row.included ? 'opacity-30' : '']"
                class="min-w-[30px] h-7 px-2 rounded-md text-[11px] font-bold">
                {{ row[`${half}_status`] === 'present' ? 'P' : 'A' }}
              </button>
            </td>
          </template>
        </tr>
      </tbody>
    </table>
  </div>

  <p v-if="form.errors.rows" class="mt-2 text-xs text-red-600">{{ form.errors.rows }}</p>
  <div class="mt-4 flex justify-end">
    <AppButton :loading="form.processing" @click="$emit('submit')">{{ submitLabel }}</AppButton>
  </div>
</template>

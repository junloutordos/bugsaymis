<script setup>
import { computed, ref } from 'vue'
import { Head, useForm, router } from '@inertiajs/vue3'
import Swal from 'sweetalert2'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppInput from '@/Components/AppInput.vue'
import AppButton from '@/Components/AppButton.vue'
import { TrashIcon } from '@heroicons/vue/24/outline'
import { confirmDelete } from '@/Composables/useConfirm.js'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({
  year: { type: Number, required: true },
  events: { type: Array, required: true },
  exemptions: { type: Array, default: () => [] },
})

const yearModel = ref(props.year)

function goto() {
  router.get(route('academic-calendar.index'), { year: yearModel.value }, { preserveState: false })
}

const form = useForm({
  date: '',
  event_type: 'holiday',
  grade_level: '',
  start_time: '',
  end_time: '',
  title: '',
})

// A suspension can cover just part of the day; only classes inside the hours are suspended.
const partialDay = ref(false)
const isPartial = computed(() => form.event_type === 'suspension' && partialDay.value)

function submit() {
  form.transform(data => ({
    ...data,
    grade_level: data.grade_level || null,
    start_time: isPartial.value ? data.start_time : null,
    end_time: isPartial.value ? data.end_time : null,
  }))
    .post(route('academic-calendar.store'), {
      preserveScroll: true,
      onSuccess: () => { form.reset('date', 'title', 'grade_level', 'start_time', 'end_time'); partialDay.value = false },
    })
}

const hours = e => (e.start_time ? `${e.start_time.slice(0, 5)}–${e.end_time.slice(0, 5)}` : 'Whole day')

const exemptForm = useForm({ date: '', grade_level: '', reason: '' })

function addExemption() {
  exemptForm.transform(data => ({ ...data, grade_level: data.grade_level || null }))
    .post(route('academic-calendar.exemptions.store'), {
      preserveScroll: true,
      onSuccess: () => exemptForm.reset('date', 'grade_level', 'reason'),
    })
}

async function removeExemption(ex) {
  const confirmed = await confirmDelete(`Remove the activity day "${ex.reason}" (${ex.date})?`)
  if (!confirmed) return
  router.delete(route('academic-calendar.exemptions.destroy', ex.id), { preserveScroll: true })
}

async function remove(event) {
  const confirmed = await confirmDelete(`Remove "${event.title}" (${event.date})?`)
  if (!confirmed) return
  router.delete(route('academic-calendar.destroy', event.id), { preserveScroll: true })
}

function formatDate(d) {
  return new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric' })
}
</script>

<template>
  <Head title="Academic Calendar" />
  <AdminLayout title="Academic Calendar">
    <AppPageHeader title="Academic Calendar" subtitle="Flag holidays and class suspensions — used to keep the schedule-driven attendance sync and school-days counts accurate" />

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4 mb-4">
      <div class="grid grid-cols-1 sm:grid-cols-5 gap-3 items-end">
        <AppInput v-model="form.date" type="date" label="Date" required :error="form.errors.date" />
        <AppSelect v-model="form.event_type" label="Type" :show-blank="false">
          <option value="holiday">Holiday</option>
          <option value="suspension">Class Suspension / Cancellation</option>
        </AppSelect>
        <AppSelect v-model="form.grade_level" label="Scope">
          <option value="">Campus-wide</option>
          <option v-for="g in [7,8,9,10,11,12]" :key="g" :value="String(g)">Grade {{ g }} only</option>
        </AppSelect>
        <AppInput v-model="form.title" label="Title / Reason" required :error="form.errors.title" placeholder="e.g. Typhoon Auring" />
        <AppButton :loading="form.processing" @click="submit">Add</AppButton>
      </div>
      <div v-if="form.event_type === 'suspension'" class="mt-3 grid grid-cols-1 sm:grid-cols-5 gap-3 items-end">
        <AppSelect :model-value="partialDay ? 'hours' : 'whole'" label="Coverage" :show-blank="false" @update:model-value="partialDay = $event === 'hours'">
          <option value="whole">Whole day</option>
          <option value="hours">Specific hours</option>
        </AppSelect>
        <template v-if="partialDay">
          <AppInput v-model="form.start_time" type="time" label="From" required :error="form.errors.start_time" />
          <AppInput v-model="form.end_time" type="time" label="Until" required :error="form.errors.end_time" />
          <p class="sm:col-span-2 text-xs text-slate-500">Only classes that overlap these hours are suspended. Classes outside them still need attendance.</p>
        </template>
      </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4 mb-4 flex items-center gap-3">
      <label class="text-xs font-medium text-slate-600">Year</label>
      <input type="number" v-model.number="yearModel" @change="goto"
        class="w-32 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
    </div>

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 overflow-hidden">
      <div class="max-sm:overflow-x-auto"><table class="min-w-full text-sm">
        <thead class="bg-slate-50/80">
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Date</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Type</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Scope</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Hours</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Title</th>
            <th class="px-4 py-2.5"></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-if="!events.length">
            <td colspan="6" class="px-4 py-8 text-center text-slate-400 text-sm">No holidays or suspensions flagged for {{ year }}.</td>
          </tr>
          <tr v-for="event in events" :key="event.id">
            <td class="px-4 py-3 text-slate-700">{{ formatDate(event.date) }}</td>
            <td class="px-4 py-3 capitalize">{{ event.event_type }}</td>
            <td class="px-4 py-3 text-slate-500">{{ event.grade_level ? `Grade ${event.grade_level}` : 'Campus-wide' }}</td>
            <td class="px-4 py-3 text-slate-500">{{ hours(event) }}</td>
            <td class="px-4 py-3 text-slate-500">
              {{ event.title }}
              <span v-if="event.holiday_id"
                    class="ml-1 inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-violet-100 text-violet-700 whitespace-nowrap"
                    title="Recorded automatically from an HR work suspension. Change or remove it in HR > Holidays.">From HR Holidays</span>
            </td>
            <td class="px-4 py-3 text-right">
              <AppActionCell v-if="!event.holiday_id">
                <AppIconButton intent="delete" @click="remove(event)" />
              </AppActionCell>
            </td>
          </tr>
        </tbody>
      </table></div>
    </div>

    <div class="bg-white rounded-xl shadow-sm ring-1 ring-slate-200/70 p-4 mt-6">
      <h2 class="font-heading text-sm font-semibold text-slate-900">Activity days (no suspected cuts)</h2>
      <p class="mt-1 text-xs text-slate-500">
        Homeroom is held but subject classes are not. On these dates a subject "absent" beside a homeroom "present" is not treated as a suspected cut.
        A cut a teacher marked directly as Cut Class is never affected.
      </p>
      <div class="mt-3 grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
        <AppInput v-model="exemptForm.date" type="date" label="Date" required :error="exemptForm.errors.date" />
        <AppSelect v-model="exemptForm.grade_level" label="Scope" :error="exemptForm.errors.grade_level">
          <option value="">Campus-wide</option>
          <option v-for="g in [7,8,9,10,11,12]" :key="g" :value="String(g)">Grade {{ g }} only</option>
        </AppSelect>
        <AppInput v-model="exemptForm.reason" label="Reason" required :error="exemptForm.errors.reason" placeholder="e.g. Buwan ng Wika program" />
        <AppButton :loading="exemptForm.processing" @click="addExemption">Add</AppButton>
      </div>
      <div class="max-sm:overflow-x-auto"><table class="mt-4 min-w-full text-sm">
        <thead class="bg-slate-50/80">
          <tr>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Date</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Scope</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Reason</th>
            <th class="px-4 py-2.5"></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-if="!exemptions.length">
            <td colspan="4" class="px-4 py-6 text-center text-slate-400 text-sm">No activity days for {{ year }}.</td>
          </tr>
          <tr v-for="ex in exemptions" :key="ex.id">
            <td class="px-4 py-3 text-slate-700">{{ formatDate(ex.date) }}</td>
            <td class="px-4 py-3 text-slate-500">{{ ex.grade_level ? `Grade ${ex.grade_level}` : 'Campus-wide' }}</td>
            <td class="px-4 py-3 text-slate-500">{{ ex.reason }}</td>
            <td class="px-4 py-3 text-right">
              <AppActionCell>
                <AppIconButton intent="delete" @click="removeExemption(ex)" />
              </AppActionCell>
            </td>
          </tr>
        </tbody>
      </table></div>
    </div>
  </AdminLayout>
</template>

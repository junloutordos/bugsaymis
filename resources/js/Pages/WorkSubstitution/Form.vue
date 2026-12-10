<script setup>
import { ref, computed } from 'vue'
import { Head, useForm } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import { ArrowPathIcon, PlusIcon, TrashIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'
import { fmtDate } from './statusBadge'

const props = defineProps({
  plan:         { type: Object, default: null },
  substitutes:  { type: Array, default: () => [] },
  earliestDate: { type: String, required: true },
})

const isEditing = computed(() => !!props.plan)

const form = useForm({
  reason: props.plan?.reason ?? '',
  periods: (props.plan?.periods ?? []).map(p => ({ ...p, substitute_user_id: String(p.substitute_user_id) })),
})

// ── Auto-fill from my loading ───────────────────────────────────────────────

const today = new Date().toISOString().slice(0, 10)
const load = ref({ date: props.earliestDate > today ? props.earliestDate : today, from: '08:00', to: '17:00' })
const loading = ref(false)
const loadMessage = ref('')

async function loadClasses () {
  loadMessage.value = ''
  if (!load.value.date) return
  loading.value = true
  try {
    const { data } = await axios.get(route('work-substitution-plans.candidates'), {
      params: { date: load.value.date, from: load.value.from || undefined, to: load.value.to || undefined },
    })
    let added = 0
    for (const p of data.periods) {
      const exists = form.periods.some(x => x.date === p.date && (p.alp_program_cycle_id
        ? x.alp_program_cycle_id === p.alp_program_cycle_id
        : x.class_schedule_id === p.class_schedule_id))
      if (exists) continue
      form.periods.push({
        date: p.date, class_schedule_id: p.class_schedule_id, alp_program_cycle_id: p.alp_program_cycle_id,
        section_label: p.section_label, room_label: p.room_label ?? '',
        start_time: p.start_time, end_time: p.end_time,
        substitute_user_id: bulkSubstitute.value, activities: '', expected_output: '',
      })
      added++
    }
    loadMessage.value = data.periods.length === 0
      ? 'You have no classes or ALP sessions in that window.'
      : (added ? `Added ${added} class${added === 1 ? '' : 'es'}.` : 'Those classes are already in the plan.')
  } catch (e) {
    loadMessage.value = e.response?.data?.message ?? 'Could not load your classes.'
  } finally {
    loading.value = false
  }
}

function addManual () {
  form.periods.push({
    date: load.value.date, class_schedule_id: null, section_label: '', room_label: '',
    start_time: '08:00', end_time: '09:00', substitute_user_id: bulkSubstitute.value, activities: '', expected_output: '',
  })
}

function removePeriod (i) { form.periods.splice(i, 1) }

// One substitute usually covers every class of the day.
const bulkSubstitute = ref('')
function applyBulk (id) {
  bulkSubstitute.value = id
  if (id) form.periods.forEach(p => { p.substitute_user_id = id })
}

function err (i, field) { return form.errors[`periods.${i}.${field}`] ?? null }

function save () {
  form.transform(d => ({ ...d, periods: d.periods.map(p => ({ ...p, substitute_user_id: Number(p.substitute_user_id) || null })) }))
  if (isEditing.value) form.put(route('work-substitution-plans.update', props.plan.id), { preserveScroll: true })
  else form.post(route('work-substitution-plans.store'), { preserveScroll: true })
}
</script>

<template>
  <Head :title="isEditing ? `Edit Plan #${plan.id}` : 'New Work Substitution Plan'" />
  <AdminLayout title="Work Substitution Plan">
    <AppPageHeader
      :title="isEditing ? `Edit Work Substitution Plan #${plan.id}` : 'New Work Substitution Plan'"
      subtitle="Choose the classes you will miss, who covers each one, and what the students will do."
      :breadcrumb="[{ label: 'Work Substitution Plans', href: route('work-substitution-plans.index') }, { label: isEditing ? `#${plan.id}` : 'New' }]"
    />

    <div v-if="plan?.returned_reason" class="mb-4 flex items-start gap-2 rounded-lg border border-orange-200 bg-orange-50 p-3 text-sm text-orange-800">
      <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
      <p><b>Returned by your supervisor:</b> {{ plan.returned_reason }}</p>
    </div>

    <form class="space-y-5" @submit.prevent="save">
      <AppCard title="Absence">
        <div class="space-y-4">
          <AppInput v-model="form.reason" label="Reason for Substitution" placeholder="e.g. Attend MANCOM Meeting" required :error="form.errors.reason" />

          <div class="grid grid-cols-1 gap-3 sm:grid-cols-4 sm:items-end">
            <AppInput v-model="load.date" type="date" label="Date" :min="earliestDate" />
            <AppInput v-model="load.from" type="time" label="Away from" />
            <AppInput v-model="load.to" type="time" label="Away until" />
            <AppButton type="button" variant="secondary" :loading="loading" @click="loadClasses">
              <ArrowPathIcon class="h-4 w-4" /> Load my classes
            </AppButton>
          </div>
          <p class="text-xs text-slate-500">
            Pulls your scheduled classes that fall in that window (Adjusted Day times included), and your ALP on Wednesdays. Load another date to add more days.
            <span v-if="loadMessage" class="ml-1 font-medium text-indigo-600">{{ loadMessage }}</span>
          </p>
        </div>
      </AppCard>

      <AppCard title="Classes to cover">
        <template #header>
          <AppButton type="button" size="sm" variant="secondary" @click="addManual"><PlusIcon class="h-4 w-4" /> Add class manually</AppButton>
        </template>

        <div v-if="form.periods.length" class="mb-4 max-w-sm">
          <AppSelect :model-value="bulkSubstitute" label="Same substitute for every class" @update:model-value="applyBulk">
            <option v-for="s in substitutes" :key="s.id" :value="String(s.id)">{{ s.name }}</option>
          </AppSelect>
        </div>

        <p v-if="!form.periods.length" class="py-6 text-center text-sm text-slate-400">No classes yet. Load your classes above or add one manually.</p>
        <p v-if="form.errors.periods" class="mb-3 text-sm text-red-500">{{ form.errors.periods }}</p>

        <div class="space-y-4">
          <div v-for="(p, i) in form.periods" :key="`${p.date}-${p.class_schedule_id ?? p.alp_program_cycle_id ?? 'm'}-${i}`" class="relative rounded-lg border border-slate-200 p-4">
            <button type="button" class="absolute right-3 top-3 text-slate-400 hover:text-red-500" aria-label="Remove class" @click="removePeriod(i)">
              <TrashIcon class="h-4 w-4" />
            </button>

            <AppBadge v-if="p.alp_program_cycle_id" color="indigo" class="mb-2">ALP session</AppBadge>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-4">
              <AppInput v-model="p.date" type="date" label="Date" :min="earliestDate" :error="err(i, 'date')" />
              <AppInput v-model="p.section_label" label="Grade and Section" :disabled="!!(p.class_schedule_id || p.alp_program_cycle_id)" :error="err(i, 'section_label')" />
              <AppInput v-model="p.room_label" label="Room / Venue" :disabled="!!p.class_schedule_id" />
              <div class="grid grid-cols-2 gap-2">
                <AppInput v-model="p.start_time" type="time" label="From" :disabled="!!p.class_schedule_id" />
                <AppInput v-model="p.end_time" type="time" label="To" :disabled="!!p.class_schedule_id" :error="err(i, 'end_time')" />
              </div>
            </div>

            <p v-if="err(i, 'class_schedule_id') || err(i, 'alp_program_cycle_id')" class="mt-2 text-xs text-red-500">{{ err(i, 'class_schedule_id') || err(i, 'alp_program_cycle_id') }}</p>

            <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
              <AppSelect v-model="p.substitute_user_id" label="Substitute Teacher" required :error="err(i, 'substitute_user_id')">
                <option v-for="s in substitutes" :key="s.id" :value="String(s.id)">{{ s.name }}</option>
              </AppSelect>
              <AppTextarea v-model="p.activities" :rows="2" label="Activities and Resources" required :error="err(i, 'activities')" />
              <AppTextarea v-model="p.expected_output" :rows="2" label="Expected Output" required :error="err(i, 'expected_output')" />
            </div>
            <p v-if="p.class_schedule_id" class="mt-2 text-[11px] text-slate-400">
              From your loading — {{ fmtDate(p.date) }}. The substitute taps for this class, and you are excused once the plan is approved.
            </p>
            <p v-else-if="p.alp_program_cycle_id" class="mt-2 text-[11px] text-slate-400">
              Your ALP — {{ fmtDate(p.date) }}. Check the time and add the venue.
            </p>
          </div>
        </div>
      </AppCard>

      <div class="flex justify-end gap-3">
        <AppButton as="link" variant="secondary" :href="isEditing ? route('work-substitution-plans.show', plan.id) : route('work-substitution-plans.index')">Cancel</AppButton>
        <AppButton type="submit" :loading="form.processing" :disabled="form.processing">{{ isEditing ? 'Save changes' : 'Save as draft' }}</AppButton>
      </div>
    </form>
  </AdminLayout>
</template>

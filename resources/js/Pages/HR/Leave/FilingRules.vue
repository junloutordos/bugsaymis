<template>
  <Head title="Leave Filing Rules" />
  <AdminLayout title="Leave Filing Rules">
    <div class="max-w-5xl mx-auto space-y-6">

      <AppPageHeader title="Leave Filing Rules" subtitle="When each leave can be filed, how far back, and how its days are counted.">
        <template #actions>
          <AppButton as="link" variant="secondary" :href="route('hr.leave.index')">Back to Leave</AppButton>
        </template>
      </AppPageHeader>

      <div v-if="$page.props.flash?.success" class="flex items-start gap-2 rounded-xl border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">
        <CheckCircleIcon class="h-5 w-5 shrink-0" />{{ $page.props.flash.success }}
      </div>

      <div class="flex items-start gap-3 rounded-xl border border-blue-100 bg-blue-50 px-4 py-3 text-sm text-blue-800">
        <InformationCircleIcon class="mt-0.5 h-5 w-5 shrink-0" />
        <div class="space-y-1">
          <p class="font-medium">How the rules work</p>
          <ul class="list-disc pl-4 text-xs leading-relaxed text-blue-700 space-y-0.5">
            <li><strong>Notice days</strong>: the first leave date must be at least this many calendar days after the filing date.</li>
            <li><strong>Emergency box</strong>: Required, Optional or Off for filings inside the notice period or after the leave date. A type with no notice period also shows it when filing on the day of the leave.</li>
            <li><strong>Days back</strong>: how many calendar days before the filing date the first leave date may be. Leaves with no notice period (for example Sick) are then filed on return; 0 means no past dates.</li>
            <li><strong>Count calendar days</strong>: weekends and holidays count as leave days (Maternity, Paternity). Otherwise only Monday to Friday count.</li>
            <li>Changes apply to new filings only, and every change is written to the audit log. A reason of at least 10 characters is always required.</li>
          </ul>
        </div>
      </div>

      <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <AppCard v-for="t in drafts" :key="t.id" :class="{ 'opacity-60': !t.is_active }">
          <div class="space-y-4">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ t.code }}</p>
                <h2 class="font-heading text-base font-semibold text-slate-900 leading-snug">{{ t.name }}</h2>
              </div>
              <span v-if="!t.is_active" class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-500">Inactive</span>
              <span v-else-if="isDirty(t)" class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700 ring-1 ring-amber-200">
                <ExclamationTriangleIcon class="h-3.5 w-3.5" />Unsaved
              </span>
            </div>

            <p class="rounded-lg bg-slate-50 px-3 py-2 text-xs leading-relaxed text-slate-600">{{ t.rule }}</p>

            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="app-label" :for="`n-${t.id}`">Notice days <span class="text-red-500">*</span></label>
                <input :id="`n-${t.id}`" v-model.number="t.min_days_notice" type="number" min="0" max="365" inputmode="numeric" :class="inputClass(t, 'min_days_notice')" />
                <p v-if="errorFor(t, 'min_days_notice')" class="mt-1 text-xs text-red-500">{{ errorFor(t, 'min_days_notice') }}</p>
              </div>
              <div>
                <label class="app-label" :for="`b-${t.id}`">Days back <span class="text-red-500">*</span></label>
                <input :id="`b-${t.id}`" v-model.number="t.max_days_after" type="number" min="0" max="365" inputmode="numeric" :class="inputClass(t, 'max_days_after')" />
                <p v-if="errorFor(t, 'max_days_after')" class="mt-1 text-xs text-red-500">{{ errorFor(t, 'max_days_after') }}</p>
              </div>
            </div>

            <div class="space-y-2.5">
              <label class="flex items-center justify-between gap-3 text-sm text-slate-700">
                <span>Allow late filing<span class="block text-xs text-slate-400">Off refuses short-notice and past-dated filings</span></span>
                <AppSwitch v-model="t.allows_late_filing" label="Allow late filing" />
              </label>
              <div class="text-sm text-slate-700">
                <p>Emergency box<span class="block text-xs text-slate-400">Shown on short-notice and late filings (and same day, where there is no notice period)</span></p>
                <div class="mt-1.5 grid grid-cols-3 gap-1 rounded-lg bg-slate-100 p-1" role="group" :aria-label="`Emergency box for ${t.name}`">
                  <button v-for="o in EMERGENCY_OPTIONS" :key="o.value" type="button" :disabled="!t.allows_late_filing" :aria-pressed="t.emergency_declaration === o.value"
                    @click="t.emergency_declaration = o.value"
                    class="rounded-md px-2 py-1 text-xs font-semibold focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:cursor-not-allowed disabled:opacity-50"
                    :class="t.emergency_declaration === o.value ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500 hover:text-slate-700'">
                    {{ o.label }}
                  </button>
                </div>
              </div>
              <label class="flex items-center justify-between gap-3 text-sm text-slate-700">
                <span>Date range picker<span class="block text-xs text-slate-400">Let the filer choose a first and last day</span></span>
                <AppSwitch v-model="t.allow_date_range" label="Date range picker" />
              </label>
              <label class="flex items-center justify-between gap-3 text-sm text-slate-700">
                <span>Count calendar days<span class="block text-xs text-slate-400">Weekends and holidays count as leave days</span></span>
                <AppSwitch v-model="t.counts_calendar_days" label="Count calendar days" />
              </label>
              <label class="flex items-center justify-between gap-3 text-sm text-slate-700">
                <span>Can be recalled<span class="block text-xs text-slate-400">The Division Chief may recall approved leave of this type for exigency of service, with the Campus Director's approval</span></span>
                <AppSwitch v-model="t.recallable" label="Can be recalled" />
              </label>
            </div>

            <div v-if="!t.allows_late_filing && t.max_days_after > 0" class="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
              <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
              Late filing is off, so "Days back" has no effect for this leave.
            </div>

            <div class="flex items-center justify-end gap-2 pt-1">
              <AppButton type="button" variant="secondary" :disabled="!isDirty(t) || saving === t.id" @click="reset(t)">Reset</AppButton>
              <AppButton type="button" :disabled="!isDirty(t)" :loading="saving === t.id" @click="save(t)">Save</AppButton>
            </div>
          </div>
        </AppCard>
      </div>
    </div>
  </AdminLayout>
</template>

<script setup>
import { ref, watch } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppSwitch from '@/Components/AppSwitch.vue'
import { CheckCircleIcon, ExclamationTriangleIcon, InformationCircleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ types: Array })

const FIELDS = ['min_days_notice', 'max_days_after', 'allows_late_filing', 'emergency_declaration', 'allow_date_range', 'counts_calendar_days', 'recallable']
const EMERGENCY_OPTIONS = [{ value: 'off', label: 'Off' }, { value: 'optional', label: 'Optional' }, { value: 'required', label: 'Required' }]
const clone = (list) => list.map((t) => ({ ...t }))

const drafts = ref(clone(props.types))
const saving = ref(null)
const errors = ref({})

// Fresh server values (after a save) replace the drafts, so "Unsaved" always means "differs from what is stored".
watch(() => props.types, (list) => { drafts.value = clone(list) })

const stored = (t) => props.types.find((x) => x.id === t.id)
const isDirty = (t) => FIELDS.some((f) => t[f] !== stored(t)?.[f])
const errorFor = (t, field) => errors.value[t.id]?.[field]
const inputClass = (t, field) => [
  'w-full rounded-lg border bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2',
  errorFor(t, field) ? 'border-red-300 focus:ring-red-400' : 'border-slate-200 focus:ring-indigo-500',
]

const reset = (t) => {
  Object.assign(t, Object.fromEntries(FIELDS.map((f) => [f, stored(t)[f]])))
  errors.value = { ...errors.value, [t.id]: {} }
}

const save = (t) => {
  saving.value = t.id
  router.put(route('hr.leave.rules.update', t.id), Object.fromEntries(FIELDS.map((f) => [f, t[f] === '' ? 0 : t[f]])), {
    preserveScroll: true,
    onSuccess: () => { errors.value = { ...errors.value, [t.id]: {} } },
    onError: (e) => { errors.value = { ...errors.value, [t.id]: e } },
    onFinish: () => { saving.value = null },
  })
}
</script>

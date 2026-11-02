<script setup>
import { ref, computed, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import { ExclamationTriangleIcon, CheckCircleIcon, NoSymbolIcon } from '@heroicons/vue/24/outline'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import { formatDate } from './slipUi'

const props = defineProps({
  show: { type: Boolean, default: false },
  mode: { type: String, default: 'items' }, // items | quarter
  items: { type: Array, default: () => [] }, // mode=items
  quarter: { type: Number, default: 1 }, // mode=quarter
  quarterLabel: { type: String, default: '' },
  sectionId: { type: Number, default: null }, // mode=quarter (null = all sections)
  scopeLabel: { type: String, default: 'all sections' },
  pendingCount: { type: Number, default: 0 },
  reasons: { type: Object, required: true }, // { manual_issued: 'Issued manually (paper slip)', others: 'Others' }
})
const emit = defineEmits(['close', 'done'])

const excused = ref('')
const reasonCode = ref('manual_issued')
const reasonOther = ref('')
const remarks = ref('')
const confirmed = ref(false)
const overrides = ref({})
const submitting = ref(false)
const error = ref('')

watch(() => props.show, (open) => {
  if (!open) return
  excused.value = ''
  reasonCode.value = 'manual_issued'
  reasonOther.value = ''
  remarks.value = ''
  confirmed.value = false
  overrides.value = {}
  error.value = ''
})

// Changing the batch value re-applies it to every row.
watch(excused, () => { overrides.value = {} })

const isQuarter = computed(() => props.mode === 'quarter')
const count = computed(() => (isQuarter.value ? props.pendingCount : props.items.length))
const single = computed(() => !isQuarter.value && props.items.length === 1 ? props.items[0] : null)
const effective = (item) => overrides.value[item.item_key] ?? excused.value

const title = computed(() => {
  if (isQuarter.value) return `Close all remaining in ${props.quarterLabel}`
  return single.value ? 'Close without issuing a slip' : `Close ${count.value} items without issuing slips`
})

const invalid = computed(() => !excused.value
  || (reasonCode.value === 'others' && !reasonOther.value.trim())
  || (isQuarter.value && !confirmed.value)
  || count.value === 0)

function submit() {
  submitting.value = true
  error.value = ''
  const base = {
    excused_status: excused.value,
    reason_code: reasonCode.value,
    reason_other: reasonCode.value === 'others' ? reasonOther.value.trim() : null,
    remarks: remarks.value.trim() || null,
  }

  const options = {
    preserveScroll: true,
    onSuccess: () => emit('done'),
    onError: (errors) => { error.value = Object.values(errors)[0] ?? 'Could not close the item(s).' },
    onFinish: () => { submitting.value = false },
  }

  if (isQuarter.value) {
    router.post(route('homeroom-attendance.admission-slips.close-quarter'), { ...base, quarter: props.quarter, section_id: props.sectionId }, options)
    return
  }

  router.post(route('homeroom-attendance.admission-slips.close'), {
    ...base,
    items: props.items.map((i) => ({
      student_id: i.student_id,
      section_id: i.section_id,
      infraction_date: i.date,
      infraction_type: i.infraction_type,
      excused_status: effective(i),
    })),
  }, options)
}
</script>

<template>
  <AppModal :show="show" :title="title" size="xl" @close="emit('close')">
    <div class="space-y-5">
      <!-- What will happen -->
      <div class="flex gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3.5 text-sm text-slate-600">
        <ExclamationTriangleIcon class="mt-0.5 h-5 w-5 shrink-0 text-amber-500" />
        <div>
          <template v-if="isQuarter">
            Closes <strong class="text-slate-900">{{ pendingCount }}</strong> pending item{{ pendingCount === 1 ? '' : 's' }} in
            <strong class="text-slate-900">{{ quarterLabel }}</strong> for <strong class="text-slate-900">{{ scopeLabel }}</strong>
            without issuing slips. Runs in the background; you get a notification when it finishes.
          </template>
          <template v-else-if="single">
            <strong class="text-slate-900">{{ single.student_name }}</strong>, {{ single.infraction_type_label }} on {{ formatDate(single.date) }}.
          </template>
          <template v-else>
            <strong class="text-slate-900">{{ count }}</strong> selected items leave the pending list.
          </template>
          No slip is created. The attendance is marked with the determination below, so reports stay correct. You can reopen a closed item later.
        </div>
      </div>

      <!-- Determination -->
      <div>
        <p class="app-label">Mark the attendance as <span class="text-red-500">*</span></p>
        <div class="grid grid-cols-2 gap-3">
          <button type="button" class="flex items-center gap-3 rounded-xl border-2 p-3 text-left transition-all"
            :class="excused === 'excused' ? 'border-emerald-500 bg-emerald-50' : 'border-slate-200 hover:border-slate-300'" @click="excused = 'excused'">
            <CheckCircleIcon class="h-6 w-6" :class="excused === 'excused' ? 'text-emerald-600' : 'text-slate-300'" />
            <span class="text-sm font-semibold text-slate-900">Excused</span>
          </button>
          <button type="button" class="flex items-center gap-3 rounded-xl border-2 p-3 text-left transition-all"
            :class="excused === 'unexcused' ? 'border-red-500 bg-red-50' : 'border-slate-200 hover:border-slate-300'" @click="excused = 'unexcused'">
            <NoSymbolIcon class="h-6 w-6" :class="excused === 'unexcused' ? 'text-red-600' : 'text-slate-300'" />
            <span class="text-sm font-semibold text-slate-900">Unexcused</span>
          </button>
        </div>
        <p v-if="isQuarter" class="mt-1.5 text-xs text-slate-500">Applies to every item. To mark individual items differently, close them from the list instead.</p>
      </div>

      <!-- Per-row override -->
      <div v-if="!isQuarter && items.length > 1 && excused" class="max-h-52 overflow-y-auto rounded-xl border border-slate-200">
        <div class="max-sm:overflow-x-auto"><table class="w-full text-sm">
          <thead class="sticky top-0 bg-slate-50 text-[11px] font-semibold uppercase tracking-wide text-slate-500">
            <tr><th class="px-3 py-2 text-left">Student</th><th class="px-3 py-2 text-left">Date</th><th class="px-3 py-2 text-left">Type</th><th class="px-3 py-2 text-left">Mark as</th></tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="i in items" :key="i.item_key">
              <td class="px-3 py-1.5 text-slate-700">{{ i.student_name }}</td>
              <td class="whitespace-nowrap px-3 py-1.5 text-slate-500">{{ formatDate(i.date) }}</td>
              <td class="px-3 py-1.5 text-slate-500">{{ i.infraction_type_label }}</td>
              <td class="px-3 py-1.5">
                <select
                  :value="effective(i)"
                  class="rounded-md border border-slate-200 bg-white px-2 py-1 text-xs"
                  @change="overrides = { ...overrides, [i.item_key]: $event.target.value }"
                >
                  <option value="excused">Excused</option>
                  <option value="unexcused">Unexcused</option>
                </select>
              </td>
            </tr>
          </tbody>
        </table></div>
      </div>

      <!-- Reason -->
      <div>
        <p class="app-label">Why is no slip needed? <span class="text-red-500">*</span></p>
        <div class="space-y-2">
          <label v-for="(label, code) in reasons" :key="code" class="flex cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2.5 text-sm transition-colors"
            :class="reasonCode === code ? 'border-indigo-500 bg-indigo-50/60' : 'border-slate-200 hover:bg-slate-50'">
            <input v-model="reasonCode" type="radio" :value="code" class="text-indigo-600 focus:ring-indigo-500" />
            {{ label }}
          </label>
        </div>
        <input v-if="reasonCode === 'others'" v-model="reasonOther" type="text" maxlength="255" placeholder="Specify the reason" class="app-input mt-2" />
      </div>

      <div>
        <label class="app-label">Remarks <span class="font-normal text-slate-400">(optional)</span></label>
        <input v-model="remarks" type="text" maxlength="255" placeholder="e.g. Q1 slips filed in the Registrar's logbook" class="app-input" />
      </div>

      <label v-if="isQuarter" class="flex cursor-pointer items-start gap-2.5 rounded-lg border border-amber-200 bg-amber-50/70 p-3 text-sm text-amber-900">
        <input v-model="confirmed" type="checkbox" class="mt-0.5 rounded border-amber-400 text-amber-600 focus:ring-amber-500" />
        I confirm these {{ pendingCount }} items do not need slips from this system.
      </label>

      <p v-if="error" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{{ error }}</p>
    </div>

    <template #footer>
      <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
      <AppButton :loading="submitting" :disabled="invalid" @click="submit">
        {{ isQuarter ? `Close ${pendingCount} items` : `Close ${count} item${count === 1 ? '' : 's'}` }}
      </AppButton>
    </template>
  </AppModal>
</template>

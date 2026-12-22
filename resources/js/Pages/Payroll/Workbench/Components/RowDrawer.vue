<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { computed, ref, watch } from 'vue'
import axios from 'axios'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'
import { confirmAction } from '@/Composables/useConfirm.js'
import FlagChip from './FlagChip.vue'

const props = defineProps({
  lineId: { type: Number, default: null },
  components: { type: Array, required: true },
  canEdit: Boolean,
})
const emit = defineEmits(['close', 'changed', 'remove'])

const detail = ref(null)
const loading = ref(false)
const error = ref('')
const days = ref('')
const daysNote = ref('')

const MONTHS = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']
const SOURCES = { salary_basis: 'Salary Basis', profile: 'Employee profile rate', payroll_upload: 'Last payroll upload' }
const peso = (v) => '₱' + Number(v ?? 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const fmtDate = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
const HISTORY = {
  payroll_amount_set: 'Changed an amount', payroll_override_cleared: 'Restored a computed amount',
  payroll_days_set: 'Changed working days', payroll_employee_added: 'Added to payroll', payroll_employee_removed: 'Removed from payroll',
}

const line = computed(() => detail.value?.line ?? null)
const att = computed(() => detail.value ? `${MONTHS[detail.value.attendance.month]} ${detail.value.attendance.year}` : '')
const overrides = computed(() => !line.value ? [] : props.components.filter((c) => line.value.amounts[c.code]?.origin === 'override'))

async function load() {
  if (!props.lineId) { detail.value = null; return }
  loading.value = true
  error.value = ''
  try {
    const { data } = await axios.get(route('payroll.workbench.line', props.lineId))
    detail.value = data
    days.value = data.line.days_employed
    daysNote.value = ''
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Could not load this employee.'
  } finally {
    loading.value = false
  }
}
watch(() => props.lineId, load, { immediate: true })

async function restore(comp) {
  const a = line.value.amounts[comp.code]
  if (!(await confirmAction({ title: 'Restore computed amount?', text: `${comp.label} goes back to the rule value and your override is removed.`, confirmText: 'Restore' }))) return
  try {
    const { data } = await axios.delete(route('payroll.workbench.override.clear', [line.value.id, a.id]))
    emit('changed', data)
    await load()
  } catch (e) { error.value = e.response?.data?.message ?? 'Could not restore the amount.' }
}

async function saveDays() {
  error.value = ''
  try {
    const { data } = await axios.patch(route('payroll.workbench.days', line.value.id), { days: Number(days.value), note: daysNote.value })
    emit('changed', data)
    await load()
  } catch (e) { error.value = e.response?.data?.errors?.note?.[0] ?? e.response?.data?.message ?? 'Could not change the working days.' }
}
</script>

<template>
  <transition enter-active-class="transition duration-150" enter-from-class="opacity-0" leave-active-class="transition duration-100" leave-to-class="opacity-0">
    <div v-if="lineId" class="fixed inset-0 z-40 bg-slate-900/30" @click="emit('close')" />
  </transition>
  <transition enter-active-class="transition duration-200" enter-from-class="translate-x-full" leave-active-class="transition duration-150" leave-to-class="translate-x-full">
    <aside v-if="lineId" class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md flex-col bg-white shadow-xl ring-1 ring-slate-200" role="dialog" aria-label="Employee payroll detail">
      <header class="flex items-start justify-between gap-3 border-b border-slate-200 px-5 py-4">
        <div class="min-w-0">
          <p class="truncate text-base font-semibold text-slate-900">{{ line?.name ?? 'Loading…' }}</p>
          <p class="text-xs text-slate-500">{{ line?.position || '—' }}</p>
          <div v-if="line" class="mt-1.5 flex flex-wrap gap-1"><FlagChip v-for="f in line.flags" :key="f.code" :flag="f" /></div>
        </div>
        <button type="button" class="rounded p-1 text-slate-400 hover:text-slate-600" aria-label="Close" @click="emit('close')"><XMarkIcon class="h-5 w-5" /></button>
      </header>

      <div class="flex-1 space-y-5 overflow-y-auto px-5 py-4 text-sm">
        <p v-if="error" class="rounded-lg bg-danger-50 px-3 py-2 text-danger-600">{{ error }}</p>
        <SkeletonRows v-if="loading && !line" :rows="5" height="h-10" />

        <template v-if="line">
          <section class="grid grid-cols-3 gap-2 rounded-xl bg-slate-50 p-3">
            <div><p class="text-[11px] uppercase tracking-wide text-slate-400">Gross</p><p class="font-medium tabular-nums">{{ peso(line.gross) }}</p></div>
            <div><p class="text-[11px] uppercase tracking-wide text-slate-400">Deductions</p><p class="font-medium tabular-nums">{{ peso(line.total_deductions) }}</p></div>
            <div><p class="text-[11px] uppercase tracking-wide text-slate-400">Net</p><p :class="['font-semibold tabular-nums', line.net < 0 ? 'text-danger-600' : 'text-slate-900']">{{ peso(line.net) }}</p></div>
            <p class="col-span-3 text-xs text-slate-500">1st half {{ peso(line.first_half) }} · 2nd half {{ peso(line.second_half) }}</p>
          </section>

          <section>
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Salary</h3>
            <p class="mt-1 text-slate-700">
              <template v-if="line.salary_source">Basic {{ peso(line.basic) }} from {{ SOURCES[line.salary_source] ?? line.salary_source }}<span class="text-slate-400"> ({{ line.salary_ref }})</span>.</template>
              <template v-else>No salary on file — set a Salary Basis for this employee.</template>
            </p>
            <p class="mt-1 text-slate-600">Working days {{ line.days_employed }} of {{ line.days_in_month }}<span v-if="line.days_override !== null" class="text-warning-700"> (set by hand)</span>. Salary and PERA are prorated by working days.</p>
            <form v-if="canEdit" class="mt-2 flex items-end gap-2" @submit.prevent="saveDays">
              <input v-model="days" type="number" min="0" :max="line.days_in_month" class="w-20 rounded-lg border border-slate-200 px-2 py-1.5 text-sm" aria-label="Working days" />
              <input v-model="daysNote" type="text" placeholder="Reason" class="min-w-0 flex-1 rounded-lg border border-slate-200 px-2 py-1.5 text-sm" aria-label="Reason" />
              <AppButton size="sm" variant="secondary" type="submit">Set days</AppButton>
            </form>
          </section>

          <section>
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">PERA and lates — from {{ att }}</h3>
            <ul class="mt-1 space-y-1 text-slate-700">
              <li>PERA {{ peso(line.pera) }} = ₱2,000 prorated − (LWOP days × ₱2,000 ÷ 22).</li>
              <li v-if="detail.feed.posted">HR posted the Lates &amp; Undertime deduction: {{ peso(detail.feed.tardiness_amount) }}.</li>
              <li v-else class="text-warning-700">HR has not posted Lates &amp; Undertime for {{ att }} (or none was needed).</li>
              <li v-if="detail.feed.leave_lwop_days > 0">Leave without pay: {{ detail.feed.leave_lwop_days }} day(s) = {{ peso(detail.feed.leave_lwop_amount) }}.</li>
              <li>LWOP days used for the PERA cut: {{ detail.feed.lwop_days }}.</li>
            </ul>
            <table v-if="detail.dtr.length" class="mt-2 w-full text-xs">
              <thead><tr class="text-left text-slate-400"><th class="py-1 font-medium">Date</th><th class="py-1 text-right font-medium">Late (min)</th><th class="py-1 text-right font-medium">Undertime (min)</th></tr></thead>
              <tbody>
                <tr v-for="d in detail.dtr" :key="d.date" class="border-t border-slate-100">
                  <td class="py-1">{{ fmtDate(d.date) }}</td><td class="py-1 text-right tabular-nums">{{ d.late }}</td><td class="py-1 text-right tabular-nums">{{ d.undertime }}</td>
                </tr>
              </tbody>
            </table>
          </section>

          <section>
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Statutory rules</h3>
            <p class="mt-1 text-slate-700">GSIS = 9% of basic · PHIC = 2.5% of basic (₱10,000–₱100,000) · Pag-IBIG = ₱200. BIR and loans are entered by hand.</p>
          </section>

          <section v-if="overrides.length">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Hand-overridden amounts</h3>
            <ul class="mt-1 space-y-2">
              <li v-for="c in overrides" :key="c.code" class="rounded-lg border border-warning-100 bg-warning-50/50 p-2">
                <div class="flex items-center justify-between gap-2">
                  <span class="font-medium text-slate-800">{{ c.label }}</span>
                  <span class="tabular-nums">{{ peso(line.amounts[c.code].amount) }} <span class="text-xs text-slate-400">(computed {{ peso(line.amounts[c.code].auto_value) }})</span></span>
                </div>
                <p v-if="line.amounts[c.code].note" class="mt-0.5 text-xs text-slate-500">“{{ line.amounts[c.code].note }}”</p>
                <AppButton v-if="canEdit" size="sm" variant="secondary" class="mt-1.5" @click="restore(c)">Restore computed amount</AppButton>
              </li>
            </ul>
          </section>

          <section v-if="detail.history.length">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">History</h3>
            <ul class="mt-1 space-y-1 text-xs text-slate-600">
              <li v-for="(h, i) in detail.history" :key="i">
                {{ HISTORY[h.action] ?? h.action }}<span v-if="h.values?.component"> · {{ h.values.component }} {{ h.values.from }} → {{ h.values.to }}</span>
                <span class="text-slate-400"> — {{ h.by }}, {{ fmtDate(h.at) }}</span>
              </li>
            </ul>
          </section>
        </template>
      </div>

      <footer v-if="line && canEdit" class="border-t border-slate-200 px-5 py-3">
        <AppButton variant="danger" size="sm" @click="emit('remove', line)">Remove from this payroll</AppButton>
      </footer>
    </aside>
  </transition>
</template>

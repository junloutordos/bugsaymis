<script setup>
import { reactive, watch } from 'vue'

const props = defineProps({
  report: { type: Object, required: true },
  filters: { type: Object, required: true },
  divisions: { type: Array, default: () => [] },
  errors: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['apply'])

const form = reactive({ ...props.filters })
// Extra filters default to null server-side; selects need '' to match the blank option.
const normalise = () => (props.report.filters || []).forEach((f) => { if (form[f.name] === null || form[f.name] === undefined) form[f.name] = '' })
normalise()
watch(() => props.filters, (f) => { Object.assign(form, f); normalise() })

const INPUT = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const iso = (d) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10)
const PRESETS = [['this-month', 'This month'], ['last-month', 'Last month'], ['this-quarter', 'This quarter'], ['this-year', 'This year']]

function preset(kind) {
  const now = new Date()
  const y = now.getFullYear(), m = now.getMonth()
  let from, to
  if (kind === 'this-month') { from = new Date(y, m, 1); to = new Date(y, m + 1, 0) }
  else if (kind === 'last-month') { from = new Date(y, m - 1, 1); to = new Date(y, m, 0) }
  else if (kind === 'this-quarter') { const q = Math.floor(m / 3) * 3; from = new Date(y, q, 1); to = new Date(y, q + 3, 0) }
  else { from = new Date(y, 0, 1); to = new Date(y, 11, 31) }
  form.date_from = iso(from)
  form.date_to = iso(to)
  emit('apply', { ...form })
}

const firstError = (name) => (props.errors?.[name] || [])[0]
</script>

<template>
  <form class="mb-5 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70" @submit.prevent="emit('apply', { ...form })">
    <div v-if="report.usesDateRange" class="mb-3 flex flex-wrap gap-2">
      <button v-for="p in PRESETS" :key="p[0]" type="button"
        class="rounded-full border border-slate-200 px-3 py-1 text-xs font-medium text-slate-600 hover:border-indigo-300 hover:text-indigo-700" @click="preset(p[0])">{{ p[1] }}</button>
    </div>

    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      <template v-if="report.usesDateRange">
        <label class="block"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">From</span>
          <input v-model="form.date_from" type="date" :class="INPUT" />
          <span v-if="firstError('date_from')" class="text-xs text-red-600">{{ firstError('date_from') }}</span></label>
        <label class="block"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">To</span>
          <input v-model="form.date_to" type="date" :class="INPUT" />
          <span v-if="firstError('date_to')" class="text-xs text-red-600">{{ firstError('date_to') }}</span></label>
      </template>

      <label class="block"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Division</span>
        <select v-model="form.division_id" :class="INPUT">
          <option :value="null">All divisions</option>
          <option v-for="d in divisions" :key="d.id" :value="d.id">{{ d.acronym || d.division_name }} — {{ d.division_name }}</option>
        </select></label>

      <label v-for="f in report.filters" :key="f.name" class="block"><span class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">{{ f.label }}</span>
        <select v-if="f.type === 'select'" v-model="form[f.name]" :class="INPUT">
          <option v-for="o in f.options" :key="o.value" :value="o.value">{{ o.label }}</option>
        </select>
        <input v-else v-model="form[f.name]" type="number" :class="INPUT" />
        <span v-if="firstError(f.name)" class="text-xs text-red-600">{{ firstError(f.name) }}</span></label>
    </div>

    <div class="mt-4 flex justify-end">
      <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">Apply filters</button>
    </div>
  </form>
</template>

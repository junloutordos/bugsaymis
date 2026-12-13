<script setup>
import { computed } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { ArrowLeftIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  period: String, periods: Array, cap: Number, used: Number, percent: Number,
  rows: Array, history: Array, settings: Object, can_manage: Boolean, rates: Object,
})

const peso = (n) => `₱${Number(n).toLocaleString('en-PH', { maximumFractionDigits: 0 })}`
const num = (n) => Number(n).toLocaleString('en-PH')
const monthLabel = (p) => new Date(`${p}-01T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'long' })
const barClass = computed(() => (props.percent >= 100 ? 'bg-red-500' : props.percent >= 80 ? 'bg-amber-500' : 'bg-indigo-600'))
const maxHistory = computed(() => Math.max(1, props.cap, ...props.history.map((h) => h.minutes)))
const totalCost = computed(() => Math.round(props.used * props.rates.usd_per_minute * props.rates.php_per_usd))

const form = useForm({ ...(props.settings || {}) })
const save = () => form.patch(route('meetings.settings.update'), { preserveScroll: true })
const goMonth = (e) => router.get(route('meetings.usage'), { month: e.target.value }, { preserveState: true })

const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
const label = 'text-xs font-semibold text-slate-500 uppercase tracking-wide'
const FIELDS = [
  ['campus_monthly_minutes', 'Campus budget per month (minutes)'],
  ['user_monthly_minutes', 'Per user per month (minutes)'],
  ['per_meeting_max_minutes', 'Per meeting maximum (minutes, up to 240)'],
  ['auto_transcribe_max_minutes', 'Transcribe automatically up to (minutes)'],
  ['pending_purge_days', 'Delete unconfirmed audio after (days)'],
  ['idle_minutes', 'Ask “Still recording?” after silence (minutes)'],
]
</script>

<template>
  <Head title="Meeting usage" />
  <AdminLayout title="Meeting usage">
    <div class="mx-auto max-w-5xl space-y-6">
      <Link :href="route('meetings.index')" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700"><ArrowLeftIcon class="h-4 w-4" /> All meetings</Link>

      <header class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 class="font-heading text-xl sm:text-2xl font-semibold text-[#0b1f4d] night:text-slate-900 text-slate-900 tracking-tight">Usage &amp; limits</h1>
          <p class="mt-1 text-sm text-slate-500">Transcription minutes charged to the campus budget. Costs are estimates (AWS Transcribe ≈ ${{ rates.usd_per_minute }}/min at ₱{{ rates.php_per_usd }}/$).</p>
        </div>
        <select :value="period" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm" aria-label="Month" @change="goMonth">
          <option v-for="p in periods" :key="p" :value="p">{{ monthLabel(p) }}</option>
        </select>
      </header>

      <section class="rounded-xl border border-slate-200 bg-white p-5">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
          <p class="text-sm font-medium text-slate-700">{{ monthLabel(period) }}</p>
          <p class="text-sm text-slate-600"><span class="text-lg font-semibold text-[#0b1f4d] night:text-slate-900">{{ num(used) }}</span> of {{ num(cap) }} minutes · {{ percent }}% · ≈ {{ peso(totalCost) }}</p>
        </div>
        <div class="mt-3 h-2.5 rounded-full bg-slate-100"><div class="h-2.5 rounded-full transition-all" :class="barClass" :style="{ width: Math.min(100, percent) + '%' }" /></div>
      </section>

      <section class="rounded-xl border border-slate-200 bg-white">
        <h2 class="border-b border-slate-100 px-5 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500">By organizer</h2>
        <p v-if="!rows.length" class="px-5 py-8 text-center text-sm text-slate-500">No transcription in this month yet.</p>
        <div v-else class="max-sm:overflow-x-auto"><table v-stack-table class="w-full text-sm">
          <thead><tr class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500"><th class="px-5 py-2">Name</th><th class="px-3 py-2 text-right">Meetings</th><th class="px-3 py-2 text-right">Minutes</th><th class="px-5 py-2 text-right">Est. cost</th></tr></thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="r in rows" :key="r.user_id"><td class="px-5 py-2.5 text-slate-800">{{ r.name }}</td><td class="px-3 py-2.5 text-right text-slate-600">{{ r.meetings }}</td><td class="px-3 py-2.5 text-right text-slate-800">{{ num(r.minutes) }}</td><td class="px-5 py-2.5 text-right text-slate-600">{{ peso(r.cost_php) }}</td></tr>
          </tbody>
        </table></div>
      </section>

      <section class="rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Last 6 months</h2>
        <ul class="mt-3 space-y-2">
          <li v-for="h in history" :key="h.period" class="flex items-center gap-3 text-sm">
            <span class="w-32 shrink-0 text-slate-600">{{ monthLabel(h.period) }}</span>
            <div class="h-2 flex-1 rounded-full bg-slate-100"><div class="h-2 rounded-full bg-indigo-500" :style="{ width: (h.minutes / maxHistory) * 100 + '%' }" /></div>
            <span class="w-20 shrink-0 text-right text-slate-700">{{ num(h.minutes) }} min</span>
          </li>
        </ul>
      </section>

      <form v-if="can_manage" class="space-y-4 rounded-xl border border-slate-200 bg-white p-5" @submit.prevent="save">
        <h2 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Limits</h2>
        <div class="grid gap-4 sm:grid-cols-2">
          <div v-for="[key, text] in FIELDS" :key="key">
            <label :class="label">{{ text }}</label>
            <input v-model.number="form[key]" type="number" min="1" :class="input" />
            <p v-if="form.errors[key]" class="mt-1 text-xs text-red-700">{{ form.errors[key] }}</p>
          </div>
        </div>
        <p class="text-xs text-slate-500">Administrators and budget managers are not blocked by the user and campus limits, but their minutes still count.</p>
        <div class="flex justify-end"><button type="submit" :disabled="form.processing" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">Save limits</button></div>
      </form>
    </div>
  </AdminLayout>
</template>

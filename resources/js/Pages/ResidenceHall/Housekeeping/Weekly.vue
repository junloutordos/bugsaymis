<script setup>
import { ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppModal from '@/Components/AppModal.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { PrinterIcon, ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ hall: String, halls: Array, date: String, items: Object, week: Object, canExport: Boolean })

const hallName = (h) => (h === 'BRH' ? 'Boys Residence Hall' : h === 'GRH' ? 'Girls Residence Hall' : h)
const fmtShort = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
const hall = ref(props.hall)
const date = ref(props.date)
function go(d) { router.get(route('rh.housekeeping.weekly'), { hall: hall.value, date: d ?? date.value }, { replace: true }) }
function shift(days) {
  const d = new Date(props.week.week_start + 'T00:00:00'); d.setDate(d.getDate() + days)
  go(d.toISOString().slice(0, 10))
}
const STATUS = { draft: ['In progress', 'slate'], submitted: ['Submitted', 'amber'], returned: ['Returned', 'red'], conformed: ['Conformed', 'green'] }

const detail = ref(null)
</script>

<template>
  <Head title="Weekly Good Housekeeping Summary" />
  <AdminLayout title="Weekly Good Housekeeping Summary">
    <AppPageHeader title="Weekly Summary" :subtitle="`${hallName(hall)} · Monday to Friday, like form PSHS-00-F-RHU-05`"
      :breadcrumb="[{ label: 'Residence Hall', href: route('rh.dashboard') }, { label: 'Good Housekeeping Checklist', href: route('rh.housekeeping.index') }, { label: 'Weekly summary' }]">
      <template #actions>
        <a v-if="canExport" :href="route('rh.housekeeping.pdf', { hall, date })" target="_blank"
          class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50"><PrinterIcon class="h-4 w-4" /> Print form (PDF)</a>
      </template>
    </AppPageHeader>

    <div class="mb-4 flex flex-wrap items-center gap-3">
      <div v-if="halls.length > 1">
        <select v-model="hall" @change="go()" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
          <option v-for="h in halls" :key="h" :value="h">{{ hallName(h) }}</option>
        </select>
      </div>
      <div class="flex items-center gap-1">
        <button type="button" class="rounded-lg border border-slate-200 bg-white p-2 hover:bg-slate-50" @click="shift(-7)" aria-label="Previous week"><ChevronLeftIcon class="h-4 w-4" /></button>
        <span class="px-2 text-sm font-medium text-slate-700">Week of {{ fmtShort(week.week_start) }}</span>
        <button type="button" class="rounded-lg border border-slate-200 bg-white p-2 hover:bg-slate-50" @click="shift(7)" aria-label="Next week"><ChevronRightIcon class="h-4 w-4" /></button>
      </div>
      <input v-model="date" type="date" @change="go()" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
    </div>

    <EmptyState v-if="!week.rooms.length" title="No rooms in this hall" />

    <div v-else class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
      <table class="min-w-full text-sm">
        <thead>
          <tr class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
            <th class="px-3 py-2.5">Room</th>
            <th v-for="d in week.days" :key="d.date" class="px-3 py-2.5">
              {{ d.label }} <span class="font-normal normal-case text-slate-400">{{ fmtShort(d.date) }}</span>
              <div v-if="d.status" class="mt-1 normal-case"><AppBadge :color="STATUS[d.status][1]">{{ STATUS[d.status][0] }}</AppBadge></div>
            </th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="r in week.rooms" :key="r.id" class="hover:bg-indigo-50/30">
            <td class="px-3 py-2 font-semibold text-slate-900">Room {{ r.room_number }}</td>
            <td v-for="(c, i) in r.days" :key="i" class="px-3 py-2">
              <button v-if="c" type="button" class="text-left" @click="detail = { room: r, i, c }">
                <span class="block text-slate-800">{{ c.total }} <span class="text-xs text-slate-400">total</span></span>
                <span class="block text-xs font-semibold" :class="c.passed ? 'text-emerald-600' : 'text-amber-600'">{{ c.average.toFixed(2) }} · {{ c.passed ? 'Passed' : 'Needs improvement' }}</span>
              </button>
              <span v-else class="text-slate-300">—</span>
            </td>
          </tr>
        </tbody>
        <tfoot>
          <tr class="bg-slate-50 text-xs text-slate-500">
            <td class="px-3 py-2 font-semibold">Conforme by</td>
            <td v-for="d in week.days" :key="d.date" class="px-3 py-2">{{ d.conformed_by ?? '' }}<div v-if="d.conformed_at" class="text-slate-400">{{ d.conformed_at }}</div></td>
          </tr>
        </tfoot>
      </table>
    </div>

    <AppModal :show="!!detail" :title="detail ? `Room ${detail.room.room_number} · ${week.days[detail.i].label}` : ''" :subtitle="detail ? fmtShort(week.days[detail.i].date) : ''" size="lg" @close="detail = null">
      <div v-if="detail">
        <div v-for="(text, n) in items" :key="n" class="flex items-start justify-between gap-3 py-1 text-sm">
          <span class="text-slate-700"><b class="text-slate-400">{{ n }}.</b> {{ text }}</span>
          <span class="shrink-0 rounded px-1.5 py-0.5 text-xs font-semibold" :class="detail.c.scores['item_' + n] >= 3 ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'">{{ detail.c.scores['item_' + n] }}</span>
        </div>
        <p class="mt-3 border-t border-slate-100 pt-3 text-sm text-slate-700">Total <b>{{ detail.c.total }}</b> · Average <b>{{ detail.c.average.toFixed(2) }}</b> · {{ detail.c.passed ? 'Passed' : 'Needs improvement' }}</p>
      </div>
    </AppModal>
  </AdminLayout>
</template>

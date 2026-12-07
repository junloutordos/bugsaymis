<template>
  <Head title="Leave Days With Punches" />
  <AdminLayout title="Leave Days With Punches">
    <div class="space-y-6">

      <AppPageHeader
        title="Leave Days With Punches"
        subtitle="Approved leave dates on which the employee has DTR punches. Nothing is cancelled until you decide."
      >
        <template #actions>
          <AppButton as="link" variant="secondary" :href="route('hr.leave.index')">Back to Leave Applications</AppButton>
        </template>
      </AppPageHeader>

      <div v-if="flash.success" class="bg-success-50 border border-success-100 text-success-700 rounded-lg px-4 py-3 text-sm">{{ flash.success }}</div>
      <div v-if="flash.warning" class="bg-amber-50 border border-amber-200 text-amber-700 rounded-lg px-4 py-3 text-sm">{{ flash.warning }}</div>
      <div v-if="flash.error" class="bg-red-50 border border-red-200 text-red-700 rounded-lg px-4 py-3 text-sm">{{ flash.error }}</div>

      <EmptyState v-if="!groups.length" title="Nothing to review" subtitle="No approved leave day has DTR punches right now. This list refreshes every morning." />

      <div v-for="g in groups" :key="g.leave_id" class="rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-start justify-between gap-2 border-b border-slate-100 px-4 py-3 sm:px-5">
          <div class="min-w-0">
            <p class="font-semibold text-slate-800 break-words">{{ g.employee }}</p>
            <p class="text-sm text-slate-500">
              {{ g.leave_type }} ·
              <Link :href="route('hr.leave.show', g.leave_id)" class="text-indigo-600 hover:text-indigo-800">{{ g.control_no }}</Link>
            </p>
          </div>
          <p class="text-xs text-slate-500">
            Leave covers {{ g.leave_dates.length }} date{{ g.leave_dates.length === 1 ? '' : 's' }} · {{ g.days_deducted }} day(s) deducted
          </p>
        </div>

        <ul class="divide-y divide-slate-100">
          <li v-for="r in g.rows" :key="r.id" class="flex items-start gap-3 px-4 py-3 sm:px-5">
            <input
              type="checkbox" :id="'c' + r.id" :value="r.id" v-model="selected[g.leave_id]"
              :disabled="r.locked" class="mt-1 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 disabled:opacity-40"
            />
            <label :for="'c' + r.id" class="min-w-0 flex-1">
              <span class="block text-sm font-medium text-slate-800">{{ fmtDate(r.date) }}</span>
              <span class="block text-xs text-slate-500">{{ punchText(r.punches) }}</span>
              <span v-if="r.locked" class="mt-1 inline-block"><AppBadge color="amber">DTR day locked. Unlock it first.</AppBadge></span>
            </label>
          </li>
        </ul>

        <div class="space-y-3 border-t border-slate-100 px-4 py-3 sm:px-5">
          <p v-if="g.blocked_reason" class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-700">
            {{ g.blocked_reason }} Open the leave application to cancel it as a whole.
          </p>
          <p v-else-if="g.whole" class="text-xs text-slate-500">
            Every remaining leave date has punches, so cancelling them cancels the whole application and returns all {{ g.days_deducted }} deducted day(s).
          </p>

          <input
            v-model="remarks[g.leave_id]" type="text" maxlength="500" placeholder="Remarks (optional)"
            class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
          />

          <div class="flex flex-col gap-2 sm:flex-row sm:justify-end">
            <AppButton variant="secondary" :disabled="!picked(g).length || busy" @click="dismiss(g)">Leave stands</AppButton>
            <AppButton variant="danger" :disabled="!picked(g).length || busy || !!g.blocked_reason" :loading="busy" @click="cancel(g)">
              Cancel selected dates
            </AppButton>
          </div>
        </div>
      </div>

      <div v-if="recent.length" class="rounded-xl border border-slate-200 bg-white shadow-sm">
        <p class="border-b border-slate-100 px-4 py-3 text-xs font-semibold uppercase tracking-wide text-slate-500 sm:px-5">Recently decided</p>
        <ul class="divide-y divide-slate-100">
          <li v-for="c in recent" :key="c.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 text-sm sm:px-5">
            <span class="min-w-0 text-slate-700">{{ c.employee }} · {{ c.control_no }} · {{ fmtDate(c.date) }}</span>
            <span class="flex items-center gap-2 text-xs text-slate-500">
              <AppBadge :color="c.status === 'cancelled' ? 'red' : 'slate'">{{ c.status === 'cancelled' ? 'Date cancelled' : 'Leave stands' }}</AppBadge>
              {{ c.by }}
            </span>
          </li>
        </ul>
      </div>
    </div>
  </AdminLayout>
</template>

<script setup>
import { reactive, ref, computed } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'

const props = defineProps({
  groups: { type: Array, default: () => [] },
  recent: { type: Array, default: () => [] },
})

const page = usePage()
const flash = computed(() => page.props.flash || {})

const selected = reactive({})
const remarks = reactive({})
const busy = ref(false)

const picked = (g) => selected[g.leave_id] || []

const fmtDate = (d) => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short', year: 'numeric', month: 'long', day: 'numeric' })

const SLOT_LABELS = { time_in_am: 'AM in', time_out_am: 'AM out', time_in_pm: 'PM in', time_out_pm: 'PM out' }
const fmtTime = (t) => {
  const [h, m] = t.split(':').map(Number)
  return `${((h + 11) % 12) + 1}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`
}
const punchText = (p) => Object.entries(SLOT_LABELS).filter(([k]) => p[k]).map(([k, l]) => `${l} ${fmtTime(p[k])}`).join(' · ')

function send(routeName, g) {
  busy.value = true
  router.post(route(routeName), { ids: picked(g), remarks: remarks[g.leave_id] || null }, {
    preserveScroll: true,
    onSuccess: () => { selected[g.leave_id] = [] },
    onFinish: () => { busy.value = false },
  })
}

const cancel = (g) => send('hr.leave.punch-conflicts.cancel', g)
const dismiss = (g) => send('hr.leave.punch-conflicts.dismiss', g)
</script>

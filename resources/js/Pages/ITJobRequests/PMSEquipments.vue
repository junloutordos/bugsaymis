<script setup>
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import { ArrowDownTrayIcon, ArrowLeftIcon, ArrowUturnLeftIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import EmptyState from '@/Components/EmptyState.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import TrackerTable from '@/Components/PMS/TrackerTable.vue'
import TrackerCards from '@/Components/PMS/TrackerCards.vue'
import MarkModal from '@/Components/PMS/MarkModal.vue'
import RemoveModal from '@/Components/PMS/RemoveModal.vue'
import ItemModal from '@/Components/PMS/ItemModal.vue'
import PrintSheet from '@/Components/PMS/PrintSheet.vue'
import { equipmentChecklist } from '@/Composables/pmsChecklists.js'
import { REASONS, formatDate, itemState, markFor, monthIndex, periodSummary, scheduledMonths } from '@/Composables/pmsSheet.js'

const props = defineProps({
  pms: Object,
  equipments: Array,
  rooms: { type: Array, default: () => [] },
  can_manage: Boolean,
  prepared_by: Object,
  noted_by: Object,
  approval_status: String,
  declined_reason: String,
})

const page = usePage()
const dates = computed(() => props.pms.schedule_dates ?? [])
const scheduled = computed(() => scheduledMonths(dates.value))
// Open on the first scheduled date that still needs work.
const period = ref((dates.value.find((d) => d.status !== 'done') ?? dates.value.at(-1))?.schedule_date ?? null)
const periodMonth = computed(() => (period.value ? monthIndex(period.value) : null))

const active = computed(() => props.equipments.filter((e) => !e.removed))
const removed = computed(() => props.equipments.filter((e) => e.removed))
const summary = computed(() => periodSummary(props.equipments, period.value))
const progress = computed(() => (summary.value.total ? Math.round(((summary.value.done + summary.value.notAttended) / summary.value.total) * 100) : 0))

// ── Filters ────────────────────────────────────────────────────────────────
const search = ref('')
const category = ref('')
const state = ref('')
const categories = computed(() => [...new Set(active.value.map((e) => e.category).filter(Boolean))].sort())
const items = computed(() => {
  const q = search.value.trim().toLowerCase()
  return active.value.filter((e) =>
    (!q || [e.description, e.serial_no, e.property_no, e.room, e.owner].some((v) => v?.toLowerCase().includes(q)))
    && (!category.value || e.category === category.value)
    && (!state.value || (state.value === 'moved' ? e.moved : itemState(e, period.value) === state.value)))
})

const stats = computed(() => [
  { key: '', label: 'On this schedule', value: summary.value.total, tone: 'text-slate-900' },
  { key: 'done', label: 'Done', value: summary.value.done, tone: 'text-indigo-700' },
  { key: 'not_attended', label: 'Not attended', value: summary.value.notAttended, tone: 'text-danger-700' },
  { key: 'pending', label: 'Still pending', value: summary.value.pending, tone: 'text-warning-700' },
])

// ── Selection and dialogs ──────────────────────────────────────────────────
const selected = ref(new Set())
const selectedItems = computed(() => active.value.filter((e) => selected.value.has(e.id)))
const toggle = (id) => {
  const next = new Set(selected.value)
  next.has(id) ? next.delete(id) : next.add(id)
  selected.value = next
}
const toggleAll = (on) => { selected.value = new Set(on ? items.value.map((e) => e.id) : []) }

const marking = ref({ show: false, items: [], date: null, outcome: 'done' })
const removing = ref({ show: false, items: [] })
const openId = ref(null)
const opened = computed(() => props.equipments.find((e) => e.id === openId.value) ?? null)

const openMark = (list, date, outcome = 'done') => { marking.value = { show: true, items: list, date, outcome } }
// A cell opens on what is already recorded there.
const openCell = (eq, date) => openMark([eq], date, markFor(eq, monthIndex(date))?.outcome ?? 'done')
const openRemove = (list) => { openId.value = null; removing.value = { show: true, items: list } }
const closeMark = () => { marking.value = { ...marking.value, show: false } }
const closeRemove = () => { removing.value = { ...removing.value, show: false } }
const afterSave = () => { closeMark(); closeRemove(); selected.value = new Set() }

const restore = (item) => router.post(route('ict-pms.equipment.restore', props.pms.id), { equipment_ids: [item.id] }, {
  preserveScroll: true,
  preserveState: true,
  onSuccess: () => { openId.value = null },
})

// ── Official form ──────────────────────────────────────────────────────────
const view = ref('tracker')
const printArea = ref(null)
const sheetProps = computed(() => ({
  pms: props.pms,
  equipments: props.equipments,
  scheduled: scheduled.value,
  prepared_by: props.prepared_by,
  noted_by: props.noted_by,
  approval_status: props.approval_status,
  declined_reason: props.declined_reason,
}))

const exporting = ref(false)
async function exportPDF() {
  // The tab is opened on the click itself so the popup blocker allows it.
  const tab = window.open('', '_blank')
  exporting.value = true
  // Tailwind makes images block-level, which makes html2canvas draw text low, onto the grid lines.
  // It measures text in the live page, so the override has to be there while it renders.
  const fix = document.head.appendChild(Object.assign(document.createElement('style'), { textContent: 'img { display: inline-block; }' }))
  try {
    const { default: html2pdf } = await import('html2pdf.js')
    const blob = await html2pdf().set({
      margin: 0.5,
      filename: `PMS_${props.pms.office_area}_${props.pms.school_year}.pdf`,
      image: { type: 'jpeg', quality: 0.98 },
      // Never cut a row or the signature block across two pages.
      pagebreak: { mode: ['css', 'legacy'], avoid: ['tr', '.avoid-break'] },
      html2canvas: { scale: 2, backgroundColor: null },
      jsPDF: { unit: 'in', format: 'a4', orientation: 'landscape' },
    }).from(printArea.value).outputPdf('blob')
    const url = URL.createObjectURL(new Blob([blob], { type: 'application/pdf' }))
    if (tab) tab.location.href = url
    else window.location.href = url
  } catch (e) {
    tab?.close()
    throw e
  } finally {
    fix.remove()
    exporting.value = false
  }
}
</script>

<template>
  <Head title="Preventive Maintenance Schedule" />
  <AdminLayout title="Preventive Maintenance Schedule">
    <Link :href="route('ict-pms.index')" class="mb-2 inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-indigo-700">
      <ArrowLeftIcon class="h-3.5 w-3.5" /> All schedules
    </Link>
    <AppPageHeader :title="pms.office_area || pms.title" :subtitle="`SY ${pms.school_year} · ${pms.frequency} maintenance`">
      <template #actions>
        <div class="flex rounded-lg bg-slate-100 p-1" role="tablist" aria-label="View">
          <button v-for="t in [['tracker', 'Tracker'], ['form', 'Official form']]" :key="t[0]" type="button" role="tab" :aria-selected="view === t[0]"
            class="rounded-md px-3 py-1.5 text-xs font-medium" :class="view === t[0] ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500'"
            @click="view = t[0]">{{ t[1] }}</button>
        </div>
        <AppButton variant="secondary" :loading="exporting" @click="exportPDF">
          <ArrowDownTrayIcon class="w-4 h-4" /> Export PDF
        </AppButton>
      </template>
    </AppPageHeader>

    <FlashMessage :success="page.props.flash?.success" :error="page.props.flash?.error" />

    <template v-if="view === 'tracker'">
      <!-- Scheduled dates -->
      <div v-if="dates.length" class="mb-3 flex gap-2 overflow-x-auto pb-1">
        <button v-for="d in dates" :key="d.schedule_date" type="button" :aria-pressed="period === d.schedule_date" @click="period = d.schedule_date"
          class="shrink-0 rounded-full border px-3.5 py-1.5 text-xs font-medium"
          :class="period === d.schedule_date ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-600 hover:border-indigo-300'">
          {{ formatDate(d.schedule_date) }}<span v-if="d.status === 'done'"> · complete</span>
        </button>
      </div>

      <!-- Summary for the chosen date; each card filters the list -->
      <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 mb-4">
        <button v-for="s in stats" :key="s.label" type="button" :aria-pressed="state === s.key" @click="state = s.key"
          class="rounded-xl bg-white p-4 text-left shadow-sm ring-1 transition"
          :class="state === s.key ? 'ring-2 ring-indigo-500' : 'ring-slate-200/70 hover:ring-indigo-300'">
          <p class="text-xs font-medium text-slate-500">{{ s.label }}</p>
          <p class="mt-1 text-2xl font-semibold tabular-nums" :class="s.tone">{{ s.value }}</p>
        </button>
      </div>
      <div class="mb-4 flex items-center gap-3">
        <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-slate-200" role="progressbar" :aria-valuenow="progress" aria-valuemin="0" aria-valuemax="100" aria-label="Recorded for this date">
          <div class="h-full rounded-full bg-indigo-600 transition-all" :style="{ width: `${progress}%` }" />
        </div>
        <p class="text-xs tabular-nums text-slate-500">{{ progress }}% recorded</p>
      </div>

      <AppCard padding="none">
        <div class="grid gap-2 border-b border-slate-100 p-3 sm:grid-cols-[1fr_14rem_14rem]">
          <div class="relative">
            <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
            <AppInput v-model="search" placeholder="Search equipment, serial, room, owner…" class="pl-9" aria-label="Search equipment" />
          </div>
          <AppSelect v-model="category" placeholder="All categories" aria-label="Category">
            <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
          </AppSelect>
          <AppSelect v-model="state" placeholder="All items" aria-label="Show">
            <option value="pending">Still pending</option>
            <option value="done">Done</option>
            <option value="not_attended">Not attended</option>
            <option value="moved">Moved to another room</option>
          </AppSelect>
        </div>

        <!-- Bulk actions -->
        <div v-if="selectedItems.length" class="flex flex-wrap items-center gap-2 border-b border-indigo-100 bg-indigo-50 px-4 py-2.5">
          <p class="mr-auto text-sm font-medium text-indigo-800">{{ selectedItems.length }} selected</p>
          <AppButton size="sm" :disabled="!period" @click="openMark(selectedItems, period, 'done')">Mark done</AppButton>
          <AppButton size="sm" variant="secondary" :disabled="!period" @click="openMark(selectedItems, period, 'not_attended')">Not attended</AppButton>
          <AppButton size="sm" variant="secondary" @click="openRemove(selectedItems)">Remove</AppButton>
          <AppButton size="sm" variant="ghost" @click="selected = new Set()">Clear</AppButton>
        </div>

        <EmptyState v-if="!items.length" :title="active.length ? 'No equipment matches these filters.' : 'No equipment on this schedule.'" />
        <template v-else>
          <div class="hidden sm:block">
            <TrackerTable :items="items" :scheduled="scheduled" :period="period" :period-month="periodMonth" :selected="selected" :can-manage="can_manage"
              @toggle="toggle" @toggle-all="toggleAll" @mark="openCell" @open="openId = $event.id" />
          </div>
          <div class="sm:hidden">
            <TrackerCards :items="items" :scheduled="scheduled" :selected="selected" :can-manage="can_manage"
              @toggle="toggle" @mark="openCell" @open="openId = $event.id" />
          </div>
        </template>

        <div class="flex flex-wrap gap-x-5 gap-y-1 border-t border-slate-100 px-4 py-2.5 text-xs text-slate-500">
          <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 rounded border border-dashed border-slate-400" /> Scheduled</span>
          <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 rounded bg-indigo-600" /> Done</span>
          <span class="inline-flex items-center gap-1.5"><span class="h-3 w-3 rounded bg-danger-50 ring-1 ring-danger-500/40" /> Not attended</span>
        </div>
      </AppCard>

      <AppCard v-if="removed.length" padding="none" class="mt-4" title="Removed from this schedule" :subtitle="`${removed.length} kept on record`">
        <ul class="divide-y divide-slate-100">
          <li v-for="eq in removed" :key="eq.id" class="flex flex-wrap items-center gap-3 px-5 py-3">
            <button type="button" class="min-w-0 flex-1 text-left" @click="openId = eq.id">
              <p class="text-sm font-medium text-slate-700 break-words">{{ eq.description }}</p>
              <p class="text-xs text-slate-500">
                {{ REASONS[eq.removed.reason] ?? eq.removed.reason }} · {{ formatDate(eq.removed.at) }}<template v-if="eq.removed.by"> · {{ eq.removed.by }}</template>
              </p>
            </button>
            <AppButton v-if="can_manage" size="sm" variant="secondary" @click="restore(eq)">
              <ArrowUturnLeftIcon class="h-3.5 w-3.5" /> Restore
            </AppButton>
          </li>
        </ul>
      </AppCard>
    </template>

    <AppCard v-else>
      <div class="overflow-x-auto">
        <div class="min-w-[960px]"><PrintSheet v-bind="sheetProps" /></div>
      </div>
    </AppCard>

    <!-- Off-screen copy at a fixed width, so the PDF is the same from a phone or a desktop -->
    <div class="fixed left-[-12000px] top-0 w-[1040px]" aria-hidden="true">
      <div ref="printArea"><PrintSheet v-bind="sheetProps" /></div>
    </div>

    <MarkModal :show="marking.show" :pms-id="pms.id" :items="marking.items" :date="marking.date" :outcome="marking.outcome"
      :checklists="equipmentChecklist" :rooms="rooms" @close="closeMark" @saved="afterSave" />
    <RemoveModal :show="removing.show" :pms-id="pms.id" :items="removing.items" :rooms="rooms" @close="closeRemove" @saved="afterSave" />
    <ItemModal :item="opened" :can-manage="can_manage" @close="openId = null" @remove="openRemove([$event])" @restore="restore" />
  </AdminLayout>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import { ArrowUturnLeftIcon, MagnifyingGlassIcon, ArchiveBoxIcon } from '@heroicons/vue/24/outline'
import AppTable from '@/Components/AppTable.vue'
import AppButton from '@/Components/AppButton.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { formatDate, formatDateTime } from './slipUi'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({
  closures: { type: Array, required: true },
  showSection: { type: Boolean, default: false },
})
const emit = defineEmits(['reopen'])

const PER_PAGE = ref(15)
const search = ref('')
const page = ref(1)

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q) return props.closures
  return props.closures.filter((c) => c.student_name.toLowerCase().includes(q)
    || c.infraction_type_label.toLowerCase().includes(q)
    || c.reason_label.toLowerCase().includes(q)
    || (c.closed_by ?? '').toLowerCase().includes(q))
})
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE.value)))
const rows = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE.value, page.value * PER_PAGE.value))
watch(search, () => { page.value = 1 })
watch(totalPages, (n) => { if (page.value > n) page.value = n })

const TH = 'px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider'
</script>

<template>
  <div>
    <div class="relative mb-4 w-full sm:max-w-xs">
      <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
      <input v-model="search" type="search" placeholder="Search student, reason or who closed…" class="app-input pl-9" />
    </div>

    <AppTable :is-empty="!rows.length" :skeleton-cols="5" card>
      <template #head>
        <tr>
          <th :class="TH">Student</th>
          <th :class="TH">Date</th>
          <th :class="TH">Marked as</th>
          <th :class="TH">Why no slip</th>
          <th :class="TH">Closed by</th>
          <th :class="TH + ' text-right'">Action</th>
        </tr>
      </template>
      <tr v-for="c in rows" :key="c.id" class="transition-colors hover:bg-slate-50/70">
        <td class="px-4 py-3">
          <p class="text-sm font-medium text-slate-800">{{ c.student_name }}</p>
          <p v-if="showSection && c.section_label" class="text-xs text-slate-400">Grade {{ c.section_label }}</p>
        </td>
        <td class="px-4 py-3">
          <p class="whitespace-nowrap text-sm text-slate-700">{{ formatDate(c.infraction_date) }}</p>
          <p class="text-xs text-slate-400">{{ c.infraction_type_label }}</p>
        </td>
        <td class="px-4 py-3">
          <span
            class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold capitalize ring-1 ring-inset"
            :class="c.excused_status === 'excused' ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : 'bg-red-50 text-red-700 ring-red-600/15'"
          >{{ c.excused_status }}</span>
        </td>
        <td class="px-4 py-3">
          <p class="text-sm text-slate-700">{{ c.reason_label }}</p>
          <p v-if="c.remarks" class="text-xs text-slate-400">{{ c.remarks }}</p>
        </td>
        <td class="px-4 py-3">
          <p class="text-sm text-slate-700">{{ c.closed_by ?? '—' }}</p>
          <p class="text-xs text-slate-400">{{ formatDateTime(c.closed_at) }}</p>
        </td>
        <td class="px-4 py-3 text-right">
          <AppActionCell>
            <AppIconButton intent="restore" label="Reopen" @click="emit('reopen', c)" />
          </AppActionCell>
        </td>
      </tr>
      <template #empty>
        <EmptyState :icon="ArchiveBoxIcon" title="Nothing closed here" subtitle="Items you close without a slip, for example those issued manually on paper, are listed here." />
      </template>
      <template #footer>
        <PaginationControl :current-page="page" :total-pages="totalPages" :total="filtered.length" @prev="page--" @next="page++" @page="page = $event" :per-page="PER_PAGE" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; page = 1" />
      </template>
    </AppTable>
  </div>
</template>

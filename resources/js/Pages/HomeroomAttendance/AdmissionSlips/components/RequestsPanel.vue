<script setup>
import { ref, computed, watch } from 'vue'
import { InboxArrowDownIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'
import AppTable from '@/Components/AppTable.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import AppButton from '@/Components/AppButton.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { formatDate } from './slipUi'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({
  requests: { type: Array, required: true },
  showSection: { type: Boolean, default: false },
})
const emit = defineEmits(['review', 'document'])

const PER_PAGE = ref(15)
const search = ref('')
const page = ref(1)

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q) return props.requests
  return props.requests.filter((r) => r.student_name.toLowerCase().includes(q)
    || (r.section_label ?? '').toLowerCase().includes(q)
    || (r.reason ?? '').toLowerCase().includes(q)
    || (r.attachment_type_label ?? '').toLowerCase().includes(q)
    || r.items.some((i) => i.label.toLowerCase().includes(q)))
})
const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE.value)))
const rows = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE.value, page.value * PER_PAGE.value))
watch(search, () => { page.value = 1 })
watch(totalPages, (n) => { if (page.value > n) page.value = n })

const TH = 'px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider'
</script>

<template>
  <div>
  <div v-if="requests.length" class="relative mb-4 w-full sm:max-w-xs">
    <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
    <input v-model="search" type="search" placeholder="Search student, section or reason…" class="app-input pl-9" />
  </div>
  <AppTable :is-empty="!rows.length" :skeleton-cols="5" card>
    <template #head>
      <tr>
        <th :class="TH">Student</th>
        <th :class="TH">Items</th>
        <th :class="TH">Reason</th>
        <th :class="TH">Attachment</th>
        <th :class="TH + ' text-right'">Action</th>
      </tr>
    </template>
    <tr v-for="req in rows" :key="req.id" class="transition-colors hover:bg-slate-50/70">
      <td class="px-4 py-3">
        <p class="text-sm font-medium text-slate-800">{{ req.student_name }}</p>
        <p v-if="showSection && req.section_label" class="text-xs text-slate-400">Grade {{ req.section_label }}</p>
        <p v-if="req.created_at" class="text-xs text-slate-400">Sent {{ formatDate(req.created_at) }}</p>
      </td>
      <td class="px-4 py-3 text-xs text-slate-600">
        <div v-for="(it, i) in req.items" :key="i">{{ formatDate(it.date) }} · {{ it.label }}</div>
      </td>
      <td class="max-w-xs px-4 py-3 text-sm text-slate-600">{{ req.reason }}</td>
      <td class="px-4 py-3 text-xs">
        <button v-if="req.document_url" type="button" class="text-indigo-600 hover:underline" @click="emit('document', req)">{{ req.attachment_type_label ?? 'View file' }}</button>
        <span v-else class="text-slate-400">—</span>
      </td>
      <td class="px-4 py-3 text-right">
        <AppActionCell>
          <AppIconButton intent="review" @click="emit('review', req)" />
        </AppActionCell>
      </td>
    </tr>
    <template #empty>
      <EmptyState v-if="requests.length" :icon="MagnifyingGlassIcon" title="No matches" subtitle="Try a different search." />
      <EmptyState v-else :icon="InboxArrowDownIcon" title="No student requests" subtitle="Requests students send from AtlasGo or the Student Portal appear here." />
    </template>
    <template #footer>
      <PaginationControl v-if="filtered.length" :current-page="page" :total-pages="totalPages" :total="filtered.length" @prev="page--" @next="page++" @page="page = $event" :per-page="PER_PAGE" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; page = 1" />
    </template>
  </AppTable>
  </div>
</template>

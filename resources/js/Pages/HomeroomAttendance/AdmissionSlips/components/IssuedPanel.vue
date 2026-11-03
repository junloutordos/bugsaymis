<script setup>
import { ref, computed, watch } from 'vue'
import { PrinterIcon, PaperClipIcon, MagnifyingGlassIcon, ClipboardDocumentCheckIcon } from '@heroicons/vue/24/outline'
import AppTable from '@/Components/AppTable.vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import TypeBadge from './TypeBadge.vue'
import { formatDate, formatDateTime } from './slipUi'

const props = defineProps({
  slips: { type: Array, required: true },
  showSection: { type: Boolean, default: false },
})
const emit = defineEmits(['sign', 'print', 'document', 'edit', 'void'])

const SIGNATURE = {
  signed: { label: 'Registrar signed', cls: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' },
  awaiting: { label: 'Awaiting signature', cls: 'bg-amber-50 text-amber-700 ring-amber-600/20' },
  legacy: { label: 'Not set up for signing', cls: 'bg-slate-100 text-slate-500 ring-slate-500/15' },
}

const PER_PAGE = ref(15)
const search = ref('')
const page = ref(1)

const filtered = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q) return props.slips
  return props.slips.filter((s) => s.student_name.toLowerCase().includes(q) || s.infraction_type_label.toLowerCase().includes(q))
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
      <input v-model="search" type="search" placeholder="Search student or type…" class="app-input pl-9" />
    </div>

    <AppTable :is-empty="!rows.length" :skeleton-cols="6" card>
      <template #head>
        <tr>
          <th :class="TH">Student</th>
          <th :class="TH">Date</th>
          <th :class="TH">Determination</th>
          <th :class="TH">Signature</th>
          <th :class="TH">Attachment</th>
          <th :class="TH + ' text-right'">Actions</th>
        </tr>
      </template>
      <tr v-for="slip in rows" :key="slip.id" class="transition-colors hover:bg-slate-50/70">
        <td class="px-4 py-3">
          <p class="text-sm font-medium text-slate-800">{{ slip.student_name }}</p>
          <p v-if="showSection && slip.section_label" class="text-xs text-slate-400">Grade {{ slip.section_label }}</p>
        </td>
        <td class="px-4 py-3">
          <p class="whitespace-nowrap text-sm text-slate-700">{{ formatDate(slip.infraction_date) }}</p>
          <div class="mt-1"><TypeBadge :type="slip.infraction_type" :label="slip.infraction_type_label" /></div>
        </td>
        <td class="px-4 py-3">
          <span
            class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold capitalize ring-1 ring-inset"
            :class="slip.excused_status === 'excused' ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : 'bg-red-50 text-red-700 ring-red-600/15'"
          >{{ slip.excused_status }}</span>
          <p v-if="slip.unexcused_reason_label" class="mt-0.5 text-xs text-slate-400">{{ slip.unexcused_reason_label }}</p>
          <span
            v-if="slip.corrected_at"
            class="mt-1 inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-700 ring-1 ring-inset ring-amber-600/20"
            :title="`Corrected ${formatDateTime(slip.corrected_at)}${slip.corrected_by ? ' by ' + slip.corrected_by : ''}`"
          >Corrected {{ formatDateTime(slip.corrected_at) }}</span>
        </td>
        <td class="px-4 py-3">
          <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset" :class="SIGNATURE[slip.registrar_signature].cls">{{ SIGNATURE[slip.registrar_signature].label }}</span>
          <div v-if="slip.signer_count" class="mt-1.5 flex items-center gap-2" :title="`${slip.signed_count} of ${slip.signer_count} signers have signed`">
            <span class="h-1.5 w-20 overflow-hidden rounded-full bg-slate-100">
              <span
                class="block h-full rounded-full transition-all"
                :class="slip.signed_count === slip.signer_count ? 'bg-emerald-500' : 'bg-amber-400'"
                :style="{ width: (slip.signed_count / slip.signer_count) * 100 + '%' }"
              ></span>
            </span>
            <span class="text-[11px] tabular-nums text-slate-500">{{ slip.signed_count }}/{{ slip.signer_count }} signed</span>
          </div>
          <p v-if="slip.issued_at" class="mt-1 text-xs text-slate-400">Issued {{ formatDateTime(slip.issued_at) }}</p>
        </td>
        <td class="px-4 py-3 text-xs text-slate-500">{{ slip.attachment_type_label ?? '—' }}</td>
        <td class="px-4 py-3 text-right">
          <div class="flex items-center justify-end gap-1.5">
            <AppButton v-if="slip.can_sign" size="sm" @click="emit('sign', slip)">Sign</AppButton>
            <AppIconButton intent="print" @click="emit('print', slip)" />
            <AppIconButton intent="view" v-if="slip.document_url" label="View document" @click="emit('document', slip)" />
            <AppIconButton intent="edit" label="Correct slip" @click="emit('edit', slip)" />
            <AppIconButton intent="cancel" label="Void slip" @click="emit('void', slip)" />
          </div>
        </td>
      </tr>
      <template #empty>
        <EmptyState :icon="ClipboardDocumentCheckIcon" title="No slips issued here yet" subtitle="Slips you issue for this quarter and section show up here." />
      </template>
      <template #footer>
        <PaginationControl :current-page="page" :total-pages="totalPages" :total="filtered.length" @prev="page--" @next="page++" @page="page = $event" :per-page="PER_PAGE" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; page = 1" />
      </template>
    </AppTable>
  </div>
</template>

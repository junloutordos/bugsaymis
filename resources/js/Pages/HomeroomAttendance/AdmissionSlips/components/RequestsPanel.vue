<script setup>
import { InboxArrowDownIcon } from '@heroicons/vue/24/outline'
import AppTable from '@/Components/AppTable.vue'
import AppButton from '@/Components/AppButton.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { formatDate } from './slipUi'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

defineProps({
  requests: { type: Array, required: true },
  showSection: { type: Boolean, default: false },
})
const emit = defineEmits(['review', 'document'])

const TH = 'px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider'
</script>

<template>
  <AppTable :is-empty="!requests.length" :skeleton-cols="5" card>
    <template #head>
      <tr>
        <th :class="TH">Student</th>
        <th :class="TH">Items</th>
        <th :class="TH">Reason</th>
        <th :class="TH">Attachment</th>
        <th :class="TH + ' text-right'">Action</th>
      </tr>
    </template>
    <tr v-for="req in requests" :key="req.id" class="transition-colors hover:bg-slate-50/70">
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
      <EmptyState :icon="InboxArrowDownIcon" title="No student requests" subtitle="Requests students send from AtlasGo or the Student Portal appear here." />
    </template>
  </AppTable>
</template>

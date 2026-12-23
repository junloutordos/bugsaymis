<script setup>
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import { REASONS, formatDate } from '@/Composables/pmsSheet.js'

defineProps({
  item: { type: Object, default: null },
  canManage: { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'remove', 'restore'])
</script>

<template>
  <AppModal :show="!!item" size="lg" :title="item?.description ?? ''" @close="emit('close')">
    <div v-if="item" class="space-y-4 text-sm">
      <dl class="grid grid-cols-2 gap-x-4 gap-y-3">
        <div v-for="row in [
          ['Property no.', item.property_no], ['Serial no.', item.serial_no], ['Category', item.category],
          ['Status', item.status], ['Current room', item.room], ['Owner', item.owner],
        ]" :key="row[0]">
          <dt class="text-xs text-slate-500">{{ row[0] }}</dt>
          <dd class="font-medium text-slate-800 break-words">{{ row[1] || '—' }}</dd>
        </div>
      </dl>

      <p v-if="item.moved" class="rounded-lg bg-warning-50 px-3 py-2 text-xs text-warning-700">
        This equipment is no longer recorded in this schedule's room.
      </p>
      <p v-if="item.removed" class="rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600">
        Removed {{ formatDate(item.removed.at) }}<template v-if="item.removed.by"> by {{ item.removed.by }}</template>:
        {{ REASONS[item.removed.reason] ?? item.removed.reason }}<template v-if="item.removed.remarks">. {{ item.removed.remarks }}</template>
      </p>

      <div>
        <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500 mb-2">Records on this schedule</h3>
        <p v-if="!item.marks.length" class="text-xs text-slate-500">Nothing recorded yet.</p>
        <ol v-else class="space-y-2">
          <li v-for="m in item.marks" :key="m.id" class="rounded-lg border border-slate-200 px-3 py-2">
            <p class="font-medium" :class="m.outcome === 'done' ? 'text-indigo-700' : 'text-danger-700'">
              {{ m.outcome === 'done' ? 'Done' : `Not attended: ${REASONS[m.reason] ?? m.reason}` }}
            </p>
            <p class="text-xs text-slate-500">
              Scheduled {{ formatDate(m.scheduled_date) || '—' }} · recorded {{ formatDate(m.actual_date) }}<template v-if="m.by"> by {{ m.by }}</template>
            </p>
            <p v-if="m.description" class="mt-1 text-xs text-slate-600">{{ m.description }}</p>
            <p v-if="m.remarks" class="mt-1 text-xs text-slate-600">{{ m.remarks }}</p>
          </li>
        </ol>
      </div>
    </div>
    <template v-if="canManage && item" #footer>
      <AppButton v-if="item.removed" @click="emit('restore', item)">Restore to schedule</AppButton>
      <AppButton v-else variant="secondary" @click="emit('remove', item)">Remove from schedule</AppButton>
    </template>
  </AppModal>
</template>

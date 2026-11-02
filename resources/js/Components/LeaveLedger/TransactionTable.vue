<script setup>
/**
 * Leave credit transaction table — shared by the org-wide "All Transactions"
 * tab (showEmployee) and the per-employee Full Ledger.
 *
 * `transactions` is a Laravel paginator; each row may carry
 * `leave_application_id` (set by LeaveCreditLedgerService) so deductions link
 * back to the application that caused them.
 */
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import AppTable from '@/Components/AppTable.vue'
import AppBadge from '@/Components/AppBadge.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { TH, TH_END, TD } from '@/Composables/useTableClasses'
import { txTypeBadgeColor, fmtSigned, fmtDays, fmtDateTime } from '@/Composables/useLeaveLedger.js'

const props = defineProps({
  transactions: { type: Object, required: true },
  showEmployee: { type: Boolean, default: false },
  loading:      { type: Boolean, default: false },
  emptyTitle:   { type: String, default: 'No transactions match the selected filters' },
})
const emit = defineEmits(['page'])

const rows     = computed(() => props.transactions?.data ?? [])
const curPage  = computed(() => props.transactions?.current_page ?? 1)
const lastPage = computed(() => props.transactions?.last_page ?? 1)
const total    = computed(() => props.transactions?.total ?? 0)

const amountClass = (n) => (Number(n) >= 0 ? 'text-success-700' : 'text-danger-600')
</script>

<template>
  <AppTable :loading="loading" :is-empty="!rows.length" :skeleton-cols="showEmployee ? 8 : 7" :card="false">
    <template #head>
      <tr>
        <th :class="TH">Date</th>
        <th v-if="showEmployee" :class="TH">Employee</th>
        <th :class="TH">Type</th>
        <th :class="TH">Leave</th>
        <th :class="TH_END">Amount</th>
        <th :class="TH_END">Balance after</th>
        <th :class="TH">Remarks</th>
        <th :class="TH">Recorded by</th>
      </tr>
    </template>

    <tr v-for="tx in rows" :key="tx.id" class="hover:bg-indigo-50/40 transition-colors">
      <td :class="[TD, 'whitespace-nowrap text-xs text-slate-500']">{{ fmtDateTime(tx.created_at) }}</td>
      <td v-if="showEmployee" :class="TD">
        <Link v-if="tx.user" :href="route('hr.leave-credits.ledger', tx.user.id)"
              class="text-xs font-medium text-slate-800 hover:text-indigo-700">{{ tx.user.name }}</Link>
        <span v-else class="text-xs text-slate-400">—</span>
        <p v-if="tx.user?.badge_id" class="text-[11px] text-slate-400">{{ tx.user.badge_id }}</p>
      </td>
      <td :class="TD"><AppBadge :color="txTypeBadgeColor(tx.type)">{{ tx.type }}</AppBadge></td>
      <td :class="[TD, 'text-xs font-medium']">{{ tx.leave_type?.code ?? '—' }}</td>
      <td :class="[TD, 'text-right font-mono text-xs font-semibold tabular-nums', amountClass(tx.amount)]">{{ fmtSigned(tx.amount) }}</td>
      <td :class="[TD, 'text-right font-mono text-xs tabular-nums text-slate-700']">{{ fmtDays(tx.balance_after) }}</td>
      <td :class="[TD, 'max-w-xs text-xs text-slate-500']">
        <p class="truncate" :title="tx.remarks ?? ''">{{ tx.remarks ?? '—' }}</p>
        <Link v-if="tx.leave_application_id" :href="route('hr.leave.show', tx.leave_application_id)"
              class="text-[11px] font-medium text-indigo-600 hover:text-indigo-800">View leave application →</Link>
      </td>
      <td :class="[TD, 'text-xs text-slate-500']">{{ tx.recorder?.name ?? 'System' }}</td>
    </tr>

    <template #mobileCard>
      <div v-for="tx in rows" :key="tx.id" class="space-y-1.5 p-4">
        <div class="flex items-start justify-between gap-2">
          <div v-if="showEmployee">
            <p class="text-sm font-medium text-slate-800">{{ tx.user?.name ?? '—' }}</p>
            <p class="text-[11px] text-slate-400">{{ tx.user?.badge_id }}</p>
          </div>
          <p v-else class="text-xs text-slate-500">{{ fmtDateTime(tx.created_at) }}</p>
          <AppBadge :color="txTypeBadgeColor(tx.type)">{{ tx.type }}</AppBadge>
        </div>
        <p v-if="showEmployee" class="text-xs text-slate-500">{{ fmtDateTime(tx.created_at) }} · {{ tx.leave_type?.code ?? '—' }}</p>
        <p v-else class="text-xs font-medium text-slate-600">{{ tx.leave_type?.code ?? '—' }}</p>
        <div class="flex justify-between text-xs">
          <span :class="['font-mono font-semibold tabular-nums', amountClass(tx.amount)]">{{ fmtSigned(tx.amount) }}</span>
          <span class="font-mono tabular-nums text-slate-700">Balance {{ fmtDays(tx.balance_after) }}</span>
        </div>
        <p v-if="tx.remarks" class="text-xs text-slate-500">{{ tx.remarks }}</p>
        <Link v-if="tx.leave_application_id" :href="route('hr.leave.show', tx.leave_application_id)"
              class="text-[11px] font-medium text-indigo-600">View leave application →</Link>
        <p class="text-[11px] text-slate-400">Recorded by {{ tx.recorder?.name ?? 'System' }}</p>
      </div>
    </template>

    <template #empty>
      <EmptyState :title="emptyTitle" subtitle="Try widening the date range or clearing a filter." />
    </template>

    <template #footer>
      <PaginationControl :page-sizes="[10, 15, 25, 50, 100]"
        :current-page="curPage"
        :total-pages="lastPage"
        :total="total"
        @prev="emit('page', curPage - 1)"
        @next="emit('page', curPage + 1)"
        @page="emit('page', $event)"
      />
    </template>
  </AppTable>
</template>

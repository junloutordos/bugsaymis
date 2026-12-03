<script setup>
import { computed } from 'vue'
import { router, useForm } from '@inertiajs/vue3'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { confirmDelete } from '@/Composables/useConfirm.js'

const props = defineProps({
  cycleId: { type: Number, required: true },
  rows: { type: Array, default: () => [] },
  members: { type: Array, default: () => [] },
  isAdviser: Boolean,
})
const emit = defineEmits(['sign'])

const STATUS = {
  draft: ['Draft', 'neutral'],
  awaiting_parent: ['Waiting for parent', 'warning'],
  awaiting_cid: ['Waiting for CID Chief', 'warning'],
  noted: ['Noted', 'success'],
  returned: ['Returned', 'danger'],
}
const form = useForm({ id: null, alp_membership_id: '', quarter: '1st Quarter', narrative: '', send: false })
const complete = computed(() => form.alp_membership_id && form.narrative.trim().length > 0)
const reset = () => { form.reset(); form.clearErrors() }
const saveDraft = () => form.post(route('alp.anecdotals.store', props.cycleId), { preserveScroll: true, onSuccess: reset })
// Signing goes through the page's PIN dialog.
const send = () => emit('sign', { url: route('alp.anecdotals.store', props.cycleId), data: { ...form.data(), send: true }, done: reset })
const edit = (row) => Object.assign(form, { id: row.id, alp_membership_id: String(row.alp_membership_id), quarter: row.quarter, narrative: row.narrative })
const resend = (row) => router.post(route('alp.anecdotals.resend', [props.cycleId, row.id]), {}, { preserveScroll: true })
const withdraw = async (row) => (await confirmDelete('The parent link stops working and any signatures are cleared.', { title: 'Withdraw this report?', confirmText: 'Withdraw' })) && router.post(route('alp.anecdotals.withdraw', [props.cycleId, row.id]), {}, { preserveScroll: true })
</script>

<template>
  <div class="space-y-4">
    <AppCard v-if="isAdviser" :title="form.id ? 'Edit anecdotal report' : 'New anecdotal report (PSHS-00-F-CID-16)'">
      <div class="grid gap-3 sm:grid-cols-2">
        <AppSelect v-model="form.alp_membership_id" label="Scholar">
          <option v-for="member in members" :key="member.id" :value="String(member.id)">{{ member.student?.full_name }}</option>
        </AppSelect>
        <AppSelect v-model="form.quarter" label="Quarter" :show-blank="false">
          <option v-for="q in ['1st Quarter', '2nd Quarter', '3rd Quarter', '4th Quarter']" :key="q" :value="q">{{ q }}</option>
        </AppSelect>
      </div>
      <AppTextarea v-model="form.narrative" class="mt-3" label="Report" :rows="6" maxlength="4000" />
      <p v-for="(message, field) in form.errors" :key="field" class="mt-1 text-xs text-danger-600">{{ message }}</p>
      <div class="mt-3 flex flex-wrap gap-2">
        <AppButton :disabled="!complete" @click="send">Sign and send to parent</AppButton>
        <AppButton variant="secondary" :disabled="!complete || form.processing" @click="saveDraft">Save draft</AppButton>
        <AppButton v-if="form.id" variant="ghost" @click="reset">Cancel</AppButton>
      </div>
    </AppCard>

    <AppCard v-for="row in rows" :key="row.id">
      <div class="flex flex-wrap items-start justify-between gap-2">
        <div class="min-w-0">
          <p class="text-sm font-semibold text-slate-800">{{ row.name }}</p>
          <p class="text-xs text-slate-500">{{ row.quarter }}<span v-if="row.parent_name"> · signed by {{ row.parent_name }}</span></p>
        </div>
        <AppBadge :color="STATUS[row.status][1]">{{ STATUS[row.status][0] }}</AppBadge>
      </div>
      <p class="mt-2 line-clamp-3 whitespace-pre-line text-sm text-slate-600">{{ row.narrative }}</p>
      <p v-if="row.cid_remarks" class="mt-2 text-sm text-slate-700"><span class="font-medium">CID Chief remarks:</span> {{ row.cid_remarks }}</p>
      <div class="mt-3 flex flex-wrap gap-2">
        <AppButton as="a" :href="route('alp.anecdotals.pdf', row.id)" target="_blank" size="sm" variant="secondary">PDF</AppButton>
        <template v-if="isAdviser">
          <AppButton v-if="['draft', 'returned'].includes(row.status)" size="sm" variant="secondary" @click="edit(row)">Edit</AppButton>
          <AppButton v-if="row.status === 'awaiting_parent'" size="sm" variant="secondary" @click="resend(row)">Email parent again</AppButton>
          <AppButton v-if="['awaiting_parent', 'awaiting_cid'].includes(row.status)" size="sm" variant="ghost" @click="withdraw(row)">Withdraw</AppButton>
        </template>
      </div>
    </AppCard>
    <EmptyState v-if="!rows.length" title="No anecdotal reports yet" />
  </div>
</template>

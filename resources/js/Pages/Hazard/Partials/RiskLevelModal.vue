<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
import { reactive, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import axios from 'axios'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppBadge from '@/Components/AppBadge.vue'

const props = defineProps({
  show:      { type: Boolean, default: false },
  row:       { type: Object, default: null }, // { user_id, name, risk_level }
  canManage: { type: Boolean, default: false },
})
const emit = defineEmits(['close'])

const state = reactive({ loading: false, loadError: false, history: [] })

const form = useForm({
  risk_level: 'low',
  effective_date: new Date().toISOString().slice(0, 10),
  certified_date: '',
  certificate_reference: '',
  remarks: '',
})

const label = (level) => ({ low: 'Low', high: 'High', for_certification: 'For Certification' }[level] ?? 'Not Certified')
const color = (level) => ({ low: 'green', high: 'red', for_certification: 'amber' }[level] ?? 'orange')
const fmt = (value) => value
  ? new Date(value).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' })
  : '—'

watch(() => props.show, async (open) => {
  if (!open || !props.row) return
  state.loading = true
  state.loadError = false
  state.history = []
  form.reset()
  form.clearErrors()
  form.risk_level = props.row.risk_level ?? 'low'
  try {
    const { data } = await axios.get(route('hazard.risk-levels.history', props.row.user_id))
    state.history = data
  } catch {
    state.loadError = true
  } finally {
    state.loading = false
  }
})

function submit () {
  form.post(route('hazard.risk-levels.store', props.row.user_id), {
    preserveScroll: true,
    onSuccess: () => emit('close'),
  })
}
</script>

<template>
  <AppModal :show="show" title="Hazard Risk Level" :subtitle="row?.name" size="lg" @close="emit('close')">
    <div class="space-y-5">
      <div>
        <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Certification History</h3>
        <SkeletonRows v-if="state.loading" :rows="2" height="h-5" />
        <p v-else-if="state.loadError" class="text-sm text-red-500">Could not load history. Please try again.</p>
        <p v-else-if="!state.history.length" class="text-sm text-slate-400">No certifications recorded yet.</p>
        <div v-else class="overflow-x-auto">
          <table class="w-full text-xs">
            <thead>
              <tr class="text-left uppercase tracking-wide text-slate-500">
                <th class="py-1 pr-3">Level</th><th class="py-1 pr-3">Effective</th><th class="py-1 pr-3">Ended</th>
                <th class="py-1 pr-3">Reference</th><th class="py-1 pr-3">Recorded by</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="h in state.history" :key="h.id">
                <td class="py-1.5 pr-3"><AppBadge :color="color(h.risk_level)">{{ label(h.risk_level) }}</AppBadge></td>
                <td class="py-1.5 pr-3 text-slate-600">{{ fmt(h.effective_date) }}</td>
                <td class="py-1.5 pr-3 text-slate-600">{{ h.end_date ? fmt(h.end_date) : 'Current' }}</td>
                <td class="py-1.5 pr-3 text-slate-600">{{ h.certificate_reference ?? '—' }}</td>
                <td class="py-1.5 pr-3 text-slate-600">{{ h.creator?.name ?? '—' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div v-if="canManage" class="space-y-3 border-t border-slate-100 pt-4">
        <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Record New Certification</h3>
        <AppSelect v-model="form.risk_level" label="Risk Level" required :error="form.errors.risk_level">
          <option value="low">Low</option>
          <option value="high">High</option>
          <option value="for_certification">For Certification</option>
        </AppSelect>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="app-label">Effective Date <span class="text-red-500">*</span></label>
            <input v-model="form.effective_date" type="date" class="app-input" />
            <p v-if="form.errors.effective_date" class="mt-1 text-xs text-red-500">{{ form.errors.effective_date }}</p>
          </div>
          <div>
            <label class="app-label">Certified Date</label>
            <input v-model="form.certified_date" type="date" class="app-input" />
          </div>
        </div>
        <div>
          <label class="app-label">Certificate / SO Reference</label>
          <input v-model="form.certificate_reference" type="text" class="app-input" />
        </div>
        <AppTextarea v-model="form.remarks" label="Remarks" :rows="2" :error="form.errors.remarks" />
      </div>
    </div>
    <template #footer>
      <AppButton variant="secondary" @click="emit('close')">{{ canManage ? 'Cancel' : 'Close' }}</AppButton>
      <AppButton v-if="canManage" :loading="form.processing" @click="submit">Save Certification</AppButton>
    </template>
  </AppModal>
</template>

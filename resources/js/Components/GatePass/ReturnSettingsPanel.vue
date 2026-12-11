<script setup>
import { watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppSwitch from '@/Components/AppSwitch.vue'

const props = defineProps({
  show: { type: Boolean, default: false },
  settings: { type: Object, required: true },
})
const emit = defineEmits(['close'])

const form = useForm({ ...props.settings })
watch(() => props.show, (open) => {
  if (!open) return
  form.defaults({ ...props.settings })
  form.reset()
  form.clearErrors()
})

const save = () => form.put(route('gatepass.returns.settings'), { preserveScroll: true, onSuccess: () => emit('close') })

const switches = [
  { key: 'block_enabled', label: 'Hold DTR printing', help: 'A DTR covering an unreturned pass cannot be printed.' },
  { key: 'auto_reminders', label: 'Automatic reminders', help: 'Every 3 days, at 7:15 AM, until the pass is returned.' },
  { key: 'month_end_summary', label: 'Month-end summary to HR', help: 'Sent on the 1st for the month just ended.' },
]
</script>

<template>
  <AppModal :show="show" title="Return settings" subtitle="Check the report before switching anything on." size="lg" @close="$emit('close')">
    <div class="space-y-5">
      <div class="grid gap-4 sm:grid-cols-2">
        <label class="block">
          <span class="app-label">Count passes dated from</span>
          <input v-model="form.tracking_from" type="date" class="app-input" />
          <span class="mt-1 block text-xs text-slate-500">Older passes never hold a DTR or send reminders.</span>
          <span v-if="form.errors.tracking_from" class="mt-1 block text-xs text-rose-600">{{ form.errors.tracking_from }}</span>
        </label>
        <label class="block">
          <span class="app-label">Grace period (working days)</span>
          <input v-model.number="form.grace_days" type="number" min="0" max="30" class="app-input" />
          <span class="mt-1 block text-xs text-slate-500">Time allowed to bring the slip back.</span>
          <span v-if="form.errors.grace_days" class="mt-1 block text-xs text-rose-600">{{ form.errors.grace_days }}</span>
        </label>
      </div>
      <ul class="divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200/70">
        <li v-for="s in switches" :key="s.key" class="flex items-center justify-between gap-4 p-4">
          <div>
            <p class="text-sm font-medium text-slate-800">{{ s.label }}</p>
            <p class="text-xs text-slate-500">{{ s.help }}</p>
          </div>
          <AppSwitch v-model="form[s.key]" :label="s.label" />
        </li>
      </ul>
    </div>
    <template #footer>
      <AppButton variant="secondary" :disabled="form.processing" @click="$emit('close')">Cancel</AppButton>
      <AppButton :loading="form.processing" @click="save">Save settings</AppButton>
    </template>
  </AppModal>
</template>

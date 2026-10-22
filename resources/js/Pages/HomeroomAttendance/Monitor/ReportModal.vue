<script setup>
import { ref, computed } from 'vue'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import { DocumentArrowDownIcon, TableCellsIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  show: Boolean,
  sectionId: { type: [Number, String], required: true },
  sectionName: { type: String, default: '' },
  quarter: { type: [Number, String], required: true },
  quarterLabel: { type: String, default: '' },
  canSeeAll: Boolean,
})
defineEmits(['close'])

const scope = ref('section')   // section | all
const custom = ref(false)
const from = ref('')
const to = ref('')

const valid = computed(() => !custom.value || (from.value && to.value && to.value >= from.value))

function open(format) {
  const params = new URLSearchParams({
    section: scope.value === 'all' ? 'all' : String(props.sectionId),
    quarter: String(props.quarter), format,
  })
  if (custom.value) { params.set('from', from.value); params.set('to', to.value) }
  window.open(route('homeroom-attendance.monitor.report') + '?' + params.toString(), '_blank')
}
</script>

<template>
  <AppModal :show="show" title="Compliance report" subtitle="Subject-teacher class attendance for your records or the Coordinator" size="md" @close="$emit('close')">
    <div class="space-y-5">
      <div v-if="canSeeAll">
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Sections</p>
        <div class="mt-2 grid grid-cols-2 gap-2">
          <button v-for="o in [{ k: 'section', t: sectionName }, { k: 'all', t: 'All my sections' }]" :key="o.k" type="button"
            class="rounded-xl px-3 py-2.5 text-left text-sm ring-1 transition"
            :class="scope === o.k ? 'bg-indigo-50 text-indigo-700 ring-indigo-300' : 'bg-white text-slate-600 ring-slate-200 hover:ring-slate-300'"
            @click="scope = o.k">{{ o.t }}</button>
        </div>
      </div>

      <div>
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Period</p>
        <div class="mt-2 grid grid-cols-2 gap-2">
          <button type="button" class="rounded-xl px-3 py-2.5 text-left text-sm ring-1 transition"
            :class="!custom ? 'bg-indigo-50 text-indigo-700 ring-indigo-300' : 'bg-white text-slate-600 ring-slate-200 hover:ring-slate-300'" @click="custom = false">{{ quarterLabel }}</button>
          <button type="button" class="rounded-xl px-3 py-2.5 text-left text-sm ring-1 transition"
            :class="custom ? 'bg-indigo-50 text-indigo-700 ring-indigo-300' : 'bg-white text-slate-600 ring-slate-200 hover:ring-slate-300'" @click="custom = true">Custom range</button>
        </div>
        <div v-if="custom" class="mt-3 grid grid-cols-2 gap-3">
          <AppInput v-model="from" type="date" label="From" />
          <AppInput v-model="to" type="date" label="To" />
        </div>
      </div>

      <p class="text-xs text-slate-500">Includes the compliance rate per subject, every date still not logged, excused meetings with reasons, and the reminders sent.</p>
    </div>

    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <AppButton variant="secondary" :disabled="!valid" @click="open('xlsx')"><TableCellsIcon class="h-4 w-4" /> Excel</AppButton>
        <AppButton :disabled="!valid" @click="open('pdf')"><DocumentArrowDownIcon class="h-4 w-4" /> PDF report</AppButton>
      </div>
    </template>
  </AppModal>
</template>

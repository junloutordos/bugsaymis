<script setup>
import { computed, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import { fmtDay } from '@/Composables/leaveTimeline.js'

// leave: { name, type_name, dates: ISO[] (only dates that can still be recalled), recall_url }
const props = defineProps({ show: Boolean, leave: { type: Object, default: null } })
const emit = defineEmits(['close'])

const MIN = 20
const picked = ref([])
const exigency = ref('')
const busy = ref(false)
const errors = ref({})

watch(() => [props.show, props.leave?.recall_url], () => {
  if (props.show) { picked.value = [...(props.leave?.dates ?? [])]; exigency.value = ''; errors.value = {} }
})

const isWeekend = (iso) => [0, 6].includes(new Date(`${iso}T00:00:00`).getDay())
const days = computed(() => picked.value.filter((d) => !isWeekend(d)).length)
const left = computed(() => Math.max(0, MIN - exigency.value.trim().length))
const canSubmit = computed(() => picked.value.length > 0 && left.value === 0 && !busy.value)

function toggle(d) {
  picked.value = picked.value.includes(d) ? picked.value.filter((x) => x !== d) : [...picked.value, d].sort()
}

function submit() {
  busy.value = true
  router.post(props.leave.recall_url, { dates: picked.value, exigency: exigency.value.trim() }, {
    preserveScroll: true,
    onSuccess: () => emit('close'),
    onError: (e) => { errors.value = e },
    onFinish: () => { busy.value = false },
  })
}
</script>

<template>
  <AppModal :show="show" title="Recall from leave" subtitle="For exigency of service only. The Campus Director decides." size="lg" @close="emit('close')">
    <div v-if="leave" class="space-y-5">
      <div class="rounded-lg bg-slate-50 px-4 py-3">
        <p class="text-sm font-semibold text-slate-900">{{ leave.name }}</p>
        <p class="text-xs text-slate-500">{{ leave.type_name }}</p>
      </div>

      <fieldset>
        <legend class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Dates to recall</legend>
        <div class="flex flex-wrap gap-2">
          <button
            v-for="d in leave.dates" :key="d" type="button" :aria-pressed="picked.includes(d)"
            class="rounded-lg border px-3 py-1.5 text-sm font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
            :class="picked.includes(d) ? 'border-indigo-600 bg-indigo-50 text-indigo-700' : 'border-slate-200 bg-white text-slate-600 hover:border-slate-300'"
            @click="toggle(d)"
          >
            {{ fmtDay(d, { weekday: 'short', month: 'short', day: 'numeric' }) }}
          </button>
        </div>
        <p v-if="errors.dates" class="mt-2 text-xs text-red-600" role="alert">{{ errors.dates }}</p>
        <p v-else class="mt-2 text-xs text-slate-500">{{ days }} leave day{{ days === 1 ? '' : 's' }} will go back to the employee's credits.</p>
      </fieldset>

      <div>
        <AppTextarea v-model="exigency" label="Exigency of service" :rows="4" required :error="errors.exigency"
          placeholder="State the urgent task that needs this employee on site, e.g. year-end deliverable, audit, critical operation." />
        <p class="mt-1 text-xs" :class="left ? 'text-slate-400' : 'text-success-700'">
          {{ left ? `${left} more character${left === 1 ? '' : 's'} needed` : 'Ready to send' }}
        </p>
      </div>
    </div>

    <template #footer>
      <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
        <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
        <AppButton :disabled="!canSubmit" :loading="busy" @click="submit">Recommend recall</AppButton>
      </div>
    </template>
  </AppModal>
</template>

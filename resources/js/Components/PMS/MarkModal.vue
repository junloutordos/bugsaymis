<script setup>
import { computed, ref, watch } from 'vue'
import { useForm, router } from '@inertiajs/vue3'
import { CheckIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import InventoryFields from './InventoryFields.vue'
import { confirmDelete } from '@/Composables/useConfirm.js'
import { REASONS, formatDate, markFor, monthIndex } from '@/Composables/pmsSheet.js'

const props = defineProps({
  show: Boolean,
  pmsId: { type: Number, required: true },
  items: { type: Array, default: () => [] },
  date: { type: String, default: null },
  outcome: { type: String, default: 'done' },
  checklists: { type: Object, required: true },
  rooms: { type: Array, required: true },
})
const emit = defineEmits(['close', 'saved'])

const form = useForm({})
const checked = ref([])
const undoing = ref(false)

const single = computed(() => (props.items.length === 1 ? props.items[0] : null))
const existing = computed(() => (single.value && props.date ? markFor(single.value, monthIndex(props.date)) : null))
// A checklist only makes sense when every selected item is the same kind of equipment.
const checklist = computed(() => {
  const categories = [...new Set(props.items.map((e) => e.category))]
  return categories.length === 1 ? (props.checklists[categories[0]] ?? []) : []
})

const replacing = computed(() => (props.items.length > 1 && props.date
  ? props.items.filter((e) => markFor(e, monthIndex(props.date))).length
  : 0))

const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila' }).format(new Date())

watch(() => props.show, (open) => {
  if (!open) return
  const mark = existing.value
  form.defaults({
    outcome: props.outcome,
    actual_date: mark?.actual_date ?? today(),
    reason: mark?.reason ?? '',
    remarks: mark?.remarks ?? '',
    cost_of_repair: mark?.cost_of_repair ?? 0,
    inventory_action: '',
    room_id: '',
    remove: false,
  })
  form.reset()
  form.clearErrors()
  checked.value = checklist.value.filter((item) => mark?.description?.includes(item))
})

function save() {
  const done = form.outcome === 'done'
  form.transform((data) => ({
    ...data,
    equipment_ids: props.items.map((e) => e.id),
    scheduled_date: props.date,
    reason: done ? null : data.reason,
    remove: done ? false : data.remove,
    inventory_action: done ? null : data.inventory_action || null,
    room_id: data.room_id || null,
    description: done ? checked.value.join(', ') : null,
  })).post(route('ict-pms.marks.store', props.pmsId), {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => emit('saved'),
  })
}

async function undo() {
  const what = `${single.value.description}, scheduled ${formatDate(props.date)}`
  if (!(await confirmDelete(`Clear the record for ${what}?`, { title: 'Clear this record?', confirmText: 'Clear' }))) return
  undoing.value = true
  router.delete(route('ict-pms.marks.destroy', [props.pmsId, existing.value.id]), {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => emit('saved'),
    onFinish: () => { undoing.value = false },
  })
}
</script>

<template>
  <AppModal :show="show" size="lg" title="Record maintenance"
    :subtitle="`${single ? single.description : `${items.length} items`} · scheduled ${formatDate(date)}`" @close="emit('close')">
    <div class="space-y-4">
      <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="Result">
        <button type="button" role="radio" :aria-checked="form.outcome === 'done'" @click="form.outcome = 'done'"
          class="flex items-center justify-center gap-2 rounded-lg border px-3 py-3 text-sm font-medium"
          :class="form.outcome === 'done' ? 'border-indigo-600 bg-indigo-50 text-indigo-700' : 'border-slate-200 text-slate-600'">
          <CheckIcon class="h-5 w-5" /> Done
        </button>
        <button type="button" role="radio" :aria-checked="form.outcome === 'not_attended'" @click="form.outcome = 'not_attended'"
          class="flex items-center justify-center gap-2 rounded-lg border px-3 py-3 text-sm font-medium"
          :class="form.outcome === 'not_attended' ? 'border-danger-600 bg-danger-50 text-danger-700' : 'border-slate-200 text-slate-600'">
          <XMarkIcon class="h-5 w-5" /> Not attended
        </button>
      </div>
      <p v-if="form.errors.equipment_ids || form.errors.scheduled_date" class="text-xs text-danger-600">
        {{ form.errors.equipment_ids || form.errors.scheduled_date }}
      </p>

      <p v-if="replacing" class="rounded-lg bg-warning-50 px-3 py-2 text-xs text-warning-700">
        {{ replacing }} of these already {{ replacing === 1 ? 'has' : 'have' }} a record for this date. Saving replaces {{ replacing === 1 ? 'it' : 'them' }}.
      </p>

      <template v-if="form.outcome === 'done'">
        <fieldset v-if="checklist.length" class="space-y-1">
          <legend class="text-xs font-medium text-slate-600 mb-1.5">Checklist</legend>
          <label v-for="item in checklist" :key="item" class="flex items-center gap-2.5 py-1 text-sm text-slate-700">
            <input v-model="checked" type="checkbox" :value="item" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
            {{ item }}
          </label>
        </fieldset>
        <div class="grid sm:grid-cols-2 gap-3">
          <AppInput v-model="form.actual_date" type="date" :max="today()" label="Date done" :error="form.errors.actual_date" />
          <AppInput v-model="form.cost_of_repair" type="number" min="0" step="0.01" label="Cost of repair, if any (₱)" :error="form.errors.cost_of_repair" />
        </div>
        <AppTextarea v-model="form.remarks" :rows="2" label="Remarks" :error="form.errors.remarks" />
      </template>

      <template v-else>
        <div>
          <p class="text-xs font-medium text-slate-600 mb-1.5">Why was it not attended? <span class="text-danger-600">*</span></p>
          <div class="flex flex-wrap gap-2">
            <button v-for="(label, key) in REASONS" :key="key" type="button" :aria-pressed="form.reason === key" @click="form.reason = key"
              class="rounded-full border px-3 py-1.5 text-xs font-medium"
              :class="form.reason === key ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 text-slate-600 hover:bg-slate-50'">
              {{ label }}
            </button>
          </div>
          <p v-if="form.errors.reason" class="mt-1 text-xs text-danger-600">{{ form.errors.reason }}</p>
        </div>
        <AppTextarea v-model="form.remarks" :rows="2" :label="form.reason === 'other' ? 'Remarks (required)' : 'Remarks'" :error="form.errors.remarks" />
        <InventoryFields v-model:action="form.inventory_action" v-model:room-id="form.room_id" :errors="form.errors" :rooms="rooms" />
        <label class="flex items-start gap-2.5 text-sm text-slate-700">
          <input v-model="form.remove" type="checkbox" class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
          <span>Also remove from this schedule<span class="block text-xs text-slate-500">It stays in the records and can be restored.</span></span>
        </label>
      </template>
    </div>

    <template #footer>
      <div class="flex w-full flex-wrap items-center justify-between gap-2">
        <AppButton v-if="existing" variant="ghost" :loading="undoing" @click="undo">Clear this record</AppButton>
        <span v-else />
        <div class="flex gap-2">
          <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
          <AppButton :loading="form.processing" @click="save">Save</AppButton>
        </div>
      </div>
    </template>
  </AppModal>
</template>

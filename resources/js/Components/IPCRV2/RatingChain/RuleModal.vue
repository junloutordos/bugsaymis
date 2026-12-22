<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import AppModal from '@/Components/AppModal.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppButton from '@/Components/AppButton.vue'
import RaterFields from './RaterFields.vue'
import { useSubmit } from '@/Composables/useSubmit'
import { needsReference } from '@/Utils/ratingChain.js'

const props = defineProps({ show: Boolean, rule: { type: Object, default: null }, options: { type: Object, required: true } })
const emit = defineEmits(['close'])

const MATCH_TYPES = [
  { value: 'designation', label: 'A designation' },
  { value: 'designation_category', label: 'A designation category' },
  { value: 'teaching', label: 'Teaching load' },
  { value: 'research', label: 'Research load' },
  { value: 'committee_chair', label: 'Committee chairs' },
  { value: 'committee_member', label: 'Committee members' },
]

const form = reactive({ match_type: '', match_id: '', rater_type: '', rater_ref: '', covers_teaching: false })
const errors = ref({})
const { isSubmitting, submit } = useSubmit()

watch(() => props.show, (show) => {
  if (!show) return
  errors.value = {}
  Object.assign(form, {
    match_type: props.rule?.match_type ?? '',
    match_id: String(props.rule?.match_id || ''),
    rater_type: props.rule?.rater_type ?? '',
    rater_ref: String(props.rule?.rater_ref ?? ''),
    covers_teaching: props.rule?.covers_teaching ?? false,
  })
})

const tied = computed(() => ['designation', 'designation_category'].includes(form.match_type))
const matches = computed(() => (form.match_type === 'designation_category' ? props.options.categories : props.options.designations))
const complete = computed(() => form.match_type && form.rater_type && (!tied.value || form.match_id) && (!needsReference(form.rater_type) || form.rater_ref))

const save = () => submit(
  (o) => router.post(route('ipcr-v2.rating-chain.rules.save'), { ...form, match_id: form.match_id || 0, is_new: !props.rule }, o),
  { preserveScroll: true, onSuccess: () => emit('close'), onError: (e) => { errors.value = e }, resetOnSuccess: true },
)
</script>

<template>
  <AppModal :show="show" :title="rule ? 'Change rule' : 'Add rule'" :subtitle="rule?.match_label" @close="emit('close')">
    <div class="space-y-4">
      <template v-if="!rule">
        <AppSelect v-model="form.match_type" label="Applies to" placeholder="Choose what is rated" :error="errors.match_type" @update:model-value="form.match_id = ''">
          <option v-for="type in MATCH_TYPES" :key="type.value" :value="type.value">{{ type.label }}</option>
        </AppSelect>
        <AppSelect v-if="tied" v-model="form.match_id" label="Which one" :error="errors.match_id">
          <option v-for="item in matches" :key="item.id" :value="String(item.id)">{{ item.name }}</option>
        </AppSelect>
      </template>
      <RaterFields v-model:rater-type="form.rater_type" v-model:rater-ref="form.rater_ref" :options="options" :errors="errors" />
      <label v-if="tied" class="flex items-start gap-2 text-sm text-slate-700">
        <input v-model="form.covers_teaching" type="checkbox" class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
        Also rates the teaching and research load of whoever holds it
      </label>
    </div>
    <template #footer>
      <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
      <AppButton :disabled="!complete" :loading="isSubmitting" @click="save">Save rule</AppButton>
    </template>
  </AppModal>
</template>

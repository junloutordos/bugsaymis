<script setup>
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'

// mode: 'create' (new incident), 'update' (post a timeline update), 'edit' (title, impact, components)
const props = defineProps({
  show: { type: Boolean, default: false },
  mode: { type: String, default: 'create' },
  incident: { type: Object, default: null },
  components: { type: Array, required: true },
})
const emit = defineEmits(['close'])

const form = useForm({ title: '', impact: 'minor', status: 'investigating', body: '', component_ids: [] })

const selectClass = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'

watch(() => props.show, (open) => {
  if (!open) return
  form.reset()
  form.clearErrors()
  if (props.mode === 'edit' && props.incident) {
    form.title = props.incident.title
    form.impact = props.incident.impact
    form.component_ids = props.incident.components.map(c => c.id)
  }
  if (props.mode === 'update' && props.incident) {
    form.status = props.incident.status === 'resolved' ? 'monitoring' : props.incident.status
  }
})

const heading = computed(() => ({ create: 'Post an incident', update: 'Post an update', edit: 'Edit incident' }[props.mode]))
const statuses = computed(() => (props.mode === 'update'
  ? [['investigating', 'Investigating'], ['identified', 'Identified'], ['monitoring', 'Monitoring'], ['resolved', 'Resolved']]
  : [['investigating', 'Investigating'], ['identified', 'Identified'], ['monitoring', 'Monitoring']]))

function toggle(id) {
  form.component_ids = form.component_ids.includes(id) ? form.component_ids.filter(x => x !== id) : [...form.component_ids, id]
}

function submit() {
  const opts = { preserveScroll: true, onSuccess: () => emit('close') }
  if (props.mode === 'create') {
    form.transform(d => d).post(route('admin.status.incidents.store'), opts)
  } else if (props.mode === 'update') {
    form.transform(d => ({ status: d.status, body: d.body })).post(route('admin.status.incidents.updates.store', props.incident.id), opts)
  } else {
    form.transform(d => ({ title: d.title, impact: d.impact, component_ids: d.component_ids })).patch(route('admin.status.incidents.update', props.incident.id), opts)
  }
}
</script>

<template>
  <AppModal :show="show" :title="heading" size="lg" @close="emit('close')">
    <form class="space-y-4" @submit.prevent="submit">
      <AppInput v-if="mode !== 'update'" v-model="form.title" label="Title" required placeholder="Sign-in is slow for some users" :error="form.errors.title" maxlength="150" />

      <div v-if="mode !== 'update'">
        <label for="status-impact" class="mb-1.5 block text-xs font-medium text-slate-600">How bad is it? <span class="text-red-500">*</span></label>
        <select id="status-impact" v-model="form.impact" :class="selectClass">
          <option value="minor">Minor: slower than usual</option>
          <option value="major">Major: part of Atlas is not working</option>
          <option value="critical">Critical: Atlas is unavailable</option>
        </select>
        <p v-if="form.errors.impact" class="mt-1 text-xs text-red-600">{{ form.errors.impact }}</p>
      </div>

      <div v-if="mode !== 'edit'">
        <label for="status-state" class="mb-1.5 block text-xs font-medium text-slate-600">Status <span class="text-red-500">*</span></label>
        <select id="status-state" v-model="form.status" :class="selectClass">
          <option v-for="[value, label] in statuses" :key="value" :value="value">{{ label }}</option>
        </select>
        <p v-if="form.errors.status" class="mt-1 text-xs text-red-600">{{ form.errors.status }}</p>
      </div>

      <AppTextarea v-if="mode !== 'edit'" v-model="form.body" label="Message for the public page" required :rows="4" placeholder="What is happening and what are you doing about it? Write for staff, students and parents." :error="form.errors.body" maxlength="2000" />

      <fieldset v-if="mode !== 'update'">
        <legend class="mb-1.5 text-xs font-medium text-slate-600">Affected services</legend>
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
          <label v-for="c in components" :key="c.id" class="flex min-h-[40px] items-center gap-2 rounded-lg border border-slate-200 px-3 text-sm text-slate-700">
            <input type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" :checked="form.component_ids.includes(c.id)" @change="toggle(c.id)" />
            {{ c.name }}
          </label>
        </div>
        <p v-if="form.errors.component_ids" class="mt-1 text-xs text-red-600">{{ form.errors.component_ids }}</p>
      </fieldset>

      <p class="text-xs text-slate-500">Publishing goes to the public status page within about 30 seconds. Write plainly and leave out technical detail.</p>

      <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
        <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
        <AppButton type="submit" :loading="form.processing">{{ mode === 'create' ? 'Post incident' : mode === 'update' ? 'Post update' : 'Save changes' }}</AppButton>
      </div>
    </form>
  </AppModal>
</template>

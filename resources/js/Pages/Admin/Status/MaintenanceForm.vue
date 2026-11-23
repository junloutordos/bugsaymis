<script setup>
import { watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'

const props = defineProps({
  show: { type: Boolean, default: false },
  components: { type: Array, required: true },
})
const emit = defineEmits(['close'])

const form = useForm({ title: '', body: '', starts_at: '', ends_at: '', component_ids: [] })

watch(() => props.show, (open) => {
  if (open) { form.reset(); form.clearErrors() }
})

function toggle(id) {
  form.component_ids = form.component_ids.includes(id) ? form.component_ids.filter(x => x !== id) : [...form.component_ids, id]
}

function submit() {
  form.post(route('admin.status.maintenances.store'), { preserveScroll: true, onSuccess: () => emit('close') })
}
</script>

<template>
  <AppModal :show="show" title="Schedule maintenance" size="lg" @close="emit('close')">
    <form class="space-y-4" @submit.prevent="submit">
      <AppInput v-model="form.title" label="Title" required placeholder="Database upgrade" :error="form.errors.title" maxlength="150" />

      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <AppInput v-model="form.starts_at" type="datetime-local" label="Starts" required :error="form.errors.starts_at" />
        <AppInput v-model="form.ends_at" type="datetime-local" label="Ends" required :error="form.errors.ends_at" />
      </div>
      <p class="-mt-2 text-xs text-slate-500">Times are Philippine time.</p>

      <AppTextarea v-model="form.body" label="What people should expect" :rows="3" placeholder="Sign-in may be unavailable for up to 20 minutes." :error="form.errors.body" maxlength="2000" />

      <fieldset>
        <legend class="mb-1.5 text-xs font-medium text-slate-600">Affected services</legend>
        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2">
          <label v-for="c in components" :key="c.id" class="flex min-h-[40px] items-center gap-2 rounded-lg border border-slate-200 px-3 text-sm text-slate-700">
            <input type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" :checked="form.component_ids.includes(c.id)" @change="toggle(c.id)" />
            {{ c.name }}
          </label>
        </div>
      </fieldset>

      <div class="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
        <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
        <AppButton type="submit" :loading="form.processing">Schedule maintenance</AppButton>
      </div>
    </form>
  </AppModal>
</template>

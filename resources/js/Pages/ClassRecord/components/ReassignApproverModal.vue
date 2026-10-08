<script setup>
import { computed, ref, watch } from 'vue'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'

const props = defineProps({
  show: Boolean,
  stage: { type: String, default: 'auh' },        // auh | acidaa
  candidates: { type: Array, default: () => [] }, // [{ id, name }]
  busy: Boolean,
  error: { type: String, default: '' },
})
const emit = defineEmits(['close', 'confirm'])

const userId = ref('')
watch(() => props.show, (v) => { if (!v) userId.value = '' })
const stageLabel = computed(() => (props.stage === 'acidaa' ? 'Assistant CID Chief for Academic Affairs' : 'Academic Unit Head'))
</script>

<template>
  <AppModal :show="show" title="Reassign approver" size="md" @close="emit('close')">
    <div class="space-y-3">
      <p class="text-sm text-slate-600">
        Choose who should check this quarter as <strong>{{ stageLabel }}</strong>. They are notified straight away,
        and the previous approver can no longer act on it.
      </p>
      <select v-model="userId"
        class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
        <option value="" disabled>Select a person</option>
        <option v-for="c in candidates" :key="c.id" :value="c.id">{{ c.name }}</option>
      </select>
      <p v-if="!candidates.length" class="text-xs text-slate-500">No unit heads or Assistant CID Chief are set up to choose from.</p>
      <p v-if="error" class="text-sm text-danger-600">{{ error }}</p>
    </div>
    <template #footer>
      <AppButton variant="secondary" :disabled="busy" @click="emit('close')">Cancel</AppButton>
      <AppButton :disabled="busy || !userId" @click="emit('confirm', Number(userId))">
        {{ busy ? 'Reassigning…' : 'Reassign' }}
      </AppButton>
    </template>
  </AppModal>
</template>

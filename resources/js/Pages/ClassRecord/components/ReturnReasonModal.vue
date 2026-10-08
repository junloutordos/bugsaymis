<script setup>
import { computed, ref, watch } from 'vue'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'

const props = defineProps({
  show: Boolean,
  title: { type: String, default: 'Return to teacher' },
  busy: Boolean,
  error: { type: String, default: '' },
})
const emit = defineEmits(['close', 'confirm'])

const reason = ref('')
watch(() => props.show, (v) => { if (!v) reason.value = '' })
const ok = computed(() => reason.value.trim().length > 0)
</script>

<template>
  <AppModal :show="show" :title="title" size="md" @close="emit('close')">
    <div class="space-y-3">
      <p class="text-sm text-slate-600">The teacher sees this reason and can fix the quarter and submit it again.</p>
      <textarea v-model="reason" rows="4" maxlength="1000" placeholder="What needs to be corrected?"
        class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      <p v-if="error" class="text-sm text-danger-600">{{ error }}</p>
    </div>
    <template #footer>
      <AppButton variant="secondary" :disabled="busy" @click="emit('close')">Cancel</AppButton>
      <AppButton variant="danger" :disabled="busy || !ok" @click="emit('confirm', reason.trim())">
        {{ busy ? 'Returning…' : 'Return' }}
      </AppButton>
    </template>
  </AppModal>
</template>

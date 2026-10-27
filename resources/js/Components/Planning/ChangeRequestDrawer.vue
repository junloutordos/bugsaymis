<script setup>
import { ref, watch } from 'vue'
import axios from 'axios'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import DateListInput from '@/Components/Planning/DateListInput.vue'
import { fmtDates } from '@/Composables/planningFormat.js'
import { CheckCircleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ show: Boolean })
const emit = defineEmits(['close', 'changed'])

const requests = ref([])
const loading = ref(false)
const accepting = ref(null)     // request id currently picking new dates
const newDates = ref([])
const error = ref('')

async function load() {
  loading.value = true
  try { requests.value = (await axios.get(route('planning.change-requests.index'))).data.requests } finally { loading.value = false }
}
watch(() => props.show, (v) => { if (v) { accepting.value = null; error.value = ''; load() } }, { immediate: true })

async function answer(r, accept) {
  error.value = ''
  try {
    await axios.post(route('planning.change-requests.respond', r.id), { accept, new_dates: accept ? newDates.value : null })
    accepting.value = null
    newDates.value = []
    await load()
    emit('changed')
  } catch (e) {
    error.value = e.response?.data?.errors ? Object.values(e.response.data.errors)[0][0] : (e.response?.data?.message ?? 'That did not go through.')
  }
}
</script>

<template>
  <AppModal :show="show" title="Date change requests" subtitle="Someone needs the dates your activity currently holds." size="2xl" @close="emit('close')">
    <p v-if="error" class="mb-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-600">{{ error }}</p>
    <div v-if="!requests.length && !loading" class="py-10 text-center text-slate-400">
      <CheckCircleIcon class="mx-auto h-10 w-10 text-emerald-300" /><p class="mt-2 text-sm">Nothing waiting for you.</p>
    </div>
    <ul class="space-y-3">
      <li v-for="r in requests" :key="r.id" class="rounded-xl bg-white p-4 ring-1 ring-slate-200">
        <div class="flex items-start justify-between gap-3">
          <p class="text-sm text-slate-700"><span class="font-semibold text-slate-900">{{ r.proponent_name }}</span> wants <span class="font-medium">{{ fmtDates(r.requested_dates) }}</span> for <span class="font-medium">{{ r.proposal_title }}</span>.</p>
          <AppBadge v-if="r.as_override" color="orange">Escalated</AppBadge>
        </div>
        <p class="mt-1 text-xs text-slate-500">Your activity: <span class="font-medium text-slate-700">{{ r.activity.title }}</span> · {{ fmtDates(r.activity.dates) }}</p>
        <div v-if="accepting === r.id" class="mt-3 space-y-3 border-t border-slate-100 pt-3">
          <DateListInput v-model="newDates" label="Move your activity to" />
          <div class="flex justify-end gap-2"><AppButton variant="secondary" size="sm" @click="accepting = null">Back</AppButton><AppButton size="sm" :disabled="!newDates.length" @click="answer(r, true)">Confirm move</AppButton></div>
        </div>
        <div v-else class="mt-3 flex justify-end gap-2">
          <AppButton variant="secondary" size="sm" @click="answer(r, false)">Keep my dates</AppButton>
          <AppButton size="sm" @click="accepting = r.id; newDates = []">Accept &amp; pick new dates</AppButton>
        </div>
      </li>
    </ul>
  </AppModal>
</template>

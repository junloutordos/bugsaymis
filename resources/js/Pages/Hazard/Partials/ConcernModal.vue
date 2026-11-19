<script setup>
import { computed, ref, watch } from 'vue'
import axios from 'axios'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import AppTextarea from '@/Components/AppTextarea.vue'

const props = defineProps({
  show:        Boolean,
  statementId: { type: Number, required: true },
  daily:       { type: Array, default: () => [] },
  preselected: { type: String, default: null },
})
const emit = defineEmits(['close', 'submitted'])

const MAX_BYTES = 5 * 1024 * 1024
const ALLOWED = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf']

const days = ref([])
const body = ref('')
const evidence = ref(null) // { name, dataUri }
const error = ref('')
const busy = ref(false)

watch(() => props.show, (v) => {
  if (v) {
    days.value = props.preselected ? [props.preselected] : []
    body.value = ''
    evidence.value = null
    error.value = ''
  }
})

const dayLabel = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric' })
const options = computed(() => props.daily.map((d) => ({ ...d, label: dayLabel(d.date) })))

function toggle(date) {
  days.value = days.value.includes(date) ? days.value.filter((d) => d !== date) : [...days.value, date]
}

function pickFile(e) {
  const file = e.target.files?.[0]
  e.target.value = ''
  if (!file) return
  if (!ALLOWED.includes(file.type)) { error.value = 'Attach a JPG, PNG, WebP or PDF file.'; return }
  if (file.size > MAX_BYTES) { error.value = 'The file must be 5 MB or smaller.'; return }
  error.value = ''
  const reader = new FileReader()
  reader.onload = () => { evidence.value = { name: file.name, dataUri: reader.result } }
  reader.onerror = () => { error.value = 'That file could not be read.' }
  reader.readAsDataURL(file)
}

async function submit() {
  error.value = ''
  if (!days.value.length) { error.value = 'Pick at least one day your concern is about.'; return }
  if (body.value.trim().length < 10) { error.value = 'Tell us what looks wrong (at least 10 characters).'; return }
  busy.value = true
  try {
    // JSON + base64 — multipart uploads are blocked by Cloudflare.
    await axios.post(route('my-hazard.concern', props.statementId), {
      body: body.value.trim(), days: [...days.value].sort(), evidence_base64: evidence.value?.dataUri ?? null,
    })
    emit('submitted')
    emit('close')
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Something went wrong. Please try again.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AppModal :show="show" title="Raise a concern" subtitle="Tell HR what looks wrong. They will review it and reply here." size="lg" @close="emit('close')">
    <div class="space-y-4">
      <fieldset>
        <legend class="text-sm font-medium text-slate-700">Which days?</legend>
        <div class="mt-2 flex max-h-40 flex-wrap gap-1.5 overflow-y-auto pr-1">
          <button v-for="o in options" :key="o.date" type="button" :aria-pressed="days.includes(o.date)"
            class="rounded-lg border px-2.5 py-1.5 text-xs font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
            :class="days.includes(o.date) ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300'"
            @click="toggle(o.date)">
            {{ o.label }}
          </button>
        </div>
      </fieldset>

      <AppTextarea v-model="body" label="What looks wrong?" :rows="4" required placeholder="For example: I was in campus the whole day; the gate pass was cancelled." />

      <div>
        <p class="text-sm font-medium text-slate-700">Evidence <span class="font-normal text-slate-400">(optional)</span></p>
        <label class="mt-1.5 flex cursor-pointer items-center justify-between gap-3 rounded-lg border border-dashed border-slate-300 px-3 py-2.5 text-sm text-slate-600 hover:border-indigo-400">
          <span class="truncate">{{ evidence?.name ?? 'Attach a photo or PDF (up to 5 MB)' }}</span>
          <span class="shrink-0 font-medium text-indigo-600">{{ evidence ? 'Replace' : 'Choose file' }}</span>
          <input type="file" class="sr-only" accept="image/jpeg,image/png,image/webp,application/pdf" @change="pickFile" />
        </label>
      </div>

      <p v-if="error" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert">{{ error }}</p>
    </div>
    <template #footer>
      <AppButton variant="secondary" @click="emit('close')">Cancel</AppButton>
      <AppButton :loading="busy" @click="submit">Send concern</AppButton>
    </template>
  </AppModal>
</template>

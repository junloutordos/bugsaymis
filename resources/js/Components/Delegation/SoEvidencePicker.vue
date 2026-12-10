<script setup>
/*
 * The Special Order behind a delegation: tag a released one from Official Issuances, or upload the scan.
 * v-model: { source: 'issuance'|'upload', issuance, number, date, file, filename, size, mime }
 * Files are read as a data URI and sent as JSON (Cloudflare blocks multipart uploads).
 */
import { ref, computed, watch } from 'vue'
import axios from 'axios'
import { ArrowUpTrayIcon, DocumentTextIcon, MagnifyingGlassIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import AppTabs from '@/Components/AppTabs.vue'
import AppInput from '@/Components/AppInput.vue'
import { fmtDate } from '@/Utils/delegation'

const props = defineProps({ modelValue: { type: Object, required: true }, errors: { type: Object, default: () => ({}) } })
const emit = defineEmits(['update:modelValue'])

const MAX = 10 * 1024 * 1024
const set = (patch) => emit('update:modelValue', { ...props.modelValue, ...patch })

const tabs = [{ key: 'issuance', label: 'Tag from Issuances' }, { key: 'upload', label: 'Upload scan' }]
const source = computed({ get: () => props.modelValue.source, set: (v) => set({ source: v }) })

// ── Issuance search ─────────────────────────────────────────────────────────
const q = ref('')
const choices = ref([])
const busy = ref(false)
let timer = null
async function search() {
  busy.value = true
  try { choices.value = (await axios.get(route('delegation.so.issuances'), { params: { q: q.value } })).data.issuances } catch { choices.value = [] } finally { busy.value = false }
}
watch(q, () => { clearTimeout(timer); timer = setTimeout(search, 250) })
search()

// ── Upload ──────────────────────────────────────────────────────────────────
const fileError = ref('')
const input = ref(null)
const dragging = ref(false)

function take(file) {
  fileError.value = ''
  if (!file) return
  if (!['application/pdf', 'image/jpeg', 'image/png'].includes(file.type)) { fileError.value = 'Use a PDF, JPG or PNG scan.'; return }
  if (file.size > MAX) { fileError.value = 'The scan is larger than 10 MB.'; return }
  const reader = new FileReader()
  reader.onload = () => set({ file: reader.result, filename: file.name, size: file.size, mime: file.type })
  reader.onerror = () => { fileError.value = 'That file could not be read. Try again.' }
  reader.readAsDataURL(file)
}
const onDrop = (e) => { dragging.value = false; take(e.dataTransfer?.files?.[0]) }
const size = computed(() => (props.modelValue.size ? `${(props.modelValue.size / 1024 / 1024).toFixed(2)} MB` : ''))
</script>

<template>
  <div class="space-y-4">
    <AppTabs v-model="source" :tabs="tabs" variant="pills" />

    <!-- Tag from Issuances -->
    <div v-if="source === 'issuance'" class="space-y-2">
      <div v-if="modelValue.issuance" class="flex items-start justify-between gap-3 rounded-lg border border-indigo-200 bg-indigo-50/50 px-3 py-2.5">
        <div class="min-w-0">
          <p class="flex items-center gap-1.5 text-sm font-semibold text-slate-900"><DocumentTextIcon class="h-4 w-4 shrink-0 text-indigo-600" />{{ modelValue.issuance.number }}</p>
          <p class="mt-0.5 text-sm text-slate-600">{{ modelValue.issuance.title }}</p>
          <p class="text-xs text-slate-500">Released {{ fmtDate(modelValue.issuance.date) }}</p>
        </div>
        <button type="button" class="rounded-md p-1 text-slate-400 hover:bg-white hover:text-slate-600" aria-label="Choose a different Special Order" @click="set({ issuance: null })"><XMarkIcon class="h-4 w-4" /></button>
      </div>
      <template v-else>
        <div class="relative">
          <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input v-model="q" type="search" placeholder="Search by SO number or title" class="w-full rounded-lg border border-slate-200 bg-white py-2 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
        </div>
        <ul class="max-h-56 divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200 bg-white">
          <li v-for="i in choices" :key="i.id">
            <button type="button" class="flex w-full flex-col px-3 py-2.5 text-left hover:bg-slate-50" @click="set({ issuance: i })">
              <span class="text-sm font-medium text-slate-900">{{ i.number }}</span>
              <span class="text-xs text-slate-500">{{ i.title }} · {{ fmtDate(i.date) }}</span>
            </button>
          </li>
          <li v-if="!choices.length" class="px-3 py-4 text-center text-sm text-slate-500">{{ busy ? 'Searching…' : 'No released Special Order found. Use "Upload scan" if it is not in Issuances yet.' }}</li>
        </ul>
      </template>
      <p v-if="errors.so_issuance_id" class="text-xs text-red-600" role="alert">{{ errors.so_issuance_id }}</p>
    </div>

    <!-- Upload scan -->
    <div v-else class="space-y-4">
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <AppInput :model-value="modelValue.number" label="Special Order number" required placeholder="e.g. SO No. 2026-014" :error="errors.so_number" @update:model-value="set({ number: $event })" />
        <div>
          <label for="so-date" class="mb-1.5 block text-xs font-medium text-slate-600">Special Order date <span class="text-red-500">*</span></label>
          <input id="so-date" :value="modelValue.date" type="date" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" @input="set({ date: $event.target.value })" />
          <p v-if="errors.so_date" class="mt-1 text-xs text-red-600" role="alert">{{ errors.so_date }}</p>
        </div>
      </div>

      <div v-if="!modelValue.file"
           class="flex cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed px-4 py-8 text-center transition-colors"
           :class="dragging ? 'border-indigo-500 bg-indigo-50/60' : 'border-slate-300 bg-slate-50/60 hover:border-indigo-400'"
           role="button" tabindex="0"
           @click="input.click()" @keydown.enter.prevent="input.click()" @dragover.prevent="dragging = true" @dragleave="dragging = false" @drop.prevent="onDrop">
        <ArrowUpTrayIcon class="h-7 w-7 text-indigo-600" />
        <p class="mt-2 text-sm font-medium text-slate-800">Drop the signed Special Order here, or tap to choose</p>
        <p class="mt-0.5 text-xs text-slate-500">PDF, JPG or PNG · up to 10 MB</p>
        <input ref="input" type="file" accept="application/pdf,image/jpeg,image/png" class="sr-only" @change="take($event.target.files[0]); $event.target.value = ''" />
      </div>

      <div v-else class="overflow-hidden rounded-xl border border-slate-200">
        <div class="flex items-center justify-between gap-3 border-b border-slate-100 bg-slate-50 px-3 py-2">
          <p class="truncate text-sm font-medium text-slate-800">{{ modelValue.filename }} <span class="font-normal text-slate-500">· {{ size }}</span></p>
          <button type="button" class="shrink-0 text-xs font-medium text-indigo-600 hover:text-indigo-700" @click="set({ file: '', filename: '', size: 0, mime: '' })">Replace</button>
        </div>
        <iframe v-if="modelValue.mime === 'application/pdf'" :src="modelValue.file" title="Special Order preview" class="h-72 w-full bg-white" />
        <img v-else :src="modelValue.file" alt="Special Order scan" class="max-h-72 w-full bg-white object-contain" />
      </div>
      <p v-if="fileError || errors.so_file" class="text-xs text-red-600" role="alert">{{ fileError || errors.so_file }}</p>
    </div>
  </div>
</template>

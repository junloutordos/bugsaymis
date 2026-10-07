<script setup>
import { ref } from 'vue'
import { ArrowUpTrayIcon, DocumentIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { formatSize } from './meta'

// v-model: [{ id, kind: 'flowchart'|'document', name, size, mime, data_uri, preview }]
const props = defineProps({ modelValue: { type: Array, default: () => [] }, error: { type: String, default: null } })
const emit = defineEmits(['update:modelValue'])

const MAX_FILES = 6
const MAX_BYTES = 4 * 1024 * 1024
const MAX_TOTAL = 14 * 1024 * 1024
const ACCEPT = ['image/png', 'image/jpeg', 'image/webp', 'application/pdf']

const dragging = ref(false)
const problems = ref([])
const input = ref(null)

function read(file) {
  return new Promise((resolve, reject) => {
    const r = new FileReader()
    r.onload = () => resolve(r.result)
    r.onerror = () => reject(new Error('read failed'))
    r.readAsDataURL(file)
  })
}

async function addFiles(fileList) {
  const next = [...props.modelValue]
  problems.value = []
  for (const file of Array.from(fileList)) {
    if (next.length >= MAX_FILES) { problems.value.push(`You can attach up to ${MAX_FILES} files.`); break }
    if (!ACCEPT.includes(file.type)) { problems.value.push(`${file.name}: only PNG, JPEG, WebP or PDF files can be attached.`); continue }
    if (file.size > MAX_BYTES) { problems.value.push(`${file.name}: files must be 4 MB or smaller (this one is ${formatSize(file.size)}).`); continue }
    if (next.reduce((sum, f) => sum + f.size, 0) + file.size > MAX_TOTAL) { problems.value.push(`${file.name}: attachments together must be 14 MB or smaller.`); continue }
    try {
      const data_uri = await read(file)
      next.push({
        id: `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`,
        kind: file.type.startsWith('image/') && !next.some(f => f.kind === 'flowchart') ? 'flowchart' : 'document',
        name: file.name || 'pasted-image.png', size: file.size, mime: file.type, data_uri,
        preview: file.type.startsWith('image/') ? data_uri : null,
      })
    } catch { problems.value.push(`${file.name}: could not be read.`) }
  }
  emit('update:modelValue', next)
}

function onDrop(e) { dragging.value = false; addFiles(e.dataTransfer.files) }
function onPaste(e) {
  const files = Array.from(e.clipboardData?.files ?? [])
  if (files.length) { e.preventDefault(); addFiles(files) }
}
function setKind(id, kind) { emit('update:modelValue', props.modelValue.map(f => f.id === id ? { ...f, kind } : f)) }
function remove(id) { emit('update:modelValue', props.modelValue.filter(f => f.id !== id)) }
</script>

<template>
  <div @paste="onPaste">
    <button
      type="button"
      :class="[
        'flex w-full flex-col items-center justify-center rounded-xl border border-dashed px-4 py-6 text-center transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500',
        dragging ? 'border-indigo-500 bg-indigo-50/60' : 'border-slate-300 bg-slate-50/60 hover:border-slate-400',
      ]"
      @click="input.click()"
      @dragover.prevent="dragging = true"
      @dragleave.prevent="dragging = false"
      @drop.prevent="onDrop"
    >
      <ArrowUpTrayIcon class="h-6 w-6 text-slate-400" />
      <span class="mt-2 text-sm font-medium text-slate-700">Drop your flowchart or documents here</span>
      <span class="mt-0.5 text-xs text-slate-500">or click to browse, or paste an image. PNG, JPEG, WebP or PDF, up to 4 MB each and 14 MB in total.</span>
    </button>
    <input ref="input" type="file" class="hidden" multiple accept="image/png,image/jpeg,image/webp,application/pdf" @change="addFiles($event.target.files); $event.target.value = ''" />

    <ul v-if="problems.length" class="mt-2 space-y-1" role="alert">
      <li v-for="p in problems" :key="p" class="text-xs text-red-600">{{ p }}</li>
    </ul>
    <p v-if="error" class="mt-2 text-xs text-red-600">{{ error }}</p>

    <ul v-if="modelValue.length" class="mt-3 divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white">
      <li v-for="f in modelValue" :key="f.id" class="flex items-center gap-3 p-2.5">
        <img v-if="f.preview" :src="f.preview" :alt="f.name" class="h-11 w-11 shrink-0 rounded-lg border border-slate-200 bg-slate-50 object-cover" />
        <span v-else class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg bg-slate-100"><DocumentIcon class="h-5 w-5 text-slate-400" /></span>
        <div class="min-w-0 flex-1">
          <p class="truncate text-sm font-medium text-slate-800">{{ f.name }}</p>
          <p class="text-xs text-slate-500">{{ formatSize(f.size) }}</p>
        </div>
        <div class="inline-flex rounded-lg bg-slate-100 p-0.5 text-xs" role="group" aria-label="File type">
          <button type="button" :aria-pressed="f.kind === 'flowchart'" :class="['rounded-md px-2 py-1 font-medium', f.kind === 'flowchart' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500']" @click="setKind(f.id, 'flowchart')">Flowchart</button>
          <button type="button" :aria-pressed="f.kind === 'document'" :class="['rounded-md px-2 py-1 font-medium', f.kind === 'document' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500']" @click="setKind(f.id, 'document')">Document</button>
        </div>
        <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600" :aria-label="`Remove ${f.name}`" @click="remove(f.id)"><XMarkIcon class="h-4 w-4" /></button>
      </li>
    </ul>
  </div>
</template>

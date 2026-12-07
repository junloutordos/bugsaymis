<script setup>
// SuperAdmin editor for a release's screenshot slides (app_versions.highlights).
// Images are static files committed under public/whats-new/<version>/ — this form only references their path.
import { PlusIcon, TrashIcon, ArrowUpIcon, ArrowDownIcon } from '@heroicons/vue/24/outline'
import AppButton from '@/Components/AppButton.vue'

const props = defineProps({
  modelValue: { type: Array, default: () => [] },
  errors:     { type: Object, default: () => ({}) },
  version:    { type: String, default: '' },
})
const emit = defineEmits(['update:modelValue'])

const MAX = 8

function blank() {
  return { type: 'image', title: '', body: '', image: `whats-new/${props.version}/`, alt: '', permission: '', route: '', anchor: '', cta: '' }
}
function set(next) { emit('update:modelValue', next) }
function add() { if (props.modelValue.length < MAX) set([...props.modelValue, blank()]) }
function remove(i) { set(props.modelValue.filter((_, idx) => idx !== i)) }
function move(i, dir) {
  const j = i + dir
  if (j < 0 || j >= props.modelValue.length) return
  const next = [...props.modelValue]
  ;[next[i], next[j]] = [next[j], next[i]]
  set(next)
}
function update(i, key, value) {
  set(props.modelValue.map((s, idx) => (idx === i ? { ...s, [key]: value } : s)))
}
const FIELDS = [
  { key: 'title',      label: 'Title',            required: true, max: 80 },
  { key: 'body',       label: 'One-line copy',    max: 300 },
  { key: 'image',      label: 'Image path',       required: true, hint: 'whats-new/<version>/name.webp' },
  { key: 'alt',        label: 'Alt text',         max: 160 },
  { key: 'permission', label: 'Only for permission', hint: 'e.g. hr.leave.approve' },
  { key: 'route',      label: 'Show me: route name', hint: 'e.g. hr.leave.index' },
  { key: 'anchor',     label: 'Show me: data-help anchor', hint: 'e.g. leave-filing' },
  { key: 'cta',        label: 'Button label',     hint: 'Show me' },
]
</script>

<template>
  <div>
    <div class="mb-2 flex items-center justify-between">
      <p class="text-xs font-medium text-slate-600">
        Highlight slides <span class="font-normal text-slate-400">({{ modelValue.length }}/{{ MAX }}, 3–5 recommended)</span>
      </p>
      <AppButton size="sm" variant="secondary" type="button" :disabled="modelValue.length >= MAX" @click="add">
        <PlusIcon class="h-4 w-4" /> Add slide
      </AppButton>
    </div>

    <p v-if="!modelValue.length" class="rounded-lg border border-dashed border-slate-200 p-3 text-xs text-slate-400">
      No slides — the release shows the plain bullet list.
    </p>

    <div v-for="(slide, i) in modelValue" :key="i" class="mb-3 rounded-lg border border-slate-200 p-3">
      <div class="mb-2 flex items-center justify-between">
        <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">Slide {{ i + 1 }}</span>
        <span class="flex gap-1">
          <button type="button" class="rounded p-1 text-slate-400 hover:bg-slate-100" :disabled="i === 0" aria-label="Move up" @click="move(i, -1)"><ArrowUpIcon class="h-4 w-4" /></button>
          <button type="button" class="rounded p-1 text-slate-400 hover:bg-slate-100" :disabled="i === modelValue.length - 1" aria-label="Move down" @click="move(i, 1)"><ArrowDownIcon class="h-4 w-4" /></button>
          <button type="button" class="rounded p-1 text-red-400 hover:bg-red-50" aria-label="Remove slide" @click="remove(i)"><TrashIcon class="h-4 w-4" /></button>
        </span>
      </div>
      <div class="grid gap-2 sm:grid-cols-2">
        <div v-for="f in FIELDS" :key="f.key" :class="f.key === 'body' ? 'sm:col-span-2' : ''">
          <label class="mb-0.5 block text-[11px] font-medium text-slate-500">
            {{ f.label }} <span v-if="f.required" class="text-red-500">*</span>
          </label>
          <input
            :value="slide[f.key]"
            type="text"
            :maxlength="f.max"
            :placeholder="f.hint"
            class="app-input"
            @input="update(i, f.key, $event.target.value)"
          />
          <p v-if="errors[`highlights.${i}.${f.key}`]" class="mt-0.5 text-xs text-red-500">{{ errors[`highlights.${i}.${f.key}`] }}</p>
        </div>
      </div>
    </div>
  </div>
</template>

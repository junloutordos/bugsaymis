<script setup>
import { computed } from 'vue'
import AppButton from '@/Components/AppButton.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AlpRichField from './AlpRichField.vue'
import { plainLength } from '@/Utils/alpRichText'
import { PlusIcon, TrashIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  modelValue: { type: Object, default: () => ({}) },
  disabled: Boolean,
  // Maps a top-level key (e.g. "hazards") to a fixed list of option labels —
  // renders that array field as a real checkbox grid instead of the generic
  // add/remove-textarea list, for form fields that are a fixed checklist on
  // the official document (e.g. PSHS-00-F-DSA-32's 15-item hazard list).
  checklists: { type: Object, default: () => ({}) },
  // Maps a top-level text key to its hard character cap (e.g. { background: 400 }).
  // Capped fields show a live used/remaining counter and refuse input past the cap.
  limits: { type: Object, default: () => ({}) },
  // Top-level keys that use the formatted-text editor instead of a plain textarea.
  richKeys: { type: Array, default: () => [] },
  // Official display order of the fields (stored JSON key order is not reliable).
  order: { type: Array, default: () => [] },
  // { key: { label, hint } } — official section headings and guidance text.
  meta: { type: Object, default: () => ({}) },
  // { key: [{ value, label }] } — fields shown as radio options.
  radios: { type: Object, default: () => ({}) },
})
const orderedEntries = computed(() => {
  const present = Object.keys(props.modelValue || {})
  const first = props.order.filter(k => present.includes(k))
  return [...first, ...present.filter(k => !first.includes(k))].map(key => ({ key, value: props.modelValue[key] }))
})
const emit = defineEmits(['update:modelValue'])
const toggleChecklistItem = (key, item, checked) => {
  const current = props.modelValue[key] || []
  update(key, checked ? [...current, item] : current.filter((existing) => existing !== item))
}

const isRich = (key) => props.richKeys.includes(key)
// Rich fields count visible text only (not markup) and are never truncated mid-markup; saving is blocked while over.
const charCount = (value, key) => isRich(key) ? plainLength(value) : [...String(value ?? '')].length
const clamp = (key, value) => props.limits[key] && !isRich(key) ? [...String(value)].slice(0, props.limits[key]).join('') : value
const remaining = (key, value) => props.limits[key] - charCount(value, key)

const title = (key) => String(key).replaceAll('_', ' ').replace(/\b\w/g, c => c.toUpperCase())
const update = (key, value) => emit('update:modelValue', { ...props.modelValue, [key]: value })
const updateArrayItem = (key, index, value) => {
  const items = [...props.modelValue[key]]
  items[index] = value
  update(key, items)
}
const addArrayItem = (key, items) => update(key, [...items, items.length && typeof items[0] === 'object' ? Object.fromEntries(Object.keys(items[0]).map(field => [field, ''])) : ''])
const removeArrayItem = (key, items, index) => update(key, items.filter((_, itemIndex) => itemIndex !== index))
</script>

<template>
  <div class="space-y-5">
    <div v-for="{ key, value } in orderedEntries" :key="key">
      <p class="mb-1.5 text-xs font-medium text-slate-600">{{ meta[key]?.label || title(key) }}</p>
      <p v-if="meta[key]?.hint" class="-mt-1 mb-1.5 text-xs text-slate-500">{{ meta[key].hint }}</p>
      <div v-if="radios[key]" class="flex flex-wrap gap-2">
        <label
          v-for="option in radios[key]"
          :key="option.value"
          :class="[
            'flex items-center gap-2 rounded-lg border px-3 py-2 text-sm transition-colors',
            modelValue[key] === option.value ? 'border-indigo-500 bg-indigo-50 text-indigo-800' : 'border-slate-200 bg-white text-slate-700',
            disabled ? 'cursor-not-allowed opacity-60' : 'cursor-pointer hover:border-slate-300',
          ]"
        >
          <input type="radio" :name="`radio-${key}`" :value="option.value" :checked="modelValue[key] === option.value" :disabled="disabled" class="h-4 w-4 border-slate-300 text-indigo-600 focus:ring-indigo-500" @change="update(key, option.value)" />
          {{ option.label }}
        </label>
      </div>
      <label
        v-else-if="typeof modelValue[key] === 'boolean'"
        :class="[
          'flex items-center gap-2.5 rounded-lg border border-slate-200 px-3 py-2.5 text-sm text-slate-700 transition-colors',
          disabled ? 'cursor-not-allowed bg-slate-50 text-slate-400' : 'cursor-pointer bg-white hover:border-slate-300',
        ]"
      >
        <input
          type="checkbox"
          :checked="value"
          :disabled="disabled"
          class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
          @change="update(key, $event.target.checked)"
        />
        {{ value ? 'Yes / Included' : 'No / Not completed' }}
      </label>
      <div v-else-if="Array.isArray(value) && checklists[key]" class="grid gap-1.5 sm:grid-cols-2">
        <label
          v-for="item in checklists[key]"
          :key="item"
          :class="[
            'flex items-center gap-2.5 rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-700 transition-colors',
            disabled ? 'cursor-not-allowed bg-slate-50 text-slate-400' : 'cursor-pointer bg-white hover:border-slate-300',
          ]"
        >
          <input
            type="checkbox"
            :checked="value.includes(item)"
            :disabled="disabled"
            class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
            @change="toggleChecklistItem(key, item, $event.target.checked)"
          />
          {{ item }}
        </label>
      </div>
      <div v-else-if="Array.isArray(value)" class="space-y-2">
        <div v-for="(item, index) in value" :key="index" class="flex gap-2 rounded-xl bg-slate-50/80 p-3 ring-1 ring-slate-200/70">
          <div v-if="item && typeof item === 'object'" class="grid min-w-0 flex-1 gap-3 sm:grid-cols-2">
            <template v-for="(_, field) in item" :key="field">
              <template v-if="field === 'level'" />
              <div v-else-if="isRich(key)">
                <p class="mb-1 text-xs font-medium text-slate-600">{{ title(field) }}</p>
                <AlpRichField compact :model-value="item[field]" :disabled="disabled" @update:model-value="updateArrayItem(key, index, { ...item, [field]: $event })" />
              </div>
              <AppTextarea
                v-else
                :model-value="item[field]"
                :label="title(field)"
                :disabled="disabled"
                :rows="2"
                @update:model-value="updateArrayItem(key, index, { ...item, [field]: $event })"
              />
            </template>
            <!-- Each identified risk carries its own Low/Medium/High level (rows saved before this existed have no level key yet). -->
            <AppSelect
              v-if="key === 'mitigations'"
              :model-value="item.level || ''"
              :disabled="disabled"
              label="Risk level"
              @update:model-value="updateArrayItem(key, index, { ...item, level: $event })"
            >
              <option value="low">Low</option>
              <option value="medium">Medium</option>
              <option value="high">High</option>
            </AppSelect>
          </div>
          <AppTextarea
            v-else
            :model-value="item"
            :disabled="disabled"
            :rows="2"
            class="min-w-0 flex-1"
            @update:model-value="updateArrayItem(key, index, $event)"
          />
          <AppIconButton intent="remove" v-if="!disabled" label="Remove entry" @click="removeArrayItem(key, value, index)" />
        </div>
        <AppButton v-if="!disabled" type="button" variant="ghost" size="sm" @click="addArrayItem(key, value)">
          <PlusIcon class="h-4 w-4" />
          Add {{ title(key).toLowerCase() }} entry
        </AppButton>
      </div>
      <template v-else>
        <AlpRichField
          v-if="isRich(key)"
          :model-value="value"
          :disabled="disabled"
          :invalid="limits[key] && remaining(key, value) < 0"
          @update:model-value="update(key, $event)"
        />
        <AppTextarea
          v-else
          :model-value="value"
          :disabled="disabled"
          :rows="limits[key] ? 5 : String(value || '').length > 80 ? 4 : 2"
          @update:model-value="update(key, clamp(key, $event))"
        />
        <p
          v-if="limits[key]"
          :class="['mt-1 text-right text-xs tabular-nums', remaining(key, value) <= 0 ? 'font-semibold text-red-600' : remaining(key, value) <= 40 ? 'text-amber-600' : 'text-slate-500']"
          aria-live="polite"
        >
          {{ charCount(value, key) }} / {{ limits[key] }} characters · {{ Math.max(0, remaining(key, value)) }} remaining
          <span v-if="remaining(key, value) < 0"> · {{ -remaining(key, value) }} over, shorten to save</span>
        </p>
      </template>
    </div>
  </div>
</template>

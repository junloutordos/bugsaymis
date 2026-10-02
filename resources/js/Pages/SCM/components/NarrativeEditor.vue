<script setup>
import { reactive, ref, onBeforeUnmount } from 'vue'
import axios from 'axios'

const props = defineProps({
  packetId: Number, kind: String, studentId: Number, subjectKey: { type: String, default: '' },
  fields: Array, initial: { type: Object, default: () => ({}) }, editable: Boolean,
})

const values = reactive(Object.fromEntries(props.fields.map((f) => [f.key, props.initial?.[f.key] ?? ''])))
const state = ref('idle') // idle | dirty | saving | saved | error
const message = ref('')
let timer = null

async function save() {
  state.value = 'saving'
  try {
    await axios.put(route('scm.packets.narratives.upsert', props.packetId), {
      student_id: props.studentId, kind: props.kind, subject_key: props.subjectKey, fields: { ...values },
    })
    state.value = 'saved'
  } catch (e) {
    state.value = 'error'
    message.value = e.response?.data?.message || 'Could not save. Check your connection and try again.'
  }
}
function changed() {
  if (!props.editable) return
  clearTimeout(timer)
  state.value = 'dirty'
  timer = setTimeout(save, 800)
}
function append(key, text) {
  values[key] = values[key] ? `${values[key]}\n${text}` : text
  changed()
}
onBeforeUnmount(() => {
  if (state.value === 'dirty') { clearTimeout(timer); save() }
})
defineExpose({ append })
</script>

<template>
  <div class="space-y-3">
    <label v-for="f in fields" :key="f.key" class="block text-sm">
      <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ f.label }}</span>
      <textarea v-model="values[f.key]" :rows="f.rows || 2" maxlength="4000" :disabled="!editable"
        class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 disabled:bg-slate-50 disabled:text-slate-600"
        @input="changed" />
    </label>
    <div v-if="editable" class="flex items-center justify-between text-xs">
      <span v-if="state === 'dirty'" class="text-slate-400">Unsaved changes…</span>
      <span v-else-if="state === 'saving'" class="text-slate-500">Saving…</span>
      <span v-else-if="state === 'saved'" class="text-emerald-600">Saved ✓</span>
      <span v-else-if="state === 'error'" class="text-red-600">
        {{ message }} <button class="ml-2 font-medium underline" @click="save">Retry</button>
      </span>
      <span v-else />
    </div>
  </div>
</template>

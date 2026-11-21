<script setup>
/*
 * Group-component contract (Tasks 8-10 components must follow it too):
 *   props: group  - the group object {key, label, settings: [...]} from the page
 *   emits: saved  - after a successful PUT /admin/settings/{group}, with the server's fresh group
 *                   (response.data.group, same shape as the prop). Index.vue patches its local copy
 *                   of `groups` from it, so a remount (tab switch) never shows stale values.
 */
import { ref, watch } from 'vue'
import axios from 'axios'
import Swal from 'sweetalert2'
import AppSwitch from '@/Components/AppSwitch.vue'

const props = defineProps({
  group: { type: Object, required: true },
})
const emit = defineEmits(['saved'])

// Local "draft" per setting: arrays are edited as one-per-line text, datetimes as datetime-local strings.
function toDraft(s) {
  if (s.type === 'array') return (s.value || []).join('\n')
  if (s.type === 'datetime') return toLocalInput(s.value)
  if (s.type === 'bool') return !!s.value
  return s.value ?? ''
}

function toLocalInput(v) {
  if (!v) return ''
  const d = new Date(v)
  if (isNaN(d)) return ''
  const p = (n) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`
}

function fromDraft(s, v) {
  if (s.type === 'array') return String(v).split('\n').map((x) => x.trim()).filter((x) => x !== '')
  if (s.type === 'datetime') return v ? new Date(v).toISOString() : null
  if (s.type === 'int') return v === '' || v === null ? null : Number(v)
  if (s.type === 'string') return v === '' ? null : v
  return v
}

const draft = ref({})
const errors = ref({})
const saving = ref(false)

function reset() {
  const d = {}
  for (const s of props.group.settings) d[s.key] = toDraft(s)
  draft.value = d
  errors.value = {}
}
watch(() => props.group, reset, { immediate: true })

async function save() {
  if (saving.value) return
  saving.value = true
  errors.value = {}
  const payload = {}
  for (const s of props.group.settings) payload[s.key] = fromDraft(s, draft.value[s.key])
  try {
    const { data } = await axios.put(`/admin/settings/${props.group.key}`, payload)
    if (data?.group) emit('saved', data.group)
    Swal.fire({ icon: 'success', title: 'Settings saved', timer: 1800, showConfirmButton: false })
  } catch (e) {
    if (e.response?.status === 422) {
      const raw = e.response.data?.errors || {}
      errors.value = Object.fromEntries(Object.entries(raw).map(([k, v]) => [k, [].concat(v)[0]]))
    } else if (e.response?.status !== 428) {
      Swal.fire({ icon: 'error', title: 'Could not save', text: e.response?.data?.message || 'Please try again.' })
    }
  } finally {
    saving.value = false
  }
}

const inputCls = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500 w-full'
</script>

<template>
  <form class="space-y-5" @submit.prevent="save">
    <div v-for="s in group.settings" :key="s.key">
      <div v-if="s.type === 'bool'" class="flex items-center justify-between gap-4">
        <label class="text-sm font-medium text-slate-700">{{ s.label }}</label>
        <AppSwitch v-model="draft[s.key]" :label="s.label" />
      </div>
      <template v-else>
        <label :for="s.key" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">{{ s.label }}</label>
        <select v-if="s.options" :id="s.key" v-model="draft[s.key]" :class="inputCls">
          <option v-for="o in s.options" :key="o" :value="o">{{ o }}</option>
        </select>
        <textarea v-else-if="s.type === 'array'" :id="s.key" v-model="draft[s.key]" rows="3" :class="inputCls" placeholder="One entry per line" />
        <input v-else-if="s.type === 'datetime'" :id="s.key" v-model="draft[s.key]" type="datetime-local" :class="inputCls" />
        <input v-else-if="s.type === 'int'" :id="s.key" v-model="draft[s.key]" type="number" :class="inputCls" />
        <textarea v-else-if="s.key.endsWith('message') || s.key.endsWith('text')" :id="s.key" v-model="draft[s.key]" rows="3" :class="inputCls" />
        <input v-else :id="s.key" v-model="draft[s.key]" type="text" :class="inputCls" />
      </template>
      <p v-if="errors[s.key]" class="mt-1 text-xs text-red-600">{{ errors[s.key] }}</p>
    </div>
    <div class="flex justify-end">
      <button type="submit" :disabled="saving" class="bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50">
        {{ saving ? 'Saving…' : 'Save changes' }}
      </button>
    </div>
  </form>
</template>

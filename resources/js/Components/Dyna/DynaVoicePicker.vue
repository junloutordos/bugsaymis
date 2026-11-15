<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { CheckIcon, UserCircleIcon } from '@heroicons/vue/24/outline'

/* The voice choice lives with the other voice controls. A change is saved at once and heard from the next session. */
const props = defineProps({ btn: { type: String, default: '' } })
const dyna = computed(() => usePage().props.dyna || {})
const male = ['matthew', 'arjun']
const voices = computed(() => Object.entries(dyna.value.voices || {}).map(([id, label]) => {
  const [name, ...rest] = String(label).split(' · ')
  return { id, name, note: rest.join(' · '), male: male.includes(id) }
}))

const open = ref(false)
const current = ref(dyna.value.voice_id)
const saved = ref(false)
const root = ref(null)

const choose = async (id) => {
  const previous = current.value
  current.value = id
  saved.value = false
  try {
    await axios.patch(route('dyna.web.preferences'), { voice_id: id })
    saved.value = true
  } catch { current.value = previous }
}
const onDoc = (e) => { if (open.value && !root.value?.contains(e.target)) open.value = false }
const onKey = (e) => { if (e.key === 'Escape' && open.value) { open.value = false; e.stopPropagation() } }
onMounted(() => { document.addEventListener('pointerdown', onDoc); document.addEventListener('keydown', onKey, true) })
onBeforeUnmount(() => { document.removeEventListener('pointerdown', onDoc); document.removeEventListener('keydown', onKey, true) })
</script>

<template>
  <div v-if="voices.length" ref="root" class="relative">
    <button type="button" :class="[btn, open ? 'text-indigo-600' : '']" aria-label="Choose Dyna's voice" aria-haspopup="listbox" :aria-expanded="open" @click="open = !open">
      <UserCircleIcon class="h-5 w-5" />
    </button>
    <div v-if="open" class="absolute bottom-full left-1/2 z-20 mb-3 w-72 -translate-x-1/2 overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-[0_18px_50px_-12px_rgba(15,23,42,0.35)]" role="listbox" aria-label="Dyna's voice">
      <p class="px-4 pb-1 pt-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Dyna's voice</p>
      <ul class="max-h-[24rem] overflow-y-auto pb-1">
        <li v-for="v in voices" :key="v.id">
          <button type="button" role="option" :aria-selected="current === v.id" class="flex w-full items-center gap-3 px-4 py-2.5 text-left hover:bg-slate-50 focus:bg-slate-50 focus:outline-none" @click="choose(v.id)">
            <span class="min-w-0 flex-1">
              <span class="block text-sm font-medium text-slate-900">{{ v.name }} <span class="ml-1 rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-slate-500">{{ v.male ? 'Male' : 'Female' }}</span></span>
              <span class="block truncate text-xs text-slate-500">{{ v.note }}</span>
            </span>
            <CheckIcon v-if="current === v.id" class="h-4 w-4 shrink-0 text-indigo-600" />
          </button>
        </li>
      </ul>
      <p class="border-t border-slate-100 px-4 py-2 text-xs text-slate-500" role="status">{{ saved ? 'Saved. You will hear it the next time you start a voice chat.' : 'Applies from your next voice chat.' }}</p>
    </div>
  </div>
</template>

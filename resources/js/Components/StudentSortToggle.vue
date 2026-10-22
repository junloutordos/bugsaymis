<script setup>
import { computed, ref } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import axios from 'axios'

// defaultMode = how this list is ordered when the user has not picked anything yet.
const props = defineProps({ defaultMode: { type: String, default: 'alpha' } })

const page = usePage()
const saving = ref(false)
const mode = computed(() => page.props.auth?.user?.student_list_sort || props.defaultMode)

const OPTIONS = [
  { value: 'alpha', label: 'A–Z' },
  { value: 'sex', label: 'Male / Female' },
]

async function choose(value) {
  if (saving.value || value === mode.value) return
  saving.value = true
  try {
    await axios.post(route('preferences.student-sort'), { mode: value })
    router.reload({ preserveScroll: true, preserveState: true, onFinish: () => { saving.value = false } })
  } catch (e) {
    saving.value = false
  }
}
</script>

<template>
  <div class="inline-flex items-center gap-2 text-xs">
    <span class="font-semibold text-slate-500 uppercase tracking-wide">Sort</span>
    <div class="inline-flex rounded-lg border border-slate-200 bg-white p-0.5" role="group" aria-label="Student list order">
      <button
        v-for="o in OPTIONS"
        :key="o.value"
        type="button"
        :disabled="saving"
        :aria-pressed="mode === o.value"
        class="px-2.5 py-1 rounded-md font-medium transition-colors disabled:opacity-60"
        :class="mode === o.value ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:bg-slate-100'"
        @click="choose(o.value)"
      >{{ o.label }}</button>
    </div>
  </div>
</template>

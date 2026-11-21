<script setup>
/* Contract: prop `group`; emits `saved` with the server's fresh group (PUT /admin/settings/banner). */
import { computed, ref, watch } from 'vue'
import SystemBanner from '@/Components/SystemBanner.vue'
import { inputCls, toLocalInput, fromLocalInput, useGroupSave } from '@/Components/Settings/useGroupSave'

const props = defineProps({ group: { type: Object, required: true } })
const emit = defineEmits(['saved'])

const { errors, saving, save: put } = useGroupSave(() => props.group.key, emit)

const TEXT_MAX = 500
const def = (key) => props.group.settings.find((s) => s.key === key) || {}
const levels = computed(() => def('banner.level').options || ['info', 'warning', 'critical'])

const draft = ref({ text: '', level: 'info', expires: '' })
function reset() {
  draft.value = {
    text: def('banner.text').value ?? '',
    level: def('banner.level').value || 'info',
    expires: toLocalInput(def('banner.expires_at').value),
  }
}
watch(() => props.group, reset, { immediate: true })

const remaining = computed(() => TEXT_MAX - draft.value.text.length)
const hasSaved = computed(() => !!(def('banner.text').value || '').trim())

const segCls = (l) => {
  const on = draft.value.level === l
  const tone = { info: 'bg-indigo-50 text-indigo-900 ring-indigo-300', warning: 'bg-amber-50 text-amber-900 ring-amber-300', critical: 'bg-rose-50 text-rose-900 ring-rose-300' }[l]
  return ['flex-1 px-3 py-2 text-sm font-medium capitalize focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-inset', on ? `${tone} ring-1 ring-inset` : 'bg-white text-slate-600 hover:bg-slate-50']
}

const save = () => put({
  'banner.text': draft.value.text.trim() === '' ? null : draft.value.text,
  'banner.level': draft.value.level,
  'banner.expires_at': fromLocalInput(draft.value.expires),
})

async function clearBanner() {
  if (saving.value) return
  const ok = await put({ 'banner.text': null, 'banner.expires_at': null })
  if (ok) {
    draft.value.text = ''
    draft.value.expires = ''
  }
}
</script>

<template>
  <form class="space-y-6" @submit.prevent="save">
    <div>
      <label for="banner-text" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Banner text</label>
      <textarea id="banner-text" v-model="draft.text" rows="2" :maxlength="TEXT_MAX" :class="inputCls" placeholder="Leave empty to show no banner" />
      <p class="mt-1 text-xs text-slate-500">{{ remaining }} characters left</p>
      <p v-if="errors['banner.text']" class="mt-1 text-xs text-red-600">{{ errors['banner.text'] }}</p>
    </div>

    <div>
      <p id="banner-level-label" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Level</p>
      <div class="flex overflow-hidden rounded-lg border border-slate-200" role="radiogroup" aria-labelledby="banner-level-label">
        <button v-for="l in levels" :key="l" type="button" role="radio" :aria-checked="draft.level === l" :class="segCls(l)" @click="draft.level = l">{{ l }}</button>
      </div>
      <p v-if="errors['banner.level']" class="mt-1 text-xs text-red-600">{{ errors['banner.level'] }}</p>
    </div>

    <div>
      <label for="banner-expires" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Hide automatically after (optional)</label>
      <input id="banner-expires" v-model="draft.expires" type="datetime-local" :class="inputCls" />
      <p class="mt-1 text-xs text-slate-500">Without a date the banner stays until you clear it.</p>
      <p v-if="errors['banner.expires_at']" class="mt-1 text-xs text-red-600">{{ errors['banner.expires_at'] }}</p>
    </div>

    <div>
      <p class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Preview</p>
      <div class="overflow-hidden rounded-lg border border-slate-200">
        <SystemBanner v-if="draft.text.trim()" :text="draft.text.trim()" :level="draft.level" />
        <p v-else class="px-4 py-3 text-sm text-slate-500">No banner will be shown.</p>
      </div>
    </div>

    <div class="flex flex-wrap justify-end gap-2">
      <button type="button" :disabled="saving || (!hasSaved && !draft.text)" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50" @click="clearBanner">Clear banner</button>
      <button type="submit" :disabled="saving" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">
        {{ saving ? 'Saving…' : 'Save changes' }}
      </button>
    </div>
  </form>
</template>

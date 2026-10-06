<script setup>
import { ref, computed, onMounted } from 'vue'
import axios from 'axios'
import { XMarkIcon, EyeSlashIcon, EyeIcon, SparklesIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ periodId: Number, resultId: Number })
const emit = defineEmits(['close', 'changed'])

const data = ref(null)
const positive = ref('')
const suggestions = ref('')
const busy = ref('')
const error = ref('')

const url = (name, extra = []) => route(`cid.teacher-evaluations.${name}`, [props.periodId, props.resultId, ...extra])
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }))

async function load() {
  const { data: d } = await axios.get(url('results.show'))
  data.value = d
  positive.value = d.remarks.positive ?? ''
  suggestions.value = d.remarks.suggestions ?? ''
}
onMounted(load)

async function call(label, fn) {
  busy.value = label
  error.value = ''
  try { await fn(); await load(); emit('changed') }
  catch (e) { error.value = e.response?.data?.message ?? 'Something went wrong.' }
  finally { busy.value = '' }
}

const toggle = (field, c) => call('mod', () => axios.post(url('results.comments', [c.response_id]), { field, hidden: !c.hidden }))
const draft = () => call('draft', () => axios.post(url('results.remarks.draft')))
const save = () => call('save', () => axios.put(url('results.remarks.save'), { remarks_positive: positive.value, remarks_suggestions: suggestions.value }))
const approve = () => call('approve', async () => {
  await axios.put(url('results.remarks.save'), { remarks_positive: positive.value, remarks_suggestions: suggestions.value })
  await axios.post(url('results.remarks.approve'))
})

const STATUS = computed(() => ({ none: 'No remarks', draft: 'Draft', approved: 'Approved' }[data.value?.remarks.status]))
</script>

<template>
  <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" @click.self="emit('close')">
    <aside class="flex h-full w-full max-w-2xl flex-col overflow-y-auto bg-white shadow-2xl">
      <header class="sticky top-0 z-10 flex items-start justify-between gap-4 border-b border-slate-200 bg-white p-5">
        <div v-if="data">
          <h2 class="text-lg font-semibold text-slate-900">{{ data.sheet.teacher }}</h2>
          <p class="text-sm text-slate-500">{{ data.sheet.subject }} · Grade {{ data.sheet.grade_level }} · {{ data.sheet.respondents }} of {{ data.sheet.enrolled }} respondents</p>
        </div>
        <div class="flex items-center gap-3">
          <a :href="route('cid.teacher-evaluations.reports.result', [periodId, resultId])" target="_blank" class="text-sm text-slate-500 underline">Result sheet PDF</a>
          <div v-if="data" class="text-right"><div class="text-xs uppercase tracking-wide text-slate-500">GWA</div><div class="text-2xl font-semibold text-slate-900">{{ fmt(data.sheet.gwa) }}</div></div>
          <button class="rounded-lg p-2 text-slate-400 hover:bg-slate-100" @click="emit('close')"><XMarkIcon class="h-5 w-5" /></button>
        </div>
      </header>

      <div v-if="!data" class="p-6 text-sm text-slate-500">Loading…</div>
      <div v-else class="space-y-8 p-5">
        <p v-if="error" class="rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>

        <section class="space-y-4">
          <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Ratings</h3>
          <div v-for="s in data.sheet.sections" :key="s.id" class="rounded-xl border border-slate-200">
            <div class="flex items-center justify-between bg-slate-50 px-4 py-2.5 text-sm"><span class="font-medium text-slate-800">{{ s.number }}. {{ s.title }}</span><span class="font-semibold text-slate-900">{{ fmt(s.mean) }}</span></div>
            <ul class="divide-y divide-slate-100">
              <li v-for="i in s.items" :key="i.id" class="flex items-center gap-3 px-4 py-2 text-sm">
                <span class="flex-1 text-slate-600">{{ i.number }}. {{ i.text }}</span>
                <div class="h-1.5 w-20 shrink-0 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-500" :style="{ width: ((i.mean ?? 0) / 5) * 100 + '%' }" /></div>
                <span class="w-10 shrink-0 text-right text-slate-800">{{ fmt(i.mean) }}</span>
              </li>
            </ul>
          </div>
        </section>

        <section class="space-y-3">
          <div class="flex items-center justify-between">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Comments</h3>
            <span v-if="data.small" class="rounded-full bg-amber-50 px-2 py-0.5 text-xs text-amber-700">Small class — comments are hidden from the teacher</span>
          </div>
          <div v-for="(label, field) in { strengths: 'Strong points', suggestions: 'Suggestions' }" :key="field">
            <h4 class="mb-2 text-sm font-medium text-slate-800">{{ label }} ({{ data.comments[field].length }})</h4>
            <ul class="space-y-1.5">
              <li v-for="c in data.comments[field]" :key="c.response_id" class="flex items-start gap-2 rounded-lg border px-3 py-2 text-sm" :class="c.hidden ? 'border-slate-200 bg-slate-50 text-slate-400 line-through' : 'border-slate-200 bg-white text-slate-700'">
                <span class="flex-1 whitespace-pre-line">{{ c.text }}</span>
                <button :disabled="busy === 'mod'" class="shrink-0 rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700" :title="c.hidden ? 'Show to teacher' : 'Hide from teacher'" @click="toggle(field, c)">
                  <EyeIcon v-if="c.hidden" class="h-4 w-4" /><EyeSlashIcon v-else class="h-4 w-4" />
                </button>
              </li>
              <li v-if="!data.comments[field].length" class="text-sm text-slate-400">None.</li>
            </ul>
          </div>
        </section>

        <section class="space-y-3">
          <div class="flex items-center justify-between">
            <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Consolidated remarks <span class="ml-2 rounded-full bg-slate-100 px-2 py-0.5 normal-case tracking-normal text-slate-600">{{ STATUS }}</span></h3>
            <button :disabled="!!busy" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-60" @click="draft">
              <SparklesIcon class="h-4 w-4" /> {{ busy === 'draft' ? 'Drafting…' : 'Draft from comments' }}
            </button>
          </div>
          <label class="block text-sm font-medium text-slate-700">Positive remarks
            <textarea v-model="positive" rows="4" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </label>
          <label class="block text-sm font-medium text-slate-700">Suggestions to improve teaching
            <textarea v-model="suggestions" rows="4" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          </label>
          <p class="text-xs text-slate-400">Drafts are written by AI from the visible comments. Review and edit before approving.</p>
          <div class="flex justify-end gap-2">
            <button :disabled="!!busy" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50 disabled:opacity-60" @click="save">Save draft</button>
            <button :disabled="!!busy || (!positive && !suggestions)" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-60" @click="approve">Approve remarks</button>
          </div>
        </section>
      </div>
    </aside>
  </div>
</template>

<script setup>
import { computed, ref, onMounted } from 'vue'
import axios from 'axios'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import { Cog6ToothIcon } from '@heroicons/vue/24/outline'
import { confirmAction } from '@/Composables/useConfirm.js'

const props = defineProps({ schoolYears: Array, schoolYear: Object, quarter: Number, sections: Array, canManage: Boolean, canSummary: Boolean })

const input = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500'
const chip = {
  null: ['Not started', 'bg-slate-100 text-slate-600'],
  draft: ['Draft', 'bg-amber-100 text-amber-800'],
  submitted: ['Submitted', 'bg-sky-100 text-sky-800'],
  checked: ['Checked', 'bg-indigo-100 text-indigo-800'],
  locked: ['Locked', 'bg-emerald-100 text-emerald-800'],
  released: ['Released', 'bg-teal-100 text-teal-800'],
}
const chipKey = (s) => (s.packet?.released ? 'released' : s.packet?.status ?? null)
const releasableCount = computed(() => props.sections.filter((s) => s.packet?.can_release).length)
async function releaseAll() {
  if (!(await confirmAction({ title: 'Release grades?', text: `Release ${releasableCount.value} locked packet(s) for Quarter ${props.quarter} to students and notify them and their parents?`, confirmText: 'Release' }))) return
  router.post(route('scm.release-bulk'), { school_year_id: props.schoolYear.id, quarter: props.quarter }, { preserveScroll: true })
}
const groups = computed(() => {
  const by = {}
  props.sections.forEach((s) => (by[s.level] ??= []).push(s))
  return Object.entries(by).sort((a, b) => a[0] - b[0])
})
const missing = ref({})            // packetId -> {narratives, ratings}
onMounted(async () => {            // sequential on purpose: each call builds a packet from live data
  for (const s of props.sections) {
    if (!s.packet) continue
    try { missing.value[s.packet.id] = (await axios.get(route('scm.packets.completeness', s.packet.id))).data } catch (e) { /* leave blank */ }
  }
})

const progress = computed(() => {
  const total = props.sections.length
  const done = props.sections.filter((s) => ['submitted', 'checked', 'locked'].includes(s.packet?.status)).length
  return { total, done }
})

function go(params) {
  router.get(route('scm.index'), { school_year_id: props.schoolYear.id, quarter: props.quarter, ...params }, { preserveState: true })
}
function generate(s) {
  router.post(route('scm.packets.store'), { section_id: s.id, school_year_id: props.schoolYear.id, quarter: props.quarter })
}
</script>

<template>
  <Head title="SCM Documents" />
  <AdminLayout title="SCM Documents">
    <div class="mx-auto max-w-6xl space-y-6">
      <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
          <h1 class="font-heading text-xl sm:text-2xl font-semibold tracking-tight text-slate-900">SCM Documents</h1>
          <p class="text-sm text-slate-500">Scholarship Committee Meeting packets · {{ progress.done }} of {{ progress.total }} sections submitted</p>
          <div class="mt-2 h-1.5 w-64 max-w-full overflow-hidden rounded-full bg-slate-100">
            <div class="h-full rounded-full bg-indigo-600 transition-all" :style="{ width: (progress.total ? (progress.done / progress.total) * 100 : 0) + '%' }" />
          </div>
        </div>
        <div class="flex items-center gap-2">
          <select :class="input" :value="schoolYear.id" @change="go({ school_year_id: $event.target.value })">
            <option v-for="sy in schoolYears" :key="sy.id" :value="sy.id">S.Y. {{ sy.name }}</option>
          </select>
          <select :class="input" :value="quarter" @change="go({ quarter: $event.target.value })">
            <option v-for="q in 4" :key="q" :value="q">Quarter {{ q }}</option>
          </select>
          <button v-if="releasableCount" class="rounded-lg bg-indigo-600 px-3 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="releaseAll">Release {{ releasableCount }} locked to students</button>
          <Link v-if="canSummary" :href="route('scm.summary-report.index', { school_year_id: schoolYear.id, quarter })"
            class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Summary report</Link>
          <Link v-if="canManage" :href="route('scm.settings.index')" class="rounded-lg border border-slate-200 bg-white p-2 text-slate-500 hover:text-slate-800" title="Settings">
            <Cog6ToothIcon class="h-5 w-5" />
          </Link>
        </div>
      </div>

      <p v-if="$page.props.errors?.packet" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $page.props.errors.packet }}</p>

      <p v-if="!sections.length" class="rounded-xl border border-dashed border-slate-300 p-10 text-center text-sm text-slate-500">
        No sections are available to you for this school year.
      </p>

      <section v-for="[level, list] in groups" :key="level" class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <header class="border-b border-slate-200 bg-slate-50 px-4 py-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Grade {{ level }}</header>
        <ul class="divide-y divide-slate-100">
          <li v-for="s in list" :key="s.id" class="flex items-center justify-between gap-3 px-4 py-3 transition-colors hover:bg-slate-50/70">
            <span class="font-medium text-slate-900">{{ s.name }}</span>
            <span class="flex items-center gap-3">
              <span class="rounded-full px-2.5 py-0.5 text-xs font-medium" :class="chip[chipKey(s)][1]">{{ chip[chipKey(s)][0] }}</span>
              <span v-if="s.packet && missing[s.packet.id]" class="text-xs"
                :class="missing[s.packet.id].narratives + missing[s.packet.id].ratings + missing[s.packet.id].grades ? 'text-red-600' : 'text-emerald-600'">
                {{ missing[s.packet.id].narratives + missing[s.packet.id].ratings + missing[s.packet.id].grades ? `${missing[s.packet.id].narratives} narrative(s), ${missing[s.packet.id].ratings} rating(s), ${missing[s.packet.id].grades} without grades` : 'Complete' }}
              </span>
              <Link v-if="s.packet" :href="route('scm.packets.show', s.packet.id)" class="text-sm font-medium text-indigo-700 hover:underline">Open</Link>
              <button v-else-if="s.can_generate" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-indigo-700" @click="generate(s)">Generate</button>
            </span>
          </li>
        </ul>
      </section>
    </div>
  </AdminLayout>
</template>

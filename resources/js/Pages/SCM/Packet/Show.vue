<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import StatusStepper from './../components/StatusStepper.vue'
import DocTable from './../components/DocTable.vue'
import AttendanceChart from './../components/AttendanceChart.vue'
import NarrativeSection from './../components/NarrativeSection.vue'
import CharacterGrid from './../components/CharacterGrid.vue'
import { ArrowLeftIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  packet: Object, viewModel: Object, blocked: String, abilities: Object, docOrder: Array, docTitles: Object, tables: Object,
})

const primary = 'bg-indigo-600 hover:bg-indigo-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50'
const ghost = 'rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-700 hover:bg-slate-50'

const tab = ref(props.docOrder[0] || null)
const meta = computed(() => props.viewModel?.meta)
const doc = computed(() => (tab.value ? props.viewModel.documents[tab.value] : null))
const tabTables = computed(() => (tab.value ? props.tables?.[tab.value] ?? [] : []))
const frozen = computed(() => props.packet.status !== 'draft')
const busy = ref(false)

function act(name) {
  busy.value = true
  router.post(route(`scm.packets.${name}`, props.packet.id), {}, { preserveScroll: true, onFinish: () => (busy.value = false) })
}
const when = (d) => (d ? new Date(d).toLocaleString('en-PH', { year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')
</script>

<template>
  <Head :title="`SCM — ${meta?.section ?? 'Packet'}`" />
  <AdminLayout title="SCM Documents">
    <div class="mx-auto max-w-7xl space-y-5 p-4 sm:p-6">
      <Link :href="route('scm.index', { school_year_id: packet.school_year_id, quarter: packet.quarter })" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-800">
        <ArrowLeftIcon class="h-4 w-4" /> Command Center
      </Link>

      <div v-if="blocked" class="rounded-xl border border-amber-300 bg-amber-50 p-5 text-sm text-amber-900">
        <div class="font-medium">This packet cannot be built yet</div>
        <p class="mt-1">{{ blocked }}</p>
        <Link v-if="abilities.settings" :href="route('scm.settings.index')" class="mt-2 inline-block text-indigo-700 underline">Open SCM Settings</Link>
      </div>

      <template v-else>
        <div class="flex flex-wrap items-start justify-between gap-4">
          <div>
            <h1 class="text-xl font-semibold text-slate-900">Grade {{ meta.level }} – {{ meta.section }}</h1>
            <p class="text-sm text-slate-500">{{ meta.quarter_label }} · S.Y. {{ meta.school_year }} · Adviser: {{ meta.adviser || '—' }}</p>
          </div>
          <StatusStepper :status="packet.status" />
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3">
          <p class="text-sm" :class="frozen ? 'text-slate-600' : 'text-emerald-700'">
            <template v-if="frozen">Frozen snapshot · submitted {{ when(packet.submitted_at) }}</template>
            <template v-else>Live data — numbers refresh each time you open this page. Submitting freezes them.</template>
          </p>
          <div class="flex flex-wrap gap-2">
            <button v-if="abilities.submit" :class="primary" :disabled="busy" @click="act('submit')">Submit packet</button>
            <button v-if="abilities.check" :class="primary" :disabled="busy" @click="act('check')">Mark as checked</button>
            <button v-if="abilities.lock" :class="primary" :disabled="busy" @click="act('lock')">Lock packet</button>
            <a :href="route('scm.packets.pdf', packet.id)" target="_blank" :class="ghost">Print packet (PDF)</a>
            <a v-if="tab" :href="route('scm.packets.pdf', [packet.id, tab])" target="_blank" :class="ghost">Print this document</a>
            <a :href="route('scm.packets.xlsx', packet.id)" :class="ghost">Download Excel</a>
          </div>
        </div>

        <nav class="flex gap-1 overflow-x-auto border-b border-slate-200">
          <button v-for="k in docOrder" :key="k" class="-mb-px whitespace-nowrap border-b-2 px-3 py-2 text-sm font-medium"
            :class="tab === k ? 'border-indigo-600 text-indigo-700' : 'border-transparent text-slate-500 hover:text-slate-700'"
            @click="tab = k">{{ docTitles[k] }}</button>
        </nav>

        <AttendanceChart v-if="tab === 'attendance_graph'" :months="doc.months" :series="doc.series" />
        <DocTable v-if="!['attendance_graph', 'character_rating'].includes(tab)" :tables="tabTables" />

        <NarrativeSection v-if="['low_grade_report', 'smct_gwa_summary', 'anecdotal_report'].includes(tab)"
          :tab="tab" :doc="doc" :packet-id="packet.id" :editable="abilities.edit"
          :narratives="viewModel.narratives" :context="viewModel.context" />
        <CharacterGrid v-if="tab === 'character_rating'" :key="packet.id" :packet-id="packet.id" :doc="doc" :editable="abilities.edit" />
      </template>
    </div>
  </AdminLayout>
</template>

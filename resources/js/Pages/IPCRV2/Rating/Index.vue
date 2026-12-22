<script setup>
import { computed, reactive, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import EmptyState from '@/Components/EmptyState.vue'
import RatingRow from '@/Components/IPCRV2/Rating/RatingRow.vue'
import { groupRows, progress } from '@/Utils/rowRating.js'

const props = defineProps({
  rows: { type: Array, required: true },
  allowNa: { type: Boolean, default: true },
})

const by = ref('target')
// Unsaved entries, kept here because switching the grouping redraws every row.
const drafts = reactive({})
const groups = computed(() => groupRows(props.rows, by.value))
const done = computed(() => progress(props.rows))
const percent = computed(() => (done.value.total ? Math.round((done.value.done / done.value.total) * 100) : 0))
</script>

<template>
  <Head title="Rows to Rate" />
  <AdminLayout title="Rows to Rate">
    <AppPageHeader title="Rows to Rate" subtitle="IPCR rows waiting for your rating. Each row is saved as you go." />

    <EmptyState v-if="!rows.length" title="Nothing to rate" subtitle="Rows appear here when someone whose work you rate submits their IPCR for rating." />

    <template v-else>
      <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4">
        <div class="min-w-0 flex-1">
          <p class="text-sm font-medium text-slate-900">{{ done.done }} of {{ done.total }} rows done</p>
          <div class="mt-2 h-2 max-w-md rounded-full bg-slate-100" role="progressbar" :aria-valuenow="done.done" aria-valuemin="0" :aria-valuemax="done.total">
            <div class="h-2 rounded-full bg-indigo-600 transition-all" :style="{ width: `${percent}%` }" />
          </div>
        </div>
        <div class="inline-flex rounded-lg border border-slate-200 p-0.5 text-sm">
          <button
            v-for="option in [['target', 'By target'], ['person', 'By person']]" :key="option[0]" type="button" :aria-pressed="by === option[0]"
            class="rounded-md px-3 py-1.5 font-medium" :class="by === option[0] ? 'bg-indigo-600 text-white' : 'text-slate-600'"
            @click="by = option[0]"
          >{{ option[1] }}</button>
        </div>
      </div>

      <section v-for="group in groups" :key="group.key" class="mb-6">
        <h2 class="mb-2 break-words text-xs font-semibold uppercase tracking-wide text-slate-500">{{ group.title }} · {{ progress(group.rows).done }}/{{ group.rows.length }}</h2>
        <div class="space-y-3">
          <RatingRow v-for="row in group.rows" :key="`${row.type}-${row.id}`" :row="row" :drafts="drafts" :allow-na="allowNa" :show-person="by === 'target'" />
        </div>
      </section>
    </template>
  </AdminLayout>
</template>

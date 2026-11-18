<script setup>
import { ref, computed, onMounted } from 'vue'
import axios from 'axios'
import { ChevronDownIcon, EnvelopeIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ periodId: Number })

const rows = ref([])
const loaded = ref(false)
const open = ref(false)
const busy = ref(null)
const error = ref(null)

const failed = computed(() => rows.value.filter((r) => r.email_status === 'failed').length)

async function load() {
  try {
    const { data } = await axios.get(route('cid.teacher-evaluations.deliveries', props.periodId))
    rows.value = data.data
  } finally {
    loaded.value = true
  }
}
onMounted(load)
defineExpose({ load })

async function resend(row) {
  busy.value = row.id
  error.value = null
  try {
    await axios.post(route('cid.teacher-evaluations.deliveries.resend', [props.periodId, row.id]))
    row.email_status = 'queued'
    row.error = null
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Could not queue the resend.'
  } finally {
    busy.value = null
  }
}

const KIND = { teacher: 'Teacher', unit_head: 'Unit head' }
const CHIP = {
  sent: 'bg-emerald-50 text-emerald-700',
  failed: 'bg-rose-50 text-rose-700',
  queued: 'bg-slate-100 text-slate-600',
  skipped: 'bg-amber-50 text-amber-700',
}
const when = (iso) => (iso ? new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—')
</script>

<template>
  <section v-if="loaded && rows.length" class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
    <button class="flex w-full items-center gap-3 px-4 py-3 text-left hover:bg-slate-50" :aria-expanded="open" @click="open = !open">
      <EnvelopeIcon class="h-5 w-5 text-slate-400" />
      <span class="min-w-0 flex-1">
        <span class="block text-sm font-semibold text-slate-900">Release notices</span>
        <span class="block text-xs text-slate-500">{{ rows.length }} notice{{ rows.length === 1 ? '' : 's' }} to teachers and unit heads<template v-if="failed"> · <span class="font-medium text-rose-600">{{ failed }} failed</span></template></span>
      </span>
      <ChevronDownIcon class="h-5 w-5 text-slate-400 transition-transform" :class="open ? 'rotate-180' : ''" />
    </button>

    <div v-if="open" class="border-t border-slate-100">
      <p v-if="error" class="bg-rose-50 px-4 py-2 text-sm text-rose-700">{{ error }}</p>
      <ul class="divide-y divide-slate-100">
        <li v-for="r in rows" :key="r.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
          <div class="min-w-0 flex-1 basis-48">
            <p class="truncate text-sm font-medium text-slate-800">{{ r.recipient }}</p>
            <p class="text-xs text-slate-500">{{ KIND[r.kind] ?? r.kind }} · version {{ r.version }} · {{ when(r.sent_at) }}</p>
            <p v-if="r.error" class="mt-0.5 break-words text-xs text-rose-600">{{ r.error }}</p>
          </div>
          <span class="rounded-full px-2 py-0.5 text-xs font-medium capitalize" :class="CHIP[r.email_status] ?? CHIP.queued">{{ r.email_status }}</span>
          <button
            :disabled="busy === r.id || r.email_status === 'queued'"
            class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50"
            @click="resend(r)"
          >Resend</button>
        </li>
      </ul>
    </div>
  </section>
</template>

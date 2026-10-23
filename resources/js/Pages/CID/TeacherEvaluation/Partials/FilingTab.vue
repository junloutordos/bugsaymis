<script setup>
import { ref, onMounted } from 'vue'
import axios from 'axios'

const props = defineProps({ period: Object })
const MAX = 10 * 1024 * 1024

const checklist = ref(null)
const filing = ref(null)
const busy = ref(false)
const error = ref('')
const confirmForce = ref(false)

const fmt = (iso) => (iso ? new Date(iso).toLocaleString('en-PH', { month: 'long', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' }) : '—')

async function load() {
  const { data } = await axios.get(route('cid.teacher-evaluations.filing', props.period.id))
  checklist.value = data.checklist
  filing.value = data.filing
}
onMounted(load)

async function file(force = false) {
  busy.value = true
  error.value = ''
  try {
    await axios.post(route('cid.teacher-evaluations.filing.file', props.period.id), { force })
    confirmForce.value = false
    await load()
  } catch (e) {
    if (e.response?.data?.incomplete !== undefined && !force) confirmForce.value = true
    else error.value = e.response?.data?.message ?? 'Filing failed.'
  } finally {
    busy.value = false
  }
}

function pickScan(e) {
  const f = e.target.files?.[0]
  if (!f) return
  if (f.size > MAX) { error.value = 'The file is larger than 10 MB.'; return }
  const reader = new FileReader()
  reader.onload = async () => {
    busy.value = true
    error.value = ''
    try { await axios.post(route('cid.teacher-evaluations.filing.scan', props.period.id), { file: reader.result }); await load() }
    catch (err) { error.value = err.response?.data?.message ?? 'Upload failed.' }
    finally { busy.value = false; e.target.value = '' }
  }
  reader.readAsDataURL(f)
}
</script>

<template>
  <div v-if="checklist" class="space-y-5">
    <div class="rounded-xl ring-1 ring-slate-200/70 bg-white p-5 shadow-sm">
      <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Checklist — {{ checklist.teachers }} teachers</h3>
      <ul class="mt-3 space-y-1.5 text-sm">
        <li :class="checklist.unreleased ? 'text-amber-700' : 'text-emerald-700'">{{ checklist.unreleased ? `${checklist.unreleased} result(s) not released yet` : 'All results released' }}</li>
        <li :class="checklist.conference_missing.length ? 'text-amber-700' : 'text-emerald-700'">{{ checklist.conference_missing.length ? `${checklist.conference_missing.length} without a held conference: ${checklist.conference_missing.join(', ')}` : 'Every conference held' }}</li>
        <li :class="checklist.plan_missing.length ? 'text-amber-700' : 'text-emerald-700'">{{ checklist.plan_missing.length ? `${checklist.plan_missing.length} without an approved plan: ${checklist.plan_missing.join(', ')}` : 'Every plan approved' }}</li>
      </ul>
      <div class="mt-4 flex flex-wrap items-center gap-3">
        <button :disabled="busy || period.status !== 'finalized'" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="file(false)">{{ filing ? 'File again (new version)' : 'File under R-13-CID-206' }}</button>
        <span v-if="period.status !== 'finalized'" class="text-xs text-slate-500">Finalize the results first.</span>
      </div>
      <p v-if="error" class="mt-3 rounded-lg bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ error }}</p>
    </div>

    <div v-if="filing" class="space-y-3 rounded-xl ring-1 ring-slate-200/70 bg-white p-5 shadow-sm">
      <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Filed — {{ filing.file_code }} v{{ filing.version }}</h3>
      <p class="text-sm text-slate-600">{{ fmt(filing.filed_at) }}<span v-if="filing.incomplete_count"> · filed with {{ filing.incomplete_count }} incomplete teacher(s)</span></p>
      <p class="text-sm" :class="filing.hr_recipient_count ? 'text-slate-600' : 'text-amber-700'">{{ filing.hr_recipient_count ? `HR notified (${filing.hr_recipient_count} account${filing.hr_recipient_count === 1 ? '' : 's'}) on ${fmt(filing.hr_notified_at)}` : 'No active HR account was found — nobody was notified.' }}</p>
      <div class="flex flex-wrap items-center gap-3">
        <a :href="route('cid.teacher-evaluations.filing.packet', period.id)" target="_blank" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50">Open packet PDF</a>
        <a v-if="filing.has_scan" :href="route('cid.teacher-evaluations.filing.scan.download', period.id)" target="_blank" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm text-slate-700 hover:bg-slate-50">Open signed copy</a>
        <label class="cursor-pointer rounded-lg border border-dashed border-slate-300 px-4 py-2 text-sm text-slate-600 hover:bg-slate-50">{{ filing.has_scan ? 'Replace signed copy' : 'Attach signed copy' }} (PDF/JPEG/PNG, ≤ 10 MB)
          <input type="file" accept="application/pdf,image/jpeg,image/png" class="hidden" @change="pickScan" />
        </label>
      </div>
    </div>

    <div v-if="confirmForce" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 backdrop-blur-sm p-4" @click.self="confirmForce = false">
      <div class="w-full max-w-md space-y-4 rounded-xl bg-white p-6 shadow-xl">
        <h2 class="text-lg font-semibold text-slate-900">File with incomplete follow-up?</h2>
        <p class="text-sm text-slate-600">Some teachers have no held conference or approved plan, or some results are unreleased. The packet will show what exists, and the filing records how many were incomplete. You can file again later.</p>
        <div class="flex justify-end gap-2">
          <button class="rounded-lg px-4 py-2 text-sm text-slate-600 hover:bg-slate-100" @click="confirmForce = false">Not yet</button>
          <button :disabled="busy" class="rounded-lg bg-slate-800 px-4 py-2 text-sm font-medium text-white hover:bg-slate-900 disabled:opacity-60" @click="file(true)">File anyway</button>
        </div>
      </div>
    </div>
  </div>
  <p v-else class="text-sm text-slate-500">Loading…</p>
</template>

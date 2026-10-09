<script setup>
// Approvals Inbox view for Weekly Assessment Trackers: cards grouped by week, multi-select, and a
// one-PIN bulk approve (each section-week still gets its own e-signature).
import { ref, computed } from 'vue'
import axios from 'axios'
import Swal from 'sweetalert2'
import WatSignModal from '@/Pages/ClassRecord/Wat/components/WatSignModal.vue'
import {
  CheckBadgeIcon, DocumentTextIcon, ClockIcon, ExclamationTriangleIcon, Square3Stack3DIcon, XMarkIcon, ArrowRightIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  items:        { type: Array, default: () => [] },
  hasPin:       { type: Boolean, default: false },
  signatureUri: { type: String, default: null },
})
const emit = defineEmits(['open', 'done'])

const selected = ref(new Set())
const showSign = ref(false)
const signing = ref(false)
const signError = ref('')

const groups = computed(() => {
  const map = new Map()
  for (const item of props.items) {
    const key = item.wat?.week_start ?? 'unknown'
    if (!map.has(key)) map.set(key, { key, label: item.wat?.week_label ?? '—', items: [] })
    map.get(key).items.push(item)
  }
  return [...map.values()].sort((a, b) => a.key.localeCompare(b.key))
})

const selectedItems = computed(() => props.items.filter(i => selected.value.has(i.id)))
const stageCounts = computed(() => ({
  acidaa: selectedItems.value.filter(i => i.wat?.stage === 'acidaa').length,
  cid: selectedItems.value.filter(i => i.wat?.stage === 'cid').length,
}))

function toggle(item) {
  const next = new Set(selected.value)
  next.has(item.id) ? next.delete(item.id) : next.add(item.id)
  selected.value = next
}
const groupAllSelected = g => g.items.every(i => selected.value.has(i.id))
function toggleGroup(g) {
  const next = new Set(selected.value)
  const all = groupAllSelected(g)
  g.items.forEach(i => (all ? next.delete(i.id) : next.add(i.id)))
  selected.value = next
}
const clear = () => { selected.value = new Set() }

const initials = n => (n || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase()
function ago(iso) {
  if (!iso) return ''
  const s = Math.max(1, Math.round((Date.now() - new Date(iso).getTime()) / 1000))
  if (s < 3600) return `${Math.max(1, Math.floor(s / 60))}m ago`
  if (s < 86400) return `${Math.floor(s / 3600)}h ago`
  return `${Math.floor(s / 86400)}d ago`
}

const summary = computed(() => [
  { label: 'Selected', value: `${selectedItems.value.length} section-week${selectedItems.value.length === 1 ? '' : 's'}` },
  ...(stageCounts.value.acidaa ? [{ label: 'ACIDAA review', value: String(stageCounts.value.acidaa) }] : []),
  ...(stageCounts.value.cid ? [{ label: 'CID Chief approval', value: String(stageCounts.value.cid) }] : []),
])

async function confirmBulk({ pin }) {
  signing.value = true
  signError.value = ''
  try {
    const { data } = await axios.post(route('approvals.wat-bulk-approve'), { ids: [...selected.value], pin })
    showSign.value = false
    emit('done', data.approved)
    clear()
    if (data.skipped?.length) {
      await Swal.fire({
        icon: data.approved.length ? 'warning' : 'error',
        title: `${data.approved.length} signed, ${data.skipped.length} skipped`,
        html: `<ul style="text-align:left;font-size:13px">${data.skipped.map(s => `<li>#${s.id}: ${s.reason}</li>`).join('')}</ul>`,
      })
    } else {
      Swal.fire({ icon: 'success', title: 'Signed', text: `${data.approved.length} Weekly Assessment Tracker(s) signed.`, timer: 2200, showConfirmButton: false })
    }
  } catch (err) {
    signError.value = err.response?.data?.errors?.pin?.[0] ?? err.response?.data?.message ?? 'Could not sign the selected items.'
  } finally {
    signing.value = false
  }
}
</script>

<template>
  <div class="space-y-6 pb-24">
    <section v-for="g in groups" :key="g.key">
      <div class="mb-3 flex items-center gap-3">
        <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600 ring-1 ring-indigo-100"><Square3Stack3DIcon class="h-4 w-4" /></span>
        <div>
          <h3 class="text-sm font-semibold text-slate-800">Week of {{ g.label }}</h3>
          <p class="text-[11px] text-slate-400">{{ g.items.length }} section{{ g.items.length === 1 ? '' : 's' }} waiting</p>
        </div>
        <div class="flex-1" />
        <button type="button" class="rounded-lg px-2.5 py-1 text-xs font-semibold text-indigo-600 transition hover:bg-indigo-50" @click="toggleGroup(g)">
          {{ groupAllSelected(g) ? 'Clear week' : 'Select week' }}
        </button>
      </div>

      <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
        <article v-for="item in g.items" :key="item.id"
          :class="['group relative overflow-hidden rounded-2xl border bg-white p-4 shadow-sm transition-all duration-200 hover:-translate-y-0.5 hover:shadow-lg',
            selected.has(item.id) ? 'border-indigo-400 ring-2 ring-indigo-500/20' : 'border-slate-200 hover:border-indigo-200']">
          <!-- stage rail -->
          <span :class="['absolute inset-y-0 left-0 w-1', item.wat?.stage === 'cid' ? 'bg-gradient-to-b from-violet-500 to-fuchsia-500' : 'bg-gradient-to-b from-indigo-500 to-sky-500']" />

          <div class="flex items-start gap-3 pl-1.5">
            <label class="mt-0.5 flex h-5 w-5 shrink-0 cursor-pointer items-center justify-center">
              <input type="checkbox" class="peer sr-only" :checked="selected.has(item.id)" :aria-label="`Select ${item.summary}`" @change="toggle(item)" />
              <span class="flex h-5 w-5 items-center justify-center rounded-md border border-slate-300 bg-white transition peer-checked:border-indigo-600 peer-checked:bg-indigo-600 peer-focus-visible:ring-2 peer-focus-visible:ring-indigo-500/40">
                <CheckBadgeIcon v-if="selected.has(item.id)" class="h-3.5 w-3.5 text-white" />
              </span>
            </label>

            <div class="min-w-0 flex-1">
              <div class="flex items-start justify-between gap-2">
                <h4 class="truncate text-sm font-semibold text-slate-900">{{ item.wat?.section_label }}</h4>
                <span v-if="item.overdue" class="inline-flex shrink-0 items-center gap-1 rounded-full bg-rose-50 px-2 py-0.5 text-[10px] font-bold text-rose-600">
                  <ExclamationTriangleIcon class="h-3 w-3" /> Overdue
                </span>
              </div>

              <span :class="['mt-1.5 inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold',
                item.wat?.stage === 'cid' ? 'bg-violet-50 text-violet-700' : 'bg-indigo-50 text-indigo-700']">
                {{ item.status }}
              </span>
              <span v-if="item.wat?.cycle > 1" class="ml-1 text-[10px] text-slate-400">Round {{ item.wat.cycle }}</span>

              <div class="mt-3 flex items-center gap-2">
                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-emerald-400 to-emerald-600 text-[10px] font-bold text-white shadow-sm">{{ initials(item.wat?.coordinator) }}</span>
                <div class="min-w-0 text-xs leading-tight">
                  <p class="truncate font-medium text-slate-700">{{ item.wat?.coordinator ?? '—' }}</p>
                  <p class="flex items-center gap-1 text-slate-400"><ClockIcon class="h-3 w-3" /> Signed {{ ago(item.wat?.coordinator_at) }}</p>
                </div>
              </div>

              <div class="mt-3 flex items-center gap-2">
                <button type="button" class="inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white shadow-sm transition hover:bg-indigo-600 active:scale-[0.98]" @click="emit('open', item)">
                  Review &amp; sign <ArrowRightIcon class="h-3.5 w-3.5 transition-transform group-hover:translate-x-0.5" />
                </button>
                <a :href="item.view_url" target="_blank" rel="noopener" title="Open the printed WAT form (PDF)"
                  class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-slate-200 text-slate-500 transition hover:border-indigo-200 hover:bg-indigo-50 hover:text-indigo-600">
                  <DocumentTextIcon class="h-4 w-4" />
                </a>
              </div>
            </div>
          </div>
        </article>
      </div>
    </section>

    <!-- Floating bulk action bar -->
    <Transition enter-active-class="transition duration-200 ease-out" enter-from-class="translate-y-4 opacity-0" enter-to-class="translate-y-0 opacity-100"
      leave-active-class="transition duration-150 ease-in" leave-from-class="translate-y-0 opacity-100" leave-to-class="translate-y-4 opacity-0">
      <div v-if="selectedItems.length" class="fixed inset-x-0 bottom-6 z-40 mx-auto flex w-[min(92vw,34rem)] items-center gap-3 rounded-2xl border border-white/10 bg-slate-900/95 px-4 py-3 text-white shadow-2xl shadow-slate-900/30 backdrop-blur">
        <span class="flex h-8 min-w-8 items-center justify-center rounded-full bg-indigo-500 px-2 text-sm font-bold">{{ selectedItems.length }}</span>
        <p class="flex-1 text-sm"><span class="font-semibold">selected</span> <span class="text-slate-400">· one PIN signs each</span></p>
        <button type="button" class="rounded-lg p-1.5 text-slate-400 transition hover:bg-white/10 hover:text-white" aria-label="Clear selection" @click="clear"><XMarkIcon class="h-4 w-4" /></button>
        <button type="button" class="inline-flex items-center gap-2 rounded-xl bg-gradient-to-r from-indigo-500 to-violet-500 px-4 py-2 text-sm font-semibold shadow-lg shadow-indigo-600/40 transition hover:from-indigo-400 hover:to-violet-400 active:scale-[0.98]"
          @click="signError = ''; showSign = true">
          <CheckBadgeIcon class="h-4 w-4" /> Approve &amp; sign
        </button>
      </div>
    </Transition>

    <WatSignModal :show="showSign" title="Approve & sign selected" subtitle="Each Weekly Assessment Tracker gets your e-signature"
      :summary="summary" consequence="Items that changed since the coordinator signed, or that you are not the designated signer for, are skipped and reported."
      :has-pin="hasPin" :signature-uri="signatureUri" :loading="signing" :server-error="signError" confirm-label="Sign all"
      tone="emerald" @confirm="confirmBulk" @cancel="showSign = false" />
  </div>
</template>

<script setup>
import { ref, onMounted, watch } from 'vue'
import axios from 'axios'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { ClockIcon, MagnifyingGlassIcon } from '@heroicons/vue/24/outline'

const rows = ref([])
const meta = ref({ current_page: 1, last_page: 1, total: 0 })
const loading = ref(true)
const q = ref('')
const action = ref('')
const open = ref(new Set())
let timer = null

const ACTIONS = {
  'rbac.roles_changed': { label: 'User roles', tone: 'indigo' },
  'rbac.role_permissions_changed': { label: 'Role permissions', tone: 'amber' },
  'rbac.role_created': { label: 'Role created', tone: 'emerald' },
  'rbac.role_updated': { label: 'Role edited', tone: 'slate' },
  'rbac.role_deleted': { label: 'Role deleted', tone: 'rose' },
  'rbac.delegation_created': { label: 'Delegation started', tone: 'emerald' },
  'rbac.delegation_ended': { label: 'Delegation ended', tone: 'slate' },
}
const tones = {
  indigo: 'bg-indigo-50 text-indigo-700 ring-indigo-100', amber: 'bg-amber-50 text-amber-700 ring-amber-100',
  emerald: 'bg-emerald-50 text-emerald-700 ring-emerald-100', slate: 'bg-slate-100 text-slate-600 ring-slate-200', rose: 'bg-rose-50 text-rose-700 ring-rose-100',
}

async function load(page = 1) {
  loading.value = true
  try {
    const { data } = await axios.get('/admin/rbac/audit', { params: { page, q: q.value || undefined, action: action.value || undefined } })
    rows.value = data.data
    meta.value = { current_page: data.current_page, last_page: data.last_page, total: data.total }
  } finally { loading.value = false }
}

watch(action, () => load(1))
watch(q, () => { clearTimeout(timer); timer = setTimeout(() => load(1), 300) })

function summary(r) {
  const n = r.new ?? {}
  if (r.action === 'rbac.roles_changed') return [...(n.added ?? []).map((x) => `+ ${x}`), ...(n.removed ?? []).map((x) => `− ${x}`)]
  if (r.action === 'rbac.role_permissions_changed') return [`+${(n.added ?? []).length} / −${(n.removed ?? []).length} permissions`]
  return []
}
function details(r) {
  const n = r.new ?? {}
  if (r.action === 'rbac.role_permissions_changed') return { Added: n.added ?? [], Removed: n.removed ?? [] }
  if (r.action === 'rbac.roles_changed') return { Before: r.old?.roles ?? [], After: n.roles ?? [] }
  if (r.action === 'rbac.delegation_created' || r.action === 'rbac.delegation_ended') {
    return {
      Modules: n.modules ?? [],
      Period: [`${n.starts_on ?? '?'} → ${n.ends_on ?? 'until ended'}`],
      ...(n.reason ? { Reason: [n.reason] } : {}),
      ...(n.end_reason ? { 'Ended because': [n.end_reason] } : {}),
    }
  }
  return {}
}
const toggle = (id) => { const s = new Set(open.value); s.has(id) ? s.delete(id) : s.add(id); open.value = s }
const fmt = (iso) => new Date(iso).toLocaleString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })

onMounted(() => load())
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-center gap-3 rounded-xl bg-white p-3 shadow-sm ring-1 ring-slate-200/70">
      <div class="relative min-w-[14rem] flex-1">
        <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
        <input v-model="q" type="search" placeholder="Search who, whom or what…" class="app-input pl-9" aria-label="Search audit log" />
      </div>
      <select v-model="action" class="app-input w-auto" aria-label="Filter by event type">
        <option value="">All events</option>
        <option v-for="(a, key) in ACTIONS" :key="key" :value="key">{{ a.label }}</option>
      </select>
      <span class="ml-auto text-xs text-slate-500">{{ meta.total }} event{{ meta.total === 1 ? '' : 's' }}</span>
    </div>

    <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-slate-200/70">
      <div v-if="loading" class="space-y-px" aria-busy="true"><div v-for="n in 6" :key="n" class="h-14 animate-pulse bg-slate-50" /></div>
      <ol v-else-if="rows.length" class="divide-y divide-slate-100">
        <li v-for="r in rows" :key="r.id" class="px-5 py-3.5">
          <div class="flex flex-wrap items-center gap-x-4 gap-y-1.5">
            <span :class="['rounded-full px-2.5 py-0.5 text-xs font-medium ring-1', tones[ACTIONS[r.action]?.tone ?? 'slate']]">{{ ACTIONS[r.action]?.label ?? r.action }}</span>
            <p class="min-w-0 flex-1 text-sm text-slate-700">
              <strong class="font-medium text-slate-900">{{ r.actor }}</strong>
              <template v-if="r.subject"> → <strong class="font-medium text-slate-900">{{ r.subject }}</strong></template>
              <span v-for="s in summary(r)" :key="s" :class="['ml-2 rounded px-1.5 py-0.5 text-xs font-medium', s.startsWith('−') ? 'bg-rose-50 text-rose-700' : s.startsWith('+') ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600']">{{ s }}</span>
            </p>
            <time class="text-xs text-slate-400" :datetime="r.created_at">{{ fmt(r.created_at) }}</time>
            <button v-if="Object.keys(details(r)).length" type="button" class="text-xs font-medium text-indigo-600 hover:underline focus:outline-none focus-visible:underline" :aria-expanded="open.has(r.id)" @click="toggle(r.id)">{{ open.has(r.id) ? 'Hide' : 'Details' }}</button>
          </div>
          <dl v-if="open.has(r.id)" class="mt-3 grid gap-3 rounded-lg bg-slate-50 p-3 text-xs sm:grid-cols-2">
            <div v-for="(items, label) in details(r)" :key="label">
              <dt class="mb-1 font-semibold uppercase tracking-wide text-slate-500">{{ label }}</dt>
              <dd class="flex flex-wrap gap-1"><span v-for="i in items" :key="i" class="rounded bg-white px-1.5 py-0.5 font-mono text-[11px] text-slate-700 ring-1 ring-slate-200">{{ i }}</span><span v-if="!items.length" class="text-slate-400">—</span></dd>
            </div>
          </dl>
        </li>
      </ol>
      <EmptyState v-else title="No access changes recorded yet" subtitle="Role and permission changes made from this page appear here." :icon="ClockIcon" />
      <div v-if="meta.last_page > 1" class="border-t border-slate-100 px-5 py-3">
        <PaginationControl :current-page="meta.current_page" :total-pages="meta.last_page" @prev="load(meta.current_page - 1)" @next="load(meta.current_page + 1)" @page="load($event)" />
      </div>
    </div>
  </div>
</template>

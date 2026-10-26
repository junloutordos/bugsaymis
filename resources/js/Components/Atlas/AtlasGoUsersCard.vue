<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue'
import AppCard from '@/Components/AppCard.vue'
import { timeAgo } from '@/Utils/watchtowerTime'
import {
  DevicePhoneMobileIcon,
  ArrowPathIcon,
  ChevronUpIcon,
  ChevronDownIcon,
  ChevronLeftIcon,
  ChevronRightIcon,
  MagnifyingGlassIcon,
} from '@heroicons/vue/24/outline'

const PER_PAGE = 15

const data     = ref(null)
const loading  = ref(false)
const expanded = ref(true)
const group    = ref('students') // students | parents
const tab      = ref('active')   // active | signed_in | never
const query    = ref('')
const page     = ref(1)
let   poll     = null
let   tick     = null

// Ticks every second so "last seen" never goes stale between polls.
const now = ref(Date.now())
const ago = (iso) => timeAgo(iso, now.value)

async function fetchUsage() {
  loading.value = true
  try {
    const res = await window.axios.get(route('atlas.watchtower.atlasgo-users'))
    data.value = res.data
  } catch {
    // silently skip — non-critical panel
  } finally {
    loading.value = false
  }
}

const groups = [
  { key: 'students', label: 'Students' },
  { key: 'parents', label: 'Parents' },
]

const current = computed(() => data.value?.[group.value] ?? null)
const noun    = computed(() => (group.value === 'students' ? 'students' : 'parents'))

const signedInPct = computed(() => {
  const c = current.value?.counts
  return c?.total ? Math.round((c.signed_in / c.total) * 100) : 0
})

const tabs = computed(() => {
  const users = current.value?.users ?? []
  const count = (fn) => users.filter(fn).length
  return [
    { key: 'active',    label: 'Active',            n: count((u) => u.status === 'online' || u.status === 'recent') },
    { key: 'signed_in', label: 'Signed in',         n: count((u) => u.status !== 'never') },
    { key: 'never',     label: 'Not signed in yet', n: count((u) => u.status === 'never') },
  ]
})

const filtered = computed(() => {
  const q = query.value.trim().toLowerCase()
  return (current.value?.users ?? []).filter((u) => {
    if (tab.value === 'active' && u.status !== 'online' && u.status !== 'recent') return false
    if (tab.value === 'signed_in' && u.status === 'never') return false
    if (tab.value === 'never' && u.status !== 'never') return false
    return !q || u.name.toLowerCase().includes(q)
  })
})

const totalPages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)))
const displayed  = computed(() => {
  const start = (page.value - 1) * PER_PAGE
  return filtered.value.slice(start, start + PER_PAGE)
})

watch([group, tab, query], () => { page.value = 1 })
watch(totalPages, (n) => { if (page.value > n) page.value = n })

const statusStyle = {
  online:    { label: 'Active now',       cls: 'bg-emerald-50 text-emerald-700' },
  recent:    { label: 'Active today',     cls: 'bg-indigo-50 text-indigo-700' },
  signed_in: { label: 'Signed in',        cls: 'bg-slate-100 text-slate-600' },
  never:     { label: 'Not signed in',    cls: 'bg-warning-50 text-warning-700' },
}

function childrenLine(user) {
  const kids = user.children ?? []
  if (!kids.length) return 'No linked student'
  const shown = kids.slice(0, 2).join(' · ')
  return kids.length > 2 ? `${shown} · +${kids.length - 2} more` : shown
}

onMounted(() => {
  fetchUsage()
  poll = setInterval(fetchUsage, 60_000)
  tick = setInterval(() => { now.value = Date.now() }, 1000)
})

onUnmounted(() => {
  clearInterval(poll)
  clearInterval(tick)
})
</script>

<template>
  <AppCard :padded="false">
    <template #header>
      <div class="flex w-full items-center justify-between">
        <div class="flex items-center gap-2 text-[11px] font-semibold text-slate-500 uppercase tracking-wider">
          <DevicePhoneMobileIcon class="h-4 w-4" /> AtlasGo Users
          <span v-if="data" class="normal-case font-normal tracking-normal text-slate-400">
            · refreshed {{ ago(data.refreshed_at) }}
          </span>
        </div>
        <div class="flex items-center gap-1">
          <button
            @click="fetchUsage"
            :disabled="loading"
            class="rounded-md p-1.5 text-slate-400 transition hover:bg-slate-100 hover:text-slate-600 disabled:opacity-40"
            title="Refresh"
          >
            <ArrowPathIcon :class="['h-3.5 w-3.5', loading && 'animate-spin']" />
          </button>
          <button
            @click="expanded = !expanded"
            class="rounded-md p-1.5 text-slate-400 transition hover:bg-slate-100 hover:text-slate-600"
            :title="expanded ? 'Collapse' : 'Expand'"
          >
            <ChevronUpIcon v-if="expanded" class="h-4 w-4" />
            <ChevronDownIcon v-else class="h-4 w-4" />
          </button>
        </div>
      </div>
    </template>

    <div v-show="expanded">
      <div v-if="!data && loading" class="grid grid-cols-2 gap-3 p-5 lg:grid-cols-4">
        <div v-for="i in 4" :key="i" class="h-20 animate-pulse rounded-xl bg-slate-100" />
      </div>

      <template v-else-if="data && current">
        <!-- Students | Parents -->
        <div class="flex items-center justify-between gap-3 px-5 pt-4">
          <div class="inline-flex rounded-lg bg-slate-100 p-0.5">
            <button
              v-for="g in groups"
              :key="g.key"
              @click="group = g.key"
              class="rounded-md px-3.5 py-1 text-xs font-medium transition"
              :class="group === g.key ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700'"
            >{{ g.label }}</button>
          </div>
          <p class="text-xs text-slate-500">{{ current.counts.total.toLocaleString() }} {{ noun }}</p>
        </div>

        <!-- Stat tiles -->
        <div class="grid grid-cols-2 gap-3 p-5 pb-4 lg:grid-cols-4">
          <div class="rounded-xl bg-emerald-50/70 px-4 py-3 ring-1 ring-emerald-100">
            <p class="text-[11px] font-semibold text-emerald-600 uppercase tracking-wider">Active now</p>
            <p class="text-3xl font-semibold tabular-nums text-emerald-700">{{ current.counts.online }}</p>
            <p class="text-[11px] text-emerald-600/70">in the last 5 min</p>
          </div>
          <div class="rounded-xl bg-indigo-50/70 px-4 py-3 ring-1 ring-indigo-100">
            <p class="text-[11px] font-semibold text-indigo-600 uppercase tracking-wider">Active today</p>
            <p class="text-3xl font-semibold tabular-nums text-indigo-700">{{ current.counts.active_24h }}</p>
            <p class="text-[11px] text-indigo-600/70">in the last 24 hours</p>
          </div>
          <div class="rounded-xl bg-slate-50 px-4 py-3 ring-1 ring-slate-200/70">
            <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Signed in</p>
            <p class="text-3xl font-semibold tabular-nums text-slate-800">
              {{ current.counts.signed_in }}<span class="text-lg font-medium text-slate-400"> / {{ current.counts.total }}</span>
            </p>
            <p class="text-[11px] text-slate-500">{{ signedInPct }}% have signed in</p>
          </div>
          <div class="rounded-xl bg-slate-50 px-4 py-3 ring-1 ring-slate-200/70">
            <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Push on</p>
            <p class="text-3xl font-semibold tabular-nums text-slate-800">{{ current.counts.push }}</p>
            <p class="text-[11px] text-slate-500">can receive notifications</p>
          </div>
        </div>

        <!-- Tabs + search -->
        <div class="flex flex-wrap items-center gap-3 border-t border-slate-100 px-5 py-3">
          <div class="relative min-w-[12rem] flex-1">
            <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
            <input
              v-model="query"
              type="search"
              placeholder="Search by name"
              class="w-full rounded-lg border border-slate-200 bg-white py-1.5 pl-9 pr-3 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
            />
          </div>
          <div class="inline-flex rounded-lg bg-slate-100 p-0.5">
            <button
              v-for="t in tabs"
              :key="t.key"
              @click="tab = t.key"
              class="rounded-md px-3 py-1 text-xs font-medium transition"
              :class="tab === t.key ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700'"
            >{{ t.label }} <span class="tabular-nums text-slate-400">{{ t.n }}</span></button>
          </div>
        </div>

        <!-- List -->
        <div v-if="displayed.length" class="divide-y divide-slate-100 border-t border-slate-100">
          <div v-for="user in displayed" :key="user.id" class="flex items-center gap-3.5 px-5 py-3">
            <div class="relative shrink-0">
              <div
                class="flex h-10 w-10 items-center justify-center rounded-full text-xs font-semibold"
                :class="user.status === 'online' ? 'bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200' : 'bg-slate-100 text-slate-600'"
              >{{ user.initials }}</div>
              <span
                v-if="user.status === 'online'"
                class="absolute -bottom-0.5 -right-0.5 h-3 w-3 rounded-full border-2 border-white bg-emerald-500"
                title="Active now"
              />
            </div>

            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-medium text-slate-900">{{ user.name }}</p>
              <p v-if="group === 'parents'" class="mt-0.5 truncate text-[11px] text-slate-400">{{ childrenLine(user) }}</p>
              <p v-else class="mt-0.5 text-[11px] text-slate-400">{{ user.push ? 'Push on' : 'Push off' }}</p>
            </div>

            <div class="shrink-0 text-right">
              <span class="inline-flex rounded-md px-2 py-0.5 text-[11px] font-medium" :class="statusStyle[user.status].cls">
                {{ statusStyle[user.status].label }}
              </span>
              <p class="mt-1 text-[11px] tabular-nums text-slate-400">
                {{ user.last_seen_at ? `Last seen ${ago(user.last_seen_at)}` : 'Never opened' }}
              </p>
              <p v-if="group === 'parents'" class="text-[11px] text-slate-400">{{ user.push ? 'Push on' : 'Push off' }}</p>
            </div>
          </div>
        </div>
        <p v-else class="border-t border-slate-100 px-5 py-8 text-center text-sm text-slate-400">
          {{ query ? `No ${noun} match.` : `No ${noun} in this list.` }}
        </p>

        <!-- Pagination -->
        <div v-if="totalPages > 1" class="flex items-center justify-between border-t border-slate-100 px-5 py-3 text-xs text-slate-500">
          <span class="tabular-nums">Page {{ page }} of {{ totalPages }} · {{ filtered.length }} {{ noun }}</span>
          <div class="flex items-center gap-1">
            <button
              @click="page--"
              :disabled="page === 1"
              class="rounded-md p-1.5 hover:bg-slate-100 disabled:opacity-30"
              title="Previous page"
            ><ChevronLeftIcon class="h-4 w-4" /></button>
            <button
              @click="page++"
              :disabled="page === totalPages"
              class="rounded-md p-1.5 hover:bg-slate-100 disabled:opacity-30"
              title="Next page"
            ><ChevronRightIcon class="h-4 w-4" /></button>
          </div>
        </div>
      </template>
    </div>
  </AppCard>
</template>

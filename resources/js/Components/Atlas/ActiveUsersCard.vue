<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import { timeAgo } from '@/Utils/watchtowerTime'
import {
  UsersIcon,
  ArrowPathIcon,
  ChevronUpIcon,
  ChevronDownIcon,
  MagnifyingGlassIcon,
} from '@heroicons/vue/24/outline'

const data     = ref(null)
const loading  = ref(false)
const expanded = ref(true)
const query    = ref('')
const filter   = ref('all') // all | online | idle
let   poll     = null
let   tick     = null

// Ticks every second so "last seen" never goes stale between polls.
const now = ref(Date.now())

// Per-user drill-down state
const openUserId       = ref(null)
const activityCache    = ref({})   // userId -> activities[]
const activityLoading  = ref(null) // userId currently fetching

async function fetchActiveUsers() {
  loading.value = true
  try {
    const res = await window.axios.get(route('atlas.watchtower.active-users'))
    data.value = res.data
  } catch {
    // silently skip — non-critical panel
  } finally {
    loading.value = false
  }
}

async function toggleUser(user) {
  if (openUserId.value === user.id) {
    openUserId.value = null
    return
  }
  openUserId.value = user.id

  if (activityCache.value[user.id]) return
  activityLoading.value = user.id
  try {
    const res = await window.axios.get(route('atlas.watchtower.user-activity', user.id))
    activityCache.value[user.id] = res.data.activities
  } catch {
    activityCache.value[user.id] = []
  } finally {
    activityLoading.value = null
  }
}

const ago = (iso) => timeAgo(iso, now.value)

const filteredUsers = computed(() => {
  const q = query.value.trim().toLowerCase()
  return (data.value?.users ?? []).filter((u) => {
    if (filter.value === 'online' && !u.is_online) return false
    if (filter.value === 'idle' && u.is_online) return false
    return !q || u.name.toLowerCase().includes(q)
  })
})

const filters = [
  { key: 'all', label: 'All' },
  { key: 'online', label: 'Online' },
  { key: 'idle', label: 'Idle' },
]

const actionBadge = {
  login:   'green',
  logout:  'slate',
  add:     'indigo',
  edit:    'amber',
  approve: 'green',
  decline: 'red',
  delete:  'red',
}

function activityLabel(a) {
  if (!a.subject) return null
  return a.subject_id ? `${a.subject} #${a.subject_id}` : a.subject
}

onMounted(() => {
  fetchActiveUsers()
  poll = setInterval(fetchActiveUsers, 60_000)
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
          <UsersIcon class="h-4 w-4" /> Active Users
          <span v-if="data" class="normal-case font-normal tracking-normal text-slate-400">
            · refreshed {{ ago(data.refreshed_at) }}
          </span>
        </div>
        <div class="flex items-center gap-1">
          <button
            @click="fetchActiveUsers"
            :disabled="loading"
            class="rounded-md p-1.5 text-slate-400 transition hover:bg-slate-100 hover:text-slate-600 disabled:opacity-40"
            title="Refresh"
          >
            <ArrowPathIcon :class="['h-3.5 w-3.5', loading && 'animate-spin']" />
          </button>
          <button
            @click="expanded = !expanded"
            class="rounded-md p-1.5 text-slate-400 transition hover:bg-slate-100 hover:text-slate-600"
          >
            <ChevronUpIcon v-if="expanded" class="h-4 w-4" />
            <ChevronDownIcon v-else class="h-4 w-4" />
          </button>
        </div>
      </div>
    </template>

    <div v-show="expanded">
      <!-- Loading skeleton -->
      <div v-if="!data && loading" class="grid grid-cols-3 gap-3 p-5">
        <div v-for="i in 3" :key="i" class="h-20 animate-pulse rounded-xl bg-slate-100" />
      </div>

      <template v-else-if="data">
        <!-- Stat tiles -->
        <div class="grid grid-cols-3 gap-3 p-5 pb-4">
          <div class="rounded-xl bg-emerald-50/70 px-4 py-3 ring-1 ring-emerald-100">
            <p class="text-[11px] font-semibold text-emerald-600 uppercase tracking-wider">Online now</p>
            <p class="text-3xl font-semibold tabular-nums text-emerald-700">{{ data.counts.now }}</p>
            <p class="text-[11px] text-emerald-600/70">active in the last 5 min</p>
          </div>
          <div class="rounded-xl bg-indigo-50/70 px-4 py-3 ring-1 ring-indigo-100">
            <p class="text-[11px] font-semibold text-indigo-600 uppercase tracking-wider">Recently active</p>
            <p class="text-3xl font-semibold tabular-nums text-indigo-700">{{ data.counts.recent }}</p>
            <p class="text-[11px] text-indigo-600/70">in the last 30 min</p>
          </div>
          <div class="rounded-xl bg-slate-50 px-4 py-3 ring-1 ring-slate-200/70">
            <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Today</p>
            <p class="text-3xl font-semibold tabular-nums text-slate-800">{{ data.counts.today }}</p>
            <p class="text-[11px] text-slate-500">unique users</p>
          </div>
        </div>

        <!-- Search + filter -->
        <div v-if="data.users.length" class="flex flex-wrap items-center gap-3 border-t border-slate-100 px-5 py-3">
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
              v-for="f in filters"
              :key="f.key"
              @click="filter = f.key"
              class="rounded-md px-3 py-1 text-xs font-medium transition"
              :class="filter === f.key ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-500 hover:text-slate-700'"
            >{{ f.label }}</button>
          </div>
        </div>

        <!-- User list -->
        <div v-if="filteredUsers.length" class="max-h-[32rem] divide-y divide-slate-100 overflow-y-auto border-t border-slate-100">
          <div v-for="user in filteredUsers" :key="user.id">
            <button
              @click="toggleUser(user)"
              class="flex w-full items-start gap-3.5 px-5 py-3 text-left transition hover:bg-slate-50"
            >
              <!-- Avatar -->
              <div class="relative mt-0.5 shrink-0">
                <div
                  class="flex h-10 w-10 items-center justify-center rounded-full text-xs font-semibold"
                  :class="user.is_online ? 'bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200' : 'bg-slate-100 text-slate-600'"
                >{{ user.initials }}</div>
                <span
                  v-if="user.is_online"
                  class="absolute -bottom-0.5 -right-0.5 flex h-3 w-3"
                  title="Online now"
                >
                  <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-400 opacity-60" />
                  <span class="relative inline-flex h-3 w-3 rounded-full border-2 border-white bg-emerald-500" />
                </span>
              </div>

              <!-- Info -->
              <div class="min-w-0 flex-1">
                <div class="flex items-center gap-2">
                  <p class="truncate text-sm font-medium text-slate-900">{{ user.name }}</p>
                  <span class="shrink-0 text-xs tabular-nums" :class="user.is_online ? 'font-medium text-emerald-600' : 'text-slate-400'">
                    {{ user.is_online ? 'Active ' : 'Last seen ' }}{{ ago(user.last_seen_at) }}
                  </span>
                </div>
                <p class="mt-0.5 text-[11px] text-slate-400">
                  <span v-if="user.browser">{{ user.browser }}</span>
                  <span v-if="user.ip_address" class="font-mono"> · {{ user.ip_address }}</span>
                </p>
                <!-- Recently visited modules -->
                <div v-if="user.recent_modules?.length" class="mt-2 flex flex-wrap items-center gap-1.5">
                  <span
                    v-for="(m, i) in user.recent_modules.slice(0, 4)"
                    :key="m.key"
                    class="inline-flex items-center gap-1.5 rounded-md px-2 py-0.5 text-[11px]"
                    :class="i === 0 ? 'bg-indigo-50 font-medium text-indigo-700' : 'bg-slate-100 text-slate-600'"
                    :title="`${m.name} · ${ago(m.at)}`"
                  >
                    {{ m.name }}
                    <span class="tabular-nums opacity-60">{{ ago(m.at).replace(' ago', '') }}</span>
                  </span>
                  <span v-if="user.recent_modules.length > 4" class="text-[11px] text-slate-400">
                    +{{ user.recent_modules.length - 4 }} more
                  </span>
                </div>
                <p v-else class="mt-1.5 text-[11px] text-slate-400">No module visits recorded yet</p>
              </div>

              <ChevronDownIcon
                class="mt-2 h-4 w-4 shrink-0 text-slate-300 transition-transform"
                :class="openUserId === user.id && 'rotate-180 text-slate-500'"
              />
            </button>

            <!-- Drill-down -->
            <div v-if="openUserId === user.id" class="space-y-4 bg-slate-50/70 px-5 pb-4 pt-3 pl-[4.75rem]">
              <div v-if="user.recent_modules?.length">
                <p class="mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-500">Modules visited · last 24 h</p>
                <ol class="space-y-1">
                  <li v-for="m in user.recent_modules" :key="m.key" class="flex items-center justify-between gap-3 text-xs">
                    <span class="min-w-0 truncate text-slate-700">{{ m.name }}</span>
                    <span class="shrink-0 tabular-nums text-slate-400">{{ ago(m.at) }}</span>
                  </li>
                </ol>
              </div>

              <div>
                <p class="mb-1.5 text-[11px] font-semibold uppercase tracking-wider text-slate-500">Recent actions</p>
                <div v-if="activityLoading === user.id" class="space-y-1.5 py-1">
                  <div v-for="i in 3" :key="i" class="h-5 animate-pulse rounded bg-slate-100" />
                </div>
                <template v-else>
                  <div v-if="(activityCache[user.id] ?? []).length" class="space-y-1.5">
                    <div
                      v-for="(a, i) in activityCache[user.id]"
                      :key="i"
                      class="flex items-center gap-2 text-xs"
                    >
                      <AppBadge :color="actionBadge[a.action] ?? 'slate'" class="w-16 justify-center shrink-0">
                        {{ a.action }}
                      </AppBadge>
                      <span class="min-w-0 flex-1 truncate text-slate-600" :title="a.path ?? ''">
                        {{ activityLabel(a) ?? a.path ?? '—' }}
                      </span>
                      <span class="shrink-0 tabular-nums text-slate-400">{{ ago(a.time) }}</span>
                    </div>
                  </div>
                  <p v-else class="py-1 text-xs text-slate-400">No recorded actions.</p>
                </template>
              </div>
            </div>
          </div>
        </div>
        <p v-else-if="data.users.length" class="border-t border-slate-100 px-5 py-6 text-center text-sm text-slate-400">
          No users match.
        </p>
        <p v-else class="border-t border-slate-100 px-5 py-6 text-center text-sm text-slate-400">
          No users active in the last 30 minutes.
        </p>
      </template>
    </div>
  </AppCard>
</template>

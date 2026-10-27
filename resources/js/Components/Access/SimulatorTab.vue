<script setup>
import { ref, computed, onMounted } from 'vue'
import axios from 'axios'
import AppButton from '@/Components/AppButton.vue'
import { CheckCircleIcon, XCircleIcon, MagnifyingGlassIcon, BeakerIcon } from '@heroicons/vue/24/solid'

const userQuery = ref('')
const candidates = ref([])
const chosen = ref(null)
const permission = ref('')
const permissionNames = ref([])
const result = ref(null)
const busy = ref(false)
const error = ref('')
let timer = null

onMounted(async () => {
  const { data } = await axios.get('/admin/rbac/permissions-all')
  permissionNames.value = data.flatMap((g) => g.permissions.map((p) => p.name))
})

function searchUsers() {
  clearTimeout(timer)
  chosen.value = null
  result.value = null
  if (userQuery.value.trim().length < 2) { candidates.value = []; return }
  timer = setTimeout(async () => {
    const { data } = await axios.get('/admin/rbac/users', { params: { search: userQuery.value, per_page: 6, scope: 'all' } })
    candidates.value = data.data
  }, 250)
}

function pick(u) { chosen.value = u; userQuery.value = u.name; candidates.value = []; result.value = null }

const canRun = computed(() => chosen.value && permission.value.trim())

async function run() {
  busy.value = true
  error.value = ''
  try {
    const { data } = await axios.post('/admin/rbac/simulate', { user_id: chosen.value.id, permission: permission.value.trim() })
    result.value = data
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Simulation failed.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="mx-auto max-w-3xl space-y-5">
    <div class="rounded-xl bg-white p-6 shadow-sm ring-1 ring-slate-200/70">
      <div class="mb-5 flex items-center gap-3">
        <span class="flex h-10 w-10 items-center justify-center rounded-lg bg-indigo-50"><BeakerIcon class="h-5 w-5 text-indigo-600" aria-hidden="true" /></span>
        <div>
          <h2 class="font-heading text-base font-semibold text-slate-900">Access simulator</h2>
          <p class="text-sm text-slate-500">Check whether someone can do something — and exactly why. Nothing is changed.</p>
        </div>
      </div>

      <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="canRun && run()">
        <div class="relative">
          <label class="app-label" for="sim-user">Person</label>
          <div class="relative">
            <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
            <input id="sim-user" v-model="userQuery" type="text" autocomplete="off" placeholder="Type a name…" class="app-input pl-9" @input="searchUsers" />
          </div>
          <ul v-if="candidates.length" class="absolute z-20 mt-1 w-full overflow-hidden rounded-lg bg-white shadow-lg ring-1 ring-slate-200" role="listbox">
            <li v-for="u in candidates" :key="u.id">
              <button type="button" class="block w-full px-3 py-2 text-left text-sm hover:bg-indigo-50 focus:bg-indigo-50 focus:outline-none" @click="pick(u)">
                <span class="font-medium text-slate-800">{{ u.name }}</span>
                <span class="ml-2 text-xs text-slate-500">{{ u.roles.map((r) => r.name).join(', ') || 'no roles' }}</span>
              </button>
            </li>
          </ul>
        </div>
        <div>
          <label class="app-label" for="sim-perm">Permission</label>
          <input id="sim-perm" v-model="permission" list="sim-perm-list" type="text" autocomplete="off" placeholder="e.g. facilities.dc-approve" class="app-input font-mono text-sm" />
          <datalist id="sim-perm-list"><option v-for="n in permissionNames" :key="n" :value="n" /></datalist>
        </div>
        <div class="sm:col-span-2 flex justify-end">
          <AppButton type="submit" :disabled="!canRun || busy">{{ busy ? 'Checking…' : 'Check access' }}</AppButton>
        </div>
      </form>
      <p v-if="error" class="mt-3 text-sm text-rose-600" role="alert">{{ error }}</p>
    </div>

    <div v-if="result" :class="['rounded-xl p-6 ring-1', result.allowed ? 'bg-emerald-50/60 ring-emerald-200' : 'bg-rose-50/60 ring-rose-200']" aria-live="polite">
      <div class="flex items-start gap-4">
        <component :is="result.allowed ? CheckCircleIcon : XCircleIcon" :class="['h-10 w-10 shrink-0', result.allowed ? 'text-emerald-500' : 'text-rose-500']" aria-hidden="true" />
        <div class="min-w-0 space-y-3">
          <div>
            <p class="text-lg font-semibold" :class="result.allowed ? 'text-emerald-800' : 'text-rose-800'">
              {{ result.allowed ? 'Allowed' : 'Not allowed' }}
            </p>
            <p class="text-sm text-slate-700">{{ result.reason }}</p>
          </div>
          <div class="flex flex-wrap items-center gap-1.5 text-xs">
            <span class="text-slate-500">Roles held:</span>
            <span v-for="r in result.roles" :key="r" class="rounded-full bg-white px-2.5 py-0.5 font-medium text-slate-700 ring-1 ring-slate-200">{{ r }}</span>
            <span v-if="!result.roles.length" class="text-slate-400">none</span>
          </div>
          <div v-if="result.grantable_by.length" class="rounded-lg bg-white/80 p-3 text-sm text-slate-700 ring-1 ring-slate-200">
            To allow this, assign one of: <strong>{{ result.grantable_by.join(', ') }}</strong>.
          </div>
          <div v-if="result.delegations && (result.delegations.covers.length || result.delegations.covered_by.length)" class="rounded-lg bg-white/80 p-3 text-sm text-slate-700 ring-1 ring-slate-200">
            <p class="mb-1 text-xs font-semibold uppercase tracking-wide text-slate-500">Delegations in force</p>
            <p v-for="d in result.delegations.covers" :key="`c${d.id}`">Covers <strong>{{ d.person }}</strong> — {{ d.modules.join(', ') }}<span v-if="d.ends_on"> (until {{ d.ends_on }})</span></p>
            <p v-for="d in result.delegations.covered_by" :key="`b${d.id}`">Covered by <strong>{{ d.person }}</strong> — {{ d.modules.join(', ') }}<span v-if="d.ends_on"> (until {{ d.ends_on }})</span></p>
            <p class="mt-1 text-xs text-slate-500">Delegations give access to someone's records, not extra permissions, so they don't change the answer above.</p>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

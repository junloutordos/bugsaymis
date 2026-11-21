<script setup>
/* Contract: prop `group`; emits `saved` with the server's fresh group (PUT /admin/settings/maintenance). */
import { computed, ref, watch } from 'vue'
import AppSwitch from '@/Components/AppSwitch.vue'
import PersonPicker from '@/Components/Access/PersonPicker.vue'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import { inputCls, toLocalInput, fromLocalInput, linesToArray, useGroupSave } from '@/Components/Settings/useGroupSave'

const props = defineProps({ group: { type: Object, required: true } })
const emit = defineEmits(['saved'])

const { errors, saving, save: put } = useGroupSave(() => props.group.key, emit)

const MESSAGE_MAX = 500
const def = (key) => props.group.settings.find((s) => s.key === key) || {}

const draft = ref({})
const users = ref([])
const confirming = ref(false)
const savedEnabled = ref(false)

function reset() {
  draft.value = {
    enabled: !!def('maintenance.enabled').value,
    message: def('maintenance.message').value ?? '',
    starts: toLocalInput(def('maintenance.starts_at').value),
    ends: toLocalInput(def('maintenance.ends_at').value),
    ips: (def('maintenance.bypass_ips').value || []).join('\n'),
  }
  users.value = (props.group.bypass_users || []).map((u) => ({ id: u.id, name: u.name }))
  savedEnabled.value = !!def('maintenance.enabled').value
  confirming.value = false
}
watch(() => props.group, reset, { immediate: true })

const remaining = computed(() => MESSAGE_MAX - draft.value.message.length)

// Mirrors SystemSettings::maintenanceActive() on the saved values: enabled blocks at once; otherwise a schedule
// blocks only inside [starts_at, ends_at); ends_at alone has no effect.
const status = computed(() => {
  if (savedEnabled.value) return { on: true, note: 'Switched on. Non-administrators are blocked now, whatever the schedule says.' }
  const starts = def('maintenance.starts_at').value
  const ends = def('maintenance.ends_at').value
  if (starts) {
    const now = Date.now()
    const s = new Date(starts).getTime()
    const e = ends ? new Date(ends).getTime() : null
    if (now >= s && (e === null || now < e)) return { on: true, note: 'Active now through its schedule window.' }
    if (now < s) return { on: false, note: `Off. A scheduled window starts ${new Date(starts).toLocaleString('en-PH')}.` }
  }
  return { on: false, note: 'Off. Everyone can use the system.' }
})

function toggle(next) {
  if (next && !savedEnabled.value) {
    confirming.value = true // asked before it can take effect
    return
  }
  confirming.value = false
  draft.value.enabled = next
}

function addUser(u) {
  if (u && !users.value.some((x) => x.id === u.id)) users.value.push({ id: u.id, name: u.name })
}
function removeUser(id) {
  users.value = users.value.filter((u) => u.id !== id)
}

function payload() {
  return {
    'maintenance.enabled': draft.value.enabled,
    'maintenance.message': draft.value.message,
    'maintenance.starts_at': fromLocalInput(draft.value.starts),
    'maintenance.ends_at': fromLocalInput(draft.value.ends),
    'maintenance.bypass_user_ids': users.value.map((u) => u.id),
    'maintenance.bypass_ips': linesToArray(draft.value.ips),
  }
}

async function save() {
  if (saving.value) return
  // Turning ON from an OFF state must go through the confirm panel.
  if (draft.value.enabled && !savedEnabled.value) {
    confirming.value = true
    return
  }
  await put(payload())
}

async function confirmEnable() {
  draft.value.enabled = true
  confirming.value = false
  const ok = await put(payload())
  if (!ok) draft.value.enabled = false
}
</script>

<template>
  <form class="space-y-6" @submit.prevent="save">
    <div :class="['rounded-lg border px-4 py-3', status.on ? 'border-rose-200 bg-rose-50' : 'border-slate-200 bg-slate-50']" role="status">
      <p :class="['text-base font-semibold', status.on ? 'text-rose-800' : 'text-slate-700']">
        Maintenance is {{ status.on ? 'ON' : 'OFF' }}
      </p>
      <p :class="['mt-0.5 text-sm', status.on ? 'text-rose-700' : 'text-slate-500']">{{ status.note }}</p>
    </div>

    <div>
      <div class="flex items-center justify-between gap-4">
        <label class="text-sm font-medium text-slate-700">Enable maintenance mode</label>
        <AppSwitch :model-value="draft.enabled" label="Enable maintenance mode" @update:model-value="toggle" />
      </div>
      <p v-if="errors['maintenance.enabled']" class="mt-1 text-xs text-red-600">{{ errors['maintenance.enabled'] }}</p>
      <div v-if="confirming" class="mt-3 rounded-lg border border-amber-200 bg-amber-50 p-4" role="alertdialog" aria-labelledby="maint-confirm-title">
        <p id="maint-confirm-title" class="text-sm font-semibold text-amber-900">Turn maintenance on?</p>
        <p class="mt-1 text-sm text-amber-800">Non-administrator users will be locked out immediately. Administrators and the bypass list keep access.</p>
        <div class="mt-3 flex flex-wrap gap-2">
          <button type="button" :disabled="saving" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" @click="confirmEnable">
            {{ saving ? 'Saving…' : 'Turn on and save' }}
          </button>
          <button type="button" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="confirming = false">Cancel</button>
        </div>
      </div>
    </div>

    <div>
      <label for="maint-message" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Message shown to users</label>
      <textarea id="maint-message" v-model="draft.message" rows="3" :maxlength="MESSAGE_MAX" :class="inputCls" />
      <p class="mt-1 text-xs text-slate-500">{{ remaining }} characters left</p>
      <p v-if="errors['maintenance.message']" class="mt-1 text-xs text-red-600">{{ errors['maintenance.message'] }}</p>
    </div>

    <div>
      <div class="grid gap-4 sm:grid-cols-2">
        <div>
          <label for="maint-starts" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Starts at (optional)</label>
          <input id="maint-starts" v-model="draft.starts" type="datetime-local" :class="inputCls" />
          <p v-if="errors['maintenance.starts_at']" class="mt-1 text-xs text-red-600">{{ errors['maintenance.starts_at'] }}</p>
        </div>
        <div>
          <label for="maint-ends" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Ends at (optional)</label>
          <input id="maint-ends" v-model="draft.ends" type="datetime-local" :class="inputCls" />
          <p v-if="errors['maintenance.ends_at']" class="mt-1 text-xs text-red-600">{{ errors['maintenance.ends_at'] }}</p>
        </div>
      </div>
      <p class="mt-2 text-xs text-slate-500">
        If the switch above is ON, maintenance blocks immediately and the schedule is ignored. With the switch OFF, a start time blocks only from that time until the end time (or until you change it, if no end is set).
        An end time on its own has no effect.
      </p>
    </div>

    <div>
      <p class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Users who can still sign in</p>
      <ul v-if="users.length" class="mb-2 flex flex-wrap gap-2">
        <li v-for="u in users" :key="u.id" class="inline-flex max-w-full items-center gap-1 rounded-full border border-slate-200 bg-slate-50 py-1 pl-3 pr-1 text-sm text-slate-800">
          <span class="truncate">{{ u.name }}</span>
          <button type="button" class="rounded-full p-1 text-slate-400 hover:bg-slate-200 hover:text-slate-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" :aria-label="`Remove ${u.name}`" @click="removeUser(u.id)">
            <XMarkIcon class="h-4 w-4" aria-hidden="true" />
          </button>
        </li>
      </ul>
      <p v-else class="mb-2 text-sm text-slate-500">No one added.</p>
      <PersonPicker id="maint-bypass-user" label="Add a user" hint="Search by name; pick to add." :error="errors['maintenance.bypass_user_ids'] || ''" :model-value="null" @update:model-value="addUser" />
    </div>

    <div>
      <label for="maint-ips" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">IP addresses that bypass</label>
      <textarea id="maint-ips" v-model="draft.ips" rows="3" placeholder="One per line" :class="inputCls" />
      <p class="mt-1 text-xs text-slate-500">One per line. IPv4/IPv6 or CIDR, e.g. 203.0.113.0/24</p>
      <p v-if="errors['maintenance.bypass_ips']" class="mt-1 text-xs text-red-600">{{ errors['maintenance.bypass_ips'] }}</p>
    </div>

    <p class="rounded-lg bg-slate-50 px-4 py-3 text-sm text-slate-600">
      Always exempt, whatever is set here: Administrators, device and biometric APIs, and the health check.
    </p>

    <div class="flex justify-end">
      <button type="submit" :disabled="saving" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">
        {{ saving ? 'Saving…' : 'Save changes' }}
      </button>
    </div>
  </form>
</template>

<script setup>
/* Contract: prop `group`; emits `saved` with the server's fresh group (PUT /admin/settings/security). */
import { computed, ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import { ExclamationTriangleIcon, ShieldCheckIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'
import { inputCls, useGroupSave } from '@/Components/Settings/useGroupSave'

const props = defineProps({ group: { type: Object, required: true } })
const emit = defineEmits(['saved'])

const { errors, saving, save: put } = useGroupSave(() => props.group.key, emit)

const LIFETIME = { min: 15, max: 1440 }
const IDLE = { min: 5, max: 480 }
// Literal URL: ziggy.js is stale for this route.
const MFA_POLICY_URL = '/admin/mfa-policy'

const def = (key) => props.group.settings.find((s) => s.key === key) || {}

const draft = ref({ lifetime: '', idle: '' })
const savedLifetime = ref(null)
function reset() {
  draft.value = {
    lifetime: def('security.session_lifetime_minutes').value ?? '',
    idle: def('security.idle_timeout_minutes').value ?? '',
  }
  savedLifetime.value = def('security.session_lifetime_minutes').value ?? null
}
watch(() => props.group, reset, { immediate: true })

const asNumber = (v) => (v === '' || v === null || v === undefined || isNaN(Number(v)) ? null : Number(v))

/** 150 -> "2 hours 30 minutes", 1440 -> "24 hours (1 day)". */
function human(minutes) {
  if (minutes === null || minutes <= 0) return ''
  const h = Math.floor(minutes / 60)
  const m = minutes % 60
  const parts = []
  if (h) parts.push(`${h} hour${h === 1 ? '' : 's'}`)
  if (m) parts.push(`${m} minute${m === 1 ? '' : 's'}`)
  return parts.join(' ') + (minutes === 1440 ? ' (1 day)' : '')
}

const lifetimeNum = computed(() => asNumber(draft.value.lifetime))
const idleNum = computed(() => asNumber(draft.value.idle))
const lifetimeHint = computed(() => (lifetimeNum.value ? `= ${human(lifetimeNum.value)}` : ''))
const idleHint = computed(() => (idleNum.value ? `= ${human(idleNum.value)}` : 'Disabled'))
const shortening = computed(() => savedLifetime.value !== null && lifetimeNum.value !== null && lifetimeNum.value < savedLifetime.value)
const idleBeyondLifetime = computed(() => idleNum.value !== null && lifetimeNum.value !== null && idleNum.value > lifetimeNum.value)

const save = () => put({
  'security.session_lifetime_minutes': lifetimeNum.value ?? draft.value.lifetime,
  'security.idle_timeout_minutes': idleNum.value,
})
</script>

<template>
  <form class="space-y-6" @submit.prevent="save">
    <div>
      <label for="sec-lifetime" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Session lifetime (minutes)</label>
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <input id="sec-lifetime" v-model="draft.lifetime" type="number" inputmode="numeric" :min="LIFETIME.min" :max="LIFETIME.max" step="1" required :class="[inputCls, 'sm:max-w-[10rem]']" aria-describedby="sec-lifetime-help" />
        <span class="text-sm text-slate-600" aria-live="polite">{{ lifetimeHint }}</span>
      </div>
      <p id="sec-lifetime-help" class="mt-1 text-xs text-slate-500">
        How long a browser session stays valid without a request, from {{ LIFETIME.min }} minutes to {{ LIFETIME.max / 60 }} hours. Mobile app sign-ins are not affected.
      </p>
      <p v-if="errors['security.session_lifetime_minutes']" class="mt-1 text-xs text-red-600">{{ errors['security.session_lifetime_minutes'] }}</p>
    </div>

    <div>
      <label for="sec-idle" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500">Idle timeout (minutes)</label>
      <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <input id="sec-idle" v-model="draft.idle" type="number" inputmode="numeric" :min="IDLE.min" :max="IDLE.max" step="1" placeholder="Off" :class="[inputCls, 'sm:max-w-[10rem]']" aria-describedby="sec-idle-help" />
        <span class="text-sm text-slate-600" aria-live="polite">{{ idleHint }}</span>
      </div>
      <p id="sec-idle-help" class="mt-1 text-xs text-slate-500">
        Leave empty to turn off. When set ({{ IDLE.min }}–{{ IDLE.max }} minutes), a continuous browser session with no activity for that long is signed out
        and the person must sign in again. This is separate from the session lifetime above. Any page request counts as activity, so a page that refreshes itself keeps its session open.
      </p>
      <p v-if="idleBeyondLifetime" class="mt-1 text-xs text-amber-700">
        Longer than the session lifetime, so the session ends first and this limit has no effect. Set it to {{ lifetimeNum }} minutes or less.
      </p>
      <p v-if="errors['security.idle_timeout_minutes']" class="mt-1 text-xs text-red-600">{{ errors['security.idle_timeout_minutes'] }}</p>
    </div>

    <div :class="['flex gap-3 rounded-lg border px-4 py-3', shortening ? 'border-amber-200 bg-amber-50' : 'border-slate-200 bg-slate-50']" role="note">
      <ExclamationTriangleIcon :class="['mt-0.5 h-5 w-5 shrink-0', shortening ? 'text-amber-600' : 'text-slate-400']" aria-hidden="true" />
      <p :class="['text-sm', shortening ? 'text-amber-900' : 'text-slate-600']">
        These limits apply to everyone as soon as you save. Shortening them can sign people out at their next request, including you.
      </p>
    </div>

    <Link :href="MFA_POLICY_URL" class="flex items-center gap-3 rounded-lg border border-slate-200 bg-white px-4 py-3 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
      <ShieldCheckIcon class="h-5 w-5 shrink-0 text-indigo-600" aria-hidden="true" />
      <span class="min-w-0 flex-1">
        <span class="block text-sm font-medium text-slate-800">Two-factor authentication</span>
        <span class="block text-xs text-slate-500">Two-factor enforcement is managed separately, on the MFA policy page.</span>
      </span>
      <ChevronRightIcon class="h-4 w-4 shrink-0 text-slate-400" aria-hidden="true" />
    </Link>

    <div class="flex justify-end">
      <button type="submit" :disabled="saving" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">
        {{ saving ? 'Saving…' : 'Save changes' }}
      </button>
    </div>
  </form>
</template>

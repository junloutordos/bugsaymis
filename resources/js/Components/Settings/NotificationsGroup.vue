<script setup>
import AppButton from '@/Components/AppButton.vue'
/* Contract: prop `group`; emits `saved` with the server's fresh group (PUT /admin/settings/notifications). */
import { computed, ref, watch } from 'vue'
import { EnvelopeIcon } from '@heroicons/vue/24/outline'
import { useGroupSave } from '@/Components/Settings/useGroupSave'

const props = defineProps({ group: { type: Object, required: true } })
const emit = defineEmits(['saved'])

const { errors, saving, save: put } = useGroupSave(() => props.group.key, emit)

const KEY = 'notifications.email_enabled'
const def = computed(() => props.group.settings.find((s) => s.key === KEY) || {})

const ALERTS_KEY = 'notifications.error_alerts'
const alertsDef = computed(() => props.group.settings.find((s) => s.key === ALERTS_KEY) || {})
const savedAlerts = computed(() => alertsDef.value.value === true)
const alerts = ref(false)

const enabled = ref(true)
const confirming = ref(false)
function reset() {
  enabled.value = def.value.value !== false
  alerts.value = savedAlerts.value
  confirming.value = false
}
watch(() => props.group, reset, { immediate: true })

const savedEnabled = computed(() => def.value.value !== false)
const dirty = computed(() => enabled.value !== savedEnabled.value || alerts.value !== savedAlerts.value)

function toggle() {
  if (saving.value) return
  if (enabled.value) {
    // ON -> OFF needs an inline confirmation before it can be saved.
    confirming.value = true
    return
  }
  enabled.value = true
  confirming.value = false
}
function confirmOff() {
  enabled.value = false
  confirming.value = false
}

const save = () => put({ [KEY]: enabled.value, [ALERTS_KEY]: alerts.value })
</script>

<template>
  <form class="space-y-6" @submit.prevent="save">
    <div :class="['flex items-start gap-3 rounded-lg border px-4 py-3', savedEnabled ? 'border-slate-200 bg-white' : 'border-rose-200 bg-rose-50']" role="status">
      <EnvelopeIcon :class="['mt-0.5 h-5 w-5 shrink-0', savedEnabled ? 'text-indigo-600' : 'text-rose-600']" aria-hidden="true" />
      <p :class="['text-sm font-medium', savedEnabled ? 'text-slate-800' : 'text-rose-900']">
        {{ savedEnabled ? 'Email is ON' : 'Email is OFF — all outgoing email is being dropped' }}
      </p>
    </div>

    <div class="flex items-center justify-between gap-4">
      <div class="min-w-0">
        <span id="mail-switch-label" class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Outgoing email</span>
        <p id="mail-switch-state" class="mt-1 text-sm text-slate-700">{{ enabled ? 'On — emails are sent normally' : 'Off — emails are dropped' }}</p>
      </div>
      <button type="button" role="switch" :aria-checked="enabled" aria-labelledby="mail-switch-label" aria-describedby="mail-switch-state" :disabled="saving"
        :class="['relative inline-flex h-7 w-12 shrink-0 items-center rounded-full transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2 disabled:opacity-50', enabled ? 'bg-indigo-600' : 'bg-slate-300']"
        @click="toggle">
        <span :class="['inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform', enabled ? 'translate-x-6' : 'translate-x-1']" />
      </button>
    </div>
    <p v-if="errors[KEY]" class="text-xs text-red-600">{{ errors[KEY] }}</p>

    <div v-if="confirming" class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3" role="alertdialog" aria-labelledby="mail-confirm-text">
      <p id="mail-confirm-text" class="text-sm text-rose-900">
        Turn email off? From the moment you save, the system sends no email to anyone. These are all dropped, not queued, and are not sent later when email is switched back on:
      </p>
      <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-rose-900">
        <li>SOS and emergency alert emails</li>
        <li>Account-security emails: suspension notices, MFA reset, signature proof codes, mobile email verification</li>
        <li>All other email</li>
      </ul>
      <div class="mt-3 flex flex-wrap gap-2">
        <button type="button" class="rounded-lg bg-rose-600 px-4 py-2 text-sm font-medium text-white hover:bg-rose-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-500" @click="confirmOff">Turn email off</button>
        <button type="button" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="confirming = false">Keep email on</button>
      </div>
    </div>

    <div class="space-y-2 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="note">
      <p class="font-medium">While email is off, every email is dropped, not queued for later. Switching email back on does not send what was missed.</p>
      <p class="font-medium">
        This includes SOS and emergency alert emails and account-security emails: suspension and reinstatement notices, two-factor reset notices,
        signature proof codes, and mobile email verification. Nothing is exempt.
      </p>
      <p>The change takes effect for everyone within about a minute. In-app notifications are not affected.</p>
    </div>

    <div class="flex items-center justify-between gap-4 border-t border-slate-200 pt-4">
      <div class="min-w-0">
        <span id="alerts-switch-label" class="block text-xs font-semibold uppercase tracking-wide text-slate-500">Error alerts to MIS</span>
        <p id="alerts-switch-state" class="mt-1 text-sm text-slate-700">
          {{ alerts ? 'On — MIS is emailed about new or repeating errors and failed jobs, checked every 10 minutes' : 'Off — errors are recorded but nobody is emailed' }}
        </p>
        <p v-if="alerts && !enabled" class="mt-1 text-sm text-rose-700">Outgoing email is off, so these alerts will not arrive.</p>
      </div>
      <button type="button" role="switch" :aria-checked="alerts" aria-labelledby="alerts-switch-label" aria-describedby="alerts-switch-state" :disabled="saving"
        :class="['relative inline-flex h-7 w-12 shrink-0 items-center rounded-full transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2 disabled:opacity-50', alerts ? 'bg-indigo-600' : 'bg-slate-300']"
        @click="alerts = !alerts">
        <span :class="['inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform', alerts ? 'translate-x-6' : 'translate-x-1']" />
      </button>
    </div>
    <p v-if="errors[ALERTS_KEY]" class="text-xs text-red-600">{{ errors[ALERTS_KEY] }}</p>

    <div class="flex justify-end">
      <AppButton type="submit" :disabled="saving || !dirty">
        {{ saving ? 'Saving…' : 'Save changes' }}
      </AppButton>
    </div>
  </form>
</template>

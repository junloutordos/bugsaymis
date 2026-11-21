<script setup>
import { ref, computed, watch } from 'vue'
import axios from 'axios'

const props = defineProps({ user: { type: Object, default: null }, open: { type: Boolean, default: false } })
const emit = defineEmits(['close', 'done'])

const reason = ref('')
const until = ref('')
const busy = ref(false)
const errors = ref({})
const message = ref('')
const confirmingUnsuspend = ref(false)

const isUnsuspend = computed(() => !!props.user?.is_suspended)

const tomorrow = computed(() => {
  const d = new Date()
  d.setDate(d.getDate() + 1)
  const pad = (n) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
})

const fmt = (iso) => new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })

watch(() => props.open, (v) => {
  if (v) {
    reason.value = ''
    until.value = ''
    errors.value = {}
    message.value = ''
    confirmingUnsuspend.value = false
  }
})

async function submit() {
  busy.value = true
  errors.value = {}
  message.value = ''
  try {
    if (isUnsuspend.value) {
      await axios.post(`/admin/users/${props.user.id}/unsuspend`)
    } else {
      await axios.post(`/admin/users/${props.user.id}/suspend`, {
        reason: reason.value,
        until: until.value || null,
      })
    }
    emit('done', { user: props.user, unsuspended: isUnsuspend.value })
  } catch (e) {
    if (e.response?.status === 422) {
      errors.value = e.response.data.errors ?? {}
      message.value = Object.keys(errors.value).length ? '' : (e.response.data.message ?? '')
    } else if (e.response?.status !== 428) {
      message.value = e.response?.data?.message ?? 'Could not complete the request.'
    }
  } finally {
    busy.value = false
  }
}

const firstError = (k) => errors.value[k]?.[0]
// Errors the server raises that are not tied to one of our two fields (e.g. "cannot suspend yourself").
const otherErrors = computed(() => Object.entries(errors.value).filter(([k]) => k !== 'reason' && k !== 'until').map(([, v]) => v[0]))
</script>

<template>
  <Teleport to="body">
    <div v-if="open && user" class="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/40 p-0 sm:items-center sm:p-4" @click.self="emit('close')" @keydown.esc="emit('close')">
      <div class="max-h-[100dvh] w-full overflow-y-auto rounded-t-2xl bg-white p-5 shadow-xl sm:max-w-md sm:rounded-2xl" role="dialog" aria-modal="true" :aria-label="isUnsuspend ? 'Unsuspend account' : 'Suspend account'">
        <h2 class="text-base font-semibold text-slate-900">{{ isUnsuspend ? 'Unsuspend' : 'Suspend' }} {{ user.name }}</h2>

        <template v-if="isUnsuspend">
          <p class="mt-2 text-sm text-slate-600">
            Suspended {{ user.suspended_until ? `until ${fmt(user.suspended_until)}` : 'indefinitely' }}.
          </p>
          <p v-if="user.suspension_reason" class="mt-1 break-words text-sm text-slate-500">Reason: {{ user.suspension_reason }}</p>
          <p v-if="confirmingUnsuspend" class="mt-4 rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700 ring-1 ring-slate-200">
            Restore access for {{ user.name }} now? They will be able to sign in again.
          </p>
        </template>

        <template v-else>
          <p class="mt-2 text-sm text-slate-600">They will be signed out and unable to sign in until the suspension ends or you lift it.</p>
          <label class="mt-4 block text-xs font-semibold uppercase tracking-wide text-slate-500" for="suspend-reason">Reason (required)</label>
          <textarea id="suspend-reason" v-model="reason" rows="3" maxlength="1000" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          <p v-if="firstError('reason')" class="mt-1 text-sm text-rose-700" role="alert">{{ firstError('reason') }}</p>

          <label class="mt-4 block text-xs font-semibold uppercase tracking-wide text-slate-500" for="suspend-until">Ends on (optional)</label>
          <input id="suspend-until" v-model="until" type="date" :min="tomorrow" class="mt-1 w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
          <p class="mt-1 text-xs text-slate-500">Leave blank to suspend indefinitely.</p>
          <p v-if="firstError('until')" class="mt-1 text-sm text-rose-700" role="alert">{{ firstError('until') }}</p>
        </template>

        <p v-for="m in otherErrors" :key="m" class="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700 ring-1 ring-rose-200" role="alert">{{ m }}</p>
        <p v-if="message" class="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700 ring-1 ring-rose-200" role="alert">{{ message }}</p>

        <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="rounded-lg border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" :disabled="busy" @click="emit('close')">Cancel</button>
          <button v-if="isUnsuspend && !confirmingUnsuspend" type="button" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700" @click="confirmingUnsuspend = true">Unsuspend</button>
          <button v-else type="button" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50" :disabled="busy || (!isUnsuspend && !reason.trim())" @click="submit">
            {{ busy ? 'Working…' : (isUnsuspend ? 'Confirm unsuspend' : 'Confirm suspend') }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

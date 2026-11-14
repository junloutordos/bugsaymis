<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { usePage, router } from '@inertiajs/vue3'
import { EyeIcon } from '@heroicons/vue/24/outline'
import axios from 'axios'
import { leaveViewAs } from '@/Composables/useImpersonation'
import { promptReason, notifyError, notifySuccess, errorMessage } from '@/Composables/useConfirm'

const page = usePage()
const info = computed(() => page.props.impersonating)

const now = ref(Date.now())
let timer = null
const remaining = computed(() => {
  if (!info.value?.expires_at) return null
  const ms = new Date(info.value.expires_at).getTime() - now.value
  if (ms <= 0) return 'time is up'
  const s = Math.floor(ms / 1000)
  return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')} left`
})

// Dev copy only (server sends allow_real_commit=false in production): sign for real, and set the viewed user's PIN.
async function setCommitMode(enabled) {
  try {
    await axios.post(route('impersonate.commit-mode'), { enabled })
    router.reload({ only: ['impersonating'] })
  } catch (e) {
    notifyError(errorMessage(e))
  }
}
async function resetPin() {
  const pin = await promptReason({ title: 'Set a PIN for this user (dev copy only)', label: 'New 6-digit PIN', placeholder: '123456', confirmText: 'Set PIN', minLength: 6 })
  if (!pin) return
  try {
    await axios.post(route('impersonate.dev-reset-pin'), { pin })
    notifySuccess('PIN set on the dev copy')
  } catch (e) {
    notifyError(errorMessage(e))
  }
}

const PREFIX = '[VIEW AS] '
function markTitle() {
  if (info.value && typeof document !== 'undefined' && !document.title.startsWith(PREFIX)) {
    document.title = PREFIX + document.title
  }
}
let offNavigate = null
onMounted(() => {
  timer = setInterval(() => { now.value = Date.now() }, 1000)
  markTitle()
  offNavigate = router.on('navigate', () => setTimeout(markTitle, 0))
})
onBeforeUnmount(() => { clearInterval(timer); offNavigate?.() })
watch(info, markTitle)
</script>

<template>
  <div
    v-if="info"
    role="status"
    class="sticky top-0 z-40 flex w-full flex-wrap items-center justify-between gap-x-4 gap-y-1 bg-amber-500 px-4 py-2 text-sm text-slate-900"
  >
    <div class="flex min-w-0 items-center gap-2">
      <EyeIcon class="h-4 w-4 shrink-0" aria-hidden="true" />
      <span class="min-w-0">
        Viewing as <strong>{{ info.name }}</strong>
        <span v-if="info.roles?.length">({{ info.roles.join(', ') }})</span>
        <span class="hidden sm:inline"> · {{ info.reason }}</span>
      </span>
    </div>
    <div class="flex shrink-0 items-center gap-3">
      <span v-if="info.rehearsal_enabled && !info.commit_real" class="hidden text-xs md:inline">Signing and PIN approvals are a rehearsal — nothing is saved.</span>
      <span v-if="info.commit_real" class="text-xs font-semibold">Signing for real (dev copy)</span>
      <template v-if="info.allow_real_commit && info.rehearsal_enabled">
        <label class="flex items-center gap-1.5 text-xs">
          <input type="checkbox" class="rounded border-slate-400" :checked="info.commit_real" @change="setCommitMode($event.target.checked)" />
          Sign for real
        </label>
        <button type="button" class="text-xs underline" @click="resetPin">Set PIN</button>
      </template>
      <span v-if="info.rehearsed" class="rounded bg-slate-900 px-2 py-0.5 text-xs font-medium text-white">Rehearsal only — nothing was saved or signed</span>
      <span class="text-xs tabular-nums">{{ remaining }}</span>
      <button
        type="button"
        class="rounded-lg bg-slate-900 px-3 py-1 text-xs font-medium text-white hover:bg-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-white"
        @click="leaveViewAs"
      >
        Exit
      </button>
    </div>
  </div>
</template>

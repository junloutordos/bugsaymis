<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { usePage, router } from '@inertiajs/vue3'
import { EyeIcon } from '@heroicons/vue/24/outline'
import axios from 'axios'
import { leaveViewAs } from '@/Composables/useImpersonation'
import { promptReason, notifyError, notifySuccess, errorMessage } from '@/Composables/useConfirm'

const page = usePage()
const info = computed(() => page.props.impersonating)

const now = ref(Date.now())
let timer = null
const msLeft = computed(() => (info.value?.expires_at ? new Date(info.value.expires_at).getTime() - now.value : null))
const remaining = computed(() => {
  if (msLeft.value === null) return null
  if (msLeft.value <= 0) return 'Time is up'
  const s = Math.floor(msLeft.value / 1000)
  return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')} left`
})
const closing = computed(() => msLeft.value !== null && msLeft.value <= 5 * 60 * 1000)

// The bar is sticky, so the sticky top bar / sidebar / portal header sit just below it: publish its height.
const bar = ref(null)
let ro = null
function publishHeight() {
  document.documentElement.style.setProperty('--imp-banner-h', bar.value ? `${bar.value.offsetHeight}px` : '0px')
}

// Dev copy only (the server sends allow_real_commit=false in production): sign for real, and set the viewed user's PIN.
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
function attach() {
  if (timer || !info.value) return
  timer = setInterval(() => { now.value = Date.now() }, 1000)
  markTitle()
}
onMounted(() => {
  attach()
  offNavigate = router.on('navigate', () => setTimeout(markTitle, 0))
  if (typeof ResizeObserver !== 'undefined') ro = new ResizeObserver(publishHeight)
  nextTick(() => { if (bar.value) ro?.observe(bar.value); publishHeight() })
})
onBeforeUnmount(() => {
  clearInterval(timer)
  offNavigate?.()
  ro?.disconnect()
  document.documentElement.style.removeProperty('--imp-banner-h')
})
watch(info, (v) => {
  if (v) attach()
  else { clearInterval(timer); timer = null }
  markTitle()
  nextTick(() => { if (bar.value) ro?.observe(bar.value); publishHeight() })
})
</script>

<template>
  <div
    v-if="info"
    ref="bar"
    role="status"
    class="sticky top-0 z-40 bg-amber-400 pt-[env(safe-area-inset-top)] text-slate-900 shadow-[0_1px_0_rgba(15,23,42,0.14)]"
  >
    <div class="mx-auto flex w-full max-w-[1600px] flex-wrap items-center gap-x-4 gap-y-1 px-4 py-2 md:px-6 lg:px-8">
      <!-- Who, and the way out. Stays on one line at every width. -->
      <div class="flex min-w-0 flex-1 items-center gap-2 sm:flex-none">
        <EyeIcon class="h-4 w-4 shrink-0" aria-hidden="true" />
        <p class="min-w-0 truncate text-sm leading-5">
          Viewing as <span class="font-semibold">{{ info.name }}</span>
        </p>
      </div>
      <button
        type="button"
        class="order-2 inline-flex h-8 shrink-0 items-center rounded-lg bg-slate-900 px-3.5 text-xs font-medium text-white transition-colors hover:bg-slate-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-slate-900 focus-visible:ring-offset-2 focus-visible:ring-offset-amber-400 sm:order-3 sm:ml-auto"
        @click="leaveViewAs"
      >
        Exit
      </button>

      <!-- Details: a quiet second line on phones, inline from sm up. -->
      <div class="order-3 flex w-full min-w-0 flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-slate-800 sm:order-2 sm:w-auto sm:flex-1 sm:flex-nowrap">
        <span v-if="info.roles?.length" class="max-w-[60%] truncate sm:max-w-[14rem]">{{ info.roles.join(', ') }}</span>
        <span v-if="info.reason" class="hidden min-w-0 truncate text-slate-800/80 md:inline">{{ info.reason }}</span>
        <span
          :class="['ml-auto tabular-nums sm:ml-0', closing ? 'rounded bg-slate-900 px-1.5 py-0.5 font-medium text-amber-300' : 'font-medium']"
        >{{ remaining }}</span>
        <span v-if="info.rehearsal_enabled && !info.commit_real && !info.rehearsed" class="hidden w-full text-slate-800/80 lg:inline lg:w-auto">
          Signing and PIN approvals are a rehearsal. Nothing is saved.
        </span>
        <span v-if="info.rehearsed" class="mt-0.5 w-full rounded bg-slate-900 px-2 py-0.5 text-center font-medium text-white sm:mt-0 sm:w-auto">
          Rehearsal only: nothing was saved or signed
        </span>
        <span v-if="info.commit_real" class="font-semibold">Signing for real (dev copy)</span>
        <template v-if="info.allow_real_commit && info.rehearsal_enabled">
          <label class="flex items-center gap-1.5">
            <input type="checkbox" class="rounded border-slate-500 text-slate-900 focus:ring-slate-900" :checked="info.commit_real" @change="setCommitMode($event.target.checked)" />
            Sign for real
          </label>
          <button type="button" class="underline underline-offset-2" @click="resetPin">Set PIN</button>
        </template>
      </div>
    </div>
  </div>
</template>

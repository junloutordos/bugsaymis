<script setup>
import { onMounted } from 'vue'
import { ArrowPathIcon, CheckCircleIcon, SignalSlashIcon } from '@heroicons/vue/24/outline'
import { startConnectionMonitor, useConnectionStatus } from '@/Composables/useConnectionStatus'

const { status, checking, retryNow } = useConnectionStatus()
onMounted(startConnectionMonitor)
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200 ease-out motion-reduce:transition-none"
      enter-from-class="-translate-y-full opacity-0"
      leave-active-class="transition duration-150 ease-in motion-reduce:transition-none"
      leave-to-class="-translate-y-full opacity-0"
    >
      <div
        v-if="status !== 'online'"
        role="status"
        aria-live="polite"
        class="fixed inset-x-0 top-0 z-[9000] flex items-center justify-center gap-3 px-4 py-2 text-sm font-medium text-white shadow-md print:hidden"
        :class="status === 'offline' ? 'bg-red-600' : 'bg-emerald-600'"
      >
        <template v-if="status === 'offline'">
          <SignalSlashIcon class="h-5 w-5 shrink-0" />
          <span class="min-w-0">No connection. Changes can't be saved until it returns.</span>
          <button
            type="button"
            class="inline-flex shrink-0 items-center gap-1 rounded-md bg-white/15 px-2.5 py-1 text-xs font-semibold hover:bg-white/25 disabled:opacity-60"
            :disabled="checking"
            @click="retryNow"
          >
            <ArrowPathIcon class="h-4 w-4" :class="checking && 'animate-spin'" />
            Retry now
          </button>
        </template>
        <template v-else>
          <CheckCircleIcon class="h-5 w-5 shrink-0" />
          <span>Back online.</span>
        </template>
      </div>
    </Transition>
  </Teleport>
</template>

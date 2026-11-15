<script setup>
import { computed } from 'vue'
import { ArrowPathIcon, CheckIcon, ExclamationTriangleIcon, LinkIcon } from '@heroicons/vue/24/outline'
import MiniMonth from '@/Components/Calendar/MiniMonth.vue'
import AppButton from '@/Components/AppButton.vue'

const props = defineProps({
  date: { type: Date, required: true },
  events: { type: Array, default: () => [] },
  layers: { type: Array, required: true },          // [{ key, label, color, on }]
  googleEnabled: { type: Boolean, default: false },
  googleStatus: { type: String, default: 'not_connected' }, // not_connected | connected | needs_reconnect | api_unavailable | unavailable
  googleLastSyncedAt: { type: String, default: null },
  syncing: { type: Boolean, default: false },
  readOnly: { type: Boolean, default: false },
})
const emit = defineEmits(['select-date', 'month', 'toggle-layer', 'connect', 'sync', 'disconnect'])

const lastSynced = computed(() => {
  if (!props.googleLastSyncedAt) return 'Not synced yet'
  const mins = Math.round((Date.now() - new Date(props.googleLastSyncedAt).getTime()) / 60000)
  if (mins < 1) return 'Synced just now'
  if (mins < 60) return `Synced ${mins} min ago`
  const hrs = Math.round(mins / 60)
  return hrs < 24 ? `Synced ${hrs} h ago` : `Synced ${Math.round(hrs / 24)} d ago`
})
</script>

<template>
  <div class="space-y-4">
    <div class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70">
      <MiniMonth :date="date" :events="events" @select="emit('select-date', $event)" @month="emit('month', $event)" />
    </div>

    <div class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70">
      <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Calendars</p>
      <ul class="space-y-0.5">
        <li v-for="layer in layers" :key="layer.key">
          <button
            type="button"
            class="flex w-full items-center gap-2.5 rounded-lg px-2 py-1.5 text-left text-sm text-slate-700 transition hover:bg-slate-50"
            :aria-pressed="layer.on"
            @click="emit('toggle-layer', layer.key)"
          >
            <span
              class="flex h-4 w-4 shrink-0 items-center justify-center rounded border"
              :class="layer.on ? 'border-transparent' : 'border-slate-300 bg-white'"
              :style="layer.on ? { backgroundColor: layer.color } : null"
            >
              <CheckIcon v-if="layer.on" class="h-3 w-3 text-white" stroke-width="3" />
            </span>
            <span class="min-w-0 flex-1 truncate" :class="layer.on ? '' : 'text-slate-400'">{{ layer.label }}</span>
          </button>
        </li>
      </ul>
    </div>

    <div v-if="googleEnabled" class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70">
      <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Google Calendar</p>

      <template v-if="googleStatus === 'connected'">
        <p class="flex items-center gap-1.5 text-sm font-medium text-slate-700">
          <span class="h-2 w-2 rounded-full bg-emerald-500" /> Connected
        </p>
        <p class="mt-0.5 text-xs text-slate-500">{{ lastSynced }}</p>
        <div v-if="!readOnly" class="mt-3 flex items-center gap-2">
          <AppButton size="sm" variant="secondary" :loading="syncing" @click="emit('sync')">
            <ArrowPathIcon class="h-4 w-4" /> Sync now
          </AppButton>
          <AppButton size="sm" variant="ghost" @click="emit('disconnect')">Disconnect</AppButton>
        </div>
      </template>

      <template v-else-if="googleStatus === 'needs_reconnect'">
        <p class="flex items-start gap-1.5 text-sm text-amber-700">
          <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
          Google sign-in expired. Reconnect to keep your calendars in sync.
        </p>
        <AppButton v-if="!readOnly" class="mt-3" size="sm" @click="emit('connect')">Reconnect Google</AppButton>
      </template>

      <template v-else-if="googleStatus === 'api_unavailable'">
        <p class="flex items-start gap-1.5 text-sm text-amber-700">
          <ExclamationTriangleIcon class="mt-0.5 h-4 w-4 shrink-0" />
          Google Calendar sync isn't available right now. Your Google account is still connected; try again shortly.
        </p>
        <div v-if="!readOnly" class="mt-3 flex items-center gap-2">
          <AppButton size="sm" variant="secondary" :loading="syncing" @click="emit('sync')">
            <ArrowPathIcon class="h-4 w-4" /> Try again
          </AppButton>
          <AppButton size="sm" variant="ghost" @click="emit('disconnect')">Disconnect</AppButton>
        </div>
      </template>

      <template v-else>
        <p class="text-sm text-slate-600">See and edit your Google Calendar here, and keep your events in sync.</p>
        <AppButton v-if="!readOnly" class="mt-3" size="sm" @click="emit('connect')">
          <LinkIcon class="h-4 w-4" /> Connect Google Calendar
        </AppButton>
      </template>
    </div>
  </div>
</template>

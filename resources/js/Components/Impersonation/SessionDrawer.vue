<script setup>
import SkeletonRows from '@/Components/SkeletonRows.vue'
/** What one "view as" session did, oldest first. Opens from a row on the View as page. */
import { ref, watch } from 'vue'
import { Link } from '@inertiajs/vue3'
import axios from 'axios'
import SlideOver from '@/Components/Access/SlideOver.vue'
import AppBadge from '@/Components/AppBadge.vue'

const props = defineProps({ session: { type: Object, default: null } })
const emit = defineEmits(['close'])

const events = ref([])
const loading = ref(false)
const failed = ref(false)

watch(() => props.session?.id, async (id) => {
  events.value = []
  failed.value = false
  if (!id) return
  loading.value = true
  try {
    const { data } = await axios.get(route('impersonate.sessions.show', { session: id }))
    events.value = data.events
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}, { immediate: true })

const dot = { green: 'bg-emerald-500', blue: 'bg-blue-500', red: 'bg-red-500', indigo: 'bg-indigo-500', orange: 'bg-orange-500', slate: 'bg-slate-400' }
const changeLine = (c) => (c.before !== null && c.before !== undefined ? `${c.field}: ${c.before} → ${c.after}` : `${c.field}: ${c.after}`)
</script>

<template>
  <SlideOver
    :show="!!session"
    :title="session?.target || ''"
    :subtitle="session ? `${session.when} · ${session.length} · ${session.outcome}` : ''"
    width="max-w-xl"
    @close="emit('close')"
  >
    <div v-if="session" class="space-y-6">
      <dl class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
        <div><dt class="text-xs font-medium text-slate-500">Viewed as</dt><dd class="mt-0.5 text-slate-900">{{ session.target }}<template v-if="session.kind === 'student'"> (student)</template></dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Started by</dt><dd class="mt-0.5 text-slate-900">{{ session.admin }}</dd></div>
        <div class="col-span-2"><dt class="text-xs font-medium text-slate-500">Reason</dt><dd class="mt-0.5 break-words text-slate-900">{{ session.reason }}</dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Started</dt><dd class="mt-0.5 text-slate-900">{{ session.when }}</dd></div>
        <div><dt class="text-xs font-medium text-slate-500">{{ session.live ? 'Ends by' : 'Ended' }}</dt><dd class="mt-0.5 text-slate-900">{{ session.ended_at || (session.live ? new Date(session.expires_at).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' }) : '—') }}</dd></div>
        <div><dt class="text-xs font-medium text-slate-500">Length</dt><dd class="mt-0.5 text-slate-900">{{ session.length }}</dd></div>
        <div><dt class="text-xs font-medium text-slate-500">How it ended</dt><dd class="mt-0.5"><AppBadge :color="session.live ? 'amber' : 'slate'">{{ session.outcome }}</AppBadge></dd></div>
      </dl>

      <dl class="grid grid-cols-4 divide-x divide-slate-100 rounded-lg ring-1 ring-slate-200/70">
        <div v-for="s in [['Changes', session.actions], ['Rehearsals', session.rehearsals], ['Blocked', session.blocked], ['Emails held', session.mail_held]]" :key="s[0]" class="px-3 py-2.5 text-center">
          <dd class="font-heading text-lg font-semibold tabular-nums text-slate-900">{{ s[1] }}</dd>
          <dt class="text-xs text-slate-500">{{ s[0] }}</dt>
        </div>
      </dl>

      <div>
        <h4 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">What happened</h4>
        <SkeletonRows v-if="loading" :rows="3" height="h-6" />
        <p v-else-if="failed" class="text-sm text-red-600" role="alert">Could not load this session's activity. Close and try again.</p>
        <ol v-else-if="events.length" class="relative space-y-4 border-l border-slate-200 pl-5">
          <li v-for="e in events" :key="e.key" class="relative">
            <span :class="['absolute -left-[1.6rem] top-1.5 h-2.5 w-2.5 rounded-full ring-4 ring-white', dot[e.color] || dot.slate]" aria-hidden="true" />
            <div class="flex items-start justify-between gap-3">
              <p class="min-w-0 text-sm text-slate-800">{{ e.what }}<span v-if="e.target" class="text-slate-500">: {{ e.target }}</span></p>
              <span class="shrink-0 text-xs tabular-nums text-slate-400">{{ e.time }}</span>
            </div>
            <p v-for="c in e.changes" :key="c.field" class="mt-0.5 truncate text-xs text-slate-500">{{ changeLine(c) }}</p>
          </li>
        </ol>
        <p v-else class="text-sm text-slate-500">Nothing else was recorded in this session.</p>
      </div>

      <dl class="grid grid-cols-[6rem_1fr] gap-x-3 gap-y-1.5 rounded-lg bg-slate-50 p-3 text-xs">
        <dt class="text-slate-500">IP address</dt><dd class="text-slate-800">{{ session.ip || '—' }}</dd>
        <dt class="text-slate-500">Device</dt><dd class="text-slate-800">{{ session.device || '—' }}</dd>
      </dl>

      <Link :href="route('reports.audit_logs', { category: 'impersonation', who: 'all' })" class="inline-block text-sm font-medium text-indigo-600 hover:text-indigo-700">
        See all Proxy activity in Audit Logs
      </Link>
    </div>
  </SlideOver>
</template>

<script>
// Module scope on purpose: it survives the layout remounting on every Inertia visit and on Back/Forward, which
// restores old props (still carrying the reminder). Once shown in this tab it is never reopened.
let shownThisSession = false
</script>

<script setup>
import { computed, ref, watch } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import AppModal from '@/Components/AppModal.vue'
import AppButton from '@/Components/AppButton.vue'
import { ageLabel } from '@/Pages/Approvals/inboxFormat.js'
import { InboxArrowDownIcon, ChevronRightIcon, ArrowRightIcon } from '@heroicons/vue/24/outline'

// Held back while a mandatory setup modal or an unseen release note is on screen, then opens.
const props = defineProps({
  blocked: { type: Boolean, default: false },
})

const MAX_ROWS = 6

const page = usePage()

// Local copy so the modal survives a background prop change while it is open. The server keeps sending the
// summary until we tell it the modal was actually seen, so a page that never shows it cannot spend the day.
const data = ref(null)
const open = ref(false)

watch(() => page.props.approvalReminder, (value) => {
  if (value && !data.value && !shownThisSession) {
    data.value = value
    open.value = true
  }
}, { immediate: true })

const show = computed(() => open.value && !props.blocked)

watch(show, (visible) => {
  if (visible && !shownThisSession) {
    shownThisSession = true
    axios.post(route('approvals.reminder.seen')).catch(() => {
      // Worst case it shows again on the next page load.
    })
  }
}, { immediate: true })

const title = computed(() => {
  const n = data.value?.total ?? 0
  return `${n} ${n === 1 ? 'item needs' : 'items need'} your action`
})

const today = new Date().toLocaleDateString('en-PH', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' })

const rows = computed(() => [...(data.value?.tabs ?? [])]
  .sort((a, b) => b.count - a.count)
  .slice(0, MAX_ROWS))

const moreCount = computed(() => Math.max(0, (data.value?.tabs?.length ?? 0) - MAX_ROWS))

function close() {
  open.value = false
}
</script>

<template>
  <AppModal :show="show" :title="title" :subtitle="today" size="md" @close="close">
    <div class="space-y-4">
      <div class="flex items-start gap-3">
        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-indigo-50">
          <InboxArrowDownIcon class="h-5 w-5 text-indigo-600" aria-hidden="true" />
        </div>
        <p class="text-sm leading-relaxed text-slate-600">
          These are waiting for your decision in the Approvals Inbox.
          <template v-if="data?.overdue">
            <span class="font-medium text-warning-700">{{ data.overdue }} {{ data.overdue === 1 ? 'is' : 'are' }} overdue.</span>
          </template>
        </p>
      </div>

      <ul class="space-y-2">
        <li v-for="t in rows" :key="t.type">
          <Link
            :href="route('approvals.inbox', { tab: t.type })"
            class="flex min-h-[3.25rem] items-center gap-3 rounded-lg border border-slate-200 bg-white px-3 py-2.5 transition-colors hover:border-indigo-200 hover:bg-indigo-50/40 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
            @click="close"
          >
            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-medium text-slate-800">{{ t.label }}</p>
              <p v-if="t.oldest_at" class="mt-0.5 truncate text-xs text-slate-500">Oldest waiting {{ ageLabel(t.oldest_at) }}</p>
            </div>
            <span
              v-if="t.overdue"
              class="shrink-0 rounded-full bg-warning-50 px-2 py-0.5 text-xs font-medium text-warning-700 ring-1 ring-warning-100"
            >{{ t.overdue }} overdue</span>
            <span class="min-w-[1.75rem] shrink-0 rounded-full bg-indigo-50 px-2 py-0.5 text-center text-sm font-semibold tabular-nums text-indigo-700">{{ t.count }}</span>
            <ChevronRightIcon class="h-4 w-4 shrink-0 text-slate-300" aria-hidden="true" />
          </Link>
        </li>
      </ul>

      <p v-if="moreCount" class="text-center text-xs text-slate-500">
        + {{ moreCount }} more {{ moreCount === 1 ? 'category' : 'categories' }} in your inbox
      </p>
    </div>

    <template #footer>
      <AppButton variant="ghost" @click="close">Later</AppButton>
      <AppButton as="link" :href="route('approvals.inbox')" @click="close">
        Open Approvals Inbox <ArrowRightIcon class="h-4 w-4" />
      </AppButton>
    </template>
  </AppModal>
</template>

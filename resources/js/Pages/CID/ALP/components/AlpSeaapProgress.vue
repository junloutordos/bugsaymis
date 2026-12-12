<script setup>
import { computed, ref } from 'vue'
import { Link } from '@inertiajs/vue3'
import axios from 'axios'
import Swal from 'sweetalert2'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import { BellAlertIcon, ChevronRightIcon, ClipboardDocumentCheckIcon, CheckCircleIcon } from '@heroicons/vue/24/outline'

/**
 * The coordinator's at-a-glance view of the open adviser evaluation (SEAAP): how many members have answered,
 * which clubs are behind, and a one-tap reminder to those who have not. Detail lives on the period page.
 */
const props = defineProps({
  seaap: { type: Object, default: null },
  canSeaap: Boolean,
  canRemind: Boolean,
})

const { showError } = useErrorHandler()
const sending = ref(null) // 'all' | cycle id

const behind = computed(() => (props.seaap?.clubs || []).filter((c) => c.rate < props.seaap.low_rate && c.answered < c.eligible))
const shown = computed(() => behind.value.slice(0, 5))
const closes = computed(() => props.seaap?.closes_on
  ? new Date(`${props.seaap.closes_on}T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
  : null)

const remind = async (club = null) => {
  const n = club ? club.eligible - club.answered : props.seaap.pending
  const { isConfirmed } = await Swal.fire({
    title: club ? `Remind ${club.club}?` : 'Remind everyone who has not answered?',
    text: `${n} member${n === 1 ? '' : 's'} will get a notification and an email asking them to answer the adviser evaluation.`,
    icon: 'question', showCancelButton: true, confirmButtonText: 'Send reminder',
  })
  if (!isConfirmed) return
  sending.value = club ? club.cycle_id : 'all'
  try {
    const { data } = await axios.post(route('alp.seaap.remind', props.seaap.id), club ? { cycle_id: club.cycle_id } : {})
    Swal.fire({ icon: 'success', title: data.sent ? `Reminder sent to ${data.sent} member${data.sent === 1 ? '' : 's'}` : (data.message || 'Nothing to send'), timer: 1800, showConfirmButton: false })
  } catch (err) {
    showError(err, { fallback: 'Could not send the reminder.' })
  } finally {
    sending.value = null
  }
}
</script>

<template>
  <AppCard v-if="seaap" :padded="false">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-4">
      <div class="flex min-w-0 items-center gap-3">
        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-indigo-600">
          <ClipboardDocumentCheckIcon class="h-5 w-5" />
        </span>
        <div class="min-w-0">
          <h3 class="font-heading text-sm font-semibold text-slate-900">Adviser evaluation</h3>
          <p class="truncate text-xs text-slate-500">{{ seaap.name }}<template v-if="closes"> · closes {{ closes }}</template></p>
        </div>
        <AppBadge color="green">Open</AppBadge>
      </div>
      <Link :href="route('alp.seaap.show', seaap.id)" class="inline-flex items-center gap-1 text-sm font-medium text-indigo-600 hover:text-indigo-700">
        Open evaluation <ChevronRightIcon class="h-4 w-4" />
      </Link>
    </div>

    <div class="grid gap-6 p-5 lg:grid-cols-5">
      <div class="lg:col-span-2">
        <p class="text-xs font-medium text-slate-500">Response rate</p>
        <p class="mt-1 font-heading text-3xl font-semibold tabular-nums text-slate-900">{{ seaap.rate }}<span class="text-lg text-slate-400">%</span></p>
        <div class="mt-3 h-2 rounded-full bg-slate-100" role="progressbar" :aria-valuenow="seaap.rate" aria-valuemin="0" aria-valuemax="100" aria-label="Evaluation response rate">
          <div class="h-2 rounded-full bg-indigo-500 transition-all" :style="{ width: seaap.rate + '%' }" />
        </div>
        <p class="mt-2 text-xs text-slate-500"><span class="font-semibold tabular-nums text-slate-700">{{ seaap.answered }}</span> of {{ seaap.eligible }} members answered</p>
        <AppButton v-if="canRemind && seaap.pending" class="mt-4" size="sm" :loading="sending === 'all'" :disabled="!!sending" @click="remind()">
          <BellAlertIcon class="h-4 w-4" />
          Remind {{ seaap.pending }} pending
        </AppButton>
      </div>

      <div class="lg:col-span-3">
        <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Clubs under {{ seaap.low_rate }}%</p>
        <div v-if="!shown.length" class="mt-3 flex items-center gap-2 rounded-xl bg-success-50 px-4 py-3 text-sm text-success-700">
          <CheckCircleIcon class="h-5 w-5 shrink-0" />
          Every club is at or above {{ seaap.low_rate }}%.
        </div>
        <ul v-else class="mt-3 divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200/70">
          <li v-for="club in shown" :key="club.cycle_id" class="flex items-center gap-3 px-4 py-3">
            <div class="min-w-0 flex-1">
              <p class="truncate text-sm font-medium text-slate-800">{{ club.club }}</p>
              <div class="mt-1.5 flex items-center gap-2">
                <div class="h-1.5 w-full max-w-40 rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-indigo-500" :style="{ width: club.rate + '%' }" /></div>
                <span class="text-xs tabular-nums text-slate-500">{{ club.answered }}/{{ club.eligible }}</span>
              </div>
            </div>
            <AppButton v-if="canRemind" size="sm" variant="secondary" :loading="sending === club.cycle_id" :disabled="!!sending" @click="remind(club)">Remind</AppButton>
          </li>
        </ul>
        <p v-if="behind.length > shown.length" class="mt-2 text-xs text-slate-500">
          and {{ behind.length - shown.length }} more —
          <Link :href="route('alp.seaap.show', seaap.id)" class="font-medium text-indigo-600 hover:text-indigo-700">see every club</Link>
        </p>
      </div>
    </div>
  </AppCard>

  <AppCard v-else-if="canSeaap" :padded="false">
    <div class="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
      <div class="flex items-center gap-3">
        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-slate-100 text-slate-500"><ClipboardDocumentCheckIcon class="h-5 w-5" /></span>
        <div>
          <h3 class="font-heading text-sm font-semibold text-slate-900">Adviser evaluation</h3>
          <p class="text-xs text-slate-500">No evaluation is open right now.</p>
        </div>
      </div>
      <Link :href="route('alp.seaap.index')" class="inline-flex items-center gap-1 text-sm font-medium text-indigo-600 hover:text-indigo-700">
        All evaluations <ChevronRightIcon class="h-4 w-4" />
      </Link>
    </div>
  </AppCard>
</template>

<script setup>
import { reactive, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import Swal from 'sweetalert2'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppCard from '@/Components/AppCard.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import { confirmAction, confirmDelete } from '@/Composables/useConfirm'
import { ArrowLeftIcon, DocumentTextIcon, ExclamationTriangleIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  correspondence: Object,
  recipients:     Array,
  events:         Array,
  candidates:     { type: Array, default: () => [] },
  birthdayOk:     { type: Boolean, default: true },
  isRmu:          Boolean,
  isRequester:    Boolean,
})

const c = computed(() => props.correspondence)
const reviewing = computed(() => props.isRmu && c.value.status === 'pending')
const canEdit = computed(() => props.isRequester && ['pending', 'returned'].includes(c.value.status))

const typeLabel = (t) => ({ academic: 'Academic status', behavioral: 'Behavioral status', both: 'Academic and behavioral' }[t] ?? t)
const trackingColor = (s) => ({
  Pending: 'amber', Returned: 'orange', Withdrawn: 'slate', Released: 'blue',
  'Notification Sent': 'indigo', Accessed: 'green', Acknowledged: 'green', 'Delivery Failed': 'red',
}[s] ?? 'slate')

const fmt = (d) => d
  ? new Date(d).toLocaleString('en-PH', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit' })
  : '—'

// ── Recipient step (RMU) ───────────────────────────────────────────────────
const flagText = {
  ok:        { text: 'On record', color: 'green' },
  missing:   { text: 'No email on record', color: 'red' },
  invalid:   { text: 'Invalid address on record', color: 'red' },
  duplicate: { text: 'Same as the other parent', color: 'amber' },
}

const rows = reactive(props.candidates.map(cn => ({
  relationship:       cn.relationship,
  original:           cn.email,
  status:             cn.status,
  email:              cn.email,
  email_confirmation: '',
  send:               cn.status === 'ok',
  update_record:      false,
})))

const isChanged = (r) => r.email.trim().toLowerCase() !== (r.status === 'invalid' ? '' : r.original.trim().toLowerCase())
const validEmail = (v) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.trim())
const rowProblem = (r) => {
  if (!r.send) return ''
  if (!validEmail(r.email)) return 'Enter a valid email address.'
  if (isChanged(r) && r.email_confirmation.trim().toLowerCase() !== r.email.trim().toLowerCase())
    return 'Type the new address again to confirm it.'
  return ''
}
const canRelease = computed(() =>
  props.birthdayOk && rows.some(r => r.send) && rows.every(r => !rowProblem(r)))

async function release() {
  const count = rows.filter(r => r.send).length
  const ok = await confirmAction({
    title: 'Release this letter?',
    text: `${count} parent/guardian${count > 1 ? 's' : ''} will be emailed a secure link. This cannot be undone.`,
    confirmText: 'Release',
  })
  if (!ok) return
  router.post(route('correspondences.release', c.value.id), {
    recipients: rows.map(r => ({
      relationship: r.relationship, email: r.email.trim(), email_confirmation: r.email_confirmation.trim(),
      send: r.send, update_record: r.update_record && isChanged(r),
    })),
  }, { preserveScroll: true })
}

async function returnIt() {
  const res = await Swal.fire({
    title: 'Return to requester',
    input: 'textarea',
    inputLabel: 'What needs to be corrected?',
    inputAttributes: { maxlength: 2000 },
    showCancelButton: true,
    confirmButtonText: 'Return',
    reverseButtons: true,
    inputValidator: (v) => (!v || !v.trim() ? 'Please tell the requester what to fix.' : undefined),
  })
  if (res.isConfirmed) router.post(route('correspondences.return', c.value.id), { reason: res.value.trim() })
}

async function withdraw() {
  if (await confirmDelete('The request will be withdrawn and RMU will no longer see it as pending.', { title: 'Withdraw this letter?', confirmText: 'Withdraw' })) {
    router.post(route('correspondences.withdraw', c.value.id))
  }
}

async function resend(r) {
  if (await confirmAction({ title: 'Resend the notice?', text: 'A new link is emailed and the previous link stops working.', confirmText: 'Resend' })) {
    router.post(route('correspondences.recipients.resend', [c.value.id, r.id]), {}, { preserveScroll: true })
  }
}

async function revoke(r) {
  if (await confirmDelete('The parent/guardian will no longer be able to open the letter with their current link.', { title: 'Revoke this link?', confirmText: 'Revoke' })) {
    router.post(route('correspondences.recipients.revoke', [c.value.id, r.id]), {}, { preserveScroll: true })
  }
}

const eventLabel = {
  filed: 'Letter filed', edited: 'Request edited', resubmitted: 'Resubmitted after correction', withdrawn: 'Withdrawn by requester',
  returned: 'Returned to requester', released: 'Released', email_entered: 'Email address entered by RMU',
  student_email_updated: 'Student record email updated', email_sent: 'Notice email sent', email_failed: 'Notice email failed',
  resend_requested: 'Resend requested', link_revoked: 'Link revoked', opened: 'Opened by parent/guardian',
  file_viewed: 'Letter viewed', verify_failed: 'Wrong date of birth entered', link_locked: 'Link locked after failed attempts',
  acknowledged: 'Acknowledged by parent/guardian',
}
const rel = (r) => (r === 'mother' ? 'Mother' : 'Father')
</script>

<template>
  <Head :title="`Letter ${c.reference_no}`" />
  <AdminLayout :title="`Letter ${c.reference_no}`">
    <div class="mx-auto max-w-4xl space-y-6">

      <div class="flex items-center gap-3">
        <AppIconButton label="Back" variant="secondary" @click="router.visit(route('correspondences.index'))">
          <ArrowLeftIcon class="h-4 w-4" />
        </AppIconButton>
        <div class="min-w-0">
          <h1 class="font-heading text-xl sm:text-2xl font-semibold text-slate-900 tracking-tight">{{ c.reference_no }}</h1>
          <p class="text-xs text-slate-500 truncate">{{ c.subject }}</p>
        </div>
        <AppBadge class="ml-auto !px-3 !py-1 !text-sm" :color="trackingColor(c.tracking_status)">{{ c.tracking_status }}</AppBadge>
      </div>

      <!-- Returned banner (requester) -->
      <div v-if="c.status === 'returned'" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
        <p class="font-semibold">Returned by RMU for correction</p>
        <p class="mt-1">{{ c.return_reason }}</p>
        <a v-if="isRequester" :href="route('correspondences.edit', c.id)" class="mt-3 inline-block rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-amber-700">Correct and resubmit</a>
      </div>

      <!-- Details -->
      <AppCard title="Letter">
        <div class="grid grid-cols-2 gap-4 text-sm sm:grid-cols-3">
          <div class="col-span-2 sm:col-span-1">
            <p class="text-xs text-slate-400">Scholar</p>
            <p class="font-medium text-slate-800">{{ c.student?.name ?? '—' }}</p>
            <p v-if="c.student?.pisay" class="text-xs text-slate-400">{{ c.student.pisay }}</p>
          </div>
          <div><p class="text-xs text-slate-400">About</p><p class="text-slate-700">{{ typeLabel(c.type) }}</p></div>
          <div><p class="text-xs text-slate-400">Requested by</p><p class="text-slate-700">{{ c.requester ?? '—' }}</p></div>
          <div><p class="text-xs text-slate-400">Filed</p><p class="text-slate-700">{{ fmt(c.created_at) }}</p></div>
          <div v-if="c.released_at"><p class="text-xs text-slate-400">Released</p><p class="text-slate-700">{{ fmt(c.released_at) }}<span v-if="c.released_by" class="text-slate-400"> · {{ c.released_by }}</span></p></div>
        </div>
        <div v-if="c.remarks" class="mt-4 rounded-lg bg-slate-50 p-3 text-sm text-slate-600">
          <p class="text-xs font-medium text-slate-400">Note to RMU</p>{{ c.remarks }}
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-3">
          <a :href="route('correspondences.file', c.id)" target="_blank" rel="noopener"
             class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50">
            <DocumentTextIcon class="h-4 w-4" /> Open signed letter (PDF)
          </a>
          <template v-if="canEdit">
            <a :href="route('correspondences.edit', c.id)" class="text-sm font-medium text-indigo-600 hover:text-indigo-700">Edit</a>
            <button type="button" class="text-sm font-medium text-red-600 hover:text-red-700" @click="withdraw">Withdraw</button>
          </template>
        </div>
        <iframe v-if="reviewing" :src="route('correspondences.file', c.id)" title="Signed letter"
          class="mt-4 hidden h-[32rem] w-full rounded-lg border border-slate-200 md:block"></iframe>
      </AppCard>

      <!-- RMU: verify recipients and release -->
      <AppCard v-if="reviewing" title="Verify recipients and release">
        <p class="mb-4 text-sm text-slate-500">
          The letter is sent to the parents' emails below as a notice with a personal secure link (no letter content in the email).
          Check each address, and correct it if it is missing or out of date.
        </p>

        <div v-if="!birthdayOk" class="mb-4 flex gap-2 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">
          <ExclamationTriangleIcon class="h-5 w-5 shrink-0" />
          <span>This scholar has no valid birthday on record, so parents cannot verify and open the letter. Update the student record before releasing.</span>
        </div>

        <div class="space-y-4">
          <div v-for="r in rows" :key="r.relationship" class="rounded-xl border border-slate-200 p-4">
            <div class="flex items-center justify-between gap-2">
              <label class="flex items-center gap-2 text-sm font-medium text-slate-800">
                <input type="checkbox" v-model="r.send" class="rounded border-slate-300 text-indigo-600" />
                {{ rel(r.relationship) }}
              </label>
              <AppBadge :color="flagText[r.status].color">{{ flagText[r.status].text }}</AppBadge>
            </div>

            <div v-if="r.send || r.status === 'missing' || r.status === 'invalid'" class="mt-3 space-y-3">
              <div>
                <label class="app-label">Email address<span v-if="!r.send" class="font-normal text-slate-400"> — type one to send to this parent</span></label>
                <input v-model="r.email" type="email" autocomplete="off" @input="r.send = r.send || r.email.trim() !== ''"
                  class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
              </div>
              <template v-if="r.send && isChanged(r)">
                <div>
                  <label class="app-label">Type the new address again to confirm</label>
                  <input v-model="r.email_confirmation" type="email" autocomplete="off" @paste.prevent
                    class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
                </div>
                <label class="flex items-start gap-2 text-xs text-slate-600">
                  <input type="checkbox" v-model="r.update_record" class="mt-0.5 rounded border-slate-300 text-indigo-600" />
                  <span>Also update the student record with this address (use when it is the new permanent address; other modules also use it).</span>
                </label>
              </template>
              <p v-if="rowProblem(r)" class="text-xs text-red-500">{{ rowProblem(r) }}</p>
            </div>
          </div>
        </div>

        <div class="mt-5 flex flex-col gap-3 sm:flex-row">
          <button type="button" @click="returnIt"
            class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Return to requester</button>
          <button type="button" :disabled="!canRelease" @click="release"
            class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50 sm:ml-auto">Release to parent/guardian</button>
        </div>
      </AppCard>

      <!-- Delivery tracking -->
      <AppCard v-if="recipients.length" title="Delivery and access">
        <div class="divide-y divide-slate-100">
          <div v-for="r in recipients" :key="r.id" class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center">
            <div class="min-w-0 flex-1">
              <p class="text-sm font-medium text-slate-800">{{ rel(r.relationship) }} <span class="font-normal text-slate-500">· {{ r.email }}</span></p>
              <p class="mt-0.5 text-xs text-slate-500">
                Email:
                <span :class="r.email_status === 'sent' ? 'text-emerald-600' : r.email_status === 'failed' ? 'text-red-600' : 'text-amber-600'">{{ r.email_status }}</span><template v-if="r.emailed_at">&nbsp;{{ fmt(r.emailed_at) }}</template>
                · Opened: {{ r.first_accessed_at ? `${fmt(r.first_accessed_at)} (${r.access_count}×)` : 'not yet' }}
                · Acknowledged: {{ r.acknowledged_at ? fmt(r.acknowledged_at) : 'no' }}
              </p>
              <p v-if="r.email_error" class="mt-0.5 text-xs text-red-500">{{ r.email_error }}</p>
              <p v-if="r.locked || r.revoked" class="mt-0.5 text-xs text-amber-600">{{ r.locked ? 'Link locked after failed date-of-birth attempts.' : 'Link revoked.' }}</p>
            </div>
            <div v-if="isRmu" class="flex gap-2">
              <button type="button" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50" @click="resend(r)">Resend</button>
              <button v-if="!r.revoked" type="button" class="rounded-lg border border-red-200 px-3 py-1.5 text-xs font-medium text-red-600 hover:bg-red-50" @click="revoke(r)">Revoke</button>
            </div>
          </div>
        </div>
      </AppCard>

      <!-- Audit trail (RMU) -->
      <AppCard v-if="isRmu && events.length" title="Audit trail">
        <ol class="space-y-2.5 text-sm">
          <li v-for="e in events" :key="e.id" class="flex gap-3">
            <span class="w-40 shrink-0 text-xs text-slate-400">{{ fmt(e.created_at) }}</span>
            <span class="text-slate-700">
              {{ eventLabel[e.event] ?? e.event }}
              <span v-if="e.actor" class="text-slate-400"> · {{ e.actor }}</span>
              <span v-if="e.meta?.new" class="text-slate-400"> · {{ e.meta.old ?? 'none' }} → {{ e.meta.new }}</span>
              <span v-else-if="e.meta?.to" class="text-slate-400"> · {{ e.meta.to }}</span>
              <span v-else-if="e.meta?.reason" class="text-slate-400"> · “{{ e.meta.reason }}”</span>
            </span>
          </li>
        </ol>
      </AppCard>

    </div>
  </AdminLayout>
</template>

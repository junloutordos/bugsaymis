<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import DocumentPicker from '../Components/DocumentPicker.vue'
import Requirements from '../Components/Requirements.vue'
import { input, label, peso, day, stamp, statusColor } from '../Components/format'

const props = defineProps({ rows: Object, tab: String, q: String, counts: Object, selected: Object, documents: Array })

const TABS = [['mine', 'Needs my action'], ['ready', 'Ready for release'], ['returned', 'Returned'], ['all', 'All requests']]
const tone = { slate: 'slate', amber: 'amber', red: 'red', green: 'green' }
const search = ref(props.q)

const go = (params) => router.get(route('request-center.queue.index'), { tab: props.tab, q: search.value || undefined, ...params }, { preserveState: true, preserveScroll: true, replace: true })
const openRow = (id) => router.get(route('request-center.queue.show', id), { tab: props.tab, q: search.value || undefined }, { preserveState: true, preserveScroll: true })
const post = (name, id, data = {}, done) => router.post(route(`request-center.queue.${name}`, id), data, { preserveScroll: true, onSuccess: done })

const payment = reactive({ or_number: '', amount_paid: '' })
const releaseForm = useForm({ claimed_by_name: '', id_presented: '', ticket_id: '' })
const reason = ref('')
const reply = useForm({ attachments: [] })
const asking = ref(null) // {type:'return'|'disapprove', id}
const errors = computed(() => [...new Set(Object.values(usePage().props.errors ?? {}))])

watch(() => props.selected?.id, () => {
  payment.or_number = ''
  payment.amount_paid = props.selected?.total_fee ?? ''
  releaseForm.reset()
  reply.reset()
  asking.value = null
})

// Declared after the reset above, so the suggested number survives a change of request.
watch(() => [props.selected?.id, props.selected?.release_ticket_id], () => { releaseForm.ticket_id = props.selected?.release_ticket_id ?? '' }, { immediate: true })

const current = (item) => item.steps.find((s) => s.status === 'current')
const sendReason = () => post(asking.value.type, asking.value.id, { reason: reason.value }, () => { asking.value = null; reason.value = '' })

const walk = ref(false)
const walkForm = useForm({ series: 'A', scholar_name: '', purpose: '', contact: '', email: '', documents: [], pages: reactive({}) })
const walkDocs = computed(() => props.documents.filter((d) => d.audiences.includes({ A: 'alumni', S: 'student', I: 'personnel' }[walkForm.series])))
const addWalkIn = () => walkForm.post(route('request-center.queue.walk-in'), { onSuccess: () => { walk.value = false; walkForm.reset() } })
</script>

<template>
  <Head title="Request Queue" />
  <AdminLayout title="Request Queue">
    <AppPageHeader title="Request queue" subtitle="Sorted by due date, most urgent first">
      <template #actions><span data-help="rc-queue-walkin"><AppButton @click="walk = true">Add walk-in request</AppButton></span></template>
    </AppPageHeader>

    <div v-if="$page.props.flash?.success" class="mb-3 rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">{{ $page.props.flash.success }}</div>
    <div v-if="errors.length" class="mb-3 rounded-lg border border-danger-100 bg-danger-50 px-4 py-3 text-sm text-danger-600"><p v-for="e in errors" :key="e">{{ e }}</p></div>

    <div class="mb-3 flex flex-wrap items-center justify-between gap-3 border-b border-slate-200">
      <nav data-help="rc-queue-tabs" class="flex gap-5 overflow-x-auto">
        <button v-for="[key, text] in TABS" :key="key" type="button" :class="['whitespace-nowrap border-b-2 py-2 text-sm font-semibold', tab === key ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-slate-500']" @click="go({ tab: key, page: undefined })">
          {{ text }} <span v-if="counts[key] !== undefined">{{ counts[key] }}</span>
        </button>
      </nav>
      <input data-help="rc-queue-search" v-model="search" :class="[input, 'mb-2 sm:!w-64']" placeholder="Search number or name" @keydown.enter="go({ page: undefined })" />
    </div>

    <div class="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_24rem]">
      <div data-help="rc-queue-list" :class="['overflow-hidden rounded-2xl border border-slate-200 bg-white', selected ? 'hidden xl:block' : '']">
        <p v-if="!rows.data.length" class="p-8 text-center text-sm text-slate-500">Nothing here.</p>
        <button v-for="r in rows.data" :key="r.id" type="button" :class="['grid w-full gap-1 border-b border-slate-100 p-3 text-left last:border-0 hover:bg-indigo-50 md:grid-cols-[11rem_1fr_1fr_9rem_7rem] md:items-center md:gap-3', selected?.id === r.id ? 'bg-indigo-50' : '']" @click="openRow(r.id)">
          <span class="text-sm font-bold text-slate-900 tabular-nums">{{ r.number }}</span>
          <span class="truncate text-sm text-slate-700">{{ r.scholar_name }}</span>
          <span class="truncate text-sm text-slate-600">{{ r.documents.join(', ') }}</span>
          <span><AppBadge :color="statusColor[r.status]">{{ r.status_label }}</AppBadge></span>
          <span><AppBadge :color="tone[r.arta.tone]">{{ r.arta.label }}</AppBadge></span>
        </button>
        <div v-if="rows.last_page > 1" class="flex justify-between p-3 text-sm">
          <Link v-if="rows.prev_page_url" :href="rows.prev_page_url" class="font-medium text-indigo-600">Previous</Link><span v-else />
          <span class="text-slate-500">Page {{ rows.current_page }} of {{ rows.last_page }}</span>
          <Link v-if="rows.next_page_url" :href="rows.next_page_url" class="font-medium text-indigo-600">Next</Link><span v-else />
        </div>
      </div>

      <aside v-if="selected" class="space-y-4 rounded-2xl border border-slate-200 bg-white p-4">
        <button type="button" class="text-sm font-medium text-indigo-600 xl:hidden" @click="go({})">Back to the list</button>
        <div data-help="rc-request-head">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-lg font-bold text-slate-900 tabular-nums">{{ selected.number }}</p>
            <AppBadge :color="statusColor[selected.status]">{{ selected.status_label }}</AppBadge>
          </div>
          <p class="text-sm text-slate-600">{{ selected.scholar_name }}<template v-if="selected.batch_year">, batch {{ selected.batch_year }}</template></p>
          <p class="break-all text-xs text-slate-500">{{ [selected.requester_kind !== 'self' ? `Filed by ${selected.requester_name}` : null, selected.email, selected.contact].filter(Boolean).join(' / ') }}</p>
          <p class="mt-1 text-xs text-slate-500">{{ selected.purpose }}</p>
          <p class="mt-2 text-sm"><AppBadge :color="tone[selected.arta.tone]">{{ selected.arta.label }}</AppBadge><span v-if="selected.due_date" class="ml-2 text-slate-600">Due {{ day(selected.due_date) }}</span></p>
          <a :href="route('request-center.queue.slip', selected.id)" target="_blank" rel="noopener" class="text-sm font-medium text-indigo-600">Print request slip</a>
          <a v-if="selected.order_number" :href="route('request-center.queue.order', selected.id)" target="_blank" rel="noopener" class="ml-4 text-sm font-medium text-indigo-600">Order of payment {{ selected.order_number }}</a>
        </div>

        <section data-help="rc-request-files" v-if="selected.attachments.length">
          <h3 class="mb-1 text-sm font-semibold text-slate-900">Requirements</h3>
          <div v-for="a in selected.attachments" :key="a.id" class="flex items-center justify-between gap-2 border-b border-slate-100 py-2 text-sm">
            <a :href="route('request-center.queue.attachment', a.id)" target="_blank" rel="noopener" class="min-w-0 truncate text-indigo-600">{{ a.name }}</a>
            <AppBadge v-if="a.verified" color="green">Verified</AppBadge>
            <AppButton v-else-if="selected.holds" size="sm" variant="secondary" @click="post('verify', a.id)">Verify</AppButton>
            <AppBadge v-else color="amber">Not verified</AppBadge>
          </div>
        </section>

        <AppButton v-if="selected.status === 'submitted' && selected.holds" block @click="post('receive', selected.id)">Receive request</AppButton>

        <div data-help="rc-request-items" class="space-y-4">
        <section v-for="item in selected.items" :key="item.id" class="rounded-xl border border-slate-200 p-3">
          <div class="flex justify-between gap-2 text-sm">
            <p :class="['font-semibold', item.disapproved ? 'text-slate-400 line-through' : 'text-slate-800']">{{ item.name }}</p>
            <p class="font-semibold">{{ peso(item.total) }}</p>
          </div>
          <ol class="mt-2 space-y-1">
            <li v-for="s in item.steps" :key="s.id" :class="['flex justify-between gap-2 text-xs', s.status === 'current' ? 'font-semibold text-indigo-600' : s.status === 'done' ? 'text-slate-700' : 'text-slate-400']">
              <span>{{ s.status === 'done' ? '✓ ' : '' }}{{ s.name }}</span><span>{{ s.status === 'skipped' ? 'Not needed' : s.role }}</span>
            </li>
          </ol>
          <div v-if="['received', 'processing'].includes(selected.status) && item.can_complete" class="mt-3 space-y-2">
            <template v-if="current(item).kind === 'payment'">
              <label class="block"><span :class="label">Official receipt number</span><input v-model="payment.or_number" :class="input" /></label>
              <label class="block"><span :class="label">Amount paid (₱)</span><input v-model="payment.amount_paid" type="number" min="0" step="0.01" :class="input" /></label>
            </template>
            <AppButton block size="sm" @click="post('step', current(item).id, current(item).kind === 'payment' ? { ...payment } : {})">Done: {{ current(item).name }}</AppButton>
          </div>
          <AppButton v-if="!item.disapproved && selected.holds && !['released', 'cancelled'].includes(selected.status)" size="sm" variant="ghost" class="mt-2" @click="asking = { type: 'disapprove', id: item.id }">Disapprove</AppButton>
        </section>
        </div>

        <section data-help="rc-request-release" v-if="selected.status === 'ready' && selected.items.some((i) => i.can_release)" class="space-y-2 rounded-xl border border-indigo-200 bg-indigo-50 p-3">
          <h3 class="text-sm font-semibold text-slate-900">Release in person</h3>
          <label class="block"><span :class="label">Claimed by</span><input v-model="releaseForm.claimed_by_name" :class="input" /></label>
          <label class="block"><span :class="label">ID presented</span><input v-model="releaseForm.id_presented" :class="input" /></label>
          <label v-if="selected.release_tickets.length" class="block">
            <span :class="label">Their queue number (optional)</span>
            <select v-model="releaseForm.ticket_id" :class="input">
              <option value="">No queue number</option>
              <option v-for="t in selected.release_tickets" :key="t.id" :value="t.id">{{ t.code }}{{ t.window ? `, ${t.window}` : '' }}{{ t.serving ? ' (being served)' : '' }}</option>
            </select>
            <span class="mt-1 block text-xs text-slate-500">Choosing it means they are asked to rate only once.</span>
          </label>
          <AppButton block :loading="releaseForm.processing" :disabled="!releaseForm.claimed_by_name || !releaseForm.id_presented" @click="releaseForm.post(route('request-center.queue.release', selected.id), { preserveScroll: true })">Mark as released</AppButton>
        </section>
        <p v-if="selected.status === 'released'" class="text-sm text-slate-600">Claimed by {{ selected.claimed_by_name }} ({{ selected.id_presented }}) on {{ day(selected.released_at) }}.</p>
        <section v-if="selected.survey_qr" data-help="rc-request-rate" class="rounded-xl border border-slate-200 p-3 text-center">
          <h3 class="text-sm font-semibold text-slate-900">Ask them to rate the service</h3>
          <p class="text-xs text-slate-500">They point their phone camera at this code. It opens only the survey.</p>
          <!-- theme-ok: a QR code needs a white backing in night mode too -->
          <img :src="selected.survey_qr" alt="QR code to the satisfaction survey" class="mx-auto my-2 w-44 rounded-xl border border-slate-200 bg-[#fff] p-2" />
        </section>

        <section v-if="selected.status === 'returned' && selected.holds" class="space-y-2 rounded-xl border border-slate-200 p-3">
          <h3 class="text-sm font-semibold text-slate-900">Reply received at the counter</h3>
          <Requirements v-model="reply.attachments" :items="selected.requirements" />
          <AppButton block :loading="reply.processing" @click="reply.post(route('request-center.queue.resubmit', selected.id), { preserveScroll: true })">Put back in the queue</AppButton>
        </section>

        <div data-help="rc-request-return"><AppButton v-if="selected.holds && ['submitted', 'received', 'processing'].includes(selected.status)" variant="secondary" block @click="asking = { type: 'return', id: selected.id }">Return to requester</AppButton></div>

        <AppButton v-if="selected.email && selected.series !== 'I' && selected.holds" variant="ghost" size="sm" @click="post('new-link', selected.id)">Cancel the old tracking link and email a new one</AppButton>

        <details class="text-xs text-slate-500">
          <summary class="cursor-pointer font-semibold">History</summary>
          <p v-for="(e, i) in selected.events" :key="i" class="mt-1">{{ stamp(e.at) }} {{ e.action }}<template v-if="e.remarks">: {{ e.remarks }}</template></p>
        </details>
      </aside>
      <p v-else class="hidden rounded-2xl border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500 xl:block">Choose a request to work on it.</p>
    </div>

    <AppModal :show="!!asking" :title="asking?.type === 'return' ? 'Return to requester' : 'Disapprove document'" @close="asking = null">
      <label class="block"><span :class="label">Reason (the requester will read this)</span><textarea v-model="reason" rows="4" :class="input" /></label>
      <template #footer>
        <AppButton variant="secondary" @click="asking = null">Close</AppButton>
        <AppButton :disabled="!reason.trim()" @click="sendReason">{{ asking?.type === 'return' ? 'Return request' : 'Disapprove' }}</AppButton>
      </template>
    </AppModal>

    <AppModal :show="walk" title="Add walk-in request" size="xl" @close="walk = false">
      <div class="space-y-3">
        <div class="grid gap-3 sm:grid-cols-2">
          <label><span :class="label">Series</span>
            <select v-model="walkForm.series" :class="input" @change="walkForm.documents = []"><option value="A">Alumni</option><option value="S">Current student</option><option value="I">Internal</option></select>
          </label>
          <label><span :class="label">Name on the record</span><input v-model="walkForm.scholar_name" :class="input" /></label>
          <label><span :class="label">Contact number</span><input v-model="walkForm.contact" :class="input" /></label>
          <label><span :class="label">Email (optional)</span><input v-model="walkForm.email" type="email" :class="input" /></label>
        </div>
        <DocumentPicker v-model="walkForm.documents" :documents="walkDocs" :pages="walkForm.pages" />
        <label class="block"><span :class="label">Purpose</span><input v-model="walkForm.purpose" :class="input" /></label>
        <p class="text-xs text-slate-500">Check the ID and other requirements at the counter.</p>
        <p v-for="e in Object.values(walkForm.errors)" :key="e" class="text-sm text-danger-600">{{ e }}</p>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="walk = false">Close</AppButton>
        <AppButton :loading="walkForm.processing" :disabled="!walkForm.scholar_name || !walkForm.purpose || !walkForm.documents.length" @click="addWalkIn">Add request</AppButton>
      </template>
    </AppModal>
  </AdminLayout>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { Head, Link, router, usePage, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppModal from '@/Components/AppModal.vue'
import { input, label } from './Components/format'

const props = defineProps({ lines: Array, windows: Array, mine: Array, windowId: Number, serving: Object, waiting: Array, stats: Object, join: Object, issued: Object })

const flash = computed(() => usePage().props.flash ?? {})
const errors = computed(() => [...new Set(Object.values(usePage().props.errors ?? {}))])
const desk = computed(() => props.windows.find((w) => w.id === props.windowId))
const line = computed(() => props.lines.find((l) => l.id === desk.value?.line_id))
const otherLines = computed(() => props.lines.filter((l) => l.id !== line.value?.id))

const showJoin = ref(false)
const giving = ref(false)
const given = ref(null)
watch(() => props.issued, (ticket) => { if (ticket) given.value = ticket }, { immediate: true })

const form = useForm({ line_id: line.value?.id ?? props.lines[0]?.id, priority: false, request_number: '' })
const open = (id) => router.get(route('request-center.counter.index'), { window: id }, { preserveState: true })
const issue = () => form.post(route('request-center.counter.issue'), { preserveScroll: true, onSuccess: () => { giving.value = false; form.reset('request_number', 'priority') } })
const act = (action, data = {}) => router.post(route('request-center.counter.act', [props.serving.id, action]), data, { preserveScroll: true })
const call = () => router.post(route('request-center.counter.call', props.windowId), {}, { preserveScroll: true })
const next = () => router.post(route('request-center.counter.next', props.windowId), {}, { preserveScroll: true })
const decide = (id, approve) => router.post(route('request-center.counter.priority', id), { approve }, { preserveScroll: true })
const toggleLine = () => router.post(route('request-center.counter.line', line.value.id), { is_open: !line.value.is_open }, { preserveScroll: true })

// Another window shares the line, and phones join it.
let timer
onMounted(() => { timer = setInterval(() => router.reload({ only: ['serving', 'waiting', 'stats', 'join', 'lines'] }), 5000) })
onUnmounted(() => clearInterval(timer))
</script>

<template>
  <Head title="Counter" />
  <AdminLayout title="Counter">
    <AppPageHeader title="Counter" subtitle="Walk-in queue for today">
      <template #actions>
        <span data-help="rc-counter-issue" class="flex flex-wrap gap-2">
          <AppButton variant="secondary" @click="showJoin = true">Show joining QR</AppButton>
          <AppButton @click="giving = true">Give a number</AppButton>
        </span>
      </template>
    </AppPageHeader>
    <div v-if="flash.success" class="mb-3 rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">{{ flash.success }}</div>
    <div v-if="errors.length" class="mb-3 rounded-lg border border-danger-100 bg-danger-50 px-4 py-3 text-sm text-danger-600"><p v-for="e in errors" :key="e">{{ e }}</p></div>

    <div class="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_22rem]">
      <div class="space-y-4">
        <nav data-help="rc-counter-windows" class="flex gap-2 overflow-x-auto">
          <AppButton v-for="w in windows.filter((x) => mine.includes(x.id))" :key="w.id" :variant="w.id === windowId ? 'primary' : 'secondary'" @click="open(w.id)">{{ w.name }}</AppButton>
        </nav>

        <section v-if="windowId" data-help="rc-counter-serving" class="rounded-2xl border border-slate-200 bg-white p-6 text-center">
          <p class="text-sm text-slate-500">Now serving at {{ desk?.name }}, {{ line?.name }} line</p>
          <p class="my-2 text-7xl font-extrabold tracking-tight tabular-nums text-slate-900">{{ serving?.code ?? '—' }}</p>
          <p class="flex flex-wrap justify-center gap-2">
            <AppBadge v-if="serving?.priority" color="amber">Priority</AppBadge>
            <AppBadge v-if="serving?.priority_requested" color="amber">Asked for priority, not confirmed</AppBadge>
            <AppBadge v-if="serving?.acknowledged" color="green">Client says they are on the way</AppBadge>
          </p>
          <Link v-if="serving?.request_id" :href="route('request-center.queue.show', serving.request_id)" class="text-sm font-semibold text-indigo-600">{{ serving.request_number }}, {{ serving.name }}</Link>
          <div class="mt-4 flex flex-wrap justify-center gap-2">
            <AppButton v-if="!serving" size="lg" :disabled="!waiting.length" @click="call">Call next</AppButton>
            <template v-else>
              <AppButton @click="next">{{ waiting.length ? 'Done, call next' : 'Done' }}</AppButton>
              <AppButton variant="secondary" @click="act('recall')">Call again</AppButton>
              <AppButton v-for="l in otherLines" :key="l.id" variant="secondary" @click="act('transfer', { line_id: l.id })">Send to {{ l.name }}</AppButton>
              <AppButton variant="ghost" @click="act('no-show')">Did not come</AppButton>
            </template>
          </div>
        </section>
        <p v-else class="rounded-2xl border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500">No window is assigned to your role. You can still give numbers.</p>

        <div v-if="stats" class="grid gap-3 sm:grid-cols-3">
          <div v-for="[title, value] in [['Served today', stats.served], ['Average service time', stats.average === null ? '—' : `${stats.average} min`], ['Longest wait now', stats.longest === null ? '—' : `${stats.longest} min`]]" :key="title" class="rounded-2xl border border-slate-200 bg-white p-4">
            <p class="text-xs text-slate-500">{{ title }}</p>
            <p class="text-2xl font-bold tabular-nums text-slate-900">{{ value }}</p>
          </div>
        </div>
      </div>

      <aside class="space-y-4">
        <label v-if="line && mine.includes(windowId)" class="flex cursor-pointer items-center justify-between gap-3 rounded-2xl border border-slate-200 bg-white p-4">
          <span>
            <span class="block text-sm font-semibold text-slate-900">{{ line.name }} line is {{ line.is_open ? 'open' : 'closed' }}</span>
            <span class="block text-xs text-slate-500">{{ line.is_open ? 'Clients can get a number' : 'Only staff can give a number' }}</span>
          </span>
          <input type="checkbox" role="switch" :checked="line.is_open" class="h-5 w-5 rounded border-slate-300 text-indigo-600" @change="toggleLine" />
        </label>
        <section data-help="rc-counter-waiting" class="rounded-2xl border border-slate-200 bg-white p-4">
          <h2 class="mb-2 text-sm font-semibold text-slate-900">Waiting {{ waiting.length }}</h2>
          <p v-if="!waiting.length" class="text-sm text-slate-500">No one is waiting.</p>
          <div v-for="t in waiting" :key="t.id" class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 py-2 last:border-0">
            <span>
              <span class="block text-base font-bold tabular-nums text-slate-900">{{ t.code }}</span>
              <span class="block text-xs text-slate-500">{{ t.source === 'phone' ? 'On phone' : 'Given at the counter' }}, {{ t.waited }} min</span>
            </span>
            <span class="flex items-center gap-2">
              <AppBadge v-if="t.priority" color="amber">Priority</AppBadge>
              <a v-if="t.source !== 'phone'" :href="route('request-center.counter.print', t.id)" target="_blank" rel="noopener" class="text-sm font-semibold text-indigo-600">Print</a>
            </span>
            <span v-if="t.priority_requested" class="flex w-full flex-wrap items-center gap-2 rounded-lg bg-warning-50 px-3 py-2">
              <span class="mr-auto text-xs font-semibold text-warning-700">Asks for priority</span>
              <AppButton size="sm" @click="decide(t.id, true)">Confirm</AppButton>
              <AppButton size="sm" variant="ghost" @click="decide(t.id, false)">Not eligible</AppButton>
            </span>
          </div>
        </section>
      </aside>
    </div>

    <AppModal :show="showJoin" title="Get a number on your phone" @close="showJoin = false">
      <div class="space-y-2 text-center">
        <img :src="join.qr" alt="QR code to join the queue" class="mx-auto w-64 rounded-xl" />
        <p class="text-sm text-slate-600">The client points their camera at this code.</p>
      </div>
    </AppModal>

    <AppModal :show="giving" title="Give a number" @close="giving = false">
      <div class="space-y-3">
        <label class="block"><span :class="label">Line</span><select v-model="form.line_id" :class="input"><option v-for="l in lines" :key="l.id" :value="l.id">{{ l.name }}</option></select></label>
        <label class="block"><span :class="label">Request number (optional)</span><input v-model="form.request_number" :class="input" placeholder="A-2026-12-001" /></label>
        <label class="flex items-start gap-2 text-sm"><input v-model="form.priority" type="checkbox" class="mt-0.5 rounded border-slate-300 text-indigo-600" />Priority: senior citizen, person with disability or pregnant</label>
        <p v-for="e in Object.values(form.errors)" :key="e" class="text-sm text-danger-600">{{ e }}</p>
      </div>
      <template #footer>
        <AppButton variant="secondary" @click="giving = false">Close</AppButton>
        <AppButton :loading="form.processing" @click="issue">Give number</AppButton>
      </template>
    </AppModal>

    <AppModal :show="!!given" :title="given ? `Number ${given.code}` : ''" @close="given = null">
      <div v-if="given" class="space-y-2 text-center">
        <img :src="given.qr" alt="QR code to follow this number" class="mx-auto w-56 rounded-xl" />
        <p class="text-sm text-slate-600">The client scans this to follow their number on their phone.</p>
      </div>
      <template #footer>
        <AppButton v-if="given" as="a" variant="secondary" :href="route('request-center.counter.print', given.id)" target="_blank">Print instead</AppButton>
        <AppButton @click="given = null">Done</AppButton>
      </template>
    </AppModal>
  </AdminLayout>
</template>

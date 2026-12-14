<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Head, Link, router, usePage, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import { input, label } from './Components/format'

const props = defineProps({ windows: Array, mine: Array, windowId: Number, serving: Object, waiting: Array })

const flash = computed(() => usePage().props.flash ?? {})
const errors = computed(() => [...new Set(Object.values(usePage().props.errors ?? {}))])
const form = useForm({ window_id: props.windowId ?? props.windows[0]?.id, priority: false, request_number: '' })
const moveTo = ref('')

const open = (id) => router.get(route('request-center.counter.index'), { window: id }, { preserveState: true })
const issue = () => form.post(route('request-center.counter.issue'), { preserveScroll: true, onSuccess: () => form.reset('request_number', 'priority') })
const act = (action, data = {}) => router.post(route('request-center.counter.act', [props.serving.id, action]), data, { preserveScroll: true })
const call = () => router.post(route('request-center.counter.call', props.windowId), {}, { preserveScroll: true })

// Another desk may add or send people here.
let timer
onMounted(() => { timer = setInterval(() => router.reload({ only: ['serving', 'waiting'] }), 10000) })
onUnmounted(() => clearInterval(timer))
</script>

<template>
  <Head title="Counter" />
  <AdminLayout title="Counter">
    <AppPageHeader title="Counter" subtitle="Walk-in queue for today" />
    <div v-if="flash.success" class="mb-3 flex flex-wrap items-center gap-3 rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">
      {{ flash.success }}
      <a v-if="flash.ticket_id" :href="route('request-center.counter.print', flash.ticket_id)" target="_blank" rel="noopener" class="font-semibold underline">Print ticket</a>
    </div>
    <div v-if="errors.length" class="mb-3 rounded-lg border border-danger-100 bg-danger-50 px-4 py-3 text-sm text-danger-600"><p v-for="e in errors" :key="e">{{ e }}</p></div>

    <div class="grid items-start gap-4 lg:grid-cols-[minmax(0,1fr)_20rem]">
      <div class="space-y-4">
        <nav data-help="rc-counter-windows" class="flex gap-2 overflow-x-auto">
          <AppButton v-for="w in windows.filter((x) => mine.includes(x.id))" :key="w.id" :variant="w.id === windowId ? 'primary' : 'secondary'" @click="open(w.id)">{{ w.name }}</AppButton>
        </nav>

        <section data-help="rc-counter-serving" v-if="windowId" class="rounded-2xl border border-slate-200 bg-white p-6 text-center">
          <p class="text-sm text-slate-500">Now serving</p>
          <p class="my-2 text-6xl font-bold tabular-nums text-slate-900">{{ serving?.code ?? '—' }}</p>
          <p v-if="serving?.priority"><AppBadge color="amber">Priority</AppBadge></p>
          <Link v-if="serving?.request_id" :href="route('request-center.queue.show', serving.request_id)" class="text-sm font-semibold text-indigo-600">{{ serving.request_number }}, {{ serving.name }}</Link>
          <div class="mt-4 flex flex-wrap justify-center gap-2">
            <AppButton v-if="!serving" size="lg" :disabled="!waiting.length" @click="call">Call next</AppButton>
            <template v-else>
              <AppButton @click="act('done')">Done</AppButton>
              <AppButton variant="secondary" @click="act('recall')">Call again</AppButton>
              <AppButton variant="ghost" @click="act('no-show')">Did not come</AppButton>
            </template>
          </div>
          <div v-if="serving" class="mx-auto mt-3 flex max-w-sm gap-2">
            <select v-model="moveTo" :class="input" aria-label="Send to another window">
              <option value="">Send to another window</option>
              <option v-for="w in windows.filter((x) => x.id !== windowId)" :key="w.id" :value="w.id">{{ w.name }}</option>
            </select>
            <AppButton variant="secondary" :disabled="!moveTo" @click="act('transfer', { window_id: moveTo }); moveTo = ''">Send</AppButton>
          </div>
        </section>
        <p v-else class="rounded-2xl border border-dashed border-slate-300 p-8 text-center text-sm text-slate-500">No window is assigned to your role. You can still issue tickets.</p>
      </div>

      <aside class="space-y-4">
        <section data-help="rc-counter-issue" class="space-y-3 rounded-2xl border border-slate-200 bg-white p-4">
          <h2 class="text-sm font-semibold text-slate-900">Issue a ticket</h2>
          <label class="block"><span :class="label">For</span><select v-model="form.window_id" :class="input"><option v-for="w in windows" :key="w.id" :value="w.id">{{ w.name }}</option></select></label>
          <label class="block"><span :class="label">Request number (optional)</span><input v-model="form.request_number" :class="input" placeholder="A-2026-12-001" /></label>
          <label class="flex items-start gap-2 text-sm"><input v-model="form.priority" type="checkbox" class="mt-0.5 rounded border-slate-300 text-indigo-600" />Priority: senior citizen, person with disability or pregnant</label>
          <AppButton block :loading="form.processing" @click="issue">Issue ticket</AppButton>
        </section>
        <section data-help="rc-counter-waiting" class="rounded-2xl border border-slate-200 bg-white p-4">
          <h2 class="mb-2 text-sm font-semibold text-slate-900">Waiting {{ waiting.length }}</h2>
          <p v-if="!waiting.length" class="text-sm text-slate-500">No one is waiting.</p>
          <div v-for="t in waiting" :key="t.id" class="flex items-center justify-between border-b border-slate-100 py-2 text-sm last:border-0">
            <span class="font-bold tabular-nums">{{ t.code }}</span>
            <span class="flex items-center gap-2"><AppBadge v-if="t.priority" color="amber">Priority</AppBadge><a :href="route('request-center.counter.print', t.id)" target="_blank" rel="noopener" class="text-indigo-600">Print</a></span>
          </div>
        </section>
      </aside>
    </div>
  </AdminLayout>
</template>

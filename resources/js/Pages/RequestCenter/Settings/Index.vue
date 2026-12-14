<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import { input, label, peso } from '../Components/format'

const props = defineProps({ types: Array, roles: Array, general: Object, sequences: Object, lines: Array, windows: Array, displayUrl: String })

const KINDS = [['review', 'Review and approve'], ['order_of_payment', 'Order of payment'], ['payment', 'Payment'], ['task', 'Task'], ['prepare', 'Prepare'], ['release', 'Release']]
const AUDIENCES = [['alumni', 'Alumni'], ['student', 'Current students'], ['personnel', 'Personnel']]
const LIMIT = { simple: 3, complex: 7, highly_technical: 20 }

const editing = ref(props.types[0]?.id ?? null)
const fields = (t) => ({
  code: t?.code ?? '', name: t?.name ?? '', description: t?.description ?? '', audiences: [...(t?.audiences ?? ['alumni'])],
  fee: t?.fee ?? 0, fee_unit: t?.fee_unit ?? 'flat', arta_class: t?.arta_class ?? 'simple', processing_days: t?.processing_days ?? 3,
  requirements: (t?.requirements ?? [{ key: 'valid_id', label: 'Valid ID of the scholar or alumnus', required: true }]).map((r) => ({ ...r })),
  is_active: t?.is_active ?? true,
  steps: t ? t.steps.map(({ name, kind, role_name, target_minutes }) => ({ name, kind, role_name, target_minutes })) : [
    { name: 'Review and approve', kind: 'review', role_name: 'Registrar', target_minutes: 5 },
    { name: 'Prepare the document', kind: 'prepare', role_name: 'Registrar', target_minutes: 20 },
    { name: 'Release', kind: 'release', role_name: 'Records', target_minutes: 5 },
  ],
})

const form = useForm(fields(props.types[0]))
const type = computed(() => props.types.find((t) => t.id === editing.value))

function edit(t) {
  editing.value = t?.id ?? null
  form.defaults(fields(t)).reset()
  form.clearErrors()
}
const move = (i, by) => { const [s] = form.steps.splice(i, 1); form.steps.splice(i + by, 0, s) }
const dragged = ref(null)
const drop = (i) => { if (dragged.value !== null && dragged.value !== i) move(dragged.value, i - dragged.value); dragged.value = null }
const addStep = () => form.steps.splice(Math.max(0, form.steps.length - 1), 0, { name: '', kind: 'task', role_name: 'Registrar', target_minutes: 5 })
const addRequirement = () => form.requirements.push({ key: `req_${Date.now()}`, label: '', required: true })
const reset = () => { form.fee = type.value.defaults.fee; form.processing_days = type.value.defaults.processing_days }
const save = () => type.value
  ? form.put(route('request-center.settings.documents.update', type.value.id), { preserveScroll: true })
  : form.post(route('request-center.settings.documents.store'), { preserveScroll: true, onSuccess: () => edit(props.types.at(-1)) })

const general = useForm({ ...props.general })
const numbers = useForm({ A: props.sequences.A, S: props.sequences.S, I: props.sequences.I })

const desks = ref([])
watch(() => props.windows, (list) => { desks.value = (list ?? []).map((w) => reactive({ ...w })) }, { immediate: true })
const addDesk = () => desks.value.push(reactive({ id: null, line_id: props.lines[0]?.id, name: '', role_name: 'Registrar', is_active: true }))
const queues = ref([])
watch(() => props.lines, (list) => { queues.value = (list ?? []).map((l) => reactive({ ...l })) }, { immediate: true })
const addLine = () => queues.value.push(reactive({ id: null, name: '', prefix: '', description: '', is_active: true }))
const saveLine = (l) => l.id
  ? router.put(route('request-center.settings.lines.update', l.id), l, { preserveScroll: true })
  : router.post(route('request-center.settings.lines.store'), l, { preserveScroll: true })
const saveDesk = (w) => w.id
  ? router.put(route('request-center.settings.windows.update', w.id), w, { preserveScroll: true })
  : router.post(route('request-center.settings.windows.store'), w, { preserveScroll: true })
const newKey = () => router.post(route('request-center.settings.display-key'), {}, { preserveScroll: true })
</script>

<template>
  <Head title="Request Center Settings" />
  <AdminLayout title="Request Center Settings">
    <AppPageHeader title="Documents and workflow" subtitle="Changes apply to new requests. Open requests keep what they were filed with.">
      <template #actions><AppButton @click="edit(null)">Add document</AppButton></template>
    </AppPageHeader>
    <div v-if="$page.props.flash?.success" class="mb-3 rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">{{ $page.props.flash.success }}</div>

    <div class="grid items-start gap-4 lg:grid-cols-[18rem_minmax(0,1fr)]">
      <nav data-help="rc-set-list" class="rounded-2xl border border-slate-200 bg-white p-2">
        <button v-for="t in types" :key="t.id" type="button" :class="['flex w-full justify-between gap-2 rounded-lg p-3 text-left', editing === t.id ? 'bg-indigo-50' : 'hover:bg-slate-50']" @click="edit(t)">
          <span class="min-w-0">
            <span :class="['block text-sm font-semibold', editing === t.id ? 'text-indigo-600' : 'text-slate-800']">{{ t.name }}</span>
            <span class="block text-xs text-slate-500">{{ t.is_active ? t.audiences.join(', ') : 'Retired' }}</span>
          </span>
          <span class="text-sm font-semibold text-slate-800">{{ peso(t.fee) }}</span>
        </button>
      </nav>

      <div class="space-y-4">
        <section data-help="rc-set-details" class="rounded-2xl border border-slate-200 bg-white p-5">
          <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <label class="sm:col-span-2"><span :class="label">Document name</span><input v-model="form.name" :class="input" /></label>
            <label><span :class="label">Short code</span><input v-model="form.code" :class="input" maxlength="20" /></label>
            <label><span :class="label">Fee (₱)</span><input v-model="form.fee" type="number" min="0" step="0.01" :class="input" /></label>
            <label><span :class="label">Charged</span><select v-model="form.fee_unit" :class="input"><option value="flat">per document</option><option value="per_page">per page</option></select></label>
            <label><span :class="label">ARTA class</span><select v-model="form.arta_class" :class="input"><option value="simple">Simple, up to 3 days</option><option value="complex">Complex, up to 7 days</option><option value="highly_technical">Highly technical, up to 20 days</option></select></label>
            <label><span :class="label">Processing working days</span><input v-model="form.processing_days" type="number" min="1" :max="LIMIT[form.arta_class]" :class="input" /></label>
            <div><span :class="label">Release</span><p class="py-2 text-sm text-slate-600">In person</p></div>
            <fieldset><legend :class="label">Who can request</legend>
              <label v-for="[v, t] in AUDIENCES" :key="v" class="mr-3 inline-flex items-center gap-1.5 text-sm"><input v-model="form.audiences" type="checkbox" :value="v" class="rounded border-slate-300 text-indigo-600" />{{ t }}</label>
            </fieldset>
          </div>
          <p v-if="type?.defaults" class="mt-3 text-xs text-slate-500">Default from the Citizen's Charter: {{ peso(type.defaults.fee) }}, {{ type.defaults.processing_days }} working days.
            <button type="button" class="font-semibold text-indigo-600" @click="reset">Reset to default</button></p>

          <h3 class="mb-2 mt-4 text-sm font-semibold text-slate-900">Requirements</h3>
          <div v-for="(r, i) in form.requirements" :key="r.key" class="mb-2 flex flex-wrap items-center gap-2">
            <input v-model="r.label" :class="[input, 'flex-1']" aria-label="Requirement" />
            <label class="inline-flex items-center gap-1 text-xs"><input v-model="r.required" type="checkbox" class="rounded border-slate-300 text-indigo-600" />Required</label>
            <AppButton size="sm" variant="ghost" @click="form.requirements.splice(i, 1)">Remove</AppButton>
          </div>
          <AppButton size="sm" variant="secondary" @click="addRequirement">Add requirement</AppButton>
          <label class="mt-3 flex items-center gap-2 text-sm"><input v-model="form.is_active" type="checkbox" class="rounded border-slate-300 text-indigo-600" />Offered to requesters</label>
        </section>

        <section data-help="rc-set-workflow" class="rounded-2xl border border-slate-200 bg-white p-5">
          <h2 class="mb-3 text-sm font-semibold text-slate-900">Workflow</h2>
          <div v-for="(s, i) in form.steps" :key="i" draggable="true" class="mb-2 grid items-center gap-2 rounded-xl border border-slate-200 p-3 sm:grid-cols-[1.5rem_1fr_11rem_10rem_auto]" @dragstart="dragged = i" @dragover.prevent @drop="drop(i)">
            <span class="text-sm font-bold text-indigo-600">{{ i + 1 }}</span>
            <input v-model="s.name" :class="input" aria-label="Step name" placeholder="Step name" />
            <select v-model="s.kind" :class="input" aria-label="Step type"><option v-for="[v, t] in KINDS" :key="v" :value="v">{{ t }}</option></select>
            <select v-model="s.role_name" :class="input" aria-label="Handled by"><option v-for="r in roles" :key="r" :value="r">{{ r }}</option></select>
            <span class="flex gap-1">
              <AppButton size="sm" variant="ghost" :disabled="i === 0" aria-label="Move up" @click="move(i, -1)">↑</AppButton>
              <AppButton size="sm" variant="ghost" :disabled="i === form.steps.length - 1" aria-label="Move down" @click="move(i, 1)">↓</AppButton>
              <AppButton size="sm" variant="ghost" @click="form.steps.splice(i, 1)">Remove</AppButton>
            </span>
          </div>
          <ul class="my-2 text-sm text-danger-600"><li v-for="e in Object.values(form.errors)" :key="e">{{ e }}</li></ul>
          <div class="flex justify-between gap-2"><AppButton size="sm" variant="secondary" @click="addStep">Add step</AppButton><AppButton :loading="form.processing" @click="save">Save changes</AppButton></div>
        </section>

        <section class="space-y-3 rounded-2xl border border-slate-200 bg-white p-5">
          <h2 class="text-sm font-semibold text-slate-900">Public form</h2>
          <label class="flex items-center gap-2 text-sm"><input v-model="general.public_enabled" type="checkbox" class="rounded border-slate-300 text-indigo-600" />Open the public request form</label>
          <label class="block"><span :class="label">Extra notice for this form (leave empty to use the published Atlas Privacy Notice)</span><textarea v-model="general.privacy_notice" rows="5" :class="input" /></label>
          <label class="block"><span :class="label">Where and when to claim</span><input v-model="general.claim_location" :class="input" /></label>
          <p v-for="e in Object.values(general.errors)" :key="e" class="text-sm text-danger-600">{{ e }}</p>
          <p class="break-all text-xs text-slate-500">Public address: {{ route('request-center.public.create') }}</p>
          <AppButton :loading="general.processing" @click="general.put(route('request-center.settings.general'), { preserveScroll: true })">Save</AppButton>
        </section>

        <section data-help="rc-set-windows" class="space-y-3 rounded-2xl border border-slate-200 bg-white p-5">
          <h2 class="text-sm font-semibold text-slate-900">Queue lines</h2>
          <p class="text-xs text-slate-500">One line per service. The letter starts its ticket numbers. All windows of a line call from it.</p>
          <p v-for="e in Object.values($page.props.errors ?? {})" :key="e" class="text-sm text-danger-600">{{ e }}</p>
          <div v-for="(l, i) in queues" :key="l.id ?? `new-${i}`" class="grid items-center gap-2 sm:grid-cols-[10rem_5rem_1fr_auto_auto]">
            <input v-model="l.name" :class="input" aria-label="Line name" placeholder="Line name" />
            <input v-model="l.prefix" :class="input" aria-label="Ticket letter" placeholder="Letter" maxlength="3" />
            <input v-model="l.description" :class="input" aria-label="What it is for" placeholder="What it is for" />
            <label class="inline-flex items-center gap-1 text-xs"><input v-model="l.is_active" type="checkbox" class="rounded border-slate-300 text-indigo-600" />In use</label>
            <AppButton size="sm" variant="secondary" @click="saveLine(l)">Save</AppButton>
          </div>
          <AppButton size="sm" variant="secondary" @click="addLine">Add line</AppButton>

          <h2 class="pt-3 text-sm font-semibold text-slate-900">Queue windows</h2>
          <div v-for="(w, i) in desks" :key="w.id ?? `new-${i}`" class="grid items-center gap-2 sm:grid-cols-[1fr_10rem_12rem_auto_auto]">
            <input v-model="w.name" :class="input" aria-label="Window name" placeholder="Window name" />
            <select v-model="w.line_id" :class="input" aria-label="Line"><option v-for="l in lines" :key="l.id" :value="l.id">{{ l.name }}</option></select>
            <select v-model="w.role_name" :class="input" aria-label="Served by"><option v-for="r in roles" :key="r" :value="r">{{ r }}</option></select>
            <label class="inline-flex items-center gap-1 text-xs"><input v-model="w.is_active" type="checkbox" class="rounded border-slate-300 text-indigo-600" />Open</label>
            <AppButton size="sm" variant="secondary" @click="saveDesk(w)">Save</AppButton>
          </div>
          <AppButton size="sm" variant="secondary" @click="addDesk">Add window</AppButton>
          <p class="break-all text-xs text-slate-500">Now serving screen (open on the TV, keep the address private): <a :href="displayUrl" target="_blank" rel="noopener" class="font-semibold text-indigo-600">{{ displayUrl }}</a></p>
          <AppButton size="sm" variant="ghost" @click="newKey">Make a new screen address</AppButton>
        </section>

        <section data-help="rc-set-numbers" class="rounded-2xl border border-slate-200 bg-white p-5">
          <h2 class="text-sm font-semibold text-slate-900">Next request numbers</h2>
          <p class="mb-3 text-xs text-slate-500">Set these to continue from the spreadsheet. The number never resets.</p>
          <div class="grid gap-3 sm:grid-cols-3">
            <label v-for="[k, t] in [['A', 'Alumni (A-)'], ['S', 'Students (S-)'], ['I', 'Internal (I-)']]" :key="k"><span :class="label">{{ t }}</span><input v-model="numbers[k]" type="number" min="1" :class="input" /></label>
          </div>
          <p v-for="e in Object.values(numbers.errors)" :key="e" class="mt-2 text-sm text-danger-600">{{ e }}</p>
          <AppButton class="mt-3" :loading="numbers.processing" @click="numbers.put(route('request-center.settings.sequences'), { preserveScroll: true })">Save numbers</AppButton>
        </section>
      </div>
    </div>
  </AdminLayout>
</template>

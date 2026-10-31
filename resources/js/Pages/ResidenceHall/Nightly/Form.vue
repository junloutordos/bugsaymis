<script setup>
import { ref, computed, reactive } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import { prepareDisciplineFile, readAsDataUri, formatSize, DISCIPLINE_MAX_TOTAL } from '@/Composables/useDisciplineFiles.js'
import {
  CameraIcon, XMarkIcon, PaperAirplaneIcon, ExclamationTriangleIcon, CheckIcon, MagnifyingGlassIcon,
  HeartIcon, ArrowTopRightOnSquareIcon, ClockIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  type:       String,
  label:      String,
  time:       String,
  night:      String,
  hall:       String,
  halls:      Array,
  hallLocked: Boolean,
  roster:     Array,      // [{ intern_id, name, grade, room, leave }]
  checkers:   Array,      // [{ id, name, role_label }]
  record:     Object,     // present when editing
  clinic:     Array,
  canFileReferral: Boolean,
  limits:     Object,
  lateAfter:  String,
})

const editing = computed(() => !!props.record)
const isHeadcount = computed(() => props.type === 'headcount')
const hallLabel = (h) => (h === 'GRH' ? 'Girls Residence Hall' : 'Boys Residence Hall')
const fmtNight = computed(() => new Date(props.night + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }))
const willBeLate = computed(() => !editing.value && Date.now() > new Date(props.lateAfter).getTime())

// ── Checked / Monitored by ─────────────────────────────────────────────────
const grouped = computed(() => ['Dorm Manager', 'Dorm Staff', 'Dorm Volunteer']
  .map(label => ({ label, items: props.checkers.filter(r => r.role_label === label) }))
  .filter(g => g.items.length))

const initialChecker = props.record
  ? (props.record.checked_by_type === 'referrer' ? `r:${props.record.referrer_id}` : props.record.checked_by_type)
  : 'self'
const checker = ref(initialChecker)

// ── Headcount marks ────────────────────────────────────────────────────────
// present: true | false | null (not yet marked). A dormer out on an approved leave pass starts as Absent with the reason filled in.
const saved = Object.fromEntries((props.record?.lines || []).map(l => [l.rh_intern_id, l]))
const marks = reactive(Object.fromEntries((props.roster || []).map(d => {
  const s = saved[d.intern_id]
  if (s) return [d.intern_id, { present: s.present, remarks: s.remarks || '', leave_pass_id: s.leave_pass_id || null, fromLeave: !!s.leave_pass_id }]
  if (d.leave) return [d.intern_id, { present: false, remarks: d.leave.text, leave_pass_id: d.leave.id, fromLeave: true }]
  return [d.intern_id, { present: null, remarks: '', leave_pass_id: null, fromLeave: false }]
})))

const search = ref('')
const visible = computed(() => {
  const q = search.value.trim().toLowerCase()
  return (props.roster || []).filter(d => !q || d.name.toLowerCase().includes(q))
})
const byGrade = computed(() => {
  const groups = new Map()
  for (const d of visible.value) {
    const g = d.grade ?? 0
    if (!groups.has(g)) groups.set(g, [])
    groups.get(g).push(d)
  }
  return [...groups.entries()].sort((a, b) => a[0] - b[0]).map(([grade, rows]) => ({ grade, rows }))
})

const counts = computed(() => {
  let present = 0, absent = 0, unmarked = 0
  for (const d of props.roster || []) {
    const m = marks[d.intern_id]
    if (m.present === true) present++
    else if (m.present === false) absent++
    else unmarked++
  }
  return { present, absent, unmarked }
})

function mark(id, value) {
  const m = marks[id]
  m.present = value
  if (value) { m.remarks = ''; m.leave_pass_id = null; m.fromLeave = false }
}
function markAllPresent() {
  for (const d of props.roster || []) if (marks[d.intern_id].present === null) marks[d.intern_id].present = true
}
const gradeUnmarked = (rows) => rows.filter(d => marks[d.intern_id].present === null).length
function markGradePresent(rows) {
  for (const d of rows) if (marks[d.intern_id].present === null) marks[d.intern_id].present = true
}

// ── Photos ─────────────────────────────────────────────────────────────────
const keep = ref((props.record?.photos || []).map((_, i) => i))
const existing = computed(() => (props.record?.photos || []).map((url, i) => ({ url, i })).filter(p => keep.value.includes(p.i)))
const added = ref([])
const photoError = ref('')
const photoCount = computed(() => existing.value.length + added.value.length)
const addedBytes = computed(() => added.value.reduce((n, p) => n + p.size, 0))

async function onPhotos(e) {
  photoError.value = ''
  for (const file of Array.from(e.target.files || [])) {
    if (photoCount.value >= props.limits.photos) { photoError.value = `Up to ${props.limits.photos} photos per form.`; break }
    if (!file.type.startsWith('image/') && !/\.(heic|heif)$/i.test(file.name)) { photoError.value = `"${file.name}" is not an image.`; continue }
    const out = await prepareDisciplineFile(file)
    if (out.error) { photoError.value = out.error; continue }
    if (addedBytes.value + out.file.size > DISCIPLINE_MAX_TOTAL) { photoError.value = 'The photos are too large in total. Remove one first.'; break }
    added.value.push({ uri: await readAsDataUri(out.file), size: out.file.size })
  }
  e.target.value = ''
}

// ── Submit ─────────────────────────────────────────────────────────────────
const form = useForm({ remarks: props.record?.remarks || '' })
const clientErrors = ref({})
const err = (k) => clientErrors.value[k] || form.errors[k]

function validate() {
  const errs = {}
  if (photoCount.value < 1) errs.photos = 'Attach at least one photo as proof.'
  if (isHeadcount.value) {
    if (counts.value.unmarked) errs.lines = `${counts.value.unmarked} ${counts.value.unmarked === 1 ? 'dormer is' : 'dormers are'} not marked yet.`
    for (const d of props.roster) {
      const m = marks[d.intern_id]
      if (m.present === false && !m.remarks.trim()) errs[`lines.${d.intern_id}.remarks`] = 'Enter the reason.'
    }
  }
  clientErrors.value = errs
  return !Object.keys(errs).length
}

function submit() {
  if (!validate()) {
    requestAnimationFrame(() => document.querySelector('[data-invalid="true"]')?.scrollIntoView({ behavior: 'smooth', block: 'center' }))
    return
  }
  const checkedType = checker.value.startsWith('r:') ? 'referrer' : checker.value
  form.transform((d) => ({
    hall: props.hall,
    checked_by_type: checkedType,
    referrer_id: checkedType === 'referrer' ? Number(checker.value.slice(2)) : null,
    remarks: d.remarks || null,
    photos: added.value.map(p => p.uri),
    keep_photos: editing.value ? keep.value : undefined,
    lines: isHeadcount.value ? props.roster.map(r => ({
      rh_intern_id: r.intern_id, present: marks[r.intern_id].present,
      remarks: marks[r.intern_id].present === false ? marks[r.intern_id].remarks.trim() : null,
      leave_pass_id: marks[r.intern_id].leave_pass_id,
    })) : undefined,
  }))

  const opts = { preserveScroll: true, onError: () => requestAnimationFrame(() => document.querySelector('[data-invalid="true"]')?.scrollIntoView({ behavior: 'smooth', block: 'center' })) }
  if (editing.value) form.put(route('rh.nightly.update', props.record.id), opts)
  else form.post(route('rh.nightly.store', props.type), opts)
}

const lineError = computed(() => Object.entries(form.errors).find(([k]) => k.startsWith('lines.'))?.[1])
const badStatus = { pending: 'amber', acknowledged: 'blue', concurred: 'green' }
</script>

<template>
  <Head :title="`${editing ? 'Edit' : 'File'} ${label}`" />
  <AdminLayout title="Residence Hall">
    <div class="mx-auto max-w-4xl pb-28 lg:pb-6">

      <AppPageHeader :title="`${editing ? 'Edit ' : ''}${label}`"
        :subtitle="`${time} · Night of ${fmtNight}${hall ? ' · ' + hallLabel(hall) : ''}`"
        :breadcrumb="[{ label: 'Nightly Monitoring', href: route('rh.nightly.index', { date: night }) }, { label }]" />

      <!-- Hall choice (staff who work both halls) -->
      <div v-if="!hall" class="app-card p-6">
        <h2 class="font-heading text-sm font-semibold text-slate-900">Which hall?</h2>
        <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
          <Link v-for="h in halls" :key="h" :href="route('rh.nightly.create', { type, hall: h })"
                class="rounded-xl border border-slate-200 p-4 text-sm font-medium text-slate-700 transition hover:border-indigo-300 hover:bg-indigo-50/40">
            {{ hallLabel(h) }}
          </Link>
        </div>
      </div>

      <form v-else class="space-y-5" novalidate @submit.prevent="submit">

        <div v-if="willBeLate" class="flex items-start gap-2 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800">
          <ClockIcon class="mt-0.5 h-4 w-4 shrink-0" /> This form is past its time, so it will be marked <strong>late</strong>. The time of submission is recorded by the system.
        </div>
        <div v-if="editing && record.is_late" class="flex items-start gap-2 rounded-lg bg-slate-50 px-4 py-3 text-sm text-slate-600">
          <ClockIcon class="mt-0.5 h-4 w-4 shrink-0" /> This form was submitted late. Correcting it does not change the time it was submitted.
        </div>

        <!-- Headcount roster -->
        <section v-if="isHeadcount" class="app-card overflow-hidden" data-help="nm-roster" :data-invalid="!!(err('lines') || lineError)">
          <div class="sticky top-0 z-10 border-b border-slate-100 bg-white/95 px-5 py-3 backdrop-blur">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="flex items-center gap-2 text-xs font-medium">
                <span class="rounded-full bg-success-50 px-2.5 py-1 text-success-700">{{ counts.present }} present</span>
                <span class="rounded-full bg-red-50 px-2.5 py-1 text-red-700">{{ counts.absent }} absent</span>
                <span :class="['rounded-full px-2.5 py-1', counts.unmarked ? 'bg-amber-50 text-amber-700' : 'bg-slate-100 text-slate-500']">{{ counts.unmarked }} not marked</span>
              </div>
              <button v-if="counts.unmarked" type="button" class="rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50"
                      @click="markAllPresent">Mark All Present</button>
            </div>
            <div class="relative mt-3">
              <MagnifyingGlassIcon class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
              <input v-model="search" type="search" placeholder="Find a dormer" class="app-input !pl-9" />
            </div>
          </div>

          <p v-if="!roster.length" class="p-8 text-center text-sm text-slate-500">There are no active dormers in this hall.</p>

          <div v-for="g in byGrade" :key="g.grade">
            <div class="flex items-center justify-between bg-slate-50 px-5 py-2">
              <h3 class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ g.grade ? `Grade ${g.grade}` : 'Grade not set' }} <span class="font-normal normal-case text-slate-400">· {{ g.rows.length }}</span></h3>
              <button v-if="gradeUnmarked(g.rows)" type="button" class="text-xs font-medium text-indigo-600 hover:underline" @click="markGradePresent(g.rows)">All Present</button>
            </div>
            <ul class="divide-y divide-slate-100">
              <li v-for="d in g.rows" :key="d.intern_id" class="px-5 py-2.5">
                <div class="flex items-center justify-between gap-3">
                  <div class="min-w-0">
                    <p class="truncate text-sm text-slate-900">{{ d.name }}</p>
                    <p v-if="d.room" class="text-[11px] text-slate-400">Room {{ d.room }}</p>
                  </div>
                  <div class="flex shrink-0 overflow-hidden rounded-lg ring-1 ring-slate-200" role="group" :aria-label="`Mark ${d.name}`">
                    <button type="button" :aria-pressed="marks[d.intern_id].present === true"
                            :class="['px-3.5 py-2 text-xs font-medium transition', marks[d.intern_id].present === true ? 'bg-success-600 text-white' : 'bg-white text-slate-600 hover:bg-slate-50']"
                            @click="mark(d.intern_id, true)">Present</button>
                    <button type="button" :aria-pressed="marks[d.intern_id].present === false"
                            :class="['border-l border-slate-200 px-3.5 py-2 text-xs font-medium transition', marks[d.intern_id].present === false ? 'bg-red-600 text-white' : 'bg-white text-slate-600 hover:bg-slate-50']"
                            @click="mark(d.intern_id, false)">Absent</button>
                  </div>
                </div>
                <div v-if="marks[d.intern_id].present === false" class="mt-2" :data-invalid="!!err(`lines.${d.intern_id}.remarks`)">
                  <input v-model="marks[d.intern_id].remarks" type="text" maxlength="500" placeholder="Remarks: reason for the absence"
                         :class="['app-input', err(`lines.${d.intern_id}.remarks`) ? '!border-red-400 bg-red-50/30' : '']" />
                  <p v-if="marks[d.intern_id].fromLeave" class="mt-1 text-[11px] text-slate-400">Filled in from the dormer's leave pass. Change it if it is not accurate.</p>
                  <p v-if="err(`lines.${d.intern_id}.remarks`)" class="mt-1 text-xs text-red-500">{{ err(`lines.${d.intern_id}.remarks`) }}</p>
                </div>
              </li>
            </ul>
          </div>

          <p v-if="err('lines') || lineError" class="flex items-center gap-1.5 bg-red-50 px-5 py-2.5 text-xs text-red-600">
            <ExclamationTriangleIcon class="h-4 w-4" /> {{ err('lines') || lineError }}
          </p>
        </section>

        <!-- Clinic referrals tonight -->
        <section v-if="!isHeadcount" class="app-card p-5" data-help="nm-clinic">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="flex items-center gap-2 font-heading text-sm font-semibold text-slate-900"><HeartIcon class="h-4 w-4 text-slate-400" /> Clinic referrals tonight</h2>
            <a v-if="canFileReferral" :href="route('rh.clinic-referrals.create')" target="_blank" rel="noopener"
               class="flex items-center gap-1 text-xs font-medium text-indigo-600 hover:underline">File a clinic referral <ArrowTopRightOnSquareIcon class="h-3.5 w-3.5" /></a>
          </div>
          <ul v-if="clinic.length" class="mt-3 divide-y divide-slate-100">
            <li v-for="c in clinic" :key="c.id" class="flex items-center justify-between gap-3 py-2">
              <div class="min-w-0">
                <p class="truncate text-sm text-slate-900">{{ c.student_name }}</p>
                <p class="text-[11px] text-slate-400">{{ c.reference_no }} · {{ c.time }}</p>
              </div>
              <div class="flex items-center gap-2">
                <AppBadge :color="badStatus[c.status] || 'slate'">{{ c.status }}</AppBadge>
                <a :href="c.url" target="_blank" rel="noopener" class="text-xs font-medium text-indigo-600 hover:underline">Open</a>
              </div>
            </li>
          </ul>
          <p v-else class="mt-2 text-xs text-slate-500">None filed yet. A dormer you refer to the clinic while roving is recorded there, not here.</p>
        </section>

        <!-- Photos -->
        <section class="app-card p-5" data-help="nm-photos" :data-invalid="!!err('photos')">
          <label class="app-label">Photo proof <span class="text-red-500">*</span> <span class="font-normal text-slate-400">(1 to {{ limits.photos }})</span></label>
          <div class="flex flex-wrap items-center gap-3">
            <div v-for="p in existing" :key="'e' + p.i" class="relative h-24 w-24 overflow-hidden rounded-lg ring-1 ring-slate-200">
              <img :src="p.url" alt="Attached photo" class="h-full w-full object-cover" />
              <button type="button" class="absolute right-1 top-1 rounded-full bg-slate-900/70 p-0.5 text-white hover:bg-red-600" aria-label="Remove photo"
                      @click="keep = keep.filter(i => i !== p.i)"><XMarkIcon class="h-3.5 w-3.5" /></button>
            </div>
            <div v-for="(p, i) in added" :key="'n' + i" class="relative h-24 w-24 overflow-hidden rounded-lg ring-1 ring-slate-200">
              <img :src="p.uri" alt="Attached photo" class="h-full w-full object-cover" />
              <button type="button" class="absolute right-1 top-1 rounded-full bg-slate-900/70 p-0.5 text-white hover:bg-red-600" aria-label="Remove photo"
                      @click="added.splice(i, 1)"><XMarkIcon class="h-3.5 w-3.5" /></button>
              <span class="absolute inset-x-0 bottom-0 bg-slate-900/60 text-center text-[10px] text-white">{{ formatSize(p.size) }}</span>
            </div>
            <label v-if="photoCount < limits.photos"
                   class="flex h-24 w-24 cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border-2 border-dashed border-slate-200 text-slate-400 transition hover:border-indigo-300 hover:bg-indigo-50/40 hover:text-indigo-600">
              <CameraIcon class="h-7 w-7" />
              <span class="text-[11px] font-medium">Add photo</span>
              <input type="file" accept="image/*" multiple class="sr-only" @change="onPhotos" />
            </label>
          </div>
          <p v-if="photoError" class="mt-2 flex items-center gap-1 text-xs text-red-500"><ExclamationTriangleIcon class="h-4 w-4" />{{ photoError }}</p>
          <p v-if="err('photos')" class="mt-2 text-xs text-red-500">{{ err('photos') }}</p>
          <p v-else class="mt-2 text-[11px] text-slate-400">Take a photo with the camera or pick one from the gallery. Photos are shrunk automatically and kept private.</p>
        </section>

        <!-- Remarks + checker -->
        <section class="app-card space-y-5 p-5">
          <div>
            <label class="app-label">Remarks <span class="font-normal text-slate-400">(optional)</span></label>
            <textarea v-model="form.remarks" rows="3" maxlength="2000" class="app-input"
                      :placeholder="isHeadcount ? 'Anything else about the headcount' : type === 'study_time' ? 'Significant happenings during duty: noise, incidents, dormers not studying…' : 'Significant happenings during lights off'" />
          </div>

          <div data-help="nm-checker" :data-invalid="!!(err('referrer_id') || err('checked'))">
            <label class="app-label">Checked / Monitored by <span class="text-red-500">*</span></label>
            <select v-model="checker" :class="['app-input', (err('referrer_id') || err('checked')) ? '!border-red-400 bg-red-50/30' : '']">
              <option v-if="editing && record.checked_by_type === 'keep'" value="keep">{{ record.checked_by_name }} (no change)</option>
              <option value="self">Myself</option>
              <optgroup v-for="g in grouped" :key="g.label" :label="g.label">
                <option v-for="r in g.items" :key="r.id" :value="'r:' + r.id">{{ r.name }}</option>
              </optgroup>
            </select>
            <p v-if="err('referrer_id') || err('checked')" class="mt-1 text-xs text-red-500">{{ err('referrer_id') || err('checked') }}</p>
            <p v-else class="mt-1 text-[11px] text-slate-400">The person who conducted the activity. Your own login is also recorded.</p>
          </div>
        </section>

        <p v-if="form.errors.form || form.errors.hall" class="flex items-center gap-1.5 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-600" data-invalid="true">
          <ExclamationTriangleIcon class="h-4 w-4" /> {{ form.errors.form || form.errors.hall }}
        </p>

        <!-- Submit bar -->
        <div class="fixed inset-x-0 bottom-0 z-20 border-t border-slate-200 bg-white/95 px-4 py-3 backdrop-blur lg:static lg:border-0 lg:bg-transparent lg:p-0" data-help="nm-submit">
          <div class="mx-auto flex max-w-4xl items-center justify-between gap-3 lg:rounded-xl lg:bg-white lg:px-5 lg:py-4 lg:shadow-sm lg:ring-1 lg:ring-slate-200/70">
            <p class="hidden text-sm text-slate-500 sm:block">
              <template v-if="isHeadcount"><strong class="text-slate-800">{{ counts.present }}</strong> present · <strong class="text-slate-800">{{ counts.absent }}</strong> absent</template>
              <template v-else>{{ photoCount }} {{ photoCount === 1 ? 'photo' : 'photos' }} attached</template>
            </p>
            <div class="flex w-full items-center justify-end gap-2 sm:w-auto">
              <AppButton variant="ghost" as="link" :href="route('rh.nightly.index', { date: night })">Cancel</AppButton>
              <AppButton type="submit" size="lg" :loading="form.processing" class="flex-1 justify-center sm:flex-none">
                <component :is="editing ? CheckIcon : PaperAirplaneIcon" class="h-4 w-4" /> {{ editing ? 'Save changes' : 'Submit' }}
              </AppButton>
            </div>
          </div>
        </div>
      </form>
    </div>
  </AdminLayout>
</template>

<script setup>
import { ref, computed } from 'vue'
import { Head, useForm, usePage } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import DormerPicker from './components/DormerPicker.vue'
import { prepareDisciplineFile, readAsDataUri, formatSize, DISCIPLINE_MAX_TOTAL } from '@/Composables/useDisciplineFiles.js'
import {
  PlusIcon, TrashIcon, CameraIcon, XMarkIcon, ShieldCheckIcon, CalendarDaysIcon, UserCircleIcon,
  ExclamationTriangleIcon, PaperAirplaneIcon, PencilSquareIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
  nurses:      Array,
  referrers:   Array,
  now:         String,
  limits:      Object,
  canViewList: Boolean,
})

const me = computed(() => usePage().props.auth?.user)

const SYMPTOMS = ['Headache', 'Fever', 'Cough / colds', 'Sore throat', 'Stomach ache', 'Dizziness', 'Vomiting', 'Body pain', 'Wound / injury']
const MAX_CARDS = 15

// ── Session (shared by every dormer on the form) ───────────────────────────
const session = useForm({
  referred_at: props.now,
  referred_by_type: 'self',
  referrer_id: '',
  referred_to_user_id: props.nurses.length === 1 ? props.nurses[0].id : '',
})

const minAt = computed(() => {
  const d = new Date(props.now.replace('T', ' ').replace(/-/g, '/'))
  d.setDate(d.getDate() - props.limits.backdate_days)
  const p = (n) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}T${p(d.getHours())}:${p(d.getMinutes())}`
})

const grouped = computed(() => ['Dorm Manager', 'Dorm Staff', 'Dorm Volunteer']
  .map(label => ({ label, items: props.referrers.filter(r => r.role_label === label) }))
  .filter(g => g.items.length))

// ── Dormer cards ───────────────────────────────────────────────────────────
let uid = 0
const blank = () => ({ key: ++uid, dormer: null, complaints: '', intervention: '', remarks: '', showRemarks: false, photos: [], photoError: '' })
const cards = ref([blank()])

const chosenIds = computed(() => cards.value.map(c => c.dormer?.intern_id).filter(Boolean))
const addCard = () => {
  if (cards.value.length >= MAX_CARDS) return
  cards.value.push(blank())
  requestAnimationFrame(() => document.getElementById(`card-${cards.value.at(-1).key}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' }))
}
const removeCard = (i) => cards.value.splice(i, 1)

function addSymptom(c, s) {
  const has = c.complaints.toLowerCase().includes(s.toLowerCase())
  if (has) return
  c.complaints = c.complaints.trim() ? c.complaints.trim().replace(/[,;]$/, '') + ', ' + s.toLowerCase() : s
}

// ── Photos (optional) ──────────────────────────────────────────────────────
const totalPhotoBytes = computed(() => cards.value.reduce((n, c) => n + c.photos.reduce((m, p) => m + p.size, 0), 0))

async function onPhotos(c, e) {
  c.photoError = ''
  for (const file of Array.from(e.target.files || [])) {
    if (c.photos.length >= props.limits.photos) { c.photoError = `Up to ${props.limits.photos} photos per dormer.`; break }
    if (!file.type.startsWith('image/') && !/\.(heic|heif)$/i.test(file.name)) { c.photoError = `"${file.name}" is not an image.`; continue }
    const out = await prepareDisciplineFile(file)
    if (out.error) { c.photoError = out.error; continue }
    if (totalPhotoBytes.value + out.file.size > DISCIPLINE_MAX_TOTAL) { c.photoError = 'Photos on this form are too large in total. Remove one first.'; break }
    c.photos.push({ uri: await readAsDataUri(out.file), size: out.file.size })
  }
  e.target.value = ''
}

// ── Submit ─────────────────────────────────────────────────────────────────
const nurseName = computed(() => props.nurses.find(n => n.id === Number(session.referred_to_user_id))?.name)
const clientErrors = ref({})

function validate() {
  const errs = {}
  if (!session.referred_to_user_id) errs.referred_to_user_id = 'Choose the Clinic Nurse.'
  if (session.referred_by_type === 'referrer' && !session.referrer_id) errs.referrer_id = 'Choose who made the referral.'
  cards.value.forEach((c, i) => {
    if (!c.dormer) errs[`entries.${i}.rh_intern_id`] = 'Choose a dormer.'
    if (!c.complaints.trim()) errs[`entries.${i}.complaints`] = 'Describe the complaint or symptoms.'
    if (!c.intervention.trim()) errs[`entries.${i}.intervention`] = 'Enter the intervention given, or write None.'
  })
  clientErrors.value = errs
  return !Object.keys(errs).length
}

const err = (k) => clientErrors.value[k] || session.errors[k]

function submit() {
  if (!validate()) {
    requestAnimationFrame(() => document.querySelector('[data-invalid="true"]')?.scrollIntoView({ behavior: 'smooth', block: 'center' }))
    return
  }
  session.transform((d) => ({
    ...d,
    referrer_id: d.referred_by_type === 'referrer' ? d.referrer_id : null,
    entries: cards.value.map(c => ({
      rh_intern_id: c.dormer.intern_id,
      complaints: c.complaints,
      intervention: c.intervention,
      remarks: c.remarks || null,
      photos: c.photos.map(p => p.uri),
    })),
  })).post(route('rh.clinic-referrals.store'), { preserveScroll: true })
}

const field = (bad) => ['app-input', bad ? '!border-red-400 bg-red-50/30' : ''].join(' ')
</script>

<template>
  <Head title="New Clinic Referral" />
  <AdminLayout title="Residence Hall">
    <div class="mx-auto max-w-6xl pb-28 lg:pb-6">

      <AppPageHeader title="New Clinic Referral" subtitle="Fill this in during or right after the nightly roving"
        :breadcrumb="[{ label: 'Clinic Referrals', href: route('rh.clinic-referrals.index') }, { label: 'New' }]" />

      <form class="grid grid-cols-1 gap-6 lg:grid-cols-3" @submit.prevent="submit" novalidate>

        <!-- Session -->
        <aside class="lg:order-2 lg:col-span-1">
          <div class="app-card p-5 lg:sticky lg:top-4" data-help="crf-session">
            <h2 class="font-heading text-sm font-semibold text-slate-900">Referral details</h2>
            <p class="mt-0.5 text-xs text-slate-500">Applies to every dormer on this form.</p>

            <div class="mt-4 space-y-4">
              <div>
                <label class="app-label flex items-center gap-1.5"><CalendarDaysIcon class="h-3.5 w-3.5" /> Date and time</label>
                <input v-model="session.referred_at" type="datetime-local" :min="minAt" :max="now"
                       :class="field(err('referred_at'))" :data-invalid="!!err('referred_at')" />
                <p v-if="err('referred_at')" class="mt-1 text-xs text-red-500">{{ err('referred_at') }}</p>
                <p v-else class="mt-1 text-[11px] text-slate-400">Filled in for you. Change it only for an earlier referral.</p>
              </div>

              <div>
                <label class="app-label flex items-center gap-1.5"><UserCircleIcon class="h-3.5 w-3.5" /> Referred by</label>
                <div class="grid grid-cols-2 gap-1 rounded-lg bg-slate-100 p-1 text-xs font-medium">
                  <button type="button" :class="['rounded-md px-2 py-1.5 transition', session.referred_by_type === 'self' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500 hover:text-slate-700']"
                          @click="session.referred_by_type = 'self'">Myself</button>
                  <button type="button" :class="['rounded-md px-2 py-1.5 transition', session.referred_by_type === 'referrer' ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500 hover:text-slate-700']"
                          @click="session.referred_by_type = 'referrer'">Someone else</button>
                </div>
                <p v-if="session.referred_by_type === 'self'" class="mt-1.5 text-xs text-slate-500">{{ me?.name }}</p>
                <template v-else>
                  <select v-model="session.referrer_id" :class="[field(err('referrer_id')), 'mt-1.5']" :data-invalid="!!err('referrer_id')">
                    <option value="">Choose a name…</option>
                    <optgroup v-for="g in grouped" :key="g.label" :label="g.label">
                      <option v-for="r in g.items" :key="r.id" :value="r.id">{{ r.name }}</option>
                    </optgroup>
                  </select>
                  <p v-if="err('referrer_id')" class="mt-1 text-xs text-red-500">{{ err('referrer_id') }}</p>
                </template>
              </div>

              <div>
                <label class="app-label">Referred to Clinic Nurse</label>
                <select v-model="session.referred_to_user_id" :class="field(err('referred_to_user_id'))" :data-invalid="!!err('referred_to_user_id')">
                  <option value="">Choose the nurse…</option>
                  <option v-for="n in nurses" :key="n.id" :value="n.id">{{ n.name }}</option>
                </select>
                <p v-if="err('referred_to_user_id')" class="mt-1 text-xs text-red-500">{{ err('referred_to_user_id') }}</p>
                <p v-else class="mt-1 text-[11px] text-slate-400">The nurse is notified at 8:00 AM.</p>
              </div>
            </div>

            <div class="mt-5 flex items-start gap-2 rounded-lg bg-slate-50 px-3 py-2.5 text-[11px] leading-relaxed text-slate-500">
              <ShieldCheckIcon class="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
              Health information. Only you, the nurse, the Dormitory Manager and the SSD Chief can open it.
            </div>
          </div>
        </aside>

        <!-- Dormers -->
        <div class="space-y-4 lg:order-1 lg:col-span-2">
          <section v-for="(c, i) in cards" :key="c.key" :id="`card-${c.key}`" class="app-card overflow-hidden">
            <header class="flex items-center justify-between border-b border-slate-100 bg-slate-50/60 px-5 py-3">
              <div class="flex items-center gap-2.5">
                <span class="flex h-6 w-6 items-center justify-center rounded-full bg-indigo-600 text-[11px] font-semibold text-white">{{ i + 1 }}</span>
                <h3 class="font-heading text-sm font-semibold text-slate-900">Dormer</h3>
              </div>
              <button v-if="cards.length > 1" type="button" class="flex items-center gap-1 rounded-lg px-2 py-1 text-xs text-slate-400 hover:bg-white hover:text-red-600"
                      @click="removeCard(i)"><TrashIcon class="h-4 w-4" /> Remove</button>
            </header>

            <div class="space-y-5 p-5">
              <div data-help="crf-dormer" :data-invalid="!!err(`entries.${i}.rh_intern_id`)">
                <label class="app-label">Name of dormer <span class="text-red-500">*</span></label>
                <DormerPicker v-model="c.dormer" :exclude-ids="chosenIds" :error="err(`entries.${i}.rh_intern_id`)" />
              </div>

              <div data-help="crf-symptoms" class="space-y-5">
                <div :data-invalid="!!err(`entries.${i}.complaints`)">
                  <label class="app-label">Complaints / symptoms <span class="text-red-500">*</span></label>
                  <div class="mb-2 flex flex-wrap gap-1.5">
                    <button v-for="s in SYMPTOMS" :key="s" type="button"
                            class="rounded-full border border-slate-200 bg-white px-2.5 py-1 text-xs text-slate-600 transition hover:border-indigo-300 hover:bg-indigo-50 hover:text-indigo-700 active:scale-95"
                            @click="addSymptom(c, s)">{{ s }}</button>
                  </div>
                  <textarea v-model="c.complaints" rows="3" maxlength="2000" placeholder="What the dormer complained of, or what you observed"
                            :class="field(err(`entries.${i}.complaints`))" />
                  <p v-if="err(`entries.${i}.complaints`)" class="mt-1 text-xs text-red-500">{{ err(`entries.${i}.complaints`) }}</p>
                </div>

                <div :data-invalid="!!err(`entries.${i}.intervention`)">
                  <div class="mb-1.5 flex items-center justify-between">
                    <label class="app-label !mb-0">Medication given / intervention done <span class="text-red-500">*</span></label>
                    <button type="button" class="rounded-full border border-slate-200 px-2.5 py-0.5 text-xs text-slate-600 hover:border-indigo-300 hover:bg-indigo-50 hover:text-indigo-700"
                            @click="c.intervention = 'None'">None given</button>
                  </div>
                  <textarea v-model="c.intervention" rows="2" maxlength="2000" placeholder="Medicine, rest, cold compress… or None"
                            :class="field(err(`entries.${i}.intervention`))" />
                  <p v-if="err(`entries.${i}.intervention`)" class="mt-1 text-xs text-red-500">{{ err(`entries.${i}.intervention`) }}</p>
                </div>
              </div>

              <div>
                <button v-if="!c.showRemarks && !c.remarks" type="button" class="flex items-center gap-1.5 text-xs font-medium text-indigo-600 hover:text-indigo-700"
                        @click="c.showRemarks = true"><PencilSquareIcon class="h-4 w-4" /> Add remarks</button>
                <div v-else>
                  <label class="app-label">Remarks <span class="font-normal text-slate-400">(optional)</span></label>
                  <textarea v-model="c.remarks" rows="2" maxlength="2000" class="app-input" placeholder="Any other notes" />
                </div>
              </div>

              <div data-help="crf-photos">
                <label class="app-label">Photos <span class="font-normal text-slate-400">(optional, up to {{ limits.photos }})</span></label>
                <div class="flex flex-wrap items-center gap-3">
                  <div v-for="(p, pi) in c.photos" :key="pi" class="group relative h-20 w-20 overflow-hidden rounded-lg ring-1 ring-slate-200">
                    <img :src="p.uri" alt="Attached photo" class="h-full w-full object-cover" />
                    <button type="button" class="absolute right-1 top-1 rounded-full bg-slate-900/70 p-0.5 text-white opacity-90 hover:bg-red-600"
                            aria-label="Remove photo" @click="c.photos.splice(pi, 1)"><XMarkIcon class="h-3.5 w-3.5" /></button>
                    <span class="absolute inset-x-0 bottom-0 bg-slate-900/60 text-center text-[10px] text-white">{{ formatSize(p.size) }}</span>
                  </div>
                  <label v-if="c.photos.length < limits.photos"
                         class="flex h-20 w-20 cursor-pointer flex-col items-center justify-center gap-1 rounded-lg border-2 border-dashed border-slate-200 text-slate-400 transition hover:border-indigo-300 hover:bg-indigo-50/40 hover:text-indigo-600">
                    <CameraIcon class="h-6 w-6" />
                    <span class="text-[10px] font-medium">Add photo</span>
                    <input type="file" accept="image/*" multiple class="sr-only" @change="onPhotos(c, $event)" />
                  </label>
                </div>
                <p v-if="c.photoError" class="mt-1.5 flex items-center gap-1 text-xs text-red-500"><ExclamationTriangleIcon class="h-4 w-4" />{{ c.photoError }}</p>
              </div>
            </div>
          </section>

          <button v-if="cards.length < 15" type="button" data-help="crf-add-dormer"
                  class="flex w-full items-center justify-center gap-2 rounded-xl border-2 border-dashed border-slate-200 py-4 text-sm font-medium text-slate-500 transition hover:border-indigo-300 hover:bg-indigo-50/40 hover:text-indigo-600"
                  @click="addCard">
            <PlusIcon class="h-5 w-5" /> Add another dormer
          </button>

          <p v-if="session.errors.status || session.errors.entries" class="flex items-center gap-1.5 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-600">
            <ExclamationTriangleIcon class="h-4 w-4" /> {{ session.errors.status || session.errors.entries }}
          </p>
        </div>

        <!-- Submit bar -->
        <div class="fixed inset-x-0 bottom-0 z-20 border-t border-slate-200 bg-white/95 px-4 py-3 backdrop-blur lg:static lg:order-3 lg:col-span-3 lg:border-0 lg:bg-transparent lg:p-0"
             data-help="crf-submit">
          <div class="mx-auto flex max-w-6xl items-center justify-between gap-3 lg:rounded-xl lg:bg-white lg:px-5 lg:py-4 lg:shadow-sm lg:ring-1 lg:ring-slate-200/70">
            <p class="hidden text-sm text-slate-500 sm:block">
              <strong class="text-slate-800">{{ cards.length }}</strong> {{ cards.length === 1 ? 'dormer' : 'dormers' }}
              <template v-if="nurseName"> · to <strong class="text-slate-800">{{ nurseName }}</strong></template>
            </p>
            <div class="flex w-full items-center justify-end gap-2 sm:w-auto">
              <AppButton variant="ghost" as="link" :href="route('rh.clinic-referrals.index')" v-if="canViewList">Cancel</AppButton>
              <AppButton type="submit" size="lg" :loading="session.processing" class="flex-1 justify-center sm:flex-none">
                <PaperAirplaneIcon class="h-4 w-4" /> Submit {{ cards.length > 1 ? `${cards.length} referrals` : 'referral' }}
              </AppButton>
            </div>
          </div>
        </div>
      </form>
    </div>
  </AdminLayout>
</template>

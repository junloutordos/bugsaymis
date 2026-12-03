<script setup>
import { ref, computed, watch, nextTick } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import StudentPageHeader from '@/Components/StudentPortal/StudentPageHeader.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AlpNoticeCard from '@/Components/ALP/AlpNoticeCard.vue'
import { notifySuccess } from '@/Composables/useConfirm'
import {
    UserGroupIcon, CheckCircleIcon, PencilSquareIcon, LockClosedIcon, CalendarDaysIcon, AcademicCapIcon,
    DocumentTextIcon, EyeIcon, ExclamationTriangleIcon, MegaphoneIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
    memberships:   { type: Array, default: () => [] },
    setupComplete: Boolean,
    locked:        Boolean,
    officerForms:  { type: Array, default: () => [] },
    notices:       { type: Array, default: () => [] },
    unreadNotices: { type: Number, default: 0 },
    certificates:  { type: Array, default: () => [] },
})

// ── Notices ──────────────────────────────────────────────────────────────────
const noticeList = ref(props.notices.map((n) => ({ ...n })))
const unreadCount = computed(() => noticeList.value.filter((n) => n.unread).length)
const showAllNotices = ref(false)
const visibleNotices = computed(() => (showAllNotices.value ? noticeList.value : noticeList.value.slice(0, 3)))
const markRead = async (n) => {
    if (!n.unread) return
    n.unread = false
    try { await axios.post(`/student-portal/alp/notices/${n.id}/read`) } catch { n.unread = true }
}
const markAllRead = async () => {
    const was = noticeList.value.filter((n) => n.unread)
    was.forEach((n) => { n.unread = false })
    try { await axios.post('/student-portal/alp/notices/read-all') } catch { was.forEach((n) => { n.unread = true }) }
}

const fmt = (iso) => iso ? new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : '—'

// ── Sign sheet ───────────────────────────────────────────────────────────────
const target = ref(null)        // what is being signed: { title, program, post, body }
const pin = ref('')
const error = ref('')
const busy = ref(false)
const inputRef = ref(null)
const boxes = computed(() => Array.from({ length: 6 }, (_, i) => pin.value[i] ?? ''))

function open(m) {
    target.value = {
        title: 'Official Class List', program: m.program, lead: 'sign next to your name on the Official Class List of',
        post: route('student-portal.alp.sign', m.id), body: {}, done: 'Class list signed',
    }
    pin.value = ''
    error.value = ''
    nextTick(() => inputRef.value?.focus())
}
function openForm(f) {
    target.value = {
        title: f.title, program: f.program, lead: `sign the ${f.form_code} as ${f.slot === 'treasurer' ? 'ALP Treasurer' : (f.head_title || 'ALP President')} for`,
        post: route('student-portal.alp.forms.sign', { type: f.type, id: f.id }), body: { slot: f.slot }, done: `${f.title} signed`,
    }
    pin.value = ''
    error.value = ''
}
const slotLabel = (f) => (f.slot === 'treasurer' ? 'Treasurer' : (f.head_title || 'President'))
const previewUrl = (f) => route('student-portal.alp.forms.preview', { type: f.type, id: f.id })
function close() { if (!busy.value) target.value = null }
watch(target, (t) => { if (t) nextTick(() => inputRef.value?.focus()) })

function onInput(e) {
    pin.value = e.target.value.replace(/\D/g, '').slice(0, 6)
    error.value = ''
}

async function confirm() {
    if (pin.value.length !== 6 || busy.value) return
    busy.value = true
    error.value = ''
    try {
        await axios.post(target.value.post, { ...target.value.body, pin: pin.value })
        notifySuccess(target.value.done)
        target.value = null
        router.reload({ only: ['memberships', 'officerForms'] })
    } catch (e) {
        const s = e.response?.status
        error.value = s === 429
            ? 'Too many tries. Please wait a minute and try again.'
            : (e.response?.data?.errors?.pin?.[0] ?? e.response?.data?.errors?.signature?.[0] ?? e.response?.data?.errors?.status?.[0] ?? 'Could not sign. Please try again.')
        pin.value = ''
    } finally {
        busy.value = false
    }
}
</script>

<template>
    <Head title="My ALP" />
    <StudentPortalLayout title="My ALP">
        <div class="mx-auto max-w-2xl space-y-6">
            <StudentPageHeader
                eyebrow="My ALP"
                title="Alternative Learning Program"
                subtitle="Your enlistment, and your signature on the Official Class List."
                back-href="/student-portal/dashboard" />

            <!-- Setup needed -->
            <div v-if="memberships.length && !setupComplete" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-indigo-100 bg-indigo-50 px-4 py-3">
                <div class="flex items-start gap-3">
                    <PencilSquareIcon class="mt-0.5 h-5 w-5 shrink-0 text-indigo-600" />
                    <div>
                        <p class="text-sm font-semibold text-indigo-900">Set up your signature first</p>
                        <p class="text-xs text-indigo-700">Add your signature and a 6-digit PIN once. Then you can sign here.</p>
                    </div>
                </div>
                <Link :href="route('student-portal.signature')">
                    <AppButton size="sm">Set up</AppButton>
                </Link>
            </div>

            <!-- Notices from the club's coordinator -->
            <section v-if="noticeList.length" class="space-y-3" aria-label="Notices">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="flex items-center gap-2 font-heading text-base font-semibold text-indigo-900">
                        <MegaphoneIcon class="h-5 w-5 text-indigo-500" /> Notices
                        <span v-if="unreadCount" class="rounded-full bg-indigo-600 px-2 py-0.5 text-[11px] font-semibold leading-none text-white">{{ unreadCount }} new</span>
                    </h2>
                    <button v-if="unreadCount" type="button" class="text-xs font-medium text-indigo-600 hover:text-indigo-700" @click="markAllRead">Mark all read</button>
                </div>
                <AlpNoticeCard v-for="n in visibleNotices" :key="n.id" :notice="n" :unread="n.unread" :show-clubs="memberships.length > 1" @open-file="markRead(n)" @expand="markRead(n)" />
                <button v-if="noticeList.length > 3" type="button" class="w-full rounded-xl border border-slate-200 bg-white py-2.5 text-sm font-medium text-slate-600 hover:bg-slate-50" @click="showAllNotices = !showAllNotices">
                    {{ showAllNotices ? 'Show fewer notices' : `Show all ${noticeList.length} notices` }}
                </button>
            </section>

            <!-- Memberships -->
            <AppCard v-for="m in memberships" :key="m.id">
                <div class="flex items-start gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600"><UserGroupIcon class="h-5 w-5" /></span>
                    <div class="min-w-0">
                        <p class="font-heading text-lg font-semibold text-indigo-900">{{ m.program }}</p>
                        <p class="mt-0.5 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">
                            <span class="inline-flex items-center gap-1"><CalendarDaysIcon class="h-3.5 w-3.5" /> S.Y. {{ m.school_year }}</span>
                            <span v-if="m.adviser" class="inline-flex items-center gap-1"><AcademicCapIcon class="h-3.5 w-3.5" /> Adviser: {{ m.adviser }}</span>
                            <span>Enlisted {{ fmt(m.joined_at) }}</span>
                        </p>
                    </div>
                </div>

                <div class="mt-4 rounded-lg border px-4 py-3" :class="m.signed ? 'border-success-100 bg-success-50' : 'border-slate-200 bg-slate-50'">
                    <template v-if="m.signed">
                        <p class="flex items-center gap-2 text-sm font-semibold text-success-700">
                            <CheckCircleIcon class="h-5 w-5" /> You signed the class list
                        </p>
                        <p class="mt-0.5 text-xs text-success-700">Signed {{ fmt(m.signed_at) }}. Your signature appears next to your name on the Official Class List.</p>
                    </template>
                    <template v-else>
                        <p class="text-sm font-semibold text-slate-800">Official Class List · PSHS-00-F-DSA-29</p>
                        <p class="mt-0.5 text-xs text-slate-600">As an enlisted member, please sign next to your name on the class list.</p>
                        <p v-if="m.blocked_reason" class="mt-2 flex items-center gap-1.5 text-xs font-medium text-warning-700">
                            <LockClosedIcon v-if="locked" class="h-4 w-4" /> {{ m.blocked_reason }}
                        </p>
                        <div class="mt-3">
                            <AppButton :disabled="!m.can_sign" @click="open(m)">Sign class list</AppButton>
                        </div>
                    </template>
                </div>
            </AppCard>

            <section v-if="certificates.length" class="space-y-3">
                <h2 class="font-heading text-base font-semibold text-indigo-900">My certificates</h2>
                <a v-for="c in certificates" :key="c.id" :href="route('student-portal.alp.certificate', c.id)" target="_blank" rel="noopener"
                    class="block rounded-xl border border-slate-200 bg-white p-4 hover:border-indigo-300">
                    <p class="text-sm font-semibold text-slate-800">Certificate of Completion · {{ c.club }}</p>
                    <p class="text-xs text-slate-500">S.Y. {{ c.school_year }} · {{ c.certificate_no }}</p>
                </a>
            </section>

            <!-- Forms the student signs as the ALP President / Treasurer -->
            <section v-if="officerForms.length" class="space-y-3">
                <div>
                    <h2 class="font-heading text-base font-semibold text-indigo-900">Forms for your signature</h2>
                    <p class="text-xs text-slate-500">As an ALP officer your name is on these forms. Read each one, then sign it.</p>
                </div>
                <AppCard v-for="f in officerForms" :key="f.key + f.slot" class="!p-4">
                    <div class="flex items-start gap-3">
                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600"><DocumentTextIcon class="h-5 w-5" /></span>
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <p class="text-sm font-semibold text-slate-900">{{ f.title }}</p>
                                <span class="rounded-full bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700">As {{ slotLabel(f) }}</span>
                            </div>
                            <p class="mt-0.5 text-xs text-slate-500">{{ f.program }} · {{ f.form_code }}</p>
                            <p v-if="f.status === 'signed'" class="mt-2 flex items-center gap-1.5 text-xs font-medium text-success-700">
                                <CheckCircleIcon class="h-4 w-4" /> Signed {{ fmt(f.signed_at) }}
                            </p>
                            <p v-else-if="f.status === 'stale'" class="mt-2 flex items-center gap-1.5 text-xs font-medium text-warning-700">
                                <ExclamationTriangleIcon class="h-4 w-4" /> Changed since you signed. Please review and sign again.
                            </p>
                            <p v-else class="mt-2 text-xs font-medium text-slate-600">Awaiting your signature</p>
                            <p v-if="f.blocked_reason" class="mt-1 text-xs font-medium text-warning-700">{{ f.blocked_reason }}</p>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <a :href="previewUrl(f)" target="_blank" rel="noopener">
                                    <AppButton variant="secondary" size="sm"><EyeIcon class="mr-1 h-4 w-4" /> Preview</AppButton>
                                </a>
                                <AppButton v-if="f.status !== 'signed'" size="sm" :disabled="!f.can_sign" @click="openForm(f)">
                                    {{ f.status === 'stale' ? 'Sign again' : 'Sign' }}
                                </AppButton>
                            </div>
                        </div>
                    </div>
                </AppCard>
            </section>

            <!-- Empty -->
            <div v-if="!memberships.length" class="rounded-xl border border-dashed border-slate-300 bg-white px-6 py-12 text-center">
                <UserGroupIcon class="mx-auto h-10 w-10 text-slate-300" />
                <p class="mt-3 font-heading text-base font-semibold text-slate-700">You are not enlisted in an ALP yet</p>
                <p class="mt-1 text-sm text-slate-500">When your adviser enlists you in a program, it will show up here.</p>
            </div>
        </div>

        <!-- Sign sheet -->
        <AppModal :show="!!target" :title="target ? `Sign: ${target.title}` : 'Sign'" size="sm" @close="close">
            <p class="text-sm text-slate-600">
                Enter your 6-digit signing PIN to {{ target?.lead }} <strong>{{ target?.program }}</strong>.
            </p>
            <div class="relative my-5" @click="inputRef?.focus()">
                <input ref="inputRef" :value="pin" inputmode="numeric" autocomplete="off" maxlength="6" type="password" aria-label="6-digit signing PIN"
                       class="absolute inset-0 h-full w-full cursor-text opacity-0" @input="onInput" @keydown.enter.prevent="confirm" />
                <div class="flex gap-2">
                    <div v-for="(d, i) in boxes" :key="i"
                         class="flex h-12 flex-1 items-center justify-center rounded-lg border bg-white text-xl font-semibold text-slate-900 transition"
                         :class="error ? 'border-danger-500' : (i === pin.length ? 'border-indigo-500 ring-2 ring-indigo-100' : 'border-slate-300')">
                        {{ d ? '•' : '' }}
                    </div>
                </div>
            </div>
            <p v-if="error" class="-mt-2 mb-3 text-sm text-danger-600" role="alert">{{ error }}</p>
            <div class="flex justify-end gap-2">
                <AppButton variant="secondary" :disabled="busy" @click="close">Cancel</AppButton>
                <AppButton :loading="busy" :disabled="pin.length !== 6 || busy" @click="confirm">Sign</AppButton>
            </div>
        </AppModal>
    </StudentPortalLayout>
</template>

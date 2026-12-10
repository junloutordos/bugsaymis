<script setup>
import { computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import TeacherEvaluationCard from '@/Pages/StudentPortal/TeacherEvaluationCard.vue'
import SeaapCard from '@/Pages/StudentPortal/SeaapCard.vue'
import {
    AcademicCapIcon, TrophyIcon, UserGroupIcon, BriefcaseIcon,
    HomeIcon, HeartIcon, ShieldCheckIcon, ExclamationTriangleIcon,
    ClipboardDocumentListIcon, BeakerIcon, CheckCircleIcon, ClockIcon,
    HomeModernIcon, ArrowRightIcon, BookOpenIcon, MagnifyingGlassIcon,
    DocumentTextIcon, ChatBubbleBottomCenterTextIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
    student:         Object,
    teacher_evaluation: Object,
    alp_evaluation: Object,
    admission_slips_pending: { type: Number, default: 0 },
    alp:             { type: Object, default: () => ({ enlisted: false, needs_signature: 0 }) },
    grade_level:     Number,
    school_year:     String,
    completion:      Array,
    rhApplication:   Object,
    intern:          Object,
    clearanceStatus: Object,
    total_done:  Number,
    total:       Number,
})

const pct = computed(() => (props.total ? Math.round((props.total_done / props.total) * 100) : 0))
const clearancePct = computed(() => {
    if (!props.clearanceStatus?.total) return 0
    return Math.round((props.clearanceStatus.done / props.clearanceStatus.total) * 100)
})

const iconMap = {
    academic:       AcademicCapIcon,
    activities:     TrophyIcon,
    social:         UserGroupIcon,
    career:         BriefcaseIcon,
    residence:      HomeIcon,
    health:         HeartIcon,
    allergies:      ExclamationTriangleIcon,
    immunizations:  ShieldCheckIcon,
    medical_history:ClipboardDocumentListIcon,
    vitamins:       BeakerIcon,
}

const profileSections = computed(() => props.completion.filter(s => s.group === 'profile'))
const medicalSections  = computed(() => props.completion.filter(s => s.group === 'medical'))
const profileLeft = computed(() => profileSections.value.filter(s => !s.submitted).length)
const medicalLeft = computed(() => medicalSections.value.filter(s => !s.submitted).length)

const firstName = computed(() => String(props.student?.firstname ?? '').toLowerCase())
const greeting = computed(() => {
    const h = new Date().getHours()
    return h < 12 ? 'Good morning' : h < 18 ? 'Good afternoon' : 'Good evening'
})

// Anything the student still has to act on (the evaluation has its own banner above)
const todo = computed(() => {
    const items = []
    const c = props.clearanceStatus
    if (c?.holds > 0) items.push({ key: 'clearance', text: `${c.holds} clearance item${c.holds > 1 ? 's' : ''} need action`, href: route('student-portal.clearance') })
    if (profileLeft.value) items.push({ key: 'profile', text: `${profileLeft.value} guidance profile section${profileLeft.value > 1 ? 's' : ''} to submit`, href: route('student-portal.profile') })
    if (medicalLeft.value) items.push({ key: 'medical', text: `${medicalLeft.value} medical record section${medicalLeft.value > 1 ? 's' : ''} to submit`, href: route('student-portal.medical') })
    if (props.alp?.needs_signature > 0) items.push({ key: 'alp', text: 'Sign your ALP class list', href: route('student-portal.alp') })
    return items
})

function goTo(section) {
    const isProfile = ['academic','activities','social','career','residence','health'].includes(section)
    router.visit(isProfile ? route('student-portal.profile') : route('student-portal.medical'))
}

function fmtDate(d) {
    if (!d) return null
    return new Date(d).toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' })
}

function clearanceLabel(status) {
    return status ? String(status).replaceAll('_', ' ') : 'No clearance period'
}

const rh = computed(() => {
    const a = props.rhApplication
    if (!a) return { text: 'Apply for accommodation', tone: 'text-slate-500' }
    if (a.status === 'approved') return { text: `Approved — ${a.preferred_hall}`, tone: 'text-emerald-600' }
    if (a.status === 'rejected') return { text: 'Not approved', tone: 'text-rose-600' }
    return { text: a.status === 'waitlisted' ? 'Waitlisted' : 'Under review', tone: 'text-amber-600' }
})

const tile = 'group flex flex-col rounded-xl bg-white p-4 ring-1 ring-slate-200 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md hover:ring-indigo-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 motion-reduce:transform-none'
const tileIcon = 'flex h-10 w-10 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600'
</script>

<template>
    <Head title="Student Portal — Dashboard" />
    <StudentPortalLayout>
        <div class="space-y-6">

            <!-- Greeting -->
            <section class="flex flex-wrap items-end justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-sm text-slate-500">{{ greeting }}</p>
                    <h1 class="font-heading text-2xl font-semibold text-indigo-900 capitalize truncate">{{ firstName || 'Student' }}</h1>
                    <p class="mt-1 text-sm text-slate-500">{{ student?.pisaysystemID }} · Grade {{ grade_level }} · S.Y. {{ school_year }}</p>
                </div>
            </section>

            <!-- Teacher evaluation: first thing they see while a period is open -->
            <TeacherEvaluationCard :card="teacher_evaluation" />

            <SeaapCard :card="alp_evaluation" />

            <!-- Needs attention -->
            <section v-if="todo.length" class="rounded-xl bg-white ring-1 ring-slate-200 shadow-sm">
                <h2 class="px-5 pt-4 text-xs font-semibold uppercase tracking-wide text-slate-500">Needs your attention</h2>
                <ul class="divide-y divide-slate-100 pb-1">
                    <li v-for="t in todo" :key="t.key">
                        <Link :href="t.href" class="flex items-center gap-3 px-5 py-3 text-sm text-slate-700 transition-colors hover:bg-slate-50">
                            <span class="h-2 w-2 shrink-0 rounded-full bg-amber-400"></span>
                            <span class="flex-1">{{ t.text }}</span>
                            <ArrowRightIcon class="h-4 w-4 text-slate-300" />
                        </Link>
                    </li>
                </ul>
            </section>
            <div v-else-if="pct === 100" class="flex items-center gap-3 rounded-xl border border-emerald-200 bg-emerald-50 p-4">
                <CheckCircleIcon class="h-6 w-6 shrink-0 text-emerald-500" />
                <p class="text-sm font-medium text-emerald-800">All sections complete for S.Y. {{ school_year }}. Thank you!</p>
            </div>

            <!-- Quick access -->
            <section>
                <h2 class="mb-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Quick access</h2>
                <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <Link :href="route('student-portal.grades')" :class="tile">
                        <span :class="tileIcon"><AcademicCapIcon class="h-5 w-5" /></span>
                        <span class="mt-3 text-sm font-semibold text-slate-800">Grades</span>
                        <span class="mt-0.5 text-xs text-slate-500">Subject grades and standing</span>
                    </Link>

                    <Link :href="route('student-portal.learn.index')" :class="tile">
                        <span :class="tileIcon"><BookOpenIcon class="h-5 w-5" /></span>
                        <span class="mt-3 text-sm font-semibold text-slate-800">Learn</span>
                        <span class="mt-0.5 text-xs text-slate-500">Courses, quizzes, assignments</span>
                    </Link>

                    <Link v-if="clearanceStatus" :href="route('student-portal.clearance')" :class="tile">
                        <span class="flex h-10 w-10 items-center justify-center rounded-lg"
                              :class="clearanceStatus.status === 'cleared' ? 'bg-emerald-50 text-emerald-600' : clearanceStatus.holds > 0 ? 'bg-amber-50 text-amber-600' : 'bg-indigo-50 text-indigo-600'">
                            <ClipboardDocumentListIcon class="h-5 w-5" />
                        </span>
                        <span class="mt-3 text-sm font-semibold text-slate-800">Clearance</span>
                        <span class="mt-0.5 text-xs capitalize"
                              :class="clearanceStatus.status === 'cleared' ? 'text-emerald-600' : clearanceStatus.holds > 0 ? 'text-amber-600' : 'text-slate-500'">
                            {{ clearanceLabel(clearanceStatus.status) }}
                        </span>
                        <div v-if="clearanceStatus.total > 0" class="mt-2">
                            <div class="h-1.5 rounded-full bg-slate-100">
                                <div class="h-1.5 rounded-full" :class="clearanceStatus.status === 'cleared' ? 'bg-emerald-500' : 'bg-indigo-500'" :style="{ width: clearancePct + '%' }"></div>
                            </div>
                            <span class="mt-1 block text-xs text-slate-400">{{ clearanceStatus.done }} of {{ clearanceStatus.total }} signed</span>
                        </div>
                    </Link>
                    <Link v-else :href="route('student-portal.clearance')" :class="tile">
                        <span :class="tileIcon"><ClipboardDocumentListIcon class="h-5 w-5" /></span>
                        <span class="mt-3 text-sm font-semibold text-slate-800">Clearance</span>
                        <span class="mt-0.5 text-xs text-slate-500">No clearance period</span>
                    </Link>

                    <Link :href="route('student-portal.rh-application.show')" :class="tile">
                        <span class="flex h-10 w-10 items-center justify-center rounded-lg" :class="rhApplication?.status === 'approved' ? 'bg-emerald-50 text-emerald-600' : 'bg-indigo-50 text-indigo-600'">
                            <HomeModernIcon class="h-5 w-5" />
                        </span>
                        <span class="mt-3 text-sm font-semibold text-slate-800">Residence Hall</span>
                        <span class="mt-0.5 text-xs" :class="rh.tone">{{ rh.text }}</span>
                    </Link>

                    <Link v-if="intern" :href="route('student-portal.rh-leave-passes.index')" :class="tile">
                        <span :class="tileIcon"><DocumentTextIcon class="h-5 w-5" /></span>
                        <span class="mt-3 text-sm font-semibold text-slate-800">Leave Passes</span>
                        <span class="mt-0.5 text-xs text-slate-500">File and track requests</span>
                    </Link>

                    <Link :href="route('student-portal.admission-slips.index')" :class="tile">
                        <span :class="tileIcon"><DocumentTextIcon class="h-5 w-5" /></span>
                        <span class="mt-3 text-sm font-semibold text-slate-800">Admission Slips</span>
                        <span class="mt-0.5 text-xs" :class="admission_slips_pending ? 'text-amber-600' : 'text-slate-500'">
                            {{ admission_slips_pending ? `${admission_slips_pending} need${admission_slips_pending === 1 ? 's' : ''} a slip` : 'Request and track slips' }}
                        </span>
                    </Link>

                    <Link v-if="alp?.enlisted" :href="route('student-portal.alp')" :class="tile">
                        <span :class="tileIcon"><UserGroupIcon class="h-5 w-5" /></span>
                        <span class="mt-3 text-sm font-semibold text-slate-800">My ALP</span>
                        <span class="mt-0.5 text-xs" :class="alp.needs_signature ? 'text-amber-600' : 'text-emerald-600'">
                            {{ alp.needs_signature ? 'Sign your class list' : 'Class list signed' }}
                        </span>
                    </Link>

                    <Link :href="route('student-portal.praise-surveys.index')" :class="tile">
                        <span :class="tileIcon"><ChatBubbleBottomCenterTextIcon class="h-5 w-5" /></span>
                        <span class="mt-3 text-sm font-semibold text-slate-800">PRAISE Surveys</span>
                        <span class="mt-0.5 text-xs text-slate-500">Pending feedback surveys</span>
                    </Link>

                    <Link :href="route('student-portal.lost-found')" :class="tile">
                        <span :class="tileIcon"><MagnifyingGlassIcon class="h-5 w-5" /></span>
                        <span class="mt-3 text-sm font-semibold text-slate-800">Lost &amp; Found</span>
                        <span class="mt-0.5 text-xs text-slate-500">Report or find an item</span>
                    </Link>
                </div>
            </section>

            <!-- Records -->
            <section class="rounded-xl bg-white ring-1 ring-slate-200 shadow-sm p-5">
                <div class="flex items-end justify-between gap-4">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-800">Your records</h2>
                        <p class="mt-0.5 text-xs text-slate-500">{{ total_done }} of {{ total }} sections submitted for S.Y. {{ school_year }}</p>
                    </div>
                    <p class="text-2xl font-semibold text-indigo-600">{{ pct }}%</p>
                </div>
                <div class="mt-3 h-2 rounded-full bg-slate-100">
                    <div class="h-2 rounded-full transition-all duration-500" :class="pct === 100 ? 'bg-emerald-500' : 'bg-indigo-500'" :style="{ width: pct + '%' }"></div>
                </div>

                <div class="mt-5 grid gap-6 md:grid-cols-2">
                    <div>
                        <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Guidance profile</h3>
                        <ul class="space-y-1">
                            <li v-for="s in profileSections" :key="s.key">
                                <button type="button" @click="goTo(s.key)" class="flex w-full items-center gap-3 rounded-lg px-2 py-2 text-left transition-colors hover:bg-slate-50">
                                    <component :is="iconMap[s.key]" class="h-5 w-5 shrink-0" :class="s.submitted ? 'text-emerald-500' : 'text-slate-400'" />
                                    <span class="flex-1 text-sm text-slate-700">{{ s.label }}</span>
                                    <span v-if="s.submitted" class="flex items-center gap-1 text-xs text-emerald-600"><CheckCircleIcon class="h-4 w-4" />{{ fmtDate(s.submitted_at) }}</span>
                                    <span v-else class="flex items-center gap-1 text-xs text-slate-400"><ClockIcon class="h-4 w-4" />To do</span>
                                </button>
                            </li>
                        </ul>
                    </div>
                    <div>
                        <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">Medical records</h3>
                        <ul class="space-y-1">
                            <li v-for="s in medicalSections" :key="s.key">
                                <button type="button" @click="goTo(s.key)" class="flex w-full items-center gap-3 rounded-lg px-2 py-2 text-left transition-colors hover:bg-slate-50">
                                    <component :is="iconMap[s.key]" class="h-5 w-5 shrink-0" :class="s.submitted ? 'text-emerald-500' : 'text-slate-400'" />
                                    <span class="flex-1 text-sm text-slate-700">{{ s.label }}</span>
                                    <span v-if="s.submitted" class="flex items-center gap-1 text-xs text-emerald-600"><CheckCircleIcon class="h-4 w-4" />Done</span>
                                    <span v-else class="flex items-center gap-1 text-xs text-slate-400"><ClockIcon class="h-4 w-4" />To do</span>
                                </button>
                            </li>
                        </ul>
                    </div>
                </div>
            </section>

        </div>
    </StudentPortalLayout>
</template>

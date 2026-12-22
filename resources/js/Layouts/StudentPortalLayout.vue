<script setup>
import { computed, ref, watch, onMounted, onBeforeUnmount } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import {
    ShieldCheckIcon,
    HomeIcon, AcademicCapIcon, BookOpenIcon, ClipboardDocumentListIcon,
    UserCircleIcon, HeartIcon, ClipboardDocumentCheckIcon, HomeModernIcon,
    MagnifyingGlassIcon, ChatBubbleBottomCenterTextIcon, EllipsisHorizontalIcon,
    ChevronDownIcon, ArrowRightStartOnRectangleIcon, XMarkIcon, DocumentTextIcon, PencilSquareIcon, UserGroupIcon,
} from '@heroicons/vue/24/outline'
import LoadingRegion from '@/Components/LoadingRegion.vue'
import SosFloatingButton from '@/Components/Sos/SosFloatingButton.vue'
import HelpInfoButton from '@/Components/Help/HelpInfoButton.vue'
import ImpersonationBanner from '@/Components/Impersonation/ImpersonationBanner.vue'

defineProps({
    title: String,
})

const page = usePage()
const portal = computed(() => page.props.studentPortal ?? {})
const firstName = computed(() => String(portal.value.first_name || '').toLowerCase())
const initial = computed(() => (firstName.value || '?').charAt(0).toUpperCase())
const pendingEvaluations = computed(() => portal.value.evaluation?.pending ?? 0)
const evaluationOpen = computed(() => !!portal.value.evaluation)
const alpEvaluation = computed(() => portal.value.alpEvaluation)
const pendingTotal = computed(() => pendingEvaluations.value + (alpEvaluation.value?.pending ?? 0))

// path-only so it works whatever the host is
const here = computed(() => (page.url || '').split('?')[0])
const path = (name) => route(name, {}, false)
const isActive = (name) => {
    const p = path(name)
    return here.value === p || here.value.startsWith(p + '/')
}

// Primary links: desktop top bar, and the first four mobile tabs
const primary = [
    { name: 'student-portal.dashboard', label: 'Home',      icon: HomeIcon },
    { name: 'student-portal.grades',    label: 'Grades',    icon: AcademicCapIcon },
    { name: 'student-portal.learn.index', label: 'Learn',   icon: BookOpenIcon },
    { name: 'student-portal.clearance', label: 'Clearance', icon: ClipboardDocumentListIcon },
]

// Everything else — desktop "More" menu and the mobile "More" sheet
const secondary = computed(() => [
    { name: 'student-portal.assessments', label: 'Assessments', icon: ClipboardDocumentCheckIcon },
    { name: 'student-portal.profile', label: 'Guidance Profile', icon: UserCircleIcon },
    { name: 'student-portal.medical', label: 'Medical Records', icon: HeartIcon },
    ...(evaluationOpen.value
        ? [{ name: 'student-portal.teacher-evaluations.index', label: 'Teacher Evaluation', icon: ClipboardDocumentCheckIcon, badge: pendingEvaluations.value }]
        : []),
    ...(alpEvaluation.value
        ? [{ name: 'student-portal.alp-evaluation.index', label: 'ALP Adviser Evaluation', icon: ClipboardDocumentCheckIcon, badge: alpEvaluation.value.pending }]
        : []),
    { name: 'student-portal.praise-surveys.index', label: 'PRAISE Surveys', icon: ChatBubbleBottomCenterTextIcon },
    { name: 'student-portal.rh-application.show', label: 'Residence Hall', icon: HomeModernIcon },
    { name: 'student-portal.admission-slips.index', label: 'Admission Slips', icon: DocumentTextIcon },
    { name: 'student-portal.requests.index', label: 'Record Requests', icon: DocumentTextIcon },
    { name: 'student-portal.lost-found', label: 'Lost & Found', icon: MagnifyingGlassIcon },
    { name: 'student-portal.alp', label: 'My ALP', icon: UserGroupIcon },
    { name: 'student-portal.signature', label: 'Digital Signature', icon: PencilSquareIcon },
    ...(page.props.policyLinks?.choices
        ? [{ name: 'student-portal.policies.choices', label: 'Privacy Choices', icon: ShieldCheckIcon }]
        : []),
])
const secondaryActive = computed(() => secondary.value.some((l) => isActive(l.name)))

const moreOpen = ref(false)   // desktop dropdown
const sheetOpen = ref(false)  // mobile sheet

watch(here, () => { moreOpen.value = false; sheetOpen.value = false })

const menuRef = ref(null)
function onDocClick(e) {
    if (moreOpen.value && menuRef.value && !menuRef.value.contains(e.target)) moreOpen.value = false
}
function onKey(e) {
    if (e.key === 'Escape') { moreOpen.value = false; sheetOpen.value = false }
}
onMounted(() => { document.addEventListener('click', onDocClick); document.addEventListener('keydown', onKey) })
onBeforeUnmount(() => { document.removeEventListener('click', onDocClick); document.removeEventListener('keydown', onKey) })

function logout() {
    router.post(route('student-portal.logout'))
}
</script>

<template>
    <div class="min-h-screen bg-slate-50 flex flex-col">
        <ImpersonationBanner />
        <!-- Top bar -->
        <header :style="{ top: 'var(--imp-banner-h, 0px)' }" class="print:hidden sticky top-0 z-30 bg-white/95 backdrop-blur border-b border-slate-200">
            <div class="max-w-5xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-4">
                <Link :href="route('student-portal.dashboard')" class="flex items-center gap-3 shrink-0" aria-label="Student Portal home">
                    <img src="/images/atlas-mark.png?v=2" alt="Atlas" class="h-9 w-9" />
                    <div class="leading-tight">
                        <p class="text-sm font-semibold text-indigo-900">Student Portal</p>
                        <p class="text-xs text-slate-500">PSHS–CRC</p>
                    </div>
                </Link>

                <!-- Desktop nav -->
                <nav class="hidden md:flex items-center gap-1 flex-1 justify-center" aria-label="Primary">
                    <Link
                        v-for="l in primary" :key="l.name" :href="route(l.name)"
                        class="relative px-3 py-2 text-sm font-medium rounded-lg transition-colors"
                        :class="isActive(l.name) ? 'text-indigo-700 bg-indigo-50' : 'text-slate-600 hover:text-indigo-700 hover:bg-slate-100'"
                        :aria-current="isActive(l.name) ? 'page' : undefined"
                    >{{ l.label }}</Link>

                    <Link
                        v-if="evaluationOpen" :href="route('student-portal.teacher-evaluations.index')"
                        class="flex items-center gap-1.5 px-3 py-2 text-sm font-medium rounded-lg transition-colors"
                        :class="isActive('student-portal.teacher-evaluations.index') ? 'text-indigo-700 bg-indigo-50' : 'text-slate-600 hover:text-indigo-700 hover:bg-slate-100'"
                    >
                        Evaluation
                        <span v-if="pendingEvaluations > 0" class="min-w-[1.25rem] rounded-full bg-indigo-600 px-1.5 text-center text-xs font-semibold leading-5 text-white">{{ pendingEvaluations }}</span>
                    </Link>

                    <div ref="menuRef" class="relative">
                        <button
                            type="button"
                            class="flex items-center gap-1 px-3 py-2 text-sm font-medium rounded-lg transition-colors"
                            :class="secondaryActive || moreOpen ? 'text-indigo-700 bg-indigo-50' : 'text-slate-600 hover:text-indigo-700 hover:bg-slate-100'"
                            :aria-expanded="moreOpen"
                            @click="moreOpen = !moreOpen"
                        >
                            More <ChevronDownIcon class="w-4 h-4 transition-transform" :class="moreOpen ? 'rotate-180' : ''" />
                        </button>
                        <div v-if="moreOpen" class="absolute right-0 top-full mt-2 w-60 rounded-xl bg-white p-1.5 shadow-lg ring-1 ring-slate-200">
                            <Link
                                v-for="l in secondary.filter((x) => x.name !== 'student-portal.teacher-evaluations.index')" :key="l.name" :href="route(l.name)"
                                class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm transition-colors"
                                :class="isActive(l.name) ? 'bg-indigo-50 text-indigo-700 font-medium' : 'text-slate-700 hover:bg-slate-50'"
                            >
                                <component :is="l.icon" class="w-5 h-5 text-slate-400" />
                                <span class="flex-1">{{ l.label }}</span>
                                <span v-if="l.badge" class="rounded-full bg-indigo-600 px-1.5 text-xs font-semibold leading-5 text-white">{{ l.badge }}</span>
                            </Link>
                        </div>
                    </div>
                </nav>

                <div class="flex items-center gap-1 shrink-0">
                    <HelpInfoButton variant="header" />
                    <div class="hidden sm:flex items-center gap-2 pl-2 ml-1 border-l border-slate-200">
                        <span class="flex h-8 w-8 items-center justify-center rounded-full bg-indigo-100 text-sm font-semibold text-indigo-700">{{ initial }}</span>
                        <span v-if="firstName" class="text-sm font-medium text-slate-700 max-w-[8rem] truncate capitalize">{{ firstName }}</span>
                    </div>
                    <button
                        type="button" @click="logout"
                        class="flex items-center gap-1.5 text-sm text-slate-500 hover:text-red-600 px-2.5 py-2 rounded-lg hover:bg-red-50 transition-colors"
                        aria-label="Sign out"
                    >
                        <ArrowRightStartOnRectangleIcon class="w-5 h-5" />
                        <span class="hidden lg:inline">Sign out</span>
                    </button>
                </div>
            </div>
        </header>

        <!-- Page content (extra bottom padding on phones clears the tab bar) -->
        <main class="flex-1 max-w-5xl mx-auto w-full px-4 sm:px-6 py-6 pb-28 md:pb-10">
            <LoadingRegion>
                <slot />
            </LoadingRegion>
        </main>

        <footer class="print:hidden hidden md:flexitems-center justify-center gap-2 py-6 text-xs text-slate-400">
            <img src="/images/atlas-mark.png?v=2" alt="" class="h-4 w-4 opacity-70" />
            Philippine Science High School – Caraga Region Campus
        </footer>

        <!-- Mobile tab bar -->
        <nav class="print:hidden md:hidden fixed inset-x-0 bottom-0 z-30 bg-white border-t border-slate-200 pb-[env(safe-area-inset-bottom)]" aria-label="Primary">
            <div class="grid grid-cols-5">
                <Link
                    v-for="l in primary" :key="l.name" :href="route(l.name)"
                    class="flex flex-col items-center gap-0.5 pt-2 pb-1.5 text-[11px] font-medium transition-colors"
                    :class="isActive(l.name) ? 'text-indigo-700' : 'text-slate-500'"
                    :aria-current="isActive(l.name) ? 'page' : undefined"
                >
                    <component :is="l.icon" class="w-6 h-6" :class="isActive(l.name) ? 'stroke-[2]' : ''" />
                    {{ l.label }}
                </Link>
                <button
                    type="button" @click="sheetOpen = true"
                    class="relative flex flex-col items-center gap-0.5 pt-2 pb-1.5 text-[11px] font-medium transition-colors"
                    :class="secondaryActive ? 'text-indigo-700' : 'text-slate-500'"
                >
                    <EllipsisHorizontalIcon class="w-6 h-6" />
                    More
                    <span v-if="pendingTotal > 0" class="absolute top-1.5 left-1/2 ml-2 h-2.5 w-2.5 rounded-full bg-indigo-600 ring-2 ring-white"></span>
                </button>
            </div>
        </nav>

        <!-- Mobile "More" sheet -->
        <div v-if="sheetOpen" class="md:hidden fixed inset-0 z-40">
            <div class="absolute inset-0 bg-slate-900/40" @click="sheetOpen = false"></div>
            <div class="absolute inset-x-0 bottom-0 rounded-t-2xl bg-white p-4 pb-[calc(1rem+env(safe-area-inset-bottom))] shadow-2xl">
                <div class="flex items-center justify-between pb-2">
                    <div class="flex items-center gap-3">
                        <span class="flex h-9 w-9 items-center justify-center rounded-full bg-indigo-100 text-sm font-semibold text-indigo-700">{{ initial }}</span>
                        <p class="text-sm font-semibold text-slate-800 truncate">{{ portal.name || 'Student' }}</p>
                    </div>
                    <button type="button" class="p-2 -mr-2 text-slate-400" aria-label="Close menu" @click="sheetOpen = false">
                        <XMarkIcon class="w-5 h-5" />
                    </button>
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <Link
                        v-for="l in secondary" :key="l.name" :href="route(l.name)"
                        class="relative flex items-center gap-3 rounded-xl border px-3 py-3 text-sm font-medium"
                        :class="isActive(l.name) ? 'border-indigo-200 bg-indigo-50 text-indigo-700' : 'border-slate-200 text-slate-700'"
                    >
                        <component :is="l.icon" class="w-5 h-5 shrink-0" :class="isActive(l.name) ? 'text-indigo-600' : 'text-slate-400'" />
                        <span class="leading-tight">{{ l.label }}</span>
                        <span v-if="l.badge" class="absolute right-2 top-2 rounded-full bg-indigo-600 px-1.5 text-xs font-semibold leading-5 text-white">{{ l.badge }}</span>
                    </Link>
                </div>
                <button type="button" @click="logout" class="mt-3 flex w-full items-center justify-center gap-2 rounded-xl border border-slate-200 py-3 text-sm font-medium text-red-600">
                    <ArrowRightStartOnRectangleIcon class="w-5 h-5" /> Sign out
                </button>
            </div>
        </div>

        <SosFloatingButton trigger-route="student-portal.sos.trigger" />
    </div>
</template>

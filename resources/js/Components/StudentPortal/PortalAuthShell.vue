<script setup>
// Shared frame for the student portal sign-in and record-link pages:
// navy brand panel on large screens, Atlas logo + content on the white side.
import {
    AcademicCapIcon, ClipboardDocumentListIcon, HeartIcon,
    HomeModernIcon, MagnifyingGlassIcon,
} from '@heroicons/vue/24/outline'

const features = [
    { icon: AcademicCapIcon, label: 'Grades and Learn courses' },
    { icon: ClipboardDocumentListIcon, label: 'Year-end clearance' },
    { icon: HeartIcon, label: 'Guidance profile and medical records' },
    { icon: HomeModernIcon, label: 'Residence hall and leave passes' },
    { icon: MagnifyingGlassIcon, label: 'Lost & Found' },
]
</script>

<template>
    <div class="min-h-screen lg:grid lg:grid-cols-[minmax(0,5fr)_minmax(0,6fr)] bg-white">
        <!-- Brand panel -->
        <aside class="relative hidden lg:flex flex-col justify-between overflow-hidden bg-indigo-600 px-12 py-14 text-white">
            <svg class="pointer-events-none absolute inset-0 h-full w-full opacity-40" viewBox="0 0 400 600" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
                <g fill="none" stroke="#6FD0FF" stroke-opacity=".25" stroke-width="1">
                    <circle cx="340" cy="120" r="150" />
                    <circle cx="340" cy="120" r="100" />
                    <path d="M60 470 C120 440 170 500 230 460 S320 420 380 450" />
                    <path d="M40 530 C110 500 170 560 240 520 S330 490 400 510" />
                </g>
                <g fill="#9BDCFF" fill-opacity=".55">
                    <circle cx="60" cy="470" r="4" /><circle cx="230" cy="460" r="5" /><circle cx="380" cy="450" r="3.5" />
                    <circle cx="240" cy="520" r="3" /><circle cx="190" cy="80" r="3" /><circle cx="300" cy="260" r="3.5" />
                </g>
            </svg>

            <p class="relative text-xs font-semibold uppercase tracking-widest text-sky-100">PSHS–CRC · Butuan City</p>

            <div class="relative">
                <h2 class="font-heading text-3xl font-semibold leading-tight">Your school year,<br />in one place.</h2>
                <ul class="mt-8 space-y-4">
                    <li v-for="f in features" :key="f.label" class="flex items-center gap-3 text-sm text-white">
                        <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-white/15">
                            <component :is="f.icon" class="h-5 w-5 text-white" />
                        </span>
                        {{ f.label }}
                    </li>
                </ul>
            </div>
        </aside>

        <!-- Content side -->
        <main class="flex min-h-screen items-center justify-center bg-slate-50 lg:bg-white px-5 py-10">
            <div class="w-full max-w-sm">
                <div class="mb-8 flex flex-col items-center text-center lg:items-start lg:text-left">
                    <img src="/images/atlas-logo-full.png?v=2" alt="Atlas" class="h-14 w-auto" />
                    <p class="mt-3 text-xs font-semibold uppercase tracking-widest text-slate-500">Student Portal</p>
                </div>
                <slot />
            </div>
        </main>
    </div>
</template>

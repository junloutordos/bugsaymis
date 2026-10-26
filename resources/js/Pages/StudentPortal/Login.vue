<script setup>
import { ref } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import PortalAuthShell from '@/Components/StudentPortal/PortalAuthShell.vue'

const flash      = usePage().props.flash ?? {}
const isLoading  = ref(false)
const errorMsg   = ref('')

// Full-page redirect to Google (server-side OAuth); the callback returns to the
// dashboard, or to the link page on first sign-in.
function googleLogin() {
    if (isLoading.value) return
    isLoading.value = true
    window.location.href = '/student-portal/auth/google'
}
</script>

<template>
    <Head title="Student Portal — Sign In" />

    <PortalAuthShell>
        <h1 class="font-heading text-2xl font-semibold text-indigo-900">Welcome, Scholar</h1>
        <p class="mt-2 text-sm leading-relaxed text-slate-600">
            Sign in with your PSHS-CRC school account to view your grades and learning materials, manage your clearance, and keep your profile and health records up to date.
        </p>

        <div v-if="flash.error || errorMsg" role="alert" class="mt-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            {{ flash.error || errorMsg }}
        </div>
        <div v-if="flash.success" class="mt-6 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
            {{ flash.success }}
        </div>

        <button
            @click="googleLogin"
            :disabled="isLoading"
            class="mt-6 flex w-full items-center justify-center gap-3 rounded-xl border border-slate-300 bg-white py-3 text-sm font-medium text-slate-700 shadow-sm transition hover:border-slate-400 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:cursor-wait disabled:opacity-60"
        >
            <!-- Google "G" logo -->
                    <svg v-if="!isLoading" class="w-5 h-5 shrink-0" viewBox="0 0 24 24">
                        <path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"/>
                        <path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/>
                        <path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l3.66-2.84z"/>
                        <path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z"/>
                    </svg>
                    <svg v-else class="w-4 h-4 shrink-0 animate-spin text-slate-400" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"/>
                    </svg>
                    {{ isLoading ? 'Signing in…' : 'Sign in with Google' }}
        </button>

        <p class="mt-3 text-center text-xs text-slate-500">
            Use your <span class="font-medium text-slate-700">@crc.pshs.edu.ph</span> account only.
        </p>

        <p class="mt-8 border-t border-slate-200 pt-5 text-xs leading-relaxed text-slate-500">
            First time here? After signing in, enter your PISAY System ID once to link your student record.
        </p>
    </PortalAuthShell>
</template>

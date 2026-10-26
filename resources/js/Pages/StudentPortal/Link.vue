<script setup>
import { Head, useForm } from '@inertiajs/vue3'
import { IdentificationIcon } from '@heroicons/vue/24/outline'
import PortalAuthShell from '@/Components/StudentPortal/PortalAuthShell.vue'

defineProps({
    google_name: String,
})

const form = useForm({
    pisaysystemID: '',
})

function submit() {
    form.post(route('student-portal.link.submit'))
}
</script>

<template>
    <Head title="Student Portal — Link Your Record" />

    <PortalAuthShell>
        <h1 class="font-heading text-2xl font-semibold text-indigo-900">One more step</h1>
        <p class="mt-2 text-sm leading-relaxed text-slate-600">
            Hi {{ google_name }}! Link your PISAY student record to continue.
        </p>

        <div class="mt-6 flex items-start gap-3 rounded-xl border border-indigo-100 bg-indigo-50 p-3.5">
            <IdentificationIcon class="mt-0.5 h-5 w-5 shrink-0 text-indigo-500" />
            <p class="text-sm text-indigo-900">
                Enter the <strong>PISAY System ID</strong> printed on your school ID. You only need to do this once.
            </p>
        </div>

        <form @submit.prevent="submit" class="mt-5 space-y-4">
            <div>
                <label for="pisaysystemID" class="mb-1.5 block text-sm font-medium text-slate-700">PISAY System ID</label>
                <input
                    id="pisaysystemID"
                    v-model="form.pisaysystemID"
                    type="text"
                    placeholder="e.g. 13-2025-130"
                    autocomplete="off"
                    class="w-full rounded-xl border border-slate-300 bg-white px-3.5 py-3 font-mono text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
                    :class="{ 'border-red-400': form.errors.pisaysystemID }"
                />
                <p v-if="form.errors.pisaysystemID" class="mt-1.5 text-xs text-red-600">{{ form.errors.pisaysystemID }}</p>
            </div>

            <button
                type="submit"
                :disabled="form.processing || !form.pisaysystemID.trim()"
                class="w-full rounded-xl bg-indigo-600 py-3 text-sm font-medium text-white transition-colors hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2 disabled:opacity-50"
            >
                {{ form.processing ? 'Verifying…' : 'Link my record' }}
            </button>
        </form>

        <p class="mt-8 border-t border-slate-200 pt-5 text-xs text-slate-500">
            Can't find your ID? Contact the Guidance Office.
        </p>
    </PortalAuthShell>
</template>

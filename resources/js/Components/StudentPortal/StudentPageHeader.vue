<script setup>
// One page title treatment for every student portal page.
import { Link } from '@inertiajs/vue3'
import { ArrowLeftIcon } from '@heroicons/vue/24/outline'

defineProps({
    title: { type: String, required: true },
    subtitle: String,
    eyebrow: String,
    backHref: String,
    backLabel: { type: String, default: 'Back to Dashboard' },
})
</script>

<template>
    <header class="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
        <div class="min-w-0">
            <Link v-if="backHref" :href="backHref" class="mb-2 inline-flex items-center gap-1.5 text-sm text-slate-500 transition-colors hover:text-indigo-600">
                <ArrowLeftIcon class="h-4 w-4" /> {{ backLabel }}
            </Link>
            <p v-if="eyebrow" class="text-xs font-semibold uppercase tracking-widest text-indigo-600">{{ eyebrow }}</p>
            <h1 class="font-heading text-xl font-semibold text-indigo-900 sm:text-2xl">{{ title }}</h1>
            <p v-if="subtitle" class="mt-1 text-sm text-slate-500">{{ subtitle }}</p>
        </div>
        <div v-if="$slots.actions" class="flex shrink-0 items-center gap-3">
            <slot name="actions" />
        </div>
    </header>
</template>

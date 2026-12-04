<script setup>
/* Shared frame for public QR verification pages: Atlas Blue hero with the result,
   then white cards. Mirrors resources/views/layouts/verify.blade.php. */
const props = defineProps({
    title:    { type: String, default: 'Document Verification' },
    tone:     { type: String, default: 'valid' }, // valid | invalid | warning
    headline: { type: String, required: true },
    sub:      { type: String, default: '' },
})

const chips = {
    valid:   { text: '✓ Authentic',      class: 'bg-success-50 text-success-700' },
    invalid: { text: '✕ Not verified',   class: 'bg-danger-50 text-danger-700' },
    warning: { text: '! Check carefully', class: 'bg-warning-50 text-warning-700' },
}
</script>

<template>
    <div class="min-h-screen bg-[#EEF3FA]">
        <header class="hero px-4 pb-20 pt-5 text-center text-white">
            <div class="mx-auto flex max-w-xl items-center justify-between gap-3">
                <img src="/images/atlas-logo-white.png" alt="Atlas" class="h-[34px] w-auto" />
                <span class="text-right text-xs font-semibold text-indigo-100">{{ props.title }}</span>
            </div>
            <img :src="`/images/verify/shield-${props.tone}.svg`" alt="" class="mx-auto mb-1 mt-2.5 w-[210px]" />
            <span class="inline-block rounded-full px-3.5 py-1 text-xs font-bold" :class="chips[props.tone].class">{{ chips[props.tone].text }}</span>
            <h1 class="mx-auto mt-3 max-w-lg text-2xl font-bold leading-tight">{{ props.headline }}</h1>
            <p class="mx-auto mt-1.5 max-w-md text-sm text-indigo-50">{{ props.sub }}</p>
        </header>

        <main class="relative mx-auto -mt-14 max-w-[628px] space-y-3.5 px-3.5 pb-8">
            <slot />
            <p class="pt-1 text-center text-xs text-slate-500">
                <slot name="footer" />
                <span class="block">Philippine Science High School – Caraga Region Campus</span>
            </p>
        </main>
    </div>
</template>

<style scoped>
.hero {
    background-color: #0068d6;
    background-image: radial-gradient(rgba(255, 255, 255, .16) 1.2px, transparent 1.2px);
    background-size: 18px 18px;
}
</style>

<script setup>
/* Full-page frame for the two-step sign-in screens: Atlas-blue brand panel (desktop) + white form panel. */
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'

const page = usePage()
const appVersion = computed(() => page.props?.appVersion?.current ?? '')
</script>

<template>
  <div class="mfa-shell min-h-screen min-h-[100dvh] bg-white font-sans text-slate-600 lg:flex">
    <aside class="brand relative hidden overflow-hidden lg:flex lg:flex-[0_0_46%] lg:flex-col lg:justify-between lg:p-14">
      <div class="dotgrid" aria-hidden="true" />
      <img src="/images/atlas-logo-white.png?v=2" alt="Atlas" class="relative z-10 h-11 w-auto self-start" />

      <div class="relative z-10 max-w-md">
        <svg viewBox="0 0 320 150" class="mb-10 w-72 text-white" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" aria-hidden="true">
          <rect x="22" y="14" width="74" height="122" rx="14" stroke-opacity=".9" />
          <line x1="48" y1="26" x2="70" y2="26" stroke-opacity=".5" />
          <g stroke-opacity=".9">
            <rect x="34" y="56" width="10" height="14" rx="3" /><rect x="48" y="56" width="10" height="14" rx="3" /><rect x="62" y="56" width="10" height="14" rx="3" />
            <rect x="34" y="76" width="10" height="14" rx="3" /><rect x="48" y="76" width="10" height="14" rx="3" /><rect x="62" y="76" width="10" height="14" rx="3" />
          </g>
          <path d="M96 75 C140 75 150 40 190 40 S 230 75 258 75" stroke-opacity=".55" />
          <circle cx="190" cy="40" r="5" fill="currentColor" fill-opacity=".9" stroke="none" />
          <circle cx="226" cy="64" r="3.5" fill="currentColor" fill-opacity=".5" stroke="none" />
          <circle cx="268" cy="75" r="15" stroke-opacity=".9" />
          <path d="M261 75 l5 5 l9 -10" stroke-opacity=".95" stroke-width="2" />
        </svg>
        <h1 class="text-3xl font-semibold leading-tight text-white">Two-step sign-in</h1>
        <p class="mt-4 text-[15px] leading-relaxed text-white/80">
          Payroll, HR records and student data stay protected even if someone gets into a Google account. They still can't open Atlas without the code on your phone.
        </p>
      </div>

      <p class="relative z-10 text-xs text-white/60">© 2026 PSHS-CRC<span v-if="appVersion"> · v{{ appVersion }}</span></p>
    </aside>

    <main class="form flex flex-1 items-center justify-center px-5 py-10 sm:px-10">
      <div class="w-full max-w-[26rem]">
        <img src="/images/atlas-mark.png?v=2" alt="Atlas" class="mb-6 h-10 w-10 lg:hidden" />
        <slot />
      </div>
    </main>
  </div>
</template>

<style scoped>
.mfa-shell { --mfa-accent: #0068d6; }
.brand { background: #0068d6; isolation: isolate; }
.dotgrid {
  position: absolute; inset: 0; z-index: 0; pointer-events: none;
  background-image: radial-gradient(circle, rgba(255, 255, 255, 0.1) 1.4px, transparent 1.4px);
  background-size: 26px 26px;
  -webkit-mask-image: radial-gradient(ellipse 80% 70% at 25% 20%, #000 25%, transparent 80%);
  mask-image: radial-gradient(ellipse 80% 70% at 25% 20%, #000 25%, transparent 80%);
}
</style>

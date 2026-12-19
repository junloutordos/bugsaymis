<script setup>
/**
 * Page frame for the error and maintenance screens: logo and eyebrow on top, text on one side and a spot
 * illustration on the other (stacked on phones), campus footer below. Standalone on purpose: these pages render
 * before the shared props or the sign-in exist, so there is no layout and no route() call in here.
 */
defineProps({ eyebrow: { type: String, default: '' } })
</script>

<template>
  <div class="flex min-h-screen min-h-[100dvh] flex-col bg-slate-50 font-sans text-slate-600">
    <header class="mx-auto flex w-full max-w-5xl items-center justify-between px-5 pt-6 sm:px-8 sm:pt-8">
      <img src="/images/atlas-logo-compact.png?v=2" alt="Atlas" class="h-8 w-auto sm:h-9" />
      <span v-if="eyebrow" class="rounded-md border border-slate-200 bg-white px-2.5 py-1 text-xs font-semibold tabular-nums tracking-wide text-slate-500">{{ eyebrow }}</span>
    </header>

    <main class="mx-auto grid w-full max-w-5xl flex-1 items-center gap-8 px-5 py-8 sm:px-8 md:grid-cols-[1.05fr_1fr] md:gap-12 md:py-12">
      <div class="order-2 min-w-0 md:order-1"><slot /></div>
      <div class="order-1 mx-auto w-full max-w-sm md:order-2 md:max-w-none"><slot name="scene" /></div>
    </main>

    <footer class="px-5 pb-6 text-center text-xs text-slate-400 sm:px-8">
      <slot name="footer" />
      <p>© 2026 Philippine Science High School – Caraga Region Campus</p>
    </footer>
  </div>
</template>

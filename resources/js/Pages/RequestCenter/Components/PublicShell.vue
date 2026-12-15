<script setup>
import { Link, usePage } from '@inertiajs/vue3'
</script>

<template>
  <div class="min-h-screen bg-canvas text-slate-800">
    <header class="border-b border-slate-200 bg-white">
      <div class="mx-auto flex max-w-5xl items-center gap-3 px-4 py-3">
        <img src="/images/atlas-mark.png" alt="" class="h-9 w-9" />
        <div class="mr-auto min-w-0">
          <p class="truncate text-sm font-bold text-slate-900">Registrar Request Center</p>
          <p class="truncate text-xs text-slate-500">PSHS Caraga Region Campus</p>
        </div>
        <Link data-help="rc-find-link" :href="route('request-center.public.find')" class="shrink-0 rounded-lg px-2 py-1.5 text-sm font-semibold text-indigo-600 hover:bg-indigo-50">Find my requests</Link>
      </div>
    </header>
    <main class="mx-auto max-w-5xl px-4 py-6">
      <div v-if="usePage().props.flash?.success" role="status" class="mb-4 rounded-xl border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">{{ usePage().props.flash.success }}</div>
      <slot />
    </main>
  </div>
</template>

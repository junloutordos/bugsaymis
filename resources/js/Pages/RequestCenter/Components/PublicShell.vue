<script setup>
import { Link, usePage } from '@inertiajs/vue3'
</script>

<template>
  <div class="min-h-screen bg-canvas text-slate-800">
    <header class="border-b border-slate-200 bg-white">
      <div class="mx-auto flex max-w-6xl items-center gap-3 px-4 py-3">
        <img src="/images/atlas-mark.png" alt="" class="h-8 w-8" />
        <div class="mr-auto min-w-0">
          <p class="text-sm font-bold text-slate-900">Registrar Request Center</p>
          <p class="text-xs text-slate-500">PSHS Caraga Region Campus</p>
        </div>
        <Link data-help="rc-find-link" :href="route('request-center.public.find')" class="text-sm font-medium text-indigo-600 hover:text-indigo-800">Find my requests</Link>
      </div>
    </header>
    <main class="mx-auto max-w-6xl px-4 py-6">
      <div v-if="usePage().props.flash?.success" class="mb-4 rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">{{ usePage().props.flash.success }}</div>
      <slot />
    </main>
  </div>
</template>

<script setup>
import { Head, Link } from '@inertiajs/vue3'
import PolicyProse from '@/Components/Policies/PolicyProse.vue'

defineProps({ policy: { type: Object, required: true } })

const fmt = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
</script>

<template>
  <Head :title="policy.title" />
  <div class="min-h-screen bg-slate-50">
    <header class="bg-[#1A3557] text-white">
      <div class="mx-auto flex max-w-4xl items-center justify-between gap-3 px-4 py-5">
        <div class="flex items-center gap-3">
          <img src="/images/atlas-mark.png?v=2" alt="" class="h-9 w-9" />
          <div>
            <p class="text-base font-semibold">Atlas</p>
            <p class="text-xs text-slate-300">Philippine Science High School – Caraga Region Campus</p>
          </div>
        </div>
        <Link href="/login" class="shrink-0 text-sm text-slate-200 underline hover:text-white">Sign in</Link>
      </div>
    </header>
    <main class="px-4 py-8">
      <article class="relative mx-auto max-w-4xl overflow-hidden rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 sm:p-10">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-indigo-600 via-indigo-500 to-indigo-100" aria-hidden="true"></div>
        <h1 class="font-heading text-2xl font-semibold tracking-tight text-slate-900">{{ policy.title }}</h1>
        <p class="mt-1 text-xs text-slate-500">Version {{ policy.version }} · {{ fmt(policy.published_at) }}</p>
        <PolicyProse :html="policy.html" class="mt-6" />
      </article>
    </main>
  </div>
</template>

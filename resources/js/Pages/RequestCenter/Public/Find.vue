<script setup>
import { Head, useForm } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'
import PublicShell from '../Components/PublicShell.vue'
import { input, label } from '../Components/format'

const form = useForm({ email: '' })
</script>

<template>
  <Head title="Find my requests" />
  <PublicShell>
    <form class="mx-auto max-w-md space-y-3 rounded-2xl border border-slate-200 bg-white p-5" @submit.prevent="form.post(route('request-center.public.find.send'))">
      <h1 class="text-lg font-semibold text-slate-900">Find my requests</h1>
      <p class="text-sm text-slate-500">We email new tracking links to the address you filed with. Older links stop working.</p>
      <label class="block"><span :class="label">Email address</span><input v-model="form.email" type="email" required :class="input" /></label>
      <p v-if="form.errors.email" class="text-sm text-danger-600">{{ form.errors.email }}</p>
      <AppButton type="submit" block :loading="form.processing">Email me the links</AppButton>
    </form>
  </PublicShell>
</template>

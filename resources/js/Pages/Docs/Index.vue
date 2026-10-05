<script setup>
import { computed } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import HelpSearch from '@/Components/Help/HelpSearch.vue'
import { helpIcon } from '@/Components/Help/helpIcons'

const props = defineProps({
  tree: { type: Array, default: () => [] },
  showAll: { type: Boolean, default: false },
  total: { type: Number, default: 0 },
})

const shown = computed(() => props.tree.reduce((n, g) => n + g.modules.length, 0))
const suffix = computed(() => (props.showAll ? '?all=1' : ''))

function toggleAll() {
  router.get(route('docs.index'), props.showAll ? {} : { all: 1 }, { preserveScroll: true, preserveState: true })
}
</script>

<template>
  <Head title="Help Center" />
  <AdminLayout title="Help Center">
    <div class="mx-auto max-w-6xl">

      <header class="mb-8 rounded-2xl bg-white px-6 py-7 shadow-sm ring-1 ring-slate-200/70 sm:px-8 sm:py-8">
        <h1 class="font-heading text-2xl font-semibold tracking-tight text-indigo-900">Help Center</h1>
        <p class="mt-1 max-w-2xl text-sm text-slate-600">
          Step-by-step guides for each Atlas module: what it is for, who can use it, how to complete the common tasks, and what to do when something goes wrong.
        </p>
        <div class="mt-5 max-w-2xl">
          <HelpSearch :show-all="showAll" />
        </div>
        <p class="mt-3 text-xs text-slate-500">
          <template v-if="showAll">Showing all {{ total }} modules, including ones your account can't open.</template>
          <template v-else>Showing the {{ shown }} modules available to your account.</template>
          <button type="button" class="ml-1 font-medium text-indigo-600 hover:text-indigo-700" @click="toggleAll">
            {{ showAll ? 'Show only mine' : 'Show all modules' }}
          </button>
        </p>
      </header>

      <div class="grid gap-10 lg:grid-cols-[13rem_minmax(0,1fr)]">
        <nav aria-label="Topics" class="hidden lg:block">
          <p class="sr-only">Topics</p>
          <ul class="sticky top-20 space-y-0.5 rounded-2xl bg-white p-2 text-sm shadow-sm ring-1 ring-slate-200/70">
            <li v-for="g in tree" :key="g.id">
              <a :href="`#${g.id}`" class="flex items-center justify-between rounded-lg px-3 py-2 text-slate-600 transition-colors hover:bg-indigo-50 hover:text-indigo-700">
                {{ g.label }}
                <span class="text-xs text-slate-400">{{ g.modules.length }}</span>
              </a>
            </li>
          </ul>
        </nav>

        <div class="space-y-6">
          <section v-for="g in tree" :id="g.id" :key="g.id" class="scroll-mt-20 overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
            <header class="border-b border-slate-100 px-5 py-4 sm:px-6">
              <h2 class="font-heading text-base font-semibold text-indigo-900">{{ g.label }}</h2>
              <p class="mt-0.5 text-sm text-slate-500">{{ g.blurb }}</p>
            </header>
            <ul class="grid sm:grid-cols-2">
              <li v-for="m in g.modules" :key="m.slug" class="border-b border-slate-100 last:border-b-0 sm:odd:border-r sm:[&:nth-last-child(2):nth-child(odd)]:border-b-0">
                <Link :href="route('docs.show', m.slug) + suffix" class="group flex h-full items-start gap-3 px-5 py-4 transition-colors hover:bg-slate-50 sm:px-6">
                  <span class="mt-0.5 flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600">
                    <component :is="helpIcon(m.icon)" class="h-[18px] w-[18px]" />
                  </span>
                  <span class="min-w-0">
                    <span class="block text-sm font-medium text-indigo-900 group-hover:text-indigo-600">
                      {{ m.title }}
                      <span v-if="m.restricted" class="ml-1.5 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-normal text-slate-500">Not on your account</span>
                    </span>
                    <span class="mt-0.5 line-clamp-2 block text-sm text-slate-500">{{ m.summary }}</span>
                  </span>
                </Link>
              </li>
            </ul>
          </section>

          <p v-if="!tree.length" class="rounded-lg border border-dashed border-slate-300 px-4 py-8 text-center text-sm text-slate-500">
            No guides are available for your account yet.
          </p>
        </div>
      </div>

      <footer class="mt-10 rounded-2xl bg-white px-6 py-5 text-sm text-slate-500 shadow-sm ring-1 ring-slate-200/70">
        Something not working, or a guide that doesn't match what you see?
        <Link :href="route('error-reports.my')" class="font-medium text-indigo-600 hover:text-indigo-700">Send an error report</Link>
        and MIS will follow up.
      </footer>
    </div>
  </AdminLayout>
</template>

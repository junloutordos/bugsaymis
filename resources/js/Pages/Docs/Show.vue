<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import HelpSearch from '@/Components/Help/HelpSearch.vue'
import HelpRail from '@/Components/Help/HelpRail.vue'
import { helpIcon } from '@/Components/Help/helpIcons'
import { ArrowTopRightOnSquareIcon, ChevronRightIcon, LightBulbIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  article: { type: Object, required: true },
  tree: { type: Array, default: () => [] },
  showAll: { type: Boolean, default: false },
})

const group = computed(() => props.tree.find(g => g.id === props.article.group))
const suffix = computed(() => (props.showAll ? '?all=1' : ''))

const toc = computed(() => {
  const items = []
  if (props.article.overview?.length) items.push({ id: 'overview', label: 'Overview' })
  if (props.article.flow?.length) items.push({ id: 'flow', label: 'How it flows' })
  props.article.tasks.forEach(t => items.push({ id: t.id, label: t.title }))
  if (props.article.problems?.length) items.push({ id: 'problems', label: 'Common problems' })
  if (props.article.related?.length) items.push({ id: 'related', label: 'Related guides' })
  return items
})

const activeId = ref(null)
let observer = null
onMounted(() => {
  observer = new IntersectionObserver((entries) => {
    const seen = entries.filter(e => e.isIntersecting).sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top)
    if (seen.length) activeId.value = seen[0].target.id
  }, { rootMargin: '-80px 0px -65% 0px' })
  toc.value.forEach(i => { const el = document.getElementById(i.id); if (el) observer.observe(el) })
})
onBeforeUnmount(() => observer?.disconnect())

const fmtDate = (d) => d ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' }) : null
</script>

<template>
  <Head :title="`${article.title} — Help Center`" />
  <AdminLayout :title="article.title">
    <div class="mx-auto max-w-7xl">
      <div class="grid gap-8 lg:grid-cols-[15rem_minmax(0,1fr)] xl:grid-cols-[15rem_minmax(0,1fr)_12rem]">

        <!-- Topic rail -->
        <aside class="hidden lg:block">
          <div class="sticky top-20 flex max-h-[calc(100vh-6rem)] flex-col rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
            <div class="p-3">
              <HelpSearch size="sm" :show-all="showAll" placeholder="Search help" />
            </div>
            <div class="overflow-y-auto border-t border-slate-100 px-3 pb-3 pt-2">
              <HelpRail :tree="tree" :current="article.slug" :show-all="showAll" />
            </div>
          </div>
        </aside>

        <!-- Article -->
        <div class="min-w-0 max-w-3xl">
          <div class="mb-6 lg:hidden"><HelpSearch size="sm" :show-all="showAll" placeholder="Search help" /></div>

          <nav aria-label="Breadcrumb" class="mb-4 flex items-center gap-1 text-xs text-slate-500">
            <Link :href="route('docs.index') + suffix" class="hover:text-indigo-700">Help Center</Link>
            <ChevronRightIcon class="h-3 w-3" />
            <Link v-if="group" :href="route('docs.index') + suffix + '#' + group.id" class="hover:text-indigo-700">{{ group.label }}</Link>
          </nav>

          <article class="overflow-hidden rounded-2xl bg-white shadow-sm ring-1 ring-slate-200/70">
          <header class="mx-6 border-b border-slate-100 pb-6 pt-7 sm:mx-10 sm:pt-9">
            <div class="flex items-start gap-4">
              <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-indigo-50 text-indigo-600">
                <component :is="helpIcon(article.icon)" class="h-6 w-6" />
              </span>
              <div class="min-w-0">
                <h1 class="font-heading text-2xl font-semibold tracking-tight text-indigo-900">{{ article.title }}</h1>
                <p class="mt-1 text-[15px] leading-relaxed text-slate-600">{{ article.summary }}</p>
              </div>
            </div>

            <div class="mt-4 flex flex-wrap items-center gap-x-4 gap-y-2">
              <a v-if="article.url" :href="article.url"
                class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-sm font-medium text-white hover:bg-indigo-700">
                Open {{ article.title }}
                <ArrowTopRightOnSquareIcon class="h-4 w-4" />
              </a>
              <p v-else-if="article.restricted" class="text-sm text-slate-500">This module isn't available to your account. Ask HR or MIS if you think it should be.</p>
              <ul v-if="article.audience.length" class="flex flex-wrap items-center gap-1.5 text-xs">
                <li class="text-slate-500">Used by</li>
                <li v-for="a in article.audience" :key="a" class="rounded-full bg-slate-100 px-2.5 py-1 font-medium text-slate-600">{{ a }}</li>
              </ul>
            </div>
          </header>

          <section v-if="article.overview.length" id="overview" class="mx-6 scroll-mt-20 py-7 sm:mx-10">
            <p v-for="(p, i) in article.overview" :key="i" class="mb-3 text-[15px] leading-7 text-slate-700 last:mb-0">{{ p }}</p>
          </section>

          <section v-if="article.flow.length" id="flow" class="mx-6 scroll-mt-20 border-t border-slate-100 py-7 sm:mx-10">
            <h2 class="font-heading text-lg font-semibold text-indigo-900">How it flows</h2>
            <ol class="mt-4 grid gap-2 [grid-template-columns:repeat(auto-fit,minmax(9.5rem,1fr))]">
              <li v-for="(step, i) in article.flow" :key="i" class="rounded-xl border border-slate-200 bg-slate-50/60 px-3.5 py-3">
                <span class="flex h-5 w-5 items-center justify-center rounded-full bg-indigo-600 text-[11px] font-semibold text-white">{{ i + 1 }}</span>
                <span class="mt-2 block text-sm leading-snug text-slate-700">{{ step }}</span>
              </li>
            </ol>
          </section>

          <section v-for="t in article.tasks" :id="t.id" :key="t.id" class="mx-6 scroll-mt-20 border-t border-slate-100 py-7 sm:mx-10">
            <h2 class="font-heading text-lg font-semibold text-indigo-900">{{ t.title }}</h2>
            <p v-if="t.who" class="mt-0.5 text-xs font-medium uppercase tracking-wide text-slate-400">{{ t.who }}</p>
            <ol class="mt-4 space-y-3">
              <li v-for="(s, i) in t.steps" :key="i" class="flex gap-3">
                <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700">{{ i + 1 }}</span>
                <span class="text-[15px] leading-7 text-slate-700">{{ s }}</span>
              </li>
            </ol>
            <div v-if="t.tip" class="mt-4 flex gap-2.5 rounded-lg border-l-2 border-indigo-500 bg-indigo-50/60 px-4 py-3 text-sm leading-6 text-slate-700">
              <LightBulbIcon class="mt-0.5 h-4 w-4 shrink-0 text-indigo-600" />
              <span>{{ t.tip }}</span>
            </div>
          </section>

          <section v-if="article.problems.length" id="problems" class="mx-6 scroll-mt-20 border-t border-slate-100 py-7 sm:mx-10">
            <h2 class="font-heading text-lg font-semibold text-indigo-900">Common problems</h2>
            <dl class="mt-4 space-y-5">
              <div v-for="(p, i) in article.problems" :key="i">
                <dt class="text-[15px] font-medium text-indigo-900">{{ p.q }}</dt>
                <dd class="mt-1 text-[15px] leading-7 text-slate-700">{{ p.a }}</dd>
              </div>
            </dl>
          </section>

          <section v-if="article.related.length" id="related" class="mx-6 scroll-mt-20 border-t border-slate-100 py-7 sm:mx-10">
            <h2 class="font-heading text-lg font-semibold text-indigo-900">Related guides</h2>
            <ul class="mt-4 grid gap-3 sm:grid-cols-2">
              <li v-for="r in article.related" :key="r.slug">
                <Link :href="route('docs.show', r.slug) + suffix" class="block h-full rounded-xl border border-slate-200 px-4 py-3 transition-colors hover:border-indigo-300 hover:bg-indigo-50/40">
                  <span class="block text-sm font-medium text-indigo-900">{{ r.title }}</span>
                  <span class="mt-0.5 line-clamp-2 block text-sm text-slate-500">{{ r.summary }}</span>
                </Link>
              </li>
            </ul>
          </section>

          <footer class="border-t border-slate-100 bg-slate-50/70 px-6 py-4 text-xs text-slate-500 sm:px-10">
            <span v-if="article.updated">Last reviewed {{ fmtDate(article.updated) }}. </span>
            If a screen doesn't match this guide, the screen is right —
            <Link :href="route('error-reports.my')" class="font-medium text-indigo-600 hover:text-indigo-700">tell MIS</Link>
            so the guide can be fixed.
          </footer>
          </article>
        </div>

        <!-- On this page -->
        <aside class="hidden xl:block">
          <nav v-if="toc.length > 1" aria-label="On this page" class="sticky top-20 rounded-2xl bg-white px-4 py-4 shadow-sm ring-1 ring-slate-200/70">
            <p class="mb-2 text-xs font-semibold uppercase tracking-wide text-slate-500">On this page</p>
            <ul class="space-y-0.5 border-l border-slate-200 text-sm">
              <li v-for="i in toc" :key="i.id">
                <a :href="`#${i.id}`"
                  :class="['-ml-px block border-l py-1 pl-3 leading-snug transition-colors',
                    activeId === i.id ? 'border-indigo-600 font-medium text-indigo-700' : 'border-transparent text-slate-500 hover:text-indigo-700']">
                  {{ i.label }}
                </a>
              </li>
            </ul>
          </nav>
        </aside>
      </div>
    </div>
  </AdminLayout>
</template>

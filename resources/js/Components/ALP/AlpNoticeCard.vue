<script setup>
// One ALP notice, as staff and students see it. The body is already sanitised by AlpRichText on the server.
import { computed, ref } from 'vue'
import { DocumentTextIcon, PhotoIcon, ChevronDownIcon } from '@heroicons/vue/24/outline'
import AppBadge from '@/Components/AppBadge.vue'
import GatePassDateTile from '@/Components/GatePass/GatePassDateTile.vue'
import { categoryMeta, effectivity, dateTile, whenFor, fmtDate, fileSize } from '@/Utils/alpNotice'

const props = defineProps({
  notice: { type: Object, required: true },
  unread: { type: Boolean, default: false },
  showClubs: { type: Boolean, default: true },
  preview: { type: Boolean, default: false },
})
const emit = defineEmits(['open-file', 'expand'])

const meta = computed(() => categoryMeta(props.notice.category))
const archived = computed(() => props.notice.status === 'archived')
const clubsLabel = computed(() => {
  const clubs = props.notice.clubs ?? []
  if (props.notice.audience === 'all') return 'All ALP clubs'
  if (!clubs.length) return ''
  return clubs.length > 2 ? `${clubs[0].name} +${clubs.length - 1} more` : clubs.map((c) => c.name).join(', ')
})
const hasBody = computed(() => !!String(props.notice.body ?? '').replace(/<[^>]*>/g, '').trim())
const expanded = ref(false)
const toggle = () => { expanded.value = !expanded.value; if (expanded.value) emit('expand') }
const long = computed(() => String(props.notice.body ?? '').replace(/<[^>]*>/g, '').length > 280)
const isImage = (f) => String(f.mime).startsWith('image/')
</script>

<template>
  <article :class="['relative rounded-2xl border bg-white p-4 shadow-sm sm:p-5', archived ? 'border-slate-200 opacity-80' : 'border-slate-200']">
    <span v-if="unread" class="absolute right-3 top-3 h-2 w-2 rounded-full bg-indigo-500" title="New" aria-label="New notice"></span>
    <div class="flex items-start gap-3 sm:gap-4">
      <GatePassDateTile :tile="dateTile(notice)" :when="whenFor(notice)" />
      <div class="min-w-0 flex-1">
        <div class="flex flex-wrap items-center gap-1.5">
          <AppBadge :color="meta.color">{{ meta.label }}</AppBadge>
          <AppBadge v-if="notice.memo_no" color="slate">Memo {{ notice.memo_no }}</AppBadge>
          <AppBadge v-if="archived" color="slate">Archived</AppBadge>
          <AppBadge v-if="notice.record_only && !preview" color="slate">Record only</AppBadge>
        </div>
        <h3 class="mt-1.5 break-words text-base font-semibold leading-snug text-slate-900">{{ notice.title }}</h3>
        <p v-if="effectivity(notice)" class="mt-0.5 text-sm font-medium text-slate-700">{{ effectivity(notice) }}</p>
        <p class="mt-1 text-xs text-slate-500">
          <template v-if="showClubs && clubsLabel">{{ clubsLabel }} · </template>Issued {{ fmtDate(notice.date_issued) }}<template v-if="notice.issued_by"> by {{ notice.issued_by }}</template>
        </p>
      </div>
      <div v-if="$slots.actions" class="flex shrink-0 items-center gap-1"><slot name="actions" /></div>
    </div>

    <div v-if="hasBody" class="mt-3">
      <div :class="['prose-notice text-sm leading-relaxed text-slate-700', long && !expanded ? 'max-h-24 overflow-hidden' : '']" v-html="notice.body"></div>
      <button v-if="long" type="button" class="mt-1 inline-flex items-center gap-1 text-xs font-medium text-indigo-600 hover:text-indigo-700" @click="toggle">
        {{ expanded ? 'Show less' : 'Read more' }}
        <ChevronDownIcon :class="['h-3.5 w-3.5 transition', expanded ? 'rotate-180' : '']" />
      </button>
    </div>

    <ul v-if="notice.files?.length" class="mt-3 flex flex-wrap gap-2">
      <li v-for="f in notice.files" :key="f.id ?? f.name" class="min-w-0 max-w-full">
        <a v-if="f.url" :href="f.url" target="_blank" rel="noopener" class="inline-flex max-w-full items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-xs text-slate-700 transition hover:border-indigo-300 hover:bg-indigo-50/50" @click="$emit('open-file', f)">
          <component :is="isImage(f) ? PhotoIcon : DocumentTextIcon" class="h-4 w-4 shrink-0 text-indigo-500" />
          <span class="truncate font-medium">{{ f.name }}</span>
          <span class="shrink-0 text-slate-400">{{ fileSize(f.size) }}</span>
        </a>
        <span v-else class="inline-flex max-w-full items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-xs text-slate-700">
          <component :is="isImage(f) ? PhotoIcon : DocumentTextIcon" class="h-4 w-4 shrink-0 text-indigo-500" />
          <span class="truncate font-medium">{{ f.name }}</span>
          <span class="shrink-0 text-slate-400">{{ fileSize(f.size) }}</span>
        </span>
      </li>
    </ul>

    <p v-if="archived && notice.archive_reason" class="mt-3 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-500">
      <span class="font-semibold uppercase tracking-wide text-slate-400">Archived</span> · {{ notice.archive_reason }}
    </p>
  </article>
</template>

<style scoped>
.prose-notice :deep(p) { margin: 0 0 0.5rem; }
.prose-notice :deep(ul) { list-style: disc; padding-left: 1.25rem; margin: 0 0 0.5rem; }
.prose-notice :deep(ol) { list-style: decimal; padding-left: 1.25rem; margin: 0 0 0.5rem; }
</style>

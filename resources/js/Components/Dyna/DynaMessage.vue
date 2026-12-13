<script setup>
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'
import { ArrowPathIcon, ClipboardDocumentIcon, HandThumbDownIcon, HandThumbUpIcon, PencilSquareIcon, ArrowTopRightOnSquareIcon, CheckIcon } from '@heroicons/vue/24/outline'
import { renderMarkdown } from './markdown'
import DynaToolSteps from './DynaToolSteps.vue'
import DynaActionCard from './DynaActionCard.vue'
import DynaBlocks from './DynaBlocks.vue'

const props = defineProps({
  message: { type: Object, required: true },
  isLast: { type: Boolean, default: false },
  canRegenerate: { type: Boolean, default: false },
})
const emit = defineEmits(['regenerate', 'edit', 'rate', 'confirm', 'cancel', 'ask'])

const html = computed(() => renderMarkdown(props.message.content))
const copied = ref(false)
const editing = ref(false)
const draft = ref('')

const copy = async () => {
  try {
    await navigator.clipboard.writeText(props.message.content)
    copied.value = true
    setTimeout(() => { copied.value = false }, 1500)
  } catch { /* clipboard blocked: nothing to do */ }
}

const startEdit = () => { draft.value = props.message.content; editing.value = true }
const submitEdit = () => { if (draft.value.trim()) { editing.value = false; emit('edit', draft.value.trim()) } }

// Links to Atlas pages navigate inside the app instead of reloading it.
const onLinkClick = (e) => {
  const a = e.target.closest?.('a')
  if (!a || !a.href) return
  const url = new URL(a.href, window.location.origin)
  if (url.origin === window.location.origin) {
    e.preventDefault()
    router.visit(url.pathname + url.search + url.hash)
  } else {
    a.target = '_blank'
  }
}
const visit = (url) => router.visit(url)
const iconBtn = 'inline-flex h-9 w-9 items-center justify-center rounded-md text-slate-400 sm:h-7 sm:w-7 hover:bg-slate-100 hover:text-slate-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500'
</script>

<template>
  <div v-if="message.role === 'user'" class="group flex flex-col items-end">
    <div v-if="editing" class="w-full max-w-[85%]">
      <textarea v-model="draft" rows="3" class="w-full resize-none rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" aria-label="Edit your message" @keydown.enter.exact.prevent="submitEdit" @keydown.esc="editing = false" />
      <div class="mt-1.5 flex justify-end gap-2">
        <button type="button" class="rounded-lg px-3 py-1 text-xs font-medium text-slate-600 hover:bg-slate-100" @click="editing = false">Cancel</button>
        <button type="button" class="rounded-lg bg-indigo-600 px-3 py-1 text-xs font-medium text-white hover:bg-indigo-700" @click="submitEdit">Send</button>
      </div>
    </div>
    <template v-else>
      <div class="max-w-[85%] whitespace-pre-wrap break-words rounded-2xl rounded-br-md bg-indigo-600 px-4 py-2.5 text-sm text-white">{{ message.content }}</div>
      <button v-if="canRegenerate" type="button" :class="[iconBtn, 'mt-1 sm:opacity-0 sm:group-hover:opacity-100 focus:opacity-100']" aria-label="Edit and resend" @click="startEdit"><PencilSquareIcon class="h-4 w-4" /></button>
    </template>
  </div>

  <div v-else class="group">
    <DynaToolSteps :steps="message.steps" />

    <div v-if="message.content" :class="['dyna-prose text-sm text-slate-800', message.error ? 'text-red-600' : '']" @click="onLinkClick" v-html="html" />
    <div v-else-if="message.streaming && !message.steps.length" class="flex items-center gap-1 py-2" aria-label="Dyna is thinking">
      <span v-for="i in 3" :key="i" class="h-1.5 w-1.5 animate-bounce rounded-full bg-slate-300 motion-reduce:animate-none" :style="{ animationDelay: `${i * 120}ms` }" />
    </div>
    <p v-if="message.stopped" class="mt-1 text-xs text-slate-400">Stopped</p>

    <DynaBlocks :blocks="message.blocks || []" @ask="(q) => emit('ask', q)" />

    <div v-if="message.links?.length" class="mt-2 flex flex-wrap gap-2">
      <button v-for="l in message.links" :key="l.url" type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-sm font-medium text-indigo-700 hover:bg-indigo-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="visit(l.url)">
        Open {{ l.label }} <ArrowTopRightOnSquareIcon class="h-4 w-4" aria-hidden="true" />
      </button>
    </div>

    <DynaActionCard v-if="message.action" :action="message.action" @confirm="emit('confirm')" @cancel="emit('cancel')" />

    <div v-if="!message.streaming && message.content && !message.error" class="mt-1.5 flex items-center gap-0.5">
      <button type="button" :class="iconBtn" :aria-label="copied ? 'Copied' : 'Copy answer'" @click="copy"><CheckIcon v-if="copied" class="h-4 w-4 text-emerald-600" /><ClipboardDocumentIcon v-else class="h-4 w-4" /></button>
      <button v-if="canRegenerate" type="button" :class="iconBtn" aria-label="Regenerate answer" @click="emit('regenerate')"><ArrowPathIcon class="h-4 w-4" /></button>
      <template v-if="message.id">
        <button type="button" :class="[iconBtn, message.feedback === 'up' ? 'text-indigo-600' : '']" aria-label="Good answer" :aria-pressed="message.feedback === 'up'" @click="emit('rate', 'up')"><HandThumbUpIcon class="h-4 w-4" /></button>
        <button type="button" :class="[iconBtn, message.feedback === 'down' ? 'text-indigo-600' : '']" aria-label="Poor answer" :aria-pressed="message.feedback === 'down'" @click="emit('rate', 'down')"><HandThumbDownIcon class="h-4 w-4" /></button>
      </template>
    </div>
  </div>
</template>

<style scoped>
.dyna-prose :deep(p) { margin: 0 0 0.6rem; line-height: 1.6; }
.dyna-prose :deep(p:last-child) { margin-bottom: 0; }
.dyna-prose :deep(ul), .dyna-prose :deep(ol) { margin: 0 0 0.6rem; padding-left: 1.25rem; }
.dyna-prose :deep(ul) { list-style: disc; }
.dyna-prose :deep(ol) { list-style: decimal; }
.dyna-prose :deep(li) { margin: 0.15rem 0; line-height: 1.55; }
.dyna-prose :deep(a) { color: #4f46e5; text-decoration: underline; text-underline-offset: 2px; }
.dyna-prose :deep(strong) { font-weight: 600; color: #0f172a; }
.dyna-prose :deep(code) { background: #f1f5f9; border-radius: 4px; padding: 0.1rem 0.3rem; font-size: 0.85em; }
.dyna-prose :deep(pre) { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 0.6rem 0.8rem; overflow-x: auto; margin: 0 0 0.6rem; }
.dyna-prose :deep(h1), .dyna-prose :deep(h2), .dyna-prose :deep(h3) { font-weight: 600; color: #0f172a; margin: 0.8rem 0 0.35rem; font-size: 0.95rem; }
.dyna-prose :deep(.dyna-table) { overflow-x: auto; margin: 0 0 0.6rem; border: 1px solid #e2e8f0; border-radius: 8px; }
.dyna-prose :deep(table) { border-collapse: collapse; width: 100%; font-size: 0.8125rem; }
.dyna-prose :deep(th) { background: #f8fafc; text-align: left; font-weight: 600; color: #475569; padding: 0.4rem 0.7rem; border-bottom: 1px solid #e2e8f0; white-space: nowrap; }
.dyna-prose :deep(td) { padding: 0.4rem 0.7rem; border-bottom: 1px solid #f1f5f9; }
.dyna-prose :deep(tr:last-child td) { border-bottom: 0; }
</style>

<style>
/* Dark theme */
@media screen {
  :root.dark .dyna-prose a { color: #84C8FB; }
  :root.dark .dyna-prose :is(strong, h1, h2, h3) { color: #EEF3FA; }
  :root.dark .dyna-prose code { background: #1C2740; }
  :root.dark .dyna-prose pre { background: #0D1526; border-color: #27344F; }
  :root.dark .dyna-prose .dyna-table { border-color: #27344F; }
  :root.dark .dyna-prose th { background: #162036; color: #AEBBD1; border-bottom-color: #27344F; }
  :root.dark .dyna-prose td { border-bottom-color: #202C46; }
}
</style>

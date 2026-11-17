<script setup>
/* Shows one-time recovery codes with copy / download / print, and requires the person to confirm they saved them. */
import { ref, computed } from 'vue'
import { ClipboardDocumentIcon, ArrowDownTrayIcon, PrinterIcon, CheckIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  codes: { type: Array, required: true },
  acknowledgeLabel: { type: String, default: "I've saved these codes somewhere safe" },
})
const emit = defineEmits(['acknowledged'])

const saved = ref(false)
const copied = ref(false)
const text = computed(() => props.codes.join('\n'))

async function copy() {
  try {
    await navigator.clipboard.writeText(text.value)
    copied.value = true
    setTimeout(() => { copied.value = false }, 2000)
  } catch { /* clipboard blocked: the codes are still on screen */ }
}

function download() {
  const body = `Atlas recovery codes\nEach code works once. Keep them somewhere only you can reach.\n\n${text.value}\n`
  const url = URL.createObjectURL(new Blob([body], { type: 'text/plain' }))
  const a = document.createElement('a')
  a.href = url
  a.download = 'atlas-recovery-codes.txt'
  a.click()
  URL.revokeObjectURL(url)
}

function printCodes() {
  const w = window.open('', '_blank', 'width=420,height=560')
  if (!w) return
  w.document.write(`<title>Atlas recovery codes</title><body style="font:15px/1.9 ui-monospace,Menlo,monospace;padding:28px"><h3 style="font:600 16px system-ui">Atlas recovery codes</h3><p style="font:13px system-ui;color:#475569">Each code works once.</p>${props.codes.map((c) => `<div>${c}</div>`).join('')}</body>`)
  w.document.close()
  w.print()
}

function toggle() {
  saved.value = !saved.value
  emit('acknowledged', saved.value)
}
</script>

<template>
  <div>
    <ul class="grid grid-cols-2 gap-x-6 gap-y-2.5 rounded-xl border border-slate-200 bg-slate-50 px-5 py-4" aria-label="Recovery codes">
      <li v-for="c in codes" :key="c" class="font-mono text-[15px] tracking-wide text-slate-800 tabular-nums">{{ c }}</li>
    </ul>

    <div class="mt-3 flex flex-wrap gap-2">
      <button type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="copy">
        <component :is="copied ? CheckIcon : ClipboardDocumentIcon" class="h-4 w-4" />{{ copied ? 'Copied' : 'Copy' }}
      </button>
      <button type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="download">
        <ArrowDownTrayIcon class="h-4 w-4" />Download
      </button>
      <button type="button" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 hover:bg-slate-50" @click="printCodes">
        <PrinterIcon class="h-4 w-4" />Print
      </button>
    </div>

    <label class="mt-4 flex cursor-pointer items-start gap-2.5 text-sm text-slate-700">
      <input type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" :checked="saved" @change="toggle" />
      <span>{{ acknowledgeLabel }}</span>
    </label>
  </div>
</template>

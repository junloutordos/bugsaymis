<script setup>
import { nextTick, onMounted, ref, watch } from 'vue'
import { ArrowUpIcon, StopIcon } from '@heroicons/vue/24/solid'
import { MicrophoneIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  sending: { type: Boolean, default: false },
  contextLabel: { type: String, default: '' },
  autofocus: { type: Boolean, default: false },
  voiceEnabled: { type: Boolean, default: false },
})
const emit = defineEmits(['send', 'stop', 'voice'])

const text = ref('')
const el = ref(null)
const showContext = ref(true)

const fit = () => {
  if (!el.value) return
  el.value.style.height = 'auto'
  el.value.style.height = `${Math.min(el.value.scrollHeight, 180)}px`
}
watch(text, () => nextTick(fit))

const submit = () => {
  if (props.sending || !text.value.trim()) return
  emit('send', text.value)
  text.value = ''
  nextTick(fit)
}
const onKey = (e) => {
  if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
    e.preventDefault()
    submit()
  }
}
const focus = () => el.value?.focus()
defineExpose({ focus, setText: (t) => { text.value = t; nextTick(() => { fit(); focus() }) } })
onMounted(() => { if (props.autofocus) focus() })
</script>

<template>
  <form class="rounded-2xl border border-slate-200 bg-white p-2 shadow-sm focus-within:border-indigo-300 focus-within:ring-2 focus-within:ring-indigo-100" @submit.prevent="submit">
    <div v-if="contextLabel && showContext" class="mb-1.5 flex">
      <span class="inline-flex max-w-full items-center gap-1 rounded-full bg-slate-100 py-0.5 pl-2.5 pr-1 text-xs text-slate-600">
        <span class="truncate">Viewing: {{ contextLabel }}</span>
        <button type="button" class="flex h-4 w-4 items-center justify-center rounded-full text-slate-400 hover:bg-slate-200 hover:text-slate-600" aria-label="Don't share this page with Dyna" @click="showContext = false">&times;</button>
      </span>
    </div>
    <div class="flex items-end gap-2">
      <textarea
        ref="el" v-model="text" rows="1" maxlength="4000" placeholder="Ask Dyna about Atlas…" aria-label="Message Dyna" enterkeyhint="send" autocapitalize="sentences"
        class="max-h-44 min-h-[2.25rem] w-full resize-none border-0 bg-transparent px-2 py-1.5 text-base text-slate-900 sm:text-sm shadow-none placeholder:text-slate-400 focus:border-0 focus:outline-none focus:ring-0"
        @keydown="onKey"
      />
      <button
        v-if="voiceEnabled && !sending && !text.trim()" type="button" aria-label="Talk to Dyna"
        class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full sm:h-8 sm:w-8 text-slate-500 hover:bg-slate-100 hover:text-indigo-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
        @click="emit('voice')"
      ><MicrophoneIcon class="h-5 w-5" /></button>
      <button
        v-else-if="sending" type="button" aria-label="Stop"
        class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-slate-900 sm:h-8 sm:w-8 text-white hover:bg-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2"
        @click="emit('stop')"
      ><StopIcon class="h-4 w-4" /></button>
      <button
        v-else type="submit" :disabled="!text.trim()" aria-label="Send"
        class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full sm:h-8 sm:w-8 bg-indigo-600 text-white hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-2 disabled:bg-slate-200 disabled:text-slate-400"
      ><ArrowUpIcon class="h-4 w-4" /></button>
    </div>
  </form>
</template>

<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { usePage } from '@inertiajs/vue3'
import DynaIcon from './DynaIcon.vue'
import { useDynaChat } from '@/Composables/useDynaChat'
import DynaMessage from './DynaMessage.vue'
import DynaComposer from './DynaComposer.vue'
import DynaVoiceOverlay from './DynaVoiceOverlay.vue'
import DynaBriefingCard from './DynaBriefingCard.vue'
import { useDynaVoice } from '@/Composables/useDynaVoice'

const props = defineProps({
  compact: { type: Boolean, default: false },
  suggested: { type: Array, default: null },
  autofocus: { type: Boolean, default: false },
})

const page = usePage()
const chat = useDynaChat()
const { messages, sending, error } = chat
const voice = useDynaVoice()
const voiceEnabled = computed(() => !!page.props.dyna?.voice_enabled)
const startVoice = () => { voice.open.value = true; voice.start() }

const scroller = ref(null)
const composer = ref(null)
const stick = ref(true)

const suggestions = computed(() => (props.suggested ?? page.props.dyna?.suggested ?? []).slice(0, 4))
const contextLabel = computed(() => document.title.replace(/\s*[-|–].*$/, ''))
// Screen readers hear one short line when an answer starts and the full answer once, not every streamed word.
const announce = computed(() => {
  const last = messages.value[messages.value.length - 1]
  if (!last || last.role !== 'assistant') return ''
  return last.streaming ? 'Dyna is writing an answer.' : last.content.replace(/[*_`#>|]/g, '') // no markdown symbols read aloud
})
const lastAssistantIndex = computed(() => { for (let i = messages.value.length - 1; i >= 0; i--) if (messages.value[i].role === 'assistant') return i; return -1 })

const onScroll = () => {
  const el = scroller.value
  if (el) stick.value = el.scrollHeight - el.scrollTop - el.clientHeight < 80
}
const toBottom = () => nextTick(() => { if (stick.value && scroller.value) scroller.value.scrollTop = scroller.value.scrollHeight })
watch(() => [messages.value.length, messages.value[messages.value.length - 1]?.content, messages.value[messages.value.length - 1]?.steps?.length], toBottom, { flush: 'post' })

const send = (t) => { stick.value = true; chat.send(t) }
onMounted(() => { toBottom(); chat.refreshHistory(); chat.loadBriefing().then(() => chat.markBriefingSeen()) })
defineExpose({ focus: () => composer.value?.focus() })
</script>

<template>
  <div class="relative flex min-h-0 flex-1 flex-col">
    <DynaVoiceOverlay v-if="voice.open.value" @close="voice.open.value = false" />
    <div class="sr-only" role="status" aria-live="polite">{{ announce }}</div>
    <div ref="scroller" class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-3 py-4 sm:px-4" role="log" @scroll="onScroll">
      <div v-if="!messages.length" class="mx-auto flex h-full max-w-md flex-col items-center justify-center text-center">
        <DynaIcon variant="chip" class="mb-3 h-12 w-12" />
        <DynaBriefingCard class="mb-6" />
        <h2 class="font-heading text-lg font-semibold text-slate-900">How can I help?</h2>
        <p class="mt-1 text-sm text-slate-500">Ask me how something works in Atlas, to look something up, or to do a task for you.</p>
        <ul v-if="suggestions.length" class="mt-5 w-full space-y-2">
          <li v-for="s in suggestions" :key="s">
            <button type="button" class="w-full rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-left text-sm text-slate-700 hover:border-indigo-200 hover:bg-indigo-50/50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="send(s)">{{ s }}</button>
          </li>
        </ul>
      </div>

      <div v-else class="mx-auto max-w-3xl space-y-5">
        <DynaMessage
          v-for="(m, i) in messages" :key="m.key ?? i" :message="m" :is-last="i === messages.length - 1"
          :can-regenerate="!sending && (m.role === 'user' ? i === messages.length - 2 : i === lastAssistantIndex)"
          @regenerate="chat.regenerate()" @edit="(t) => chat.editAndResend(i, t)" @rate="(r) => chat.rate(m, r)" @ask="send"
          @confirm="chat.confirmAction(m, 'tap')" @cancel="chat.cancelAction(m)"
        />
      </div>
    </div>

    <div class="px-3 pt-2 pb-[max(1rem,env(safe-area-inset-bottom))] sm:px-4">
      <div class="mx-auto max-w-3xl">
        <DynaComposer ref="composer" :sending="sending" :context-label="compact ? contextLabel : ''" :autofocus="autofocus" :voice-enabled="voiceEnabled" @send="send" @voice="startVoice" @stop="chat.stop()" />
        <p class="mt-1.5 px-1 text-center text-[11px] text-slate-400">Dyna can make mistakes. Check important details.</p>
      </div>
    </div>
  </div>
</template>

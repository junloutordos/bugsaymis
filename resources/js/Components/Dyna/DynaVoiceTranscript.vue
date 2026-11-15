<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'

/*
 * What is being said, on screen. Your words sit above in a quiet line; Dyna's reply appears word by word at the pace
 * of a calm voice, the sentence being spoken at full strength and earlier sentences dimmed. Nova's captions arrive
 * ahead of the audio, so the reveal is paced here rather than dropped in all at once.
 */
const props = defineProps({
  turns: { type: Array, default: () => [] },
  speaking: { type: Boolean, default: false },
})

const user = computed(() => props.turns.find((t) => t.role === 'user')?.text || '')
const reply = computed(() => [...props.turns].reverse().find((t) => t.role !== 'user'))
const words = computed(() => (reply.value?.text || '').split(/\s+/).filter(Boolean))

const reduceMotion = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
const revealed = ref(0)
const box = ref(null)
let lastId = null
let timer = null
let carry = 0

// Sentence number of each word, so the current sentence can stay bright while earlier ones dim.
const sentenceOf = computed(() => {
  let n = 0
  return words.value.map((w) => { const cur = n; if (/[.!?]["')\]]?$/.test(w)) n++; return cur })
})
const currentSentence = computed(() => sentenceOf.value[Math.max(0, revealed.value - 1)] ?? 0)

const tick = () => {
  const backlog = words.value.length - revealed.value
  if (backlog <= 0) return
  // About three words a second, faster when a long reply has queued up so the text never lags far behind the voice.
  carry += (3.2 + backlog * 0.12) * 0.1
  const step = Math.floor(carry)
  if (step > 0) { revealed.value = Math.min(words.value.length, revealed.value + step); carry -= step }
}

watch(() => reply.value?.id, (id) => {
  if (id !== lastId) { lastId = id; revealed.value = 0; carry = 0 }
})
watch(words, (w) => {
  if (reduceMotion) { revealed.value = w.length; return }
  if (!timer) timer = setInterval(tick, 100)
}, { immediate: true })
watch(revealed, async () => { await nextTick(); box.value?.scrollTo({ top: box.value.scrollHeight, behavior: reduceMotion ? 'auto' : 'smooth' }) })
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div class="flex w-full max-w-md flex-col items-center gap-3 px-2" aria-live="polite">
    <p v-if="user" class="max-w-full text-center text-sm text-slate-400 line-clamp-2">“{{ user }}”</p>
    <div
      v-if="words.length"
      ref="box"
      class="transcript-box max-h-44 w-full overflow-y-auto rounded-2xl border border-slate-200/70 bg-white/80 px-5 py-4 text-center shadow-[0_10px_40px_-18px_rgba(15,23,42,0.35)] backdrop-blur"
    >
      <p class="text-[17px] font-medium leading-relaxed tracking-[-0.005em] text-slate-900">
        <span
          v-for="(w, i) in words"
          :key="i"
          class="word"
          :style="{ opacity: i < revealed ? (sentenceOf[i] === currentSentence ? 1 : 0.42) : 0, transform: i < revealed ? 'none' : 'translateY(4px)' }"
        >{{ w }}</span>
      </p>
    </div>
  </div>
</template>

<style scoped>
.word { display: inline-block; margin-right: 0.27em; transition: opacity 420ms ease, transform 420ms ease; }
.transcript-box { -webkit-mask-image: linear-gradient(to bottom, transparent 0, #000 14px); mask-image: linear-gradient(to bottom, transparent 0, #000 14px); }
@media (prefers-reduced-motion: reduce) { .word { transition: none; } }
</style>

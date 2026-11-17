<script setup>
/*
 * Six-box one-time-code entry. Digits only; typing advances, backspace steps back,
 * pasting (or an OS "one-time code" autofill) fills every box. Emits `complete` once
 * all boxes are filled. The accent colour follows --mfa-accent (indigo in the app,
 * Atlas blue on the sign-in shell).
 */
import { ref, watch, nextTick, onMounted } from 'vue'

const props = defineProps({
  modelValue: { type: String, default: '' },
  length: { type: Number, default: 6 },
  error: { type: String, default: '' },
  disabled: { type: Boolean, default: false },
  autofocus: { type: Boolean, default: true },
})
const emit = defineEmits(['update:modelValue', 'complete'])

const boxes = ref([])
const shake = ref(false)

const digitAt = (i) => props.modelValue[i] ?? ''

function setValue(next) {
  const clean = next.replace(/\D/g, '').slice(0, props.length)
  emit('update:modelValue', clean)
  if (clean.length === props.length) emit('complete', clean)
}

function focusBox(i) {
  const el = boxes.value[Math.max(0, Math.min(props.length - 1, i))]
  el?.focus()
  el?.select()
}

function onInput(i, event) {
  const typed = (event.target.value || '').replace(/\D/g, '')
  event.target.value = digitAt(i)
  if (!typed) return
  const chars = props.modelValue.padEnd(props.length, ' ').split('')
  // A multi-character input (autofill, IME) spreads across the following boxes.
  typed.split('').forEach((d, k) => { if (i + k < props.length) chars[i + k] = d })
  setValue(chars.join('').replace(/ /g, ''))
  nextTick(() => focusBox(Math.min(i + typed.length, props.length - 1)))
}

function onKeydown(i, event) {
  if (event.key === 'Backspace') {
    event.preventDefault()
    if (digitAt(i)) {
      setValue(props.modelValue.slice(0, i) + props.modelValue.slice(i + 1))
    } else if (i > 0) {
      setValue(props.modelValue.slice(0, i - 1) + props.modelValue.slice(i))
      focusBox(i - 1)
    }
  } else if (event.key === 'ArrowLeft') {
    event.preventDefault(); focusBox(i - 1)
  } else if (event.key === 'ArrowRight') {
    event.preventDefault(); focusBox(i + 1)
  }
}

function onPaste(event) {
  const text = (event.clipboardData?.getData('text') || '').replace(/\D/g, '')
  if (!text) return
  event.preventDefault()
  setValue(text)
  nextTick(() => focusBox(Math.min(text.length, props.length - 1)))
}

watch(() => props.error, (msg) => {
  if (!msg) return
  let reduce = false
  try { reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches } catch { /* ignore */ }
  if (reduce) return
  shake.value = true
  setTimeout(() => { shake.value = false }, 420)
})

watch(() => props.modelValue, (v) => { if (v === '') nextTick(() => focusBox(0)) })

onMounted(() => { if (props.autofocus) focusBox(0) })
defineExpose({ focus: () => focusBox(0) })
</script>

<template>
  <div>
    <div
      role="group"
      :aria-label="`${length}-digit verification code`"
      :class="['flex justify-between gap-2 sm:gap-2.5', shake && 'mfa-shake']"
    >
      <input
        v-for="i in length"
        :key="i"
        :ref="(el) => (boxes[i - 1] = el)"
        :value="digitAt(i - 1)"
        :disabled="disabled"
        :aria-label="`Digit ${i} of ${length}`"
        :aria-invalid="!!error"
        :autocomplete="i === 1 ? 'one-time-code' : 'off'"
        type="text"
        inputmode="numeric"
        pattern="[0-9]*"
        maxlength="6"
        :class="[
          'mfa-box h-14 w-full min-w-0 rounded-xl border bg-white text-center text-xl font-semibold tabular-nums text-slate-900 shadow-sm transition-colors',
          'focus:outline-none focus:ring-2 disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-slate-400 motion-reduce:transition-none',
          error ? 'border-red-400 focus:ring-red-400/40' : digitAt(i - 1) ? 'border-slate-300' : 'border-slate-200',
        ]"
        @input="onInput(i - 1, $event)"
        @keydown="onKeydown(i - 1, $event)"
        @paste="onPaste"
        @focus="$event.target.select()"
      />
    </div>
    <p v-if="error" class="mt-3 text-sm leading-snug text-red-600" role="alert">{{ error }}</p>
  </div>
</template>

<style scoped>
.mfa-box:focus { border-color: var(--mfa-accent, #4f46e5); --tw-ring-color: color-mix(in srgb, var(--mfa-accent, #4f46e5) 35%, transparent); }
.mfa-shake { animation: mfa-shake .4s cubic-bezier(.36, .07, .19, .97) both; }
@keyframes mfa-shake {
  10%, 90% { transform: translateX(-1px); }
  20%, 80% { transform: translateX(2px); }
  30%, 50%, 70% { transform: translateX(-4px); }
  40%, 60% { transform: translateX(4px); }
}
@media (prefers-reduced-motion: reduce) { .mfa-shake { animation: none; } }
</style>

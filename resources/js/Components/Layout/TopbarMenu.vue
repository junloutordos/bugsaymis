<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'

defineProps({
  align: { type: String, default: 'right' },
  widthClass: { type: String, default: 'w-64' },
})

const open = ref(false)
const root = ref(null)
const panel = ref(null)

const close = (returnFocus = false) => {
  open.value = false
  if (returnFocus) root.value?.querySelector('[data-menu-trigger]')?.focus()
}

const toggle = async () => {
  open.value = !open.value
  if (open.value) {
    await nextTick()
    panel.value?.querySelector('a, button')?.focus()
  }
}

const onDocumentClick = (e) => {
  if (open.value && root.value && !root.value.contains(e.target)) close()
}
const onKeydown = (e) => {
  if (!open.value) return
  if (e.key === 'Escape') {
    e.stopPropagation()
    close(true)
    return
  }
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    const items = [...panel.value.querySelectorAll('a, button')]
    if (!items.length) return
    e.preventDefault()
    const i = items.indexOf(document.activeElement)
    const next = e.key === 'ArrowDown' ? (i + 1) % items.length : (i - 1 + items.length) % items.length
    items[next].focus()
  }
}

onMounted(() => document.addEventListener('mousedown', onDocumentClick))
onBeforeUnmount(() => document.removeEventListener('mousedown', onDocumentClick))
</script>

<template>
  <div ref="root" class="relative" @keydown="onKeydown">
    <slot name="trigger" :open="open" :toggle="toggle" />

    <Transition
      enter-active-class="transition duration-100 ease-out"
      enter-from-class="opacity-0 scale-95"
      enter-to-class="opacity-100 scale-100"
      leave-active-class="transition duration-75 ease-in"
      leave-from-class="opacity-100 scale-100"
      leave-to-class="opacity-0 scale-95"
    >
      <div
        v-if="open"
        ref="panel"
        class="absolute top-full z-30 mt-2 rounded-xl bg-white py-1.5 shadow-lg ring-1 ring-slate-200 motion-reduce:transition-none"
        :class="[widthClass, align === 'right' ? 'right-0 origin-top-right' : 'left-0 origin-top-left']"
      >
        <slot :close="close" />
      </div>
    </Transition>
  </div>
</template>

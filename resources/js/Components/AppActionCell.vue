<script setup>
/**
 * AppActionCell — the standard actions cell for table rows and cards.
 *
 *   <td class="px-4 py-3">
 *     <AppActionCell>
 *       <AppIconButton intent="view" :href="route('x.show', r.id)" />
 *       <AppIconButton intent="edit" @click="edit(r)" />
 *       <AppIconButton v-if="r.can_delete" intent="delete" @click="del(r)" />
 *     </AppActionCell>
 *   </td>
 *
 * Right-aligned, never wraps. Shows up to `max` (default 4) actions; extras fold into a "⋯" menu.
 */
import { Comment, Fragment, h, ref, useSlots, cloneVNode, Teleport, nextTick, onBeforeUnmount } from 'vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({
  max:   { type: Number, default: 4 },
  align: { type: String, default: 'end' }, // end | start
})

const slots = useSlots()
const open = ref(false)
const anchor = ref(null)
const pos = ref({ top: 0, left: 0 })

const flatten = (nodes) => nodes.flatMap((n) => {
  if (n.type === Fragment) return flatten(n.children ?? [])
  if (n.type === Comment) return []
  if (typeof n.children === 'string' && n.type === Symbol.for('v-txt')) return []
  return [n]
})

const close = () => { open.value = false }
const toggle = async () => {
  open.value = !open.value
  if (!open.value) return
  await nextTick()
  const r = anchor.value?.getBoundingClientRect?.() ?? anchor.value?.$el?.getBoundingClientRect?.()
  if (!r) return
  const w = 190
  pos.value = {
    top: Math.min(r.bottom + 6, window.innerHeight - 20),
    left: Math.max(8, Math.min(r.right - w, window.innerWidth - w - 8)),
  }
}
const onKey = (e) => { if (e.key === 'Escape') close() }
if (typeof document !== 'undefined') document.addEventListener('keydown', onKey)
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))

defineExpose({})

const Cell = () => {
  const items = flatten(slots.default?.() ?? [])
  const over = items.length > props.max
  const shown = over ? items.slice(0, props.max - 1) : items
  const extra = over ? items.slice(props.max - 1) : []
  const wrapCls = ['aac flex items-center gap-0.5 whitespace-nowrap', props.align === 'start' ? 'justify-start' : 'justify-end']

  const kids = [...shown]
  if (extra.length) {
    kids.push(h(AppIconButton, { ref: (el) => { anchor.value = el }, intent: 'more', label: 'More actions', onClick: toggle }))
    if (open.value) {
      kids.push(h(Teleport, { to: 'body' }, [
        h('div', { class: 'fixed inset-0 z-[60]', onClick: close }),
        h('div', {
          class: 'aac-menu fixed z-[61] w-[190px] overflow-hidden rounded-xl bg-white py-1 shadow-lg ring-1 ring-slate-200',
          style: { top: `${pos.value.top}px`, left: `${pos.value.left}px` },
          onClick: close,
        }, extra.map((vn) => (vn.type === AppIconButton ? cloneVNode(vn, { menu: true }) : vn))),
      ]))
    }
  }
  return h('div', { class: wrapCls }, kids)
}
</script>

<template>
  <Cell />
</template>

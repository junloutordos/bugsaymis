<script setup>
/**
 * MobileCard — the standard phone row for data lists (use inside AppTable's #mobileCard slot).
 *
 *   <template #mobileCard>
 *     <MobileCard v-for="r in rows" :key="r.id" :title="r.name" :subtitle="r.office"
 *       :meta="[{ label: 'Filed', value: fmt(r.date) }, { label: 'Days', value: r.days }]"
 *       @click="open(r)">
 *       <template #badge><AppBadge ... /></template>
 *       <template #actions><button>…</button></template>
 *     </MobileCard>
 *   </template>
 *
 * Slots: badge (top-right status), default (free content under the title),
 *        meta (replaces the meta grid), actions (bottom action row)
 * Props: title, subtitle, meta [{label,value}], clickable (auto when a click listener is attached)
 */
import { useAttrs } from 'vue'

defineProps({
  title:    { type: String, default: '' },
  subtitle: { type: String, default: '' },
  meta:     { type: Array,  default: () => [] }, // [{ label, value }]
})
defineEmits(['click'])
const attrs = useAttrs()
const clickable = !!attrs.onClick
</script>

<template>
  <div
    :class="['px-4 py-3.5', clickable ? 'cursor-pointer active:bg-slate-50' : '']"
    :role="clickable ? 'button' : undefined"
    :tabindex="clickable ? 0 : undefined"
    @click="$emit('click', $event)"
    @keydown.enter="clickable && $emit('click', $event)"
  >
    <div class="flex items-start justify-between gap-3">
      <div class="min-w-0">
        <p v-if="title" class="truncate text-sm font-semibold leading-snug text-slate-900">{{ title }}</p>
        <p v-if="subtitle" class="mt-0.5 truncate text-xs text-slate-500">{{ subtitle }}</p>
      </div>
      <div v-if="$slots.badge" class="shrink-0"><slot name="badge" /></div>
    </div>

    <div v-if="$slots.default" class="mt-2 text-sm text-slate-600"><slot /></div>

    <slot name="meta">
      <dl v-if="meta.length" class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2.5">
        <div v-for="m in meta" :key="m.label" class="min-w-0">
          <dt class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ m.label }}</dt>
          <dd class="mt-0.5 break-words text-sm text-slate-700">{{ m.value ?? '—' }}</dd>
        </div>
      </dl>
    </slot>

    <div v-if="$slots.actions" class="mobile-card-actions mt-3 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3" @click.stop>
      <slot name="actions" />
    </div>
  </div>
</template>

<script setup>
/**
 * PageContainer — standard page body wrapper for use inside AdminLayout.
 *
 * AdminLayout already supplies outer padding and a 1600px max width, so pages must NOT
 * add their own p-* / py-* wrapper. Use this when a page should be narrower (forms,
 * detail views) or simply wants the canonical vertical rhythm between sections.
 *
 *   <PageContainer width="narrow"> ...sections... </PageContainer>
 *
 * width: full (default, fills AdminLayout) | wide (7xl) | default (5xl) | narrow (3xl)
 */
defineProps({
  width: { type: String, default: 'full' },
})

const widthMap = {
  full:    '',
  wide:    'mx-auto max-w-7xl',
  default: 'mx-auto max-w-5xl',
  narrow:  'mx-auto max-w-3xl',
}
</script>

<template>
  <div :class="['w-full space-y-6', widthMap[width] ?? '']">
    <slot />
  </div>
</template>

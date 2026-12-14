<script setup>
// Renders server-sanitised policy HTML (raw HTML in the source is escaped, unsafe links removed).
defineProps({ html: { type: String, required: true } })
</script>

<template>
  <div class="policy-prose" v-html="html" />
</template>

<style scoped>
.policy-prose { color: #334155; font-size: 0.875rem; line-height: 1.7; overflow-wrap: anywhere; }
.policy-prose :deep(h2) { margin: 1.75rem 0 0.5rem; font-size: 0.95rem; font-weight: 600; color: #0f172a; }
.policy-prose :deep(h3) { margin: 1.25rem 0 0.35rem; font-size: 0.875rem; font-weight: 600; color: #1e293b; }
.policy-prose :deep(> :first-child) { margin-top: 0; }
.policy-prose :deep(p) { margin: 0.6rem 0; }
.policy-prose :deep(ul), .policy-prose :deep(ol) { margin: 0.6rem 0; padding-left: 1.25rem; }
.policy-prose :deep(ul) { list-style: disc; }
.policy-prose :deep(ol) { list-style: decimal; }
.policy-prose :deep(li) { margin: 0.3rem 0; }
.policy-prose :deep(li::marker) { color: #6366f1; }
.policy-prose :deep(a) { color: #4f46e5; text-decoration: underline; }
.policy-prose :deep(strong) { color: #0f172a; font-weight: 600; }
.policy-prose :deep(mark) { background: #fef3c7; color: #92400e; border-radius: 0.25rem; padding: 0 0.25rem; }
.policy-prose :deep(table) { display: block; max-width: 100%; overflow-x: auto; border-collapse: collapse; margin: 0.9rem 0; font-size: 0.8125rem; }
.policy-prose :deep(th), .policy-prose :deep(td) { border: 1px solid #e2e8f0; padding: 0.5rem 0.75rem; text-align: left; vertical-align: top; min-width: 9rem; overflow-wrap: normal; }
.policy-prose :deep(th) { background: #f8fafc; font-weight: 600; color: #475569; }
</style>

<style>
/* Dark theme */
@media screen {
  :root.dark .policy-prose { color: #D2D5DA; }
  :root.dark .policy-prose :is(h2, h3, strong) { color: #F2F3F5; }
  :root.dark .policy-prose a { color: #84C8FB; }
  :root.dark .policy-prose mark { background: #4A3512; color: #FDE68A; }
  :root.dark .policy-prose :is(th, td) { border-color: #33353A; }
  :root.dark .policy-prose th { background: #1F2024; color: #B5B9C0; }
}
</style>

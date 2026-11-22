<script setup>
import AppButton from '@/Components/AppButton.vue'
import AppBadge from '@/Components/AppBadge.vue'
import { CheckCircleIcon, ArrowPathIcon, SparklesIcon } from '@heroicons/vue/24/outline'

defineProps({
  r: { type: Object, required: true },
  edit: { type: Object, required: true },
  misList: { type: Array, default: () => [] },
})
defineEmits(['save'])

// Only http(s) becomes a link; anything else (javascript:, data:) stays plain text.
function safeUrl(u) {
  try { const p = new URL(u); return ['http:', 'https:'].includes(p.protocol) ? p.href : null } catch { return null }
}
function severityBadge(v) {
  return { critical: 'red', high: 'red', medium: 'amber', low: 'slate' }[v] ?? 'slate'
}
function classLabel(c) {
  return String(c).replace(/_/g, ' ').replace(/^./, (x) => x.toUpperCase())
}
function formatDate(iso) {
  if (!iso) return '—'
  return new Date(iso).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })
}
</script>

<template>
  <div class="border-t border-slate-100">

              <!-- Description + screenshot -->
              <div class="px-5 py-4 space-y-3">
                <div>
                  <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-1.5">Description</p>
                  <p class="text-sm text-slate-700 whitespace-pre-wrap">{{ r.description }}</p>
                </div>
                <div v-if="r.page_url" class="text-xs text-slate-400">
                  <span class="font-semibold text-slate-500">Page:</span>
                  <a v-if="safeUrl(r.page_url)" :href="safeUrl(r.page_url)" target="_blank" rel="noopener noreferrer" class="text-indigo-500 hover:underline ml-1 break-all">{{ r.page_url }}</a>
      <span v-else class="ml-1 break-all text-slate-600">{{ r.page_url }}</span>
                </div>
                <div v-if="r.browser_info?.error" class="text-xs text-slate-400">
                  <span class="font-semibold text-slate-500">Error:</span>
                  <span class="ml-1 text-slate-600">
                    {{ [r.browser_info.error.status, r.browser_info.error.code, r.browser_info.error.reference].filter(Boolean).join(' · ') }}
                  </span>
                  <span v-if="r.browser_info.error.message" class="ml-1">— {{ r.browser_info.error.message }}</span>
                </div>
                <div v-if="r.browser_info" class="text-xs text-slate-400">
                  <span class="font-semibold text-slate-500">Browser:</span>
                  {{ r.browser_info.browser }} on {{ r.browser_info.os }}
                  <span v-if="r.browser_info.viewport" class="ml-1">({{ r.browser_info.viewport }})</span>
                </div>
                <div v-if="r.has_screenshot">
                  <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-1.5">Screenshot</p>
                  <img :src="r.screenshot_url" alt="Error screenshot"
                    class="rounded-lg border border-slate-200 max-h-72 object-contain bg-slate-50 w-full" />
                </div>
              </div>

              <!-- AI analysis (read-only; the model proposes, MIS decides) -->
              <div v-if="r.triage_status" class="border-t border-slate-100 px-5 py-4 space-y-3">
                <div class="flex items-center gap-2">
                  <SparklesIcon class="h-4 w-4 text-indigo-500" />
                  <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">AI analysis</p>
                </div>

                <p v-if="r.triage_status === 'running'" class="flex items-center gap-2 text-sm text-slate-500">
                  <ArrowPathIcon class="h-4 w-4 animate-spin motion-reduce:animate-none" /> Analysing this report…
                </p>
                <p v-else-if="r.triage_status === 'failed'" class="rounded-lg bg-danger-50 px-3 py-2 text-sm text-danger-600" role="alert">
                  The analysis did not complete{{ r.triage_error ? ` (${r.triage_error})` : '' }}. Review this report manually.
                </p>

                <template v-else-if="r.triage">
                  <div class="flex flex-wrap items-center gap-2">
                    <AppBadge color="indigo">{{ classLabel(r.triage.classification) }}</AppBadge>
                    <AppBadge color="slate">{{ r.triage.confidence }} confidence</AppBadge>
                    <AppBadge :color="severityBadge(r.triage.severity)">{{ r.triage.severity }} severity</AppBadge>
                    <span v-if="r.triage.module_key" class="font-mono text-xs text-slate-500">{{ r.triage.module_key }}</span>
                  </div>
                  <p v-if="r.triage.severity_reason" class="text-xs text-slate-500">{{ r.triage.severity_reason }}</p>

                  <div v-if="r.triage.summary"><p class="app-label">Summary</p><p class="text-sm text-slate-700 whitespace-pre-wrap">{{ r.triage.summary }}</p></div>
                  <div v-if="r.triage.root_cause"><p class="app-label">Likely root cause</p><p class="text-sm text-slate-700 whitespace-pre-wrap">{{ r.triage.root_cause }}</p></div>
                  <div v-if="r.triage.suspected_files?.length">
                    <p class="app-label">Suspected files</p>
                    <ul class="space-y-0.5"><li v-for="f in r.triage.suspected_files" :key="f" class="font-mono text-xs text-slate-600 break-all">{{ f }}</li></ul>
                  </div>
                  <div v-if="r.triage.suggested_fix"><p class="app-label">Suggested fix</p><p class="text-sm text-slate-700 whitespace-pre-wrap">{{ r.triage.suggested_fix }}</p></div>
                  <div v-if="r.triage.plan?.length">
                    <p class="app-label">Plan</p>
                    <ol class="list-decimal space-y-1 pl-5 text-sm text-slate-700"><li v-for="(step, i) in r.triage.plan" :key="i">{{ step }}</li></ol>
                  </div>
                  <div v-if="r.triage.test_to_add"><p class="app-label">Test to add</p><p class="text-sm text-slate-700">{{ r.triage.test_to_add }}</p></div>
                  <div v-if="r.triage.questions?.length">
                    <p class="app-label">Open questions</p>
                    <ul class="list-disc space-y-1 pl-5 text-sm text-slate-700"><li v-for="(q, i) in r.triage.questions" :key="i">{{ q }}</li></ul>
                  </div>
                  <div v-if="r.triage.reporter_reply" class="rounded-lg border border-slate-200 bg-white px-3 py-2">
                    <p class="app-label">Draft reply to the reporter</p>
                    <p class="text-sm text-slate-600 whitespace-pre-wrap">{{ r.triage.reporter_reply }}</p>
                  </div>
                </template>
              </div>

              <!-- MIS action panel -->
              <div class="border-t border-slate-100 bg-slate-50/60 px-5 py-4 space-y-3">
                <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">MIS Response</p>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                  <div>
                    <label class="app-label">Status</label>
                    <select v-model="edit.status"
                      class="app-input focus:border-transparent">
                      <option value="open">Open</option>
                      <option value="in_progress">In Progress</option>
                      <option value="resolved">Resolved</option>
                    </select>
                  </div>
                  <div>
                    <label class="app-label">Priority</label>
                    <select v-model="edit.priority"
                      class="app-input focus:border-transparent">
                      <option value="low">Low</option>
                      <option value="medium">Medium</option>
                      <option value="high">High</option>
                      <option value="critical">Critical</option>
                    </select>
                  </div>
                  <div>
                    <label class="app-label">Assigned To</label>
                    <select v-model="edit.assigned_to"
                      class="app-input focus:border-transparent">
                      <option :value="null">Unassigned</option>
                      <option v-for="m in misList" :key="m.id" :value="m.id">{{ m.name }}</option>
                    </select>
                  </div>
                </div>

                <div>
                  <label class="app-label">Action Taken</label>
                  <textarea v-model="edit.action_taken" rows="3"
                    placeholder="Describe what was done to fix this issue…"
                    class="app-input focus:border-transparent resize-none"></textarea>
                </div>

                <div v-if="r.resolved_at" class="text-xs text-success-600 flex items-center gap-1">
                  <CheckCircleIcon class="h-3.5 w-3.5" /> Resolved on {{ formatDate(r.resolved_at) }}
                </div>

                <div class="flex justify-end">
                  <AppButton @click="$emit('save')">Save Changes</AppButton>
                </div>
              </div>

            </div>
</template>

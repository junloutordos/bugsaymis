<script setup>
// Slide-over for one inbox item: facts and sections, the approval route, Previous/Next through the
// current tab, and a sticky Approve / Decline footer. Approving and declining stay in the parent.
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { XMarkIcon, ChevronUpIcon, ChevronDownIcon, ArrowTopRightOnSquareIcon, CheckCircleIcon, XCircleIcon, CalendarDaysIcon } from '@heroicons/vue/24/outline'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import ApprovalTimeline from '@/Pages/ClassRecord/components/ApprovalTimeline.vue'
import WatStepper from '@/Pages/ClassRecord/Wat/components/WatStepper.vue'
import FunctionRequestWeightEffect from '@/Components/IPCRV2/FunctionRequestWeightEffect.vue'
import { formatDate, ageLabel, statusColor, eventWhenClass } from './inboxFormat.js'

const props = defineProps({
  item:          { type: Object, default: null },
  tabLabel:      { type: String, default: '' },
  position:      { type: Number, default: 0 },     // 1-based place in the current list
  total:         { type: Number, default: 0 },
  detailLoading: { type: Boolean, default: false },
  busy:          { type: Boolean, default: false },
})
const emit = defineEmits(['close', 'prev', 'next', 'approve', 'decline'])

const panel = ref(null)
const showDecline = ref(false)
const reason = ref('')
const isWat = computed(() => props.item?.type === 'wat_reviews')
// WAT reviews, SCM packets and ALP reports are returned to their owner for revision rather than declined.
const isReturn = computed(() => ['wat_reviews', 'scm_packet_signatures', 'alp_reports', 'alp_certificates', 'alp_anecdotals'].includes(props.item?.type))
const canDecline = computed(() => reason.value.trim().length > 0)

// A new item starts clean; opening moves focus into the panel.
watch(() => [props.item?.type, props.item?.id], () => { showDecline.value = false; reason.value = '' })
watch(() => !!props.item, async open => { if (open) { await nextTick(); panel.value?.focus() } })

function onKeydown(e) {
  if (!props.item) return
  const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target?.tagName)
  if (e.key === 'Escape') { emit('close'); return }
  if (!typing && e.key === 'j' && props.position < props.total) { emit('next'); return }
  if (!typing && e.key === 'k' && props.position > 1) { emit('prev'); return }
  if (e.key === 'Tab' && panel.value) {
    const f = [...panel.value.querySelectorAll('a[href],button:not([disabled]),input,textarea,select,[tabindex]:not([tabindex="-1"])')].filter(el => el.offsetParent !== null)
    if (!f.length) return
    const first = f[0], last = f[f.length - 1]
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus() }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus() }
  }
}
onMounted(() => window.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))

const approveLabel = computed(() => {
  if (props.busy) return 'Processing…'
  if (isWat.value) return props.item?.wat?.stage === 'cid' ? 'Approve & sign' : 'Review & sign'
  return props.item?.approve_label ?? 'Approve'
})
const needsDetail = computed(() => props.detailLoading && !props.item?.timeline && !props.item?.stats && !props.item?.wat_stats)
</script>

<template>
  <Teleport to="body">
    <Transition name="drawer">
      <div v-if="item" class="fixed inset-0 z-40">
        <div class="drawer-scrim absolute inset-0 bg-slate-900/40" @click="emit('close')" />
        <aside ref="panel" tabindex="-1" role="dialog" aria-modal="true" :aria-label="`${tabLabel} ${item.reference_no}`"
          class="drawer-panel absolute inset-y-0 right-0 flex w-full flex-col bg-white shadow-xl outline-none sm:w-[34rem]">

          <header class="flex items-start gap-3 border-b border-slate-200 px-5 py-4">
            <div class="min-w-0 flex-1">
              <p class="text-xs text-slate-500">{{ tabLabel }}</p>
              <h2 class="truncate text-base font-semibold text-slate-900">{{ item.reference_no }}</h2>
              <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                <AppBadge :color="statusColor(item.status)">{{ item.status }}</AppBadge>
                <AppBadge v-if="item.overdue" color="red">Overdue</AppBadge>
              </div>
              <p v-if="item.delegated_for" class="mt-2 rounded-lg bg-indigo-50 px-3 py-2 text-xs text-indigo-900">You are acting for <strong>{{ item.delegated_for.name }}</strong> under {{ item.delegated_for.so_number }}. You approve as yourself, with your own PIN; the decision is recorded as made for them.</p>
            </div>
            <div class="flex items-center gap-0.5">
              <span class="mr-1.5 text-xs tabular-nums text-slate-400">{{ position }} of {{ total }}</span>
              <button type="button" :disabled="position <= 1" class="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100 disabled:opacity-30" aria-label="Previous request (k)" @click="emit('prev')"><ChevronUpIcon class="h-4 w-4" /></button>
              <button type="button" :disabled="position >= total" class="rounded-lg p-1.5 text-slate-500 hover:bg-slate-100 disabled:opacity-30" aria-label="Next request (j)" @click="emit('next')"><ChevronDownIcon class="h-4 w-4" /></button>
              <button type="button" class="ml-1 rounded-lg p-1.5 text-slate-500 hover:bg-slate-100" aria-label="Close" @click="emit('close')"><XMarkIcon class="h-4 w-4" /></button>
            </div>
          </header>

          <div class="flex-1 overflow-y-auto px-5 py-5">
            <p class="text-base font-medium leading-snug text-slate-900">{{ item.summary }}</p>
            <!-- The date (and time) the request is for, so it is never buried in a section -->
            <div v-if="item.event_label" class="mt-3 flex items-center gap-3 rounded-xl border border-indigo-100 bg-indigo-50/70 px-3.5 py-2.5">
              <CalendarDaysIcon class="h-5 w-5 shrink-0 text-indigo-600" />
              <p class="min-w-0 flex-1 text-sm font-semibold text-indigo-900">{{ item.event_label }}</p>
              <span v-if="item.event_when" :class="['shrink-0 rounded-full px-2 py-0.5 text-[11px] font-semibold', eventWhenClass(item.event_when)]">{{ item.event_when.label }}</span>
            </div>
            <dl class="mt-4 grid grid-cols-2 gap-4 text-sm">
              <div><dt class="text-xs text-slate-500">Requestor</dt><dd class="mt-0.5 font-medium text-slate-800">{{ item.requester_name }}</dd></div>
              <div><dt class="text-xs text-slate-500">Filed</dt><dd class="mt-0.5 text-slate-700">{{ formatDate(item.filed_at) }} <span :class="item.overdue ? 'font-semibold text-rose-600' : 'text-slate-400'">· {{ ageLabel(item.filed_at) }}</span></dd></div>
            </dl>

            <section v-for="section in (item.sections ?? [])" :key="section.title" class="mt-5 border-t border-slate-100 pt-4">
              <h3 class="mb-3 text-sm font-semibold text-slate-800">{{ section.title }}</h3>
              <dl class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                <div v-for="field in section.fields" :key="field.label" :class="field.full ? 'col-span-2' : 'col-span-1'">
                  <dt class="text-xs text-slate-500">{{ field.label }}</dt>
                  <dd class="mt-0.5 whitespace-pre-wrap break-words text-slate-700">{{ field.value ?? '—' }}</dd>
                </div>
              </dl>
            </section>

            <section v-if="item.extra?.preview" class="mt-5 border-t border-slate-100 pt-4">
              <FunctionRequestWeightEffect :preview="item.extra.preview" :is-add="item.extra.is_add !== false" />
            </section>

            <!-- Detail loads after the drawer opens -->
            <div v-if="needsDetail" class="mt-5 space-y-3 border-t border-slate-100 pt-4" aria-hidden="true">
              <div class="h-3.5 w-1/3 animate-pulse rounded-full bg-slate-200 motion-reduce:animate-none" />
              <div class="h-16 animate-pulse rounded-xl bg-slate-100 motion-reduce:animate-none" />
              <div class="h-3.5 w-1/2 animate-pulse rounded-full bg-slate-200 motion-reduce:animate-none" />
            </div>

            <section v-if="item.stats" class="mt-5 border-t border-slate-100 pt-4">
              <h3 class="mb-3 text-sm font-semibold text-slate-800">Quarter at a glance</h3>
              <dl class="grid grid-cols-3 gap-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-center">
                <div><dt class="text-xs text-slate-500">Students</dt><dd class="text-lg font-semibold text-slate-900">{{ item.stats.enrolled }}</dd></div>
                <div><dt class="text-xs text-slate-500">Assessments</dt><dd class="text-lg font-semibold text-slate-900">{{ item.stats.assessments }}</dd></div>
                <div><dt class="text-xs text-slate-500">Scores entered</dt><dd class="text-lg font-semibold text-slate-900">{{ item.stats.completeness_pct == null ? '—' : item.stats.completeness_pct + '%' }}</dd></div>
              </dl>
            </section>

            <section v-if="item.wat_stats" class="mt-5 border-t border-slate-100 pt-4">
              <h3 class="mb-3 text-sm font-semibold text-slate-800">Week at a glance</h3>
              <dl class="grid grid-cols-3 gap-2.5 text-center">
                <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                  <dd :class="['text-xl font-bold', item.wat_stats.over_weekly ? 'text-rose-600' : 'text-slate-900']">{{ item.wat_stats.graded }}<span class="text-xs font-medium text-slate-400">/{{ item.wat_stats.graded_limit }}</span></dd>
                  <dt class="text-xs text-slate-500">Graded</dt>
                </div>
                <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                  <dd :class="['text-xl font-bold', item.wat_stats.over_weekly ? 'text-rose-600' : 'text-slate-900']">{{ item.wat_stats.major }}<span class="text-xs font-medium text-slate-400">/{{ item.wat_stats.major_limit }}</span></dd>
                  <dt class="text-xs text-slate-500">Major</dt>
                </div>
                <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
                  <dd class="text-xl font-bold text-slate-900">{{ item.wat_stats.teachers_plotted }}<span class="text-xs font-medium text-slate-400">/{{ item.wat_stats.teachers_total }}</span></dd>
                  <dt class="text-xs text-slate-500">Teachers plotted</dt>
                </div>
              </dl>
              <p v-if="item.wat_stats.over_weekly || item.wat_stats.over_daily" class="mt-2.5 rounded-lg border border-rose-100 bg-rose-50 px-3 py-2 text-xs text-rose-700">This week exceeds the WAT daily/weekly limits.</p>
              <p v-if="item.wat_stats.teachers_missing?.length" class="mt-2 text-xs text-amber-700">Not plotted: {{ item.wat_stats.teachers_missing.join(', ') }}</p>
              <p v-if="item.content_changed" class="mt-2.5 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">The plotted entries changed after the coordinator signed. Return this to the coordinator so it can be reviewed again.</p>
            </section>

            <section v-if="item.revision_changes?.length" class="mt-5 border-t border-slate-100 pt-4">
              <h3 class="mb-1 text-sm font-semibold text-slate-800">What changed in Revision {{ item.revision_no }}</h3>
              <p class="mb-3 text-xs text-slate-500">The coordinator regenerated this week after these accepted reschedules. Everything else is as previously signed.</p>
              <ul class="space-y-2">
                <li v-for="(c, i) in item.revision_changes" :key="i" class="rounded-xl border border-sky-200 bg-sky-50/60 px-3 py-2 text-sm">
                  <p class="font-medium text-slate-800">{{ c.subject }} — {{ c.title }}</p>
                  <p class="text-xs text-slate-600">{{ c.from }} → <strong>{{ c.to }}</strong> · {{ c.teacher }}</p>
                  <p class="text-xs text-slate-500">{{ c.reason }}</p>
                </li>
              </ul>
            </section>

            <section v-if="item.timeline?.length" class="mt-5 border-t border-slate-100 pt-4">
              <h3 class="mb-3 text-sm font-semibold text-slate-800">Approval route</h3>
              <WatStepper v-if="isWat" :steps="item.timeline" :verify-url="t => route('document.verify', t)" />
              <ApprovalTimeline v-else :steps="item.timeline" />
            </section>

            <section v-if="item.comments?.length" class="mt-5 border-t border-slate-100 pt-4">
              <h3 class="mb-3 text-sm font-semibold text-slate-800">Coordinator thread</h3>
              <ul class="space-y-2">
                <li v-for="c in item.comments" :key="c.id"
                  :class="['rounded-xl border px-3 py-2 text-sm', c.kind === 'return' ? 'border-rose-200 bg-rose-50/70' : (c.kind === 'note' ? 'border-slate-200 bg-slate-50' : (c.kind === 'reschedule' ? 'border-sky-200 bg-sky-50/70' : 'border-amber-200 bg-amber-50/70'))]">
                  <p class="text-xs font-semibold text-slate-500">{{ c.author }} · {{ c.kind === 'return' ? 'Returned' : (c.kind === 'note' ? 'Sign-off remark' : (c.kind === 'reschedule' ? 'Reschedule' : 'Revision request')) }}</p>
                  <p class="mt-0.5 whitespace-pre-line text-slate-700">{{ c.body }}</p>
                </li>
              </ul>
            </section>
          </div>

          <footer class="border-t border-slate-200 bg-white px-5 py-3">
            <div v-if="showDecline" class="mb-3">
              <label for="inbox-decline-reason" class="mb-1.5 block text-sm font-medium text-slate-700">
                {{ isWat ? 'Reason for returning to the coordinator' : 'Reason for decline' }} <span class="text-rose-600">*</span>
              </label>
              <textarea id="inbox-decline-reason" v-model="reason" rows="3" placeholder="Say what needs to change…"
                class="app-input focus:ring-rose-400/50" />
            </div>
            <div class="flex items-center gap-2">
              <a v-if="item.view_url && !showDecline && !item.review_only" :href="item.view_url" target="_blank" rel="noopener"
                class="mr-auto inline-flex items-center gap-1 text-sm font-medium text-indigo-600 hover:text-indigo-700">
                <ArrowTopRightOnSquareIcon class="h-4 w-4" /> {{ item.stats ? 'Open record (read-only)' : 'Open full record' }}
              </a>
              <span v-else class="mr-auto" />
              <a v-if="item.review_only" :href="item.view_url"
                 class="inline-flex items-center justify-center rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700">Review request</a>
              <template v-else-if="!showDecline">
                <AppButton v-if="item.can_decline !== false" variant="secondary" class="!text-rose-700 hover:!bg-rose-50" :disabled="busy" @click="showDecline = true"><XCircleIcon class="h-4 w-4" /> {{ isReturn ? 'Return' : 'Decline' }}</AppButton>
                <AppButton :disabled="busy" @click="emit('approve', item)"><CheckCircleIcon class="h-4 w-4" /> {{ approveLabel }}</AppButton>
              </template>
              <template v-else>
                <AppButton variant="secondary" @click="showDecline = false; reason = ''">Cancel</AppButton>
                <AppButton variant="danger" :disabled="!canDecline || busy" @click="emit('decline', { item, reason })">
                  {{ busy ? (isReturn ? 'Returning…' : 'Declining…') : (isReturn ? 'Return for revision' : 'Submit decline') }}
                </AppButton>
              </template>
            </div>
          </footer>
        </aside>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.drawer-enter-active, .drawer-leave-active { transition: opacity 0.18s ease; }
.drawer-enter-active .drawer-panel, .drawer-leave-active .drawer-panel { transition: transform 0.2s ease; }
.drawer-enter-from, .drawer-leave-to { opacity: 0; }
.drawer-enter-from .drawer-panel, .drawer-leave-to .drawer-panel { transform: translateX(2rem); }
@media (prefers-reduced-motion: reduce) {
  .drawer-enter-active, .drawer-leave-active, .drawer-enter-active .drawer-panel, .drawer-leave-active .drawer-panel { transition: none; }
}
</style>

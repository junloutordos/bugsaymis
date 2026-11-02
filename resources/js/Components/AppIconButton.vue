<script setup>
/**
 * AppIconButton — the one action button for table rows, cards and toolbars.
 *
 *   <AppIconButton intent="edit" @click="open(row)" />
 *   <AppIconButton intent="view" :href="route('x.show', row.id)" />
 *   <AppIconButton label="Reassign" tone="blue" @click="..."><ArrowsRightLeftIcon class="h-4 w-4" /></AppIconButton>
 *
 * `intent` supplies the default icon, label and colour so the same action looks identical in
 * every module. Pass `label` to override the text, or a default-slot icon to override the icon.
 * Inside table rows the icon sits quiet until the row is hovered (see app.css `.aib-quiet`).
 * `menu` renders it as a labelled row for AppActionCell's overflow menu.
 */
import { computed } from 'vue'
import { Link } from '@inertiajs/vue3'
import {
  EyeIcon, PencilSquareIcon, TrashIcon, CheckCircleIcon, XCircleIcon, NoSymbolIcon, XMarkIcon,
  PrinterIcon, ArrowDownTrayIcon, ClipboardDocumentCheckIcon, Cog6ToothIcon, DocumentTextIcon,
  ArchiveBoxIcon, ArrowUturnLeftIcon, PaperAirplaneIcon, ArrowPathIcon, ClipboardIcon, ClockIcon,
  ArrowTopRightOnSquareIcon, EllipsisHorizontalIcon, PlusIcon, EnvelopeIcon, LockClosedIcon, LockOpenIcon,
  CheckBadgeIcon, HandRaisedIcon, BookOpenIcon, DocumentArrowDownIcon, PlayIcon, PauseIcon, ChartBarIcon, ArrowRightCircleIcon,
} from '@heroicons/vue/24/outline'
import { vTip } from '@/Utils/tooltip'

const props = defineProps({
  label:    { type: String, default: null },
  intent:   { type: String, default: null },
  tone:     { type: String, default: null },       // blue | green | red | amber | slate (defaults from intent / variant)
  variant:  { type: String, default: 'ghost' },    // ghost | primary | secondary | danger | success | warning (legacy)
  size:     { type: String, default: 'md' },       // sm | md | lg
  type:     { type: String, default: 'button' },
  disabled: { type: Boolean, default: false },
  href:     { type: String, default: null },       // Inertia <Link> when set
  external: { type: Boolean, default: false },     // plain <a> (downloads, new tab, PDFs)
  menu:     { type: Boolean, default: false },
})

const INTENTS = {
  view:     { icon: EyeIcon,                       label: 'View',     tone: 'blue' },
  open:     { icon: ArrowTopRightOnSquareIcon,     label: 'Open',     tone: 'blue' },
  edit:     { icon: PencilSquareIcon,              label: 'Edit',     tone: 'blue' },
  review:   { icon: ClipboardDocumentCheckIcon,    label: 'Review',   tone: 'blue' },
  manage:   { icon: Cog6ToothIcon,                 label: 'Manage',   tone: 'blue' },
  details:  { icon: DocumentTextIcon,              label: 'Details',  tone: 'blue' },
  approve:  { icon: CheckCircleIcon,               label: 'Approve',  tone: 'green' },
  restore:  { icon: ArrowUturnLeftIcon,            label: 'Restore',  tone: 'green' },
  send:     { icon: PaperAirplaneIcon,             label: 'Send',     tone: 'green' },
  add:      { icon: PlusIcon,                      label: 'Add',      tone: 'green' },
  reject:   { icon: XCircleIcon,                   label: 'Reject',   tone: 'red' },
  cancel:   { icon: NoSymbolIcon,                  label: 'Cancel',   tone: 'red' },
  delete:   { icon: TrashIcon,                     label: 'Delete',   tone: 'red' },
  remove:   { icon: XMarkIcon,                     label: 'Remove',   tone: 'red' },
  archive:  { icon: ArchiveBoxIcon,                label: 'Archive',  tone: 'amber' },
  return:   { icon: ArrowUturnLeftIcon,            label: 'Return',   tone: 'amber' },
  print:    { icon: PrinterIcon,                   label: 'Print',    tone: 'slate' },
  download: { icon: ArrowDownTrayIcon,             label: 'Download', tone: 'slate' },
  refresh:  { icon: ArrowPathIcon,                 label: 'Refresh',  tone: 'slate' },
  copy:     { icon: ClipboardIcon,                 label: 'Copy',     tone: 'slate' },
  history:  { icon: ClockIcon,                     label: 'History',  tone: 'slate' },
  email:    { icon: EnvelopeIcon,                  label: 'Email',    tone: 'slate' },
  lock:     { icon: LockClosedIcon,                label: 'Lock',     tone: 'slate' },
  endorse:  { icon: CheckBadgeIcon,                label: 'Endorse',  tone: 'green' },
  complete: { icon: CheckCircleIcon,               label: 'Complete', tone: 'green' },
  resolve:  { icon: CheckCircleIcon,               label: 'Resolve',  tone: 'green' },
  unlock:   { icon: LockOpenIcon,                  label: 'Unlock',   tone: 'green' },
  play:     { icon: PlayIcon,                      label: 'Start',    tone: 'green' },
  pause:    { icon: PauseIcon,                     label: 'Pause',    tone: 'amber' },
  claim:    { icon: HandRaisedIcon,                label: 'Claim',    tone: 'blue' },
  ledger:   { icon: BookOpenIcon,                  label: 'Ledger',   tone: 'blue' },
  evaluate: { icon: ClipboardDocumentCheckIcon,    label: 'Evaluate', tone: 'blue' },
  summary:  { icon: ChartBarIcon,                  label: 'Summary',  tone: 'blue' },
  go:       { icon: ArrowRightCircleIcon,          label: 'Open',     tone: 'blue' },
  pdf:      { icon: DocumentArrowDownIcon,         label: 'PDF',      tone: 'slate' },
  more:     { icon: EllipsisHorizontalIcon,        label: 'More',     tone: 'slate' },
}

const spec = computed(() => INTENTS[props.intent] ?? null)
const text = computed(() => props.label ?? spec.value?.label ?? '')
const toneName = computed(() => props.tone ?? spec.value?.tone
  ?? ({ danger: 'red', success: 'green', warning: 'amber', ghost: 'blue' }[props.variant] ?? 'blue'))
const filled = computed(() => props.variant === 'primary' || props.variant === 'secondary')

// hover: soft tint + hairline ring, colour by action. No purple anywhere.
const TONES = {
  blue:  'hover:bg-indigo-50 hover:text-indigo-600 hover:ring-1 hover:ring-inset hover:ring-indigo-100 focus-visible:bg-indigo-50 focus-visible:text-indigo-600',
  green: 'hover:bg-emerald-50 hover:text-emerald-600 hover:ring-1 hover:ring-inset hover:ring-emerald-100 focus-visible:bg-emerald-50 focus-visible:text-emerald-600',
  red:   'hover:bg-red-50 hover:text-red-600 hover:ring-1 hover:ring-inset hover:ring-red-100 focus-visible:bg-red-50 focus-visible:text-red-600',
  amber: 'hover:bg-amber-50 hover:text-amber-600 hover:ring-1 hover:ring-inset hover:ring-amber-100 focus-visible:bg-amber-50 focus-visible:text-amber-600',
  slate: 'hover:bg-slate-100 hover:text-slate-700 hover:ring-1 hover:ring-inset hover:ring-slate-200 focus-visible:bg-slate-100 focus-visible:text-slate-700',
}
const MENU_ICON = { blue: 'text-indigo-500', green: 'text-emerald-500', red: 'text-red-500', amber: 'text-amber-500', slate: 'text-slate-500' }

const sizeMap = {
  sm: 'h-7 w-7 rounded-md [@media(pointer:coarse)]:h-10 [@media(pointer:coarse)]:w-10',
  md: 'h-8 w-8 rounded-lg [@media(pointer:coarse)]:h-10 [@media(pointer:coarse)]:w-10',
  lg: 'h-9 w-9 rounded-lg [@media(pointer:coarse)]:h-11 [@media(pointer:coarse)]:w-11',
}
const iconSize = { sm: 'h-3.5 w-3.5', md: 'h-[18px] w-[18px]', lg: 'h-5 w-5' }

const classes = computed(() => {
  if (props.menu) {
    return 'aib-menu flex w-full items-center gap-2.5 px-3 py-2 text-left text-sm text-slate-700 transition-colors hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40'
  }
  if (filled.value) {
    return [
      'aib inline-flex shrink-0 items-center justify-center transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-1 disabled:cursor-not-allowed disabled:opacity-50',
      props.variant === 'primary' ? 'bg-indigo-600 text-white hover:bg-indigo-700 shadow-sm' : 'bg-white text-slate-700 border border-slate-200 hover:bg-slate-50 shadow-sm',
      sizeMap[props.size] ?? sizeMap.md,
    ]
  }
  return [
    'aib aib-quiet inline-flex shrink-0 items-center justify-center text-slate-500 transition duration-150 ease-out active:scale-95',
    'focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-1',
    'disabled:pointer-events-none disabled:cursor-not-allowed disabled:opacity-40',
    TONES[toneName.value] ?? TONES.blue,
    sizeMap[props.size] ?? sizeMap.md,
  ]
})

const tag = computed(() => (props.href ? (props.external ? 'a' : Link) : 'button'))
const tagAttrs = computed(() => (props.href
  ? { href: props.href, ...(props.external ? { target: '_blank', rel: 'noopener' } : {}) }
  : { type: props.type, disabled: props.disabled }))
</script>

<template>
  <component
    :is="tag"
    v-bind="tagAttrs"
    v-tip="menu ? '' : text"
    :aria-label="text"
    :class="classes"
  >
    <template v-if="menu">
      <component :is="spec?.icon" v-if="spec && !$slots.default" class="h-4 w-4 shrink-0" :class="MENU_ICON[toneName]" />
      <span v-else class="shrink-0 [&>svg]:h-4 [&>svg]:w-4" :class="MENU_ICON[toneName]"><slot /></span>
      <span class="truncate">{{ text }}</span>
    </template>
    <template v-else>
      <slot>
        <component :is="spec?.icon" v-if="spec" :class="iconSize[size] ?? iconSize.md" />
      </slot>
      <span class="aib-label sr-only">{{ text }}</span>
    </template>
  </component>
</template>

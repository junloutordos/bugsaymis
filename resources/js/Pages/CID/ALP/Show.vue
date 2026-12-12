<script setup>
import { computed, ref, watch } from 'vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import axios from 'axios'
import Swal from 'sweetalert2'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppIconButton from '@/Components/AppIconButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppSelect from '@/Components/AppSelect.vue'
import AppTable from '@/Components/AppTable.vue'
import AppTabs from '@/Components/AppTabs.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import EmptyState from '@/Components/EmptyState.vue'
import ControlledFormEditor from './Partials/ControlledFormEditor.vue'
import { plainLength } from '@/Utils/alpRichText'
import AlpAttendanceGrid from './components/AlpAttendanceGrid.vue'
import AlpNotices from './components/AlpNotices.vue'
import AlpCertificates from './components/AlpCertificates.vue'
import AlpAnecdotals from './components/AlpAnecdotals.vue'
import AlpReportPrepare from './components/AlpReportPrepare.vue'
import { ArrowTopRightOnSquareIcon, CheckCircleIcon, DocumentArrowDownIcon, ExclamationTriangleIcon, MagnifyingGlassIcon, PlusIcon, TrashIcon } from '@heroicons/vue/24/outline'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import SearchInput from '@/Components/SearchInput.vue'
import { confirmDelete, promptReason } from '@/Composables/useConfirm.js'
import AppActionCell from '@/Components/AppActionCell.vue'
import DigitalSignaturePin from '@/Components/DigitalSignaturePin.vue'
import AlpAwards from './components/AlpAwards.vue'
import AlpActivityFormEditor from './components/AlpActivityFormEditor.vue'

const { showError } = useErrorHandler()

const props = defineProps({
  activityForms: { type: Object, default: () => ({}) },
  awards: { type: Array, default: () => [] },
  awardOptions: { type: Object, default: () => ({}) },
  cycle: Object, headOfficer: { type: Object, default: () => ({ title: 'ALP President', name: null, officer_id: null }) }, checklist: Array, yearEndDeficiencies: Array,
  classListProgress: { type: Object, default: () => ({ signed: 0, total: 0, unsigned_membership_ids: [] }) },
  officerSignatureStatus: { type: Object, default: () => ({ forms: [], summary: { signed: 0, total: 0 } }) },
  financialSummary: Object, attendanceSummary: Array, abilities: Object,
  reportSigning: { type: Object, default: () => ({}) }, reportPeriods: { type: Object, default: () => ({}) }, reportRemarks: { type: Array, default: () => [] },
  certificates: { type: Object, required: true }, anecdotals: { type: Array, default: () => [] }, isAdviser: Boolean,
  hasPin: Boolean, signatureUri: { type: String, default: null }, integrationLinks: Array, riskChecklistItems: Array,
  letterSectionLimit: { type: Number, default: 400 }, letterSectionFields: { type: Object, default: () => ({}) }, richFields: { type: Object, default: () => ({}) }, fieldOrder: { type: Object, default: () => ({}) }, fieldMeta: { type: Object, default: () => ({}) }, radioFields: { type: Object, default: () => ({}) },
})

// Twelve flat tabs were too many to scan, so they sit in five groups with a pill row for the group's pages.
// `activeTab` stays the leaf key every section below already checks.
const TAB_GROUPS = [
  { key: 'overview', label: 'Overview', tabs: [{ key: 'overview', label: 'Overview' }] },
  { key: 'people', label: 'People', tabs: [{ key: 'members', label: 'Members & Officers' }, { key: 'attendance', label: 'Attendance' }, { key: 'anecdotals', label: 'Anecdotal' }] },
  { key: 'activities', label: 'Activities', tabs: [{ key: 'activities', label: 'Activities' }, { key: 'notices', label: 'Notices' }] },
  { key: 'paperwork', label: 'Forms & Reports', tabs: [{ key: 'forms', label: 'QMS Forms' }, { key: 'reports', label: 'Reports' }, { key: 'certificates', label: 'Certificates' }, { key: 'awards', label: 'Awards' }] },
  { key: 'finance', label: 'Finance', tabs: [{ key: 'finance', label: 'Finance' }] },
  { key: 'audit', label: 'Audit Trail', tabs: [{ key: 'audit', label: 'Audit Trail' }] },
]
const LEAF_KEYS = TAB_GROUPS.flatMap((g) => g.tabs.map((t) => t.key))
const initialTab = typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('tab') : null
const activeTab = ref(LEAF_KEYS.includes(initialTab) ? initialTab : 'overview')
const lastTabOfGroup = {}
const currentGroup = computed(() => TAB_GROUPS.find((g) => g.tabs.some((t) => t.key === activeTab.value)) || TAB_GROUPS[0])
const activeGroup = computed({
  get: () => currentGroup.value.key,
  set: (key) => {
    const group = TAB_GROUPS.find((g) => g.key === key)
    if (group) activeTab.value = lastTabOfGroup[key] || group.tabs[0].key
  },
})
const groupTabs = TAB_GROUPS.map(({ key, label }) => ({ key, label }))
watch(activeTab, (tab) => {
  lastTabOfGroup[currentGroup.value.key] = tab
  // Keep the open tab in the address so a refresh or shared link lands on it, without another server round trip.
  const url = new URL(window.location.href)
  tab === 'overview' ? url.searchParams.delete('tab') : url.searchParams.set('tab', tab)
  window.history.replaceState(window.history.state, '', url)
})
const attendanceMonth = ref(new Date().toISOString().slice(0, 7))
const attendanceGridPdfUrl = computed(() => route('alp.attendance.grid.pdf', [props.cycle.id]) + '?month=' + attendanceMonth.value)
const FINANCE_CATEGORIES = {
  income: [
    { value: 'membership_fees', label: 'Membership Fees' },
    { value: 'income_generating', label: 'Income Generating Activities' },
    { value: 'other_sources', label: 'Other Sources of Income' },
  ],
  expense: [
    { value: 'sponsored_activity', label: 'Sponsored Activity Expenses' },
    { value: 'administrative', label: 'Administrative/Operational Expenses' },
    { value: 'other', label: 'Other Expenses' },
  ],
}
const label = (value) => String(value || '').replaceAll('_', ' ').replace(/\b\w/g, c => c.toUpperCase())
const money = (value) => Number(value || 0).toLocaleString('en-PH', { style: 'currency', currency: 'PHP' })
const date = (value) => value ? new Date(`${String(value).slice(0, 10)}T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }) : '—'
const statusColor = (status) => ({ accredited: 'green', approved: 'green', completed: 'green', certified: 'green', received: 'green', submitted: 'amber', pending: 'amber', pending_coordinator: 'amber', reviewed: 'blue', recommended: 'indigo', returned: 'red', declined: 'red' }[status] || 'slate')
const postAction = (url, data = {}) => router.post(url, data, { preserveScroll: true })

// ── Officer e-signatures (President/Treasurer on DSA-24/25/26/30/34) ────────────
const officerStatusByForm = computed(() => Object.fromEntries((props.officerSignatureStatus.forms || []).map((f) => [f.key, f])))
const officerPills = (key) => {
  const f = officerStatusByForm.value[key]
  if (!f) return []
  const names = { signed: 'signed', awaiting: 'awaiting', stale: 'changed' }
  const colors = { signed: 'green', awaiting: 'slate', stale: 'amber' }
  return ['president', 'treasurer'].filter((slot) => f[slot]).map((slot) => ({ slot, text: `${slot === 'president' ? props.headOfficer.title : 'Treasurer'} ${names[f[slot]]}`, color: colors[f[slot]] }))
}

const remindingOfficers = ref(false)
const officersWaiting = computed(() => (props.officerSignatureStatus.forms || []).some((f) => ['president', 'treasurer'].some((slot) => ['awaiting', 'stale'].includes(f[slot]))))
const remindOfficers = async () => {
  const { isConfirmed } = await Swal.fire({
    title: 'Remind the ALP officers?',
    text: `The ${props.headOfficer.title} and Treasurer will get a notification and an email listing the forms that need their e-signature.`,
    icon: 'question', showCancelButton: true, confirmButtonText: 'Send reminder',
  })
  if (!isConfirmed) return
  remindingOfficers.value = true
  try {
    const { data } = await axios.post(route('alp.forms.remind-officers', props.cycle.id))
    Swal.fire({ icon: 'success', title: data.sent ? `Reminder sent to ${data.sent} officer${data.sent === 1 ? '' : 's'}` : 'No officer has forms waiting', timer: 1800, showConfirmButton: false })
  } catch (err) {
    showError(err, { fallback: 'Could not send the reminder.' })
  } finally {
    remindingOfficers.value = false
  }
}

// ── Class list e-signatures (DSA-29): remind members who have not signed yet ───
const reminding = ref(false)
const classListPct = computed(() => (props.classListProgress.total ? Math.round((props.classListProgress.signed / props.classListProgress.total) * 100) : 0))
const remindUnsigned = async () => {
  const waiting = props.classListProgress.total - props.classListProgress.signed
  const { isConfirmed } = await Swal.fire({
    title: 'Remind unsigned members?',
    text: `${waiting} member${waiting === 1 ? '' : 's'} will get a notification and an email asking them to sign the Official Class List.`,
    icon: 'question', showCancelButton: true, confirmButtonText: 'Send reminder',
  })
  if (!isConfirmed) return
  reminding.value = true
  try {
    const { data } = await axios.post(route('alp.members.remind', props.cycle.id))
    Swal.fire({ icon: 'success', title: data.sent ? `Reminder sent to ${data.sent}` : 'Everyone has signed', timer: 1800, showConfirmButton: false })
  } catch (err) {
    showError(err, { fallback: 'Could not send the reminder.' })
  } finally {
    reminding.value = false
  }
}
const jsonClone = (value) => JSON.parse(JSON.stringify(value ?? {}))

const programForm = useForm({ name: props.cycle.program.name, head_officer_title: props.cycle.program.head_officer_title || '', nature: props.cycle.program.nature || '', mission: props.cycle.program.mission || '', objectives: props.cycle.program.objectives?.length ? props.cycle.program.objectives : [''] })
const saveProgram = () => programForm.put(route('alp.program.update', props.cycle.id), { preserveScroll: true })


// Every signing action asks for the signature PIN or a passkey tap in one modal (same as the other modules).
const gate = ref({ show: false, label: 'Confirm', url: '', data: {}, loading: false, error: '' })
const signPost = (label, url, data = {}, done = null) => {
  if (!props.hasPin) return Swal.fire('Set your signature PIN first', 'ALP approvals are signed with your PIN or passkey. Set it up in Profile → Digital Signature, then try again.', 'info')
  gate.value = { show: true, label, url, data, done, loading: false, error: '' }
}
const confirmSign = (pin) => {
  gate.value.loading = true
  gate.value.error = ''
  router.post(gate.value.url, { ...gate.value.data, pin }, {
    preserveScroll: true,
    onSuccess: () => { gate.value.show = false; gate.value.done?.() },
    onError: errs => { gate.value.error = errs.pin || Object.values(errs)[0] || 'Could not sign.' },
    onFinish: () => { gate.value.loading = false },
  })
}
// ── Activity Proposal (DSA-01) and Activity Report (DSA-06), SWR-2026-0086/0087 ──
const formEditor = ref({ show: false, activity: null, kind: 'proposal' })
const openForm = (activity, kind) => { formEditor.value = { show: true, activity, kind } }
const signFromEditor = (e) => { formEditor.value.show = false; signPost(e.label, e.url, {}) }
const afterFormSaved = () => router.reload({ only: ['activityForms', 'cycle', 'reportSigning'], preserveScroll: true })
const formProgress = (activity) => {
  const f = props.activityForms?.[activity.id] || {}
  const p = f.proposal
  const r = f.report
  const done = [
    ['submitted', 'approved'].includes(p?.status),
    p?.status === 'approved',
    activity.status === 'completed',
    r?.status === 'approved',
  ]
  const labels = ['Proposal sent', 'Approved', 'Conducted', 'Report signed']
  const current = done.findIndex(d => !d)
  const wait = (form) => form?.status === 'submitted' && form.next ? `Waiting for ${form.next}` : null
  const notes = [p?.status === 'returned' ? 'Returned for revision' : null, wait(p), null, r?.status === 'returned' ? 'Returned for revision' : wait(r)]
  return {
    steps: labels.map((text, i) => ({ text, state: done[i] ? 'done' : i === current ? 'current' : 'todo' })),
    note: current >= 0 ? notes[current] : null,
    proposalLabel: !p ? 'Write proposal' : p.status === 'returned' ? 'Revise proposal' : p.status === 'draft' ? 'Continue proposal' : 'Proposal',
    reportLabel: !r ? 'Write report' : r.status === 'returned' ? 'Revise report' : r.status === 'draft' ? 'Continue report' : 'Report',
    highlight: current === 0 || current === 1 ? 'proposal' : current === 3 ? 'report' : null,
    proposalNo: p?.form_no || null,
  }
}

const transitionLabel = { submit: 'Submit package', review: 'Sign as reviewed', recommend: 'Sign & recommend', late_recommend: 'Sign recommendation', approve: 'Sign & accredit', close: 'Sign & close year' }
const transition = async (action) => {
  const url = route('alp.cycles.transition', props.cycle.id)
  if (action === 'return') {
    const remarks = await promptReason({ title: 'Return package', label: 'Deficiency remarks for the adviser', required: true, confirmText: 'Return' })
    if (remarks === null) return
    return router.post(url, { action, remarks }, { preserveScroll: true })
  }
  signPost(transitionLabel[action] || 'Sign', url, { action })
}

const search = ref('')
const searchResults = ref([])
const selectedStudents = ref([])
const searching = ref(false)
const findStudents = async () => {
  if (search.value.trim().length < 2) return
  searching.value = true
  try { searchResults.value = (await axios.get(route('alp.students.search', props.cycle.id), { params: { search: search.value } })).data } finally { searching.value = false }
}
const addMembers = () => postAction(route('alp.members.store', props.cycle.id), { student_ids: selectedStudents.value })
const removeMember = async (member) => (await confirmDelete(`Remove ${member.student?.full_name || 'this member'} from this cycle?`, { title: 'Remove member?', confirmText: 'Remove' })) && router.delete(route('alp.members.destroy', [props.cycle.id, member.id]), { preserveScroll: true })
const consentUploadingId = ref(null)
const patchMembership = (membershipId, fields) => {
  const member = props.cycle.memberships.find(m => m.id === membershipId)
  if (member) Object.assign(member, fields)
}
const updateConsent = async (member, event) => {
  const file = event.target.files?.[0]
  let file_base64 = null
  if (file) file_base64 = await new Promise((resolve, reject) => { const reader = new FileReader(); reader.onload = () => resolve(reader.result); reader.onerror = reject; reader.readAsDataURL(file) })
  consentUploadingId.value = member.id
  try {
    const { data } = await axios.put(route('alp.members.consent', [props.cycle.id, member.id]), { consent_status: file ? 'received' : member.consent_status, file_base64 })
    patchMembership(member.id, data.membership)
  } catch (err) {
    showError(err, { fallback: 'Failed to upload consent form.' })
  } finally {
    consentUploadingId.value = null
    event.target.value = ''
  }
}
const setConsent = async (member, status) => {
  try {
    const { data } = await axios.put(route('alp.members.consent', [props.cycle.id, member.id]), { consent_status: status })
    patchMembership(member.id, data.membership)
  } catch (err) {
    showError(err, { fallback: 'Failed to update consent status.' })
  }
}
const setAccountability = async (member) => {
  const accountability = await promptReason({ title: 'Outstanding ALP accountability', label: 'Accountability (leave blank to clear)', value: member.accountability || '', required: false, confirmText: 'Save' })
  if (accountability !== null) router.put(route('alp.members.accountability', [props.cycle.id, member.id]), { accountability }, { preserveScroll: true })
}

const officerForm = useForm({ membership_id: '', position: '', sort_order: 0, is_president: false })
const saveOfficer = () => officerForm.post(route('alp.officers.store', props.cycle.id), { preserveScroll: true, onSuccess: () => officerForm.reset() })
const editable = computed(() => props.abilities.manage && ['draft', 'returned'].includes(props.cycle.status))
const removeOfficer = async (officer) => (await confirmDelete(`Remove ${officer.membership?.student?.full_name || 'this officer'} as ${officer.position}? Any Registrar certification for this officer is discarded.`, { title: 'Remove officer?', confirmText: 'Remove' })) && router.delete(route('alp.officers.destroy', [props.cycle.id, officer.id]), { preserveScroll: true })
const replacingOfficerId = ref(null)
const replacementId = ref('')
// Members who can take over a position: active and not already an officer.
const replacementCandidates = computed(() => {
  const taken = new Set(props.cycle.officers.map(o => o.alp_membership_id))
  return activeMembers.value.filter(m => !taken.has(m.id))
})
const startReplace = (officer) => { replacingOfficerId.value = officer.id; replacementId.value = '' }
const cancelReplace = () => { replacingOfficerId.value = null; replacementId.value = '' }
const replaceOfficer = (officer) => router.put(route('alp.officers.replace', [props.cycle.id, officer.id]), { membership_id: replacementId.value }, { preserveScroll: true, onSuccess: cancelReplace })
const REGISTRAR_REMARKS = [
  { value: 'verified_eligible', label: 'Verified—Eligible' },
  { value: 'verified_ineligible', label: 'Verified—Ineligible' },
  { value: 'pending_verification', label: 'Pending Verification' },
]
const remarkLabel = (value) => REGISTRAR_REMARKS.find(r => r.value === value)?.label
const remarkDrafts = ref({})
const certify = async (officer) => {
  const remark = remarkDrafts.value[officer.id] ?? officer.registrar_remark
  if (!remark) return Swal.fire('Choose a remark', 'Select Verified—Eligible, Verified—Ineligible or Pending Verification.', 'info')
  let remarks = null
  if (remark === 'verified_ineligible') {
    remarks = await promptReason({ title: 'Ineligibility note', label: 'Note for the adviser (optional)', required: false, confirmText: 'Record remark' })
    if (remarks === null) return
  }
  return signPost('Sign & certify', route('alp.officers.certify', [props.cycle.id, officer.id]), { remark, remarks })
}

const documentDrafts = ref(Object.fromEntries(props.cycle.documents.map(doc => [doc.id, jsonClone(doc.content)])))
const docLimits = (doc) => Object.fromEntries((props.letterSectionFields[doc.document_type] || []).map(field => [field, props.letterSectionLimit]))
const docOverLimit = (doc) => Object.entries(docLimits(doc)).some(([field, max]) => plainLength(documentDrafts.value[doc.id]?.[field]) > max)
const saveDocument = (doc, status) => docOverLimit(doc) ? null : router.put(route('alp.documents.update', [props.cycle.id, doc.id]), { content: documentDrafts.value[doc.id], status }, { preserveScroll: true })

const blankActivity = () => ({ title: '', activity_type: 'regular', semester: '', start_date: '', start_time: '', end_date: '', end_time: '', learning_outcomes: '', target_participants: '', venue: '', is_off_campus: false, budget_amount: '', resources_needed: '', risk_level: 'low', risk_data: { hazards: [], controls: [], emergency_plan: '', responsible_person: '' }, consent_required: true })
const activityForm = useForm(blankActivity())
const editingActivityId = ref(null)
// "Save & add another" keeps the fields advisers repeat from entry to entry (type, semester, venue, risk owner).
const KEEP_ON_ADD_ANOTHER = ['activity_type', 'semester', 'venue']
const saveActivity = (addAnother = false) => {
  const opts = {
    preserveScroll: true,
    onSuccess: () => {
      const keep = addAnother && !editingActivityId.value ? { ...Object.fromEntries(KEEP_ON_ADD_ANOTHER.map(k => [k, activityForm[k]])), responsible_person: activityForm.risk_data.responsible_person } : null
      editingActivityId.value = null
      activityForm.defaults(blankActivity()).reset()
      if (keep) {
        KEEP_ON_ADD_ANOTHER.forEach(k => { activityForm[k] = keep[k] })
        activityForm.risk_data = { ...activityForm.risk_data, responsible_person: keep.responsible_person }
      }
    },
    onError: errs => Swal.fire('Cannot save activity', Object.values(errs)[0] || 'Please check the form.', 'error'),
  }
  return editingActivityId.value
    ? activityForm.put(route('alp.activities.update', [props.cycle.id, editingActivityId.value]), opts)
    : activityForm.post(route('alp.activities.store', props.cycle.id), opts)
}
const editActivity = (activity) => {
  editingActivityId.value = activity.id
  Object.assign(activityForm, {
    title: activity.title, activity_type: activity.activity_type, semester: activity.semester || '',
    start_date: activity.start_date, start_time: activity.start_time ? String(activity.start_time).slice(0, 5) : '', end_date: activity.end_date, end_time: activity.end_time ? String(activity.end_time).slice(0, 5) : '',
    learning_outcomes: activity.learning_outcomes || '', target_participants: activity.target_participants || '', venue: activity.venue || '', is_off_campus: !!activity.is_off_campus,
    budget_amount: activity.budget_amount ?? '', resources_needed: activity.resources_needed || '', risk_level: activity.risk_level || 'low',
    risk_data: { hazards: [], controls: [], emergency_plan: '', responsible_person: '', ...(activity.risk_data || {}) }, consent_required: !!activity.consent_required,
  })
  window.scrollTo({ top: 0, behavior: 'smooth' })
}
const cancelEditActivity = () => { editingActivityId.value = null; activityForm.defaults(blankActivity()).reset(); activityForm.clearErrors() }
const removeActivity = async (activity) => (await confirmDelete(`Delete "${activity.title}" from the calendar?`, { title: 'Delete activity?', confirmText: 'Delete' })) && router.delete(route('alp.activities.destroy', [props.cycle.id, activity.id]), { preserveScroll: true })
const draftActivityCount = computed(() => props.cycle.activities.filter(a => ['draft', 'returned'].includes(a.status)).length)
const submitAllActivities = () => postAction(route('alp.activities.submit-all', props.cycle.id), {})
const canPlanActivities = computed(() => props.abilities.manage && props.cycle.status !== 'closed')
const activityAction = async (activity, action) => {
  let remarks = null
  if (action === 'return' || action === 'complete') {
    remarks = await promptReason({ title: action === 'return' ? 'Return remarks' : 'Completion highlights', label: 'Remarks / completion highlights', required: false })
    if (remarks === null) return
  }
  if (action === 'approve') return signPost('Sign & approve', route('alp.activities.action', [props.cycle.id, activity.id]), { action, remarks })
  return postAction(route('alp.activities.action', [props.cycle.id, activity.id]), { action, remarks })
}

const financeForm = useForm({ activity_id: '', transaction_date: '', entry_type: 'expense', category: '', description: '', amount: '', source: '', receipt_base64: null })
const financeCategoryOptions = computed(() => FINANCE_CATEGORIES[financeForm.entry_type] || [])
const setReceipt = async (event) => { const file = event.target.files?.[0]; if (file) financeForm.receipt_base64 = await new Promise((resolve, reject) => { const reader = new FileReader(); reader.onload = () => resolve(reader.result); reader.onerror = reject; reader.readAsDataURL(file) }) }
const saveFinance = () => financeForm.post(route('alp.finances.store', props.cycle.id), { preserveScroll: true, onSuccess: () => financeForm.reset() })

const reportStamp = computed(() => props.cycle.reports.map(report => `${report.id}:${report.status}:${report.updated_at}`).join('|'))
const approvedCertificateIds = computed(() => new Set(props.certificates.rows.filter(row => row.status === 'approved').map(row => row.membership_id)))
const activeMembers = computed(() => props.cycle.memberships.filter(item => item.status === 'active'))
const workflowActions = computed(() => {
  const status = props.cycle.status
  const actions = []
  if (props.abilities.manage && ['draft', 'returned'].includes(status)) actions.push(['submit', 'Submit package'])
  if (props.abilities.coordinate && status === 'pending_coordinator') actions.push(['review', 'Sign as reviewed'])
  if (props.abilities.recommend && status === 'reviewed') actions.push(['recommend', 'Sign & recommend'])
  if (props.abilities.approve && status === 'recommended') actions.push(['approve', 'Sign & accredit'])
  if (props.abilities.lateRecommend) actions.push(['late_recommend', 'Sign recommendation'])
  if (props.abilities.return) actions.push(['return', 'Return'])
  if (props.abilities.manage && status === 'accredited') actions.push(['close', 'Close year'])
  return actions
})

const awaitingMySignature = computed(() => workflowActions.value.some(([action]) => ['review', 'recommend', 'approve'].includes(action)))

const financeStats = computed(() => [
  ['Opening', props.financialSummary.opening],
  ['Income', props.financialSummary.income],
  ['Expenses', props.financialSummary.expenses],
  ['Turnover', props.financialSummary.turnover],
  ['Available', props.financialSummary.available],
])

const TH = 'px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider whitespace-nowrap'
const TD = 'px-4 py-3 text-sm text-slate-600 align-top'
</script>

<template>
  <Head :title="`${cycle.program.code} · ALP`" />
  <AdminLayout :title="cycle.program.name">
    <div class="space-y-6">
      <AppPageHeader
        data-help="alp-club-header"
        hero
        :title="cycle.program.name"
        :subtitle="`${cycle.school_year.name} · Adviser: ${cycle.adviser?.name || 'Unassigned'} · Coordinator: ${cycle.coordinator?.name || 'Unassigned'}`"
        :breadcrumb="[{ label: 'Alternative Learning Program', href: route('alp.index') }, { label: cycle.program.code }]"
      >
        <template #actions>
          <AppBadge :color="statusColor(cycle.status)">{{ label(cycle.status) }}</AppBadge>
          <AppButton data-help="alp-qms-package" as="a" :href="route('alp.cycles.package', cycle.id)" target="_blank" variant="secondary">
            <DocumentArrowDownIcon class="h-4 w-4" />
            QMS package
          </AppButton>
          <AppButton
            v-for="action in workflowActions"
            :key="action[0]"
            :loading="gate.loading"
            @click="transition(action[0])"
          >
            {{ action[1] }}
          </AppButton>
        </template>
      </AppPageHeader>

      <div v-if="!hasPin && (abilities.approve || abilities.recommend || abilities.coordinate || abilities.certify || abilities.activityApprove)" class="rounded-xl border border-warning-200 bg-warning-50 p-4">
        <p class="text-sm font-medium text-warning-800">Set your signature PIN to sign ALP approvals</p>
        <p class="text-xs text-warning-700">Reviewing, recommending, accrediting, certifying and approving are signed with your PIN or passkey. Set it up in Profile → Digital Signature.</p>
      </div>
      <p v-else-if="!signatureUri && (abilities.approve || abilities.recommend || abilities.coordinate || abilities.certify || abilities.activityApprove)" class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs text-slate-600">No signature image is on file, so the forms will show your name and date without a signature. Add one in Profile → Digital Signature.</p>

      <p v-if="awaitingMySignature" class="rounded-xl border border-indigo-200 bg-indigo-50 p-3 text-sm text-indigo-900">This package is waiting for your signature. Check the QMS package and the QMS Forms tab first. Nothing changes until you sign.</p>

      <AlpActivityFormEditor
        :show="formEditor.show"
        :cycle-id="cycle.id"
        :activity="formEditor.activity"
        :kind="formEditor.kind"
        @close="formEditor.show = false"
        @saved="afterFormSaved"
        @sign="signFromEditor"
      />

      <DigitalSignaturePin
        :show="gate.show"
        :has-pin="hasPin"
        :signature-uri="signatureUri"
        :loading="gate.loading"
        :server-error="gate.error"
        :confirm-label="gate.label"
        @confirm="confirmSign"
        @cancel="gate.show = false"
      />

      <AppTabs v-model="activeGroup" :tabs="groupTabs" data-help="alp-club-tabs">
      <AppTabs v-if="currentGroup.tabs.length > 1" v-model="activeTab" :tabs="currentGroup.tabs" variant="pills" data-help="alp-club-subtabs" />
      <template v-if="activeTab === 'overview'">
        <div class="space-y-5">
        <div class="grid gap-5 lg:grid-cols-3">
          <AppCard title="Program profile" class="lg:col-span-2">
            <form class="mt-4 space-y-4" @submit.prevent="saveProgram">
              <AppInput v-model="programForm.name" label="Program name" :disabled="!abilities.manage" />
              <div>
                <AppInput v-model="programForm.head_officer_title" label="Head officer title on printed forms" placeholder="ALP President" :disabled="!abilities.manage" maxlength="60" />
                <p class="mt-1 text-xs text-slate-500">Leave blank for "ALP President". Use e.g. "Prime Minister" if this club's leader is titled that; an officer with exactly this position is then recognised and printed automatically.</p>
              </div>
              <AppTextarea v-model="programForm.nature" label="Nature and description" :disabled="!abilities.manage" :rows="3" />
              <AppTextarea v-model="programForm.mission" label="Mission" :disabled="!abilities.manage" :rows="3" />
              <div class="space-y-2">
                <p class="text-xs font-medium text-slate-600">Objectives</p>
                <div v-for="(_, index) in programForm.objectives" :key="index" class="flex gap-2">
                  <AppInput v-model="programForm.objectives[index]" :disabled="!abilities.manage" :placeholder="`Objective ${index + 1}`" class="min-w-0 flex-1" />
                  <AppIconButton intent="remove" v-if="abilities.manage && programForm.objectives.length > 1" label="Remove objective" @click="programForm.objectives.splice(index, 1)" />
                </div>
              </div>
              <div v-if="abilities.manage" class="flex flex-wrap justify-between gap-2">
                <AppButton type="button" variant="ghost" size="sm" @click="programForm.objectives.push('')">Add objective</AppButton>
                <AppButton type="submit" :loading="programForm.processing">Save profile</AppButton>
              </div>
            </form>
          </AppCard>
          <AppCard title="Accreditation checklist" data-help="alp-club-checklist">
            <div class="space-y-3">
              <div v-for="item in checklist" :key="item.key" class="flex gap-2.5 text-sm">
                <CheckCircleIcon v-if="item.complete" class="h-5 w-5 flex-none text-success-500" />
                <ExclamationTriangleIcon v-else class="h-5 w-5 flex-none text-warning-500" />
                <div><p class="font-medium text-slate-800">{{ item.label }}</p><p v-if="item.detail" class="text-xs text-slate-500">{{ item.detail }}</p></div>
              </div>
            </div>
          </AppCard>
        </div>
        <div v-if="yearEndDeficiencies.length" class="rounded-xl border border-warning-200 bg-warning-50 p-5">
          <h2 class="font-heading text-sm font-semibold text-warning-900">Year-end requirements still open</h2>
          <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-warning-800"><li v-for="item in yearEndDeficiencies" :key="item">{{ item }}</li></ul>
        </div>
        <AppCard title="Connected services">
          <div class="flex flex-wrap gap-2">
            <AppButton v-for="item in integrationLinks" :key="item.label" as="a" :href="item.href" variant="secondary" size="sm">
              {{ item.label }} <ArrowTopRightOnSquareIcon class="h-4 w-4" />
            </AppButton>
          </div>
        </AppCard>
        </div>
      </template>

      <template v-else-if="activeTab === 'members'">
        <div class="space-y-5">
        <AppCard v-if="abilities.manage && ['draft', 'returned'].includes(cycle.status)" title="Add enrolled scholars" subtitle="Search the current school-year enrollment by name or PSHS ID.">
          <div class="flex gap-2">
            <SearchInput v-model="search" placeholder="Search name or PSHS ID" @search="findStudents" />
            <AppButton :loading="searching" aria-label="Search scholars" @click="findStudents"><MagnifyingGlassIcon class="h-5 w-5" /></AppButton>
          </div>
          <div v-if="searchResults.length" class="mt-3 max-h-56 overflow-auto rounded-xl ring-1 ring-slate-200/70">
            <label v-for="student in searchResults" :key="student.student_id" class="flex items-center gap-3 border-b border-slate-100 px-3 py-2.5 text-sm last:border-0 hover:bg-slate-50">
              <input v-model="selectedStudents" type="checkbox" :value="student.student_id" :disabled="!!student.assigned_program" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
              <span class="min-w-0 flex-1 text-slate-700">{{ student.name }} · Grade {{ student.grade_level }} {{ student.section }}</span>
              <span v-if="student.assigned_program" class="text-xs text-danger-600">Already in {{ student.assigned_program }}</span>
            </label>
          </div>
          <AppButton v-if="selectedStudents.length" class="mt-3" @click="addMembers">Add {{ selectedStudents.length }} member(s)</AppButton>
        </AppCard>

        <AppCard :padded="false" :title="`Membership roster (${activeMembers.length})`">
          <div v-if="classListProgress.total" class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-4 py-3">
            <div class="min-w-[12rem]">
              <p class="text-sm font-semibold text-slate-800">Class list e-signatures</p>
              <p class="text-xs text-slate-500">{{ classListProgress.signed }} of {{ classListProgress.total }} members signed</p>
              <div class="mt-2 h-1.5 w-48 max-w-full rounded-full bg-slate-100"><div class="h-1.5 rounded-full bg-success-500" :style="{ width: classListPct + '%' }"></div></div>
            </div>
            <AppButton v-if="abilities.manage && classListProgress.total > classListProgress.signed" size="sm" variant="secondary" :loading="reminding" @click="remindUnsigned">Remind unsigned</AppButton>
          </div>
          <AppTable :is-empty="cycle.memberships.length === 0" :skeleton-cols="6" :card="false">
            <template #head><tr><th :class="TH">Scholar</th><th :class="TH">Grade/Section</th><th :class="TH">Class list</th><th :class="TH">Consent</th><th :class="TH">Accountability</th><th :class="TH">Actions</th></tr></template>
            <tr v-for="member in cycle.memberships" :key="member.id" class="hover:bg-indigo-50/40">
              <td :class="TD"><p class="font-medium text-slate-800">{{ member.student?.full_name }}</p></td>
              <td :class="TD">Grade {{ member.enrollment?.grade_level }} {{ member.enrollment?.section?.sectionname }}</td>
              <td :class="TD">
                <span v-if="member.status !== 'active'" class="text-slate-400">—</span>
                <AppBadge v-else :color="member.class_list_signed ? 'green' : 'amber'">{{ member.class_list_signed ? 'Signed' : 'Not yet' }}</AppBadge>
              </td>
              <td :class="TD">
                <AppBadge :color="statusColor(member.consent_status)">{{ label(member.consent_status) }}</AppBadge>
                <div v-if="abilities.manage" class="mt-2 flex flex-wrap gap-1.5">
                  <select :value="member.consent_status" class="rounded-lg border border-slate-200 bg-white px-2 py-1 text-xs focus:outline-none focus:ring-2 focus:ring-indigo-500/25" @change="setConsent(member, $event.target.value)"><option>pending</option><option>received</option><option>declined</option></select>
                  <label class="cursor-pointer rounded-lg border border-slate-200 bg-white px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50" :class="{ 'opacity-50 pointer-events-none': consentUploadingId === member.id }">{{ consentUploadingId === member.id ? 'Uploading…' : 'Upload' }}<input class="hidden" type="file" accept="application/pdf,image/jpeg,image/png" :disabled="consentUploadingId === member.id" @change="updateConsent(member, $event)" /></label>
                  <a v-if="member.consent_file_id" :href="route('alp.files.show', [cycle.id, member.consent_file_id])" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-slate-200 bg-white px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50">View</a>
                </div>
              </td>
              <td :class="TD"><span :class="member.accountability ? 'text-danger-600' : 'text-success-600'">{{ member.accountability || 'Clear' }}</span></td>
              <td :class="TD"><div class="flex flex-wrap gap-1.5"><AppButton v-if="abilities.manage" size="sm" variant="ghost" @click="setAccountability(member)">Accountability</AppButton><AppButton as="a" :href="route('alp.members.consent-form.pdf', [cycle.id, member.id])" target="_blank" size="sm" variant="secondary">Consent Form</AppButton><AppButton v-if="approvedCertificateIds.has(member.id)" as="a" :href="route('alp.members.certificate', [cycle.id, member.id])" target="_blank" size="sm" variant="secondary">Certificate</AppButton><AppIconButton intent="remove" v-if="abilities.manage && ['draft', 'returned'].includes(cycle.status)" label="Remove member" @click="removeMember(member)" /></div></td>
            </tr>
            <template #mobileCard>
              <div v-for="member in cycle.memberships" :key="member.id" class="space-y-2 p-4">
                <div class="flex items-start justify-between gap-2"><div><p class="text-sm font-semibold text-slate-800">{{ member.student?.full_name }}</p><p class="text-xs text-slate-500">Grade {{ member.enrollment?.grade_level }} {{ member.enrollment?.section?.sectionname }}</p></div><AppBadge :color="statusColor(member.consent_status)">{{ label(member.consent_status) }}</AppBadge></div>
                <p v-if="member.status === 'active'" class="text-xs"><AppBadge :color="member.class_list_signed ? 'green' : 'amber'">Class list: {{ member.class_list_signed ? 'Signed' : 'Not yet' }}</AppBadge></p>
                <p class="text-xs" :class="member.accountability ? 'text-danger-600' : 'text-success-600'">Accountability: {{ member.accountability || 'Clear' }}</p>
                <div class="flex flex-wrap gap-1.5 pt-1"><AppButton v-if="abilities.manage" size="sm" variant="ghost" @click="setAccountability(member)">Accountability</AppButton><AppButton as="a" :href="route('alp.members.consent-form.pdf', [cycle.id, member.id])" target="_blank" size="sm" variant="secondary">Consent Form</AppButton><AppButton v-if="approvedCertificateIds.has(member.id)" as="a" :href="route('alp.members.certificate', [cycle.id, member.id])" target="_blank" size="sm" variant="secondary">Certificate</AppButton><AppButton v-if="abilities.manage && ['draft', 'returned'].includes(cycle.status)" size="sm" variant="danger" @click="removeMember(member)">Remove</AppButton></div>
              </div>
            </template>
            <template #empty><EmptyState title="No members assigned" /></template>
          </AppTable>
        </AppCard>

        <AppCard title="Officers and Registrar certification">
          <form v-if="abilities.manage && ['draft', 'returned'].includes(cycle.status)" class="grid gap-3 sm:grid-cols-4" @submit.prevent="saveOfficer">
            <AppSelect v-model="officerForm.membership_id" label="Member" required placeholder="Select member" class="sm:col-span-2"><option v-for="member in activeMembers" :key="member.id" :value="member.id">{{ member.student?.full_name }}</option></AppSelect>
            <AppInput v-model="officerForm.position" label="Position" required />
            <AppButton type="submit" :loading="officerForm.processing" class="self-end">Save officer</AppButton>
            <label class="flex cursor-pointer items-center gap-2 text-sm text-slate-700 sm:col-span-4">
              <input v-model="officerForm.is_president" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
              Signs as {{ headOfficer.title }} <span class="text-xs text-slate-500">(use when the head officer's position doesn't match, e.g. Editor-in-Chief)</span>
            </label>
          </form>
          <p v-if="headOfficer.name" class="mt-3 text-xs text-slate-500">Forms will print <span class="font-medium text-slate-700">{{ headOfficer.name }}</span> as {{ headOfficer.title }}.</p>
          <p v-else-if="cycle.officers.length" class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">No officer is set as {{ headOfficer.title }}, so the forms will print a blank line. Tick "Signs as {{ headOfficer.title }}" for the head officer, or give that officer the position "{{ headOfficer.title }}" exactly.</p>
          <div v-if="cycle.officers.length" class="mt-4 divide-y divide-slate-100">
            <div v-for="officer in cycle.officers" :key="officer.id" class="flex flex-wrap items-center gap-3 py-3 text-sm">
              <div class="min-w-0 flex-1"><p class="font-medium text-slate-800">{{ officer.membership?.student?.full_name }} — {{ officer.position }}<AppBadge v-if="officer.id === headOfficer.officer_id" color="indigo" class="ml-2">Signs as {{ headOfficer.title }}</AppBadge></p><p class="text-xs text-slate-500">{{ [remarkLabel(officer.registrar_remark), officer.certification_remarks].filter(Boolean).join(' — ') || 'Awaiting Registrar review' }}</p></div>
              <AppBadge :color="statusColor(officer.registrar_status)">{{ label(officer.registrar_status) }}</AppBadge>
              <template v-if="abilities.certify"><select :value="remarkDrafts[officer.id] ?? officer.registrar_remark ?? ''" class="rounded-lg border border-slate-200 bg-white px-2 py-1.5 text-xs focus:outline-none focus:ring-2 focus:ring-indigo-500/25" aria-label="Registrar remarks" @change="remarkDrafts[officer.id] = $event.target.value"><option value="" disabled>Remarks…</option><option v-for="r in REGISTRAR_REMARKS" :key="r.value" :value="r.value">{{ r.label }}</option></select><AppButton size="sm" @click="certify(officer)">Save remark</AppButton></template>
              <template v-if="editable && replacingOfficerId !== officer.id">
                <AppButton size="sm" variant="secondary" @click="startReplace(officer)">Replace</AppButton>
                <AppButton size="sm" variant="ghost" @click="removeOfficer(officer)">Remove</AppButton>
              </template>
              <form v-if="editable && replacingOfficerId === officer.id" class="flex basis-full flex-wrap items-end gap-2 rounded-xl bg-slate-50/80 p-3 ring-1 ring-slate-200/70" @submit.prevent="replaceOfficer(officer)">
                <AppSelect v-model="replacementId" :label="`New ${officer.position}`" required placeholder="Select member" class="min-w-56 flex-1"><option v-for="member in replacementCandidates" :key="member.id" :value="member.id">{{ member.student?.full_name }}</option></AppSelect>
                <AppButton type="submit" size="sm" :disabled="!replacementId">Replace officer</AppButton>
                <AppButton type="button" size="sm" variant="ghost" @click="cancelReplace">Cancel</AppButton>
                <p class="basis-full text-xs text-slate-500">The new officer takes over this position and needs a fresh Registrar certification.</p>
              </form>
            </div>
          </div>
          <EmptyState v-else title="No officers assigned" />
        </AppCard>
        </div>
      </template>

      <template v-else-if="activeTab === 'forms'">
        <div v-if="officerSignatureStatus.summary.total" class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3">
          <div>
            <p class="text-sm font-semibold text-slate-900">Officer e-signatures</p>
            <p class="text-xs text-slate-500">{{ officerSignatureStatus.summary.signed }} of {{ officerSignatureStatus.summary.total }} signed by the {{ headOfficer.title }} and Treasurer. These never hold up the adviser's or coordinator's approval.</p>
          </div>
          <AppButton v-if="abilities.manage && officersWaiting" size="sm" variant="secondary" :loading="remindingOfficers" @click="remindOfficers">Remind officers</AppButton>
          <div v-if="officerSignatureStatus.forms.some((f) => officerPills(f.key).some((p) => p.color !== 'green'))" class="flex w-full flex-wrap gap-1.5">
            <template v-for="f in officerSignatureStatus.forms" :key="f.key"><template v-for="p in officerPills(f.key)" :key="f.key + p.slot"><AppBadge v-if="p.color !== 'green'" :color="p.color">{{ f.form_code }} · {{ p.text }}</AppBadge></template></template>
          </div>
        </div>
        <div v-if="cycle.documents.length" class="grid gap-5 xl:grid-cols-2">
          <AppCard v-for="doc in cycle.documents" :key="doc.id" data-help="alp-qms-form">
            <div class="flex items-start justify-between gap-3 border-b border-slate-100 pb-4">
              <div><p class="text-xs font-semibold uppercase tracking-wide text-indigo-600">{{ doc.form_code }}</p><h2 class="font-heading text-sm font-semibold text-slate-900">{{ label(doc.document_type) }}</h2><p class="text-xs text-slate-500">Version {{ doc.version_no }} · Revision {{ doc.revision_no }}</p></div>
              <div class="flex flex-col items-end gap-1">
                <AppBadge :color="statusColor(doc.status)">{{ label(doc.status) }}</AppBadge>
                <AppBadge v-for="p in officerPills('document:' + doc.id)" :key="p.slot" :color="p.color">{{ p.text }}</AppBadge>
              </div>
            </div>
            <div class="mt-4"><ControlledFormEditor v-model="documentDrafts[doc.id]" :disabled="!abilities.manage || !['draft', 'returned'].includes(cycle.status)" :checklists="doc.document_type === 'risk_plan' ? { hazards: riskChecklistItems } : {}" :limits="docLimits(doc)" :rich-keys="richFields[doc.document_type] || []" :order="fieldOrder[doc.document_type] || []" :meta="fieldMeta[doc.document_type] || {}" :radios="radioFields[doc.document_type] || {}" /></div>
            <p v-if="doc.document_type === 'parent_consent'" class="mt-3 text-xs text-slate-500">The Parent Consent Form is printed per member with their name pre-filled. Generate it from the Members &amp; Officers tab.</p>
            <div class="mt-4 flex flex-wrap gap-2">
              <AppButton v-if="doc.document_type === 'parent_consent'" size="sm" variant="secondary" @click="activeTab = 'members'">Go to Members tab</AppButton>
              <AppButton v-else as="a" :href="route('alp.documents.pdf', [cycle.id, doc.id])" target="_blank" variant="secondary" size="sm">Preview PDF</AppButton>
              <template v-if="abilities.manage && ['draft', 'returned'].includes(cycle.status)"><AppButton variant="secondary" size="sm" :disabled="docOverLimit(doc)" @click="saveDocument(doc, 'draft')">Save draft</AppButton><AppButton size="sm" :disabled="docOverLimit(doc)" @click="saveDocument(doc, 'submitted')">Mark submitted</AppButton><p v-if="docOverLimit(doc)" class="basis-full text-xs text-red-600">A section exceeds {{ letterSectionLimit }} characters. Shorten it before saving.</p></template>
            </div>
          </AppCard>
        </div>
        <AppCard v-else><EmptyState title="No QMS forms generated" /></AppCard>
      </template>

      <template v-else-if="activeTab === 'activities'">
        <div class="space-y-5">
        <AppCard v-if="canPlanActivities" data-help="alp-activity-plan" :title="editingActivityId ? 'Edit activity plan' : 'New activity plan'" subtitle="Plan your activities now — you don't need to wait for accreditation. They print on the Calendar of Activities (PSHS-00-F-DSA-30).">
          <form class="grid gap-3 md:grid-cols-2" @submit.prevent="saveActivity(false)">
            <AppInput v-model="activityForm.title" :error="activityForm.errors.title" maxlength="255" label="Activity title" required class="md:col-span-2" />
            <AppSelect v-model="activityForm.activity_type" :error="activityForm.errors.activity_type" label="Activity type" :show-blank="false"><option value="regular">Regular</option><option value="major">Major</option><option value="community_service">Community service</option></AppSelect>
            <AppSelect v-model="activityForm.semester" :error="activityForm.errors.semester" label="Semester" placeholder="Select semester"><option value="1st">1st Semester</option><option value="2nd">2nd Semester</option></AppSelect>
            <AppInput v-model="activityForm.venue" :error="activityForm.errors.venue" maxlength="255" label="Venue" required />
            <label class="flex items-center gap-2 text-sm text-slate-700"><input v-model="activityForm.is_off_campus" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" /> Held outside campus</label>
            <AppInput v-model="activityForm.budget_amount" :error="activityForm.errors.budget_amount" label="Budget (PHP)" type="number" min="0" step="0.01" />
            <AppTextarea v-model="activityForm.resources_needed" :error="activityForm.errors.resources_needed" maxlength="5000" label="Resources needed (materials, logistics)" :rows="2" />
            <AppInput v-model="activityForm.start_date" :error="activityForm.errors.start_date" label="Start date" required type="date" />
            <AppInput v-model="activityForm.end_date" :min="activityForm.start_date || null" :error="activityForm.errors.end_date" label="End date" required type="date" />
            <AppTextarea v-model="activityForm.learning_outcomes" :error="activityForm.errors.learning_outcomes" maxlength="5000" label="Learning outcomes" required :rows="3" />
            <AppTextarea v-model="activityForm.target_participants" :error="activityForm.errors.target_participants" maxlength="2000" label="Target participants" required :rows="3" />
            <AppSelect v-model="activityForm.risk_level" :error="activityForm.errors.risk_level" label="Risk level" :show-blank="false"><option value="low">Low</option><option value="medium">Medium</option><option value="high">High</option></AppSelect>
            <AppInput v-model="activityForm.risk_data.responsible_person" label="Risk owner / responsible person" required />
            <AppTextarea v-model="activityForm.risk_data.emergency_plan" :error="activityForm.errors.risk_data" label="Emergency and control plan" required :rows="2" class="md:col-span-2" />
            <label class="flex items-center gap-2 text-sm text-slate-700"><input v-model="activityForm.consent_required" type="checkbox" class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" /> Parent consent required</label>
            <div class="flex flex-wrap gap-2 md:col-span-2 md:justify-end">
              <AppButton v-if="editingActivityId" type="button" variant="ghost" @click="cancelEditActivity">Cancel</AppButton>
              <AppButton v-if="!editingActivityId" type="button" variant="secondary" :loading="activityForm.processing" @click="saveActivity(true)">Save &amp; add another</AppButton>
              <AppButton type="submit" :loading="activityForm.processing">{{ editingActivityId ? 'Save changes' : 'Save activity' }}</AppButton>
            </div>
          </form>
        </AppCard>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <p class="text-sm text-slate-600">{{ cycle.activities.length }} planned {{ cycle.activities.length === 1 ? 'activity' : 'activities' }}<span v-if="cycle.status !== 'accredited'" class="text-slate-500"> · submitted for approval after accreditation</span></p>
          <div class="flex flex-wrap gap-2">
            <AppButton v-if="abilities.manage && cycle.status === 'accredited' && draftActivityCount" size="sm" @click="submitAllActivities">Submit all drafts ({{ draftActivityCount }})</AppButton>
            <AppButton as="a" :href="route('alp.calendar.index')" size="sm" variant="secondary">All-ALP calendar</AppButton>
            <AppButton v-if="cycle.documents.some(d => d.document_type === 'calendar')" as="a" :href="route('alp.documents.pdf', [cycle.id, cycle.documents.find(d => d.document_type === 'calendar').id])" target="_blank" size="sm" variant="secondary">Calendar PDF (DSA-30)</AppButton>
          </div>
        </div>
        <div v-if="cycle.activities.length" class="grid gap-4 lg:grid-cols-2">
          <AppCard v-for="activity in cycle.activities" :key="activity.id">
            <div class="flex justify-between gap-3"><div><h2 class="font-heading text-sm font-semibold text-slate-800">{{ activity.title }}</h2><p class="text-sm text-slate-500">{{ label(activity.activity_type) }} · {{ date(activity.start_date) }} to {{ date(activity.end_date) }}</p></div><AppBadge :color="statusColor(activity.status)">{{ label(activity.status) }}</AppBadge></div>
            <p class="mt-3 text-sm text-slate-700">{{ activity.learning_outcomes }}</p><p class="mt-2 text-xs text-slate-500">{{ activity.venue }} · Risk: {{ label(activity.risk_level) }}<span v-if="activity.ams_activity_id"> · Synced to AMS #{{ activity.ams_activity_id }}</span></p>
            <div class="mt-4 rounded-lg border border-slate-100 bg-slate-50/70 p-3" data-help="alp-activity-steps">
              <ol class="flex items-center gap-1.5" aria-label="Proposal and report progress">
                <li v-for="(step, i) in formProgress(activity).steps" :key="step.text" class="flex min-w-0 items-center gap-1.5" :class="i < 3 ? 'flex-1' : ''">
                  <span :class="['h-2.5 w-2.5 shrink-0 rounded-full', step.state === 'done' ? 'bg-success-500' : step.state === 'current' ? 'bg-indigo-600 ring-4 ring-indigo-100' : 'bg-slate-200']" />
                  <span :class="['truncate text-[11px]', step.state === 'todo' ? 'text-slate-400' : step.state === 'current' ? 'font-semibold text-slate-800' : 'text-slate-600']">{{ step.text }}</span>
                  <span v-if="i < 3" :class="['h-px min-w-3 flex-1', step.state === 'done' ? 'bg-success-500' : 'bg-slate-200']" />
                </li>
              </ol>
              <p v-if="formProgress(activity).note" class="mt-2 text-xs text-slate-500">{{ formProgress(activity).note }}</p>
              <div class="mt-2.5 flex flex-wrap items-center gap-2" data-help="alp-activity-forms">
                <AppButton size="sm" :variant="formProgress(activity).highlight === 'proposal' ? 'primary' : 'secondary'" @click="openForm(activity, 'proposal')">{{ formProgress(activity).proposalLabel }}</AppButton>
                <AppButton size="sm" :variant="formProgress(activity).highlight === 'report' ? 'primary' : 'secondary'" @click="openForm(activity, 'report')">{{ formProgress(activity).reportLabel }}</AppButton>
                <span v-if="formProgress(activity).proposalNo" class="text-[11px] text-slate-400">AP {{ formProgress(activity).proposalNo }}</span>
              </div>
            </div>
            <div class="mt-3 flex flex-wrap gap-2"><template v-if="abilities.manage && ['draft', 'returned'].includes(activity.status)"><AppButton size="sm" variant="ghost" @click="editActivity(activity)">Edit</AppButton><AppButton size="sm" variant="ghost" @click="removeActivity(activity)">Delete</AppButton></template><AppButton v-if="abilities.manage && cycle.status === 'accredited' && ['draft', 'returned'].includes(activity.status)" size="sm" variant="secondary" @click="activityAction(activity, 'submit')">Submit</AppButton><template v-if="abilities.activityApprove && activity.status === 'submitted'"><AppButton size="sm" variant="success" @click="activityAction(activity, 'approve')">Approve</AppButton><AppButton size="sm" variant="danger" @click="activityAction(activity, 'return')">Return</AppButton></template><AppButton v-if="abilities.manage && activity.status === 'approved'" size="sm" variant="success" @click="activityAction(activity, 'complete')">Complete</AppButton></div>
          </AppCard>
        </div>
        <AppCard v-else><EmptyState title="No activities planned" /></AppCard>
        </div>
      </template>

      <template v-else-if="activeTab === 'attendance'">
        <div class="space-y-5">
        <AppCard title="Print monthly attendance form (PSHS-00-F-DSA-33)">
          <div class="flex flex-wrap items-end gap-3">
            <label class="block"><span class="mb-1 block text-xs font-medium text-slate-600">Month</span><input v-model="attendanceMonth" type="month" class="app-input" /></label>
            <AppButton as="a" :href="attendanceGridPdfUrl" target="_blank" variant="secondary">Preview PDF</AppButton>
          </div>
        </AppCard>
        <AppCard>
          <AlpAttendanceGrid :cycle-id="cycle.id" :can-edit="abilities.manage" />
        </AppCard>
        <AppCard :padded="false" title="Attendance summary">
          <AppTable :is-empty="attendanceSummary.length === 0" :skeleton-cols="5" :card="false">
            <template #head><tr><th :class="TH">Member</th><th :class="TH">Sessions</th><th :class="TH">Present</th><th :class="TH">Absent</th><th :class="TH">Tardy/Cutting</th></tr></template>
            <tr v-for="row in attendanceSummary" :key="row.membership_id" class="hover:bg-indigo-50/40"><td :class="TD" class="font-medium text-slate-800">{{ row.name }}</td><td :class="TD">{{ row.sessions }}</td><td :class="TD">{{ row.present }}</td><td :class="TD">{{ row.absent }}</td><td :class="TD">{{ row.tardy }} / {{ row.cutting }}</td></tr>
            <template #empty><EmptyState title="No attendance data" /></template>
          </AppTable>
        </AppCard>
        </div>
      </template>

      <template v-else-if="activeTab === 'awards'">
        <AlpAwards :cycle-id="cycle.id" :awards="awards" :options="awardOptions" :members="activeMembers" :club-name="cycle.program.name" :can-manage="abilities.manage" />
      </template>

      <template v-else-if="activeTab === 'anecdotals'">
        <AlpAnecdotals :cycle-id="cycle.id" :rows="anecdotals" :members="activeMembers" :is-adviser="isAdviser" @sign="e => signPost('Sign and send', e.url, e.data, e.done)" />
      </template>

      <template v-else-if="activeTab === 'certificates'">
        <AlpCertificates :cycle-id="cycle.id" :certificates="certificates" @sign="signPost('Sign certificates', route('alp.certificates.sign', cycle.id))" />
      </template>

      <template v-else-if="activeTab === 'notices'">
        <AlpNotices :cycle-id="cycle.id" :school-year-id="cycle.school_year_id" :club-name="cycle.program?.name" :can-post="abilities.manage" />
      </template>

      <template v-else-if="activeTab === 'finance'">
        <div class="space-y-5">
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5"><AppCard v-for="item in financeStats" :key="item[0]"><p class="text-xs font-medium text-slate-500">{{ item[0] }}</p><p class="mt-1 font-heading text-xl font-semibold text-slate-900">{{ money(item[1]) }}</p></AppCard></div>
        <AppCard v-if="abilities.manage" title="Record transaction">
          <form class="grid gap-3 md:grid-cols-3" @submit.prevent="saveFinance"><AppInput v-model="financeForm.transaction_date" label="Transaction date" required type="date" /><AppSelect v-model="financeForm.entry_type" label="Entry type" :show-blank="false" @update:model-value="financeForm.category = ''"><option value="opening_balance">Opening balance</option><option value="income">Income</option><option value="expense">Expense</option><option value="turnover">Turnover</option></AppSelect><AppSelect v-if="financeCategoryOptions.length" v-model="financeForm.category" label="Financial Report bucket" placeholder="Select bucket"><option v-for="opt in financeCategoryOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option></AppSelect><AppInput v-model="financeForm.amount" label="Amount" required type="number" step="0.01" min="0" /><AppInput v-model="financeForm.description" label="Description" required class="md:col-span-2" /><div><label class="mb-1 block text-xs font-medium text-slate-600">Receipt</label><input type="file" accept="application/pdf,image/jpeg,image/png" class="block w-full rounded-lg border border-slate-200 bg-white text-sm text-slate-600 file:mr-3 file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-xs file:font-medium file:text-slate-700 hover:file:bg-slate-200" @change="setReceipt" /></div><AppButton type="submit" :loading="financeForm.processing" class="md:col-start-3 md:justify-self-end">Post entry</AppButton></form>
        </AppCard>
        <AppCard :padded="false" title="Financial entries">
          <AppTable :is-empty="cycle.financial_entries.length === 0" :skeleton-cols="5" :card="false">
            <template #head><tr><th :class="TH">Date</th><th :class="TH">Type</th><th :class="TH">Description</th><th :class="`${TH} text-right`">Amount</th><th class="w-12 px-4 py-3"><span class="sr-only">Actions</span></th></tr></template>
            <tr v-for="entry in cycle.financial_entries" :key="entry.id" class="hover:bg-indigo-50/40"><td :class="TD">{{ date(entry.transaction_date) }}</td><td :class="TD"><AppBadge :color="statusColor(entry.entry_type)">{{ label(entry.entry_type) }}</AppBadge></td><td :class="TD">{{ entry.description }}</td><td :class="`${TD} text-right font-medium text-slate-800`">{{ money(entry.amount) }}</td><td class="px-4 py-3">
    <AppActionCell>
      <AppIconButton intent="delete" v-if="abilities.manage && entry.status === 'posted'" label="Delete entry" @click="router.delete(route('alp.finances.destroy', [cycle.id, entry.id]), { preserveScroll: true })" />
    </AppActionCell>
  </td></tr>
            <template #empty><EmptyState title="No financial entries" /></template>
          </AppTable>
        </AppCard>
        </div>
      </template>

      <template v-else-if="activeTab === 'reports'">
        <div class="space-y-5">
        <AlpReportPrepare v-if="abilities.manage" data-help="alp-report-prepare" :cycle-id="cycle.id" :school-year="cycle.school_year?.name" :periods="reportPeriods" :remark-options="reportRemarks"
          :has-ledger="cycle.financial_entries.length > 0" :is-adviser="isAdviser" :stamp="reportStamp" @sign="e => signPost(e.label, e.url, e.data, e.done)" />
        <div v-if="cycle.reports.length" class="grid gap-4 lg:grid-cols-2"><AppCard v-for="report in cycle.reports" :key="report.id"><div class="flex justify-between gap-3"><div><h2 class="font-heading text-sm font-semibold text-slate-800">{{ label(report.report_type) }}</h2><p class="text-sm text-slate-500">{{ report.subject || report.period }}</p></div><AppBadge :color="statusColor(report.status)">{{ label(report.status) }}</AppBadge></div><ol v-if="reportSigning[report.id] && report.status !== 'draft'" class="mt-3 space-y-1.5"><li v-for="(step, i) in reportSigning[report.id].stages" :key="step.stage" class="flex items-start gap-2 text-xs"><span :class="['mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded-full text-[10px] font-semibold', step.state === 'signed' ? 'bg-success-100 text-success-700' : step.state === 'next' && report.status === 'submitted' ? 'bg-warning-100 text-warning-700' : 'bg-slate-100 text-slate-500']">{{ i + 1 }}</span><span class="min-w-0 flex-1 text-slate-700">{{ step.label }} · <span class="text-slate-500">{{ step.name || 'No one assigned' }}</span></span><span class="shrink-0 text-slate-500">{{ step.state === 'signed' ? date(step.signed_at) : step.state === 'next' && report.status === 'submitted' ? 'Their turn' : 'Waiting' }}</span></li></ol><div class="mt-4 flex gap-2"><AppButton as="a" :href="route('alp.reports.pdf', [cycle.id, report.id])" target="_blank" size="sm" variant="secondary">PDF</AppButton><AppButton v-if="reportSigning[report.id]?.canSign" size="sm" variant="success" @click="signPost('Sign report', route('alp.reports.approve', [cycle.id, report.id]))">Sign</AppButton><AppButton v-else-if="!reportSigning[report.id] && (abilities.coordinate || abilities.approve) && report.status === 'submitted'" size="sm" variant="success" @click="signPost('Sign & approve', route('alp.reports.approve', [cycle.id, report.id]))">Approve</AppButton></div></AppCard></div>
        <AppCard v-else><EmptyState title="No reports prepared" /></AppCard>
        </div>
      </template>

      <template v-else>
        <AppCard :padded="false" title="Immutable activity trail">
          <AppTable :is-empty="cycle.activity_logs.length === 0" :skeleton-cols="3" :card="false">
            <template #head><tr><th :class="TH">Date and time</th><th :class="TH">Action</th><th :class="TH">Actor</th></tr></template>
            <tr v-for="log in cycle.activity_logs" :key="log.id" class="hover:bg-indigo-50/40"><td :class="TD">{{ new Date(log.created_at).toLocaleString('en-PH') }}</td><td :class="TD" class="font-medium text-slate-800">{{ label(log.action) }}</td><td :class="TD">{{ log.actor?.name || 'System' }}</td></tr>
            <template #empty><EmptyState title="No activity recorded" /></template>
          </AppTable>
        </AppCard>
      </template>
      </AppTabs>
    </div>
  </AdminLayout>
</template>

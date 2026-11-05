<script setup>
import { ref, computed, watch, nextTick } from "vue"
import { Head, router, usePage } from "@inertiajs/vue3"
import AdminLayout from "@/Layouts/AdminLayout.vue"
import AppFilterBar from "@/Components/AppFilterBar.vue"
import AppSelect from "@/Components/AppSelect.vue"
import AppInput from "@/Components/AppInput.vue"
import AppTextarea from "@/Components/AppTextarea.vue"
import AppButton from "@/Components/AppButton.vue"
import AppIconButton from "@/Components/AppIconButton.vue"
import AppTable from "@/Components/AppTable.vue"
import AppModal from "@/Components/AppModal.vue"
import EmptyState from "@/Components/EmptyState.vue"
import AppBadge from "@/Components/AppBadge.vue"
import {
  PlusIcon, PencilSquareIcon, TrashIcon, XMarkIcon, DocumentTextIcon, PhotoIcon, LinkIcon,
  ArrowUpTrayIcon, UsersIcon, InformationCircleIcon,
} from "@heroicons/vue/24/outline"
import Swal from "sweetalert2"
import axios from "axios"
import { useSubmit } from "@/Composables/useSubmit"
import { confirmDelete } from "@/Composables/useConfirm.js"
import AppActionCell from '@/Components/AppActionCell.vue'
import TargetBoard from '@/Components/Accomplishments/TargetBoard.vue'
import ProgressReportsPanel from '@/Components/Accomplishments/ProgressReportsPanel.vue'

const props = defineProps({
  accomplishments: Array,
  ipcrPlans:       { type: Array, default: () => [] },
  v2Items:         { type: Array, default: () => [] },
  targets:         { type: Array, default: () => [] },
  progressReports: { type: Array, default: () => [] },
  committeeUpdates:{ type: Array, default: () => [] },
  months:          Array,
  selectedMonth:   String,
})

const page = usePage()
const { isSubmitting, submit } = useSubmit()

// ─── Month filter ────────────────────────────────────────────────────────────
const filterMonth = ref(props.selectedMonth ?? "")

function applyFilter() {
  router.get(route("my-accomplishments.index"), { month: filterMonth.value || undefined }, { preserveState: true })
}

function onMonthChange(val) {
  filterMonth.value = val
  applyFilter()
}

// ─── Add / Edit modal ────────────────────────────────────────────────────────
const showModal    = ref(false)
const editingId    = ref(null)
const form         = ref({ link: "", accomplishment_date: "", description: "", quantity: "", milestone_id: "" })
const view         = ref("diary") // diary | targets | reports
const reportsOwed = computed(() => props.progressReports.flatMap(r => r.cycles).filter(c => ['due', 'overdue', 'needs_action'].includes(c.state)).length)
const formErrors   = ref({})

function linkKeyOf(acc) {
  if (acc.ipcr_v2_core_item_id)    return "core:" + acc.ipcr_v2_core_item_id
  if (acc.ipcr_v2_support_item_id) return "support:" + acc.ipcr_v2_support_item_id
  if (acc.ipcr_plan_id)            return "plan:" + acc.ipcr_plan_id
  return ""
}

function linkPayload(key) {
  const out = { ipcr_plan_id: null, ipcr_v2_core_item_id: null, ipcr_v2_support_item_id: null }
  const [type, id] = String(key || "").split(":")
  if (!id) return out
  if (type === "core")    out.ipcr_v2_core_item_id = Number(id)
  if (type === "support") out.ipcr_v2_support_item_id = Number(id)
  if (type === "plan")    out.ipcr_plan_id = Number(id)
  return out
}

const coreItems    = computed(() => props.v2Items.filter(i => i.kind === "core"))
const supportItems = computed(() => props.v2Items.filter(i => i.kind === "support"))

const selectedV2Item = computed(() => props.v2Items.find(i => i.key === form.value.link) ?? null)
const milestoneOptions = computed(() => selectedV2Item.value?.milestones ?? [])

// A milestone belongs to one item: changing the linked item clears it.
watch(() => form.value.link, (now, was) => { if (now !== was) form.value.milestone_id = "" })

const dateOutsidePeriod = computed(() => {
  const it = selectedV2Item.value
  const d  = form.value.accomplishment_date
  if (!it || !d || !it.period_start || !it.period_end) return false
  return d < it.period_start || d > it.period_end
})

const periodHint = computed(() => {
  const it = selectedV2Item.value
  if (!it) return null
  return "Rating period: " + fmtDate(it.period_start) + " – " + fmtDate(it.period_end)
})

function openAdd() {
  editingId.value  = null
  form.value       = { link: "", accomplishment_date: today(), description: "", quantity: "", milestone_id: "" }
  formErrors.value = {}
  showModal.value  = true
}

// Opened from the "By target" board, already pointing at a target (and optionally one of its milestones).
function openAddFor(itemKey, milestoneId = "") {
  openAdd()
  form.value.link = itemKey
  // the link watcher clears milestone_id on the next tick, so set it after that
  nextTick(() => { form.value.milestone_id = milestoneId ? String(milestoneId) : "" })
}

function openEdit(acc) {
  editingId.value  = acc.id
  form.value       = {
    link:                linkKeyOf(acc),
    accomplishment_date: String(acc.accomplishment_date).slice(0, 10),
    description:         acc.description,
    quantity:            acc.quantity ?? "",
    milestone_id:        acc.milestone_id ? String(acc.milestone_id) : "",
  }
  formErrors.value = {}
  showModal.value  = true
}

function closeModal() { showModal.value = false }

function submitForm() {
  const payload = {
    ...linkPayload(form.value.link),
    accomplishment_date: form.value.accomplishment_date,
    description:         form.value.description,
    quantity:            form.value.quantity === "" ? null : Number(form.value.quantity),
    milestone_id:        form.value.milestone_id ? Number(form.value.milestone_id) : null,
  }
  const opts = {
    resetOnSuccess: true,
    onSuccess: () => { closeModal(); flash("Accomplishment saved.") },
    onError:   (e) => { formErrors.value = e },
  }

  if (editingId.value) {
    submit.put(route("my-accomplishments.update", editingId.value), payload, opts)
  } else {
    submit.post(route("my-accomplishments.store"), payload, opts)
  }
}

async function deleteAccomplishment(id) {
  if (await confirmDelete("This action cannot be undone.")) {
    submit.delete(route("my-accomplishments.destroy", id), {
      resetOnSuccess: true,
      onSuccess: () => flash("Deleted."),
    })
  }
}

// ─── Photo upload ────────────────────────────────────────────────────────────
const photoAccId     = ref(null)
const showPhotoModal = ref(false)
const photoFile      = ref(null)
const driveLink      = ref("")
const uploading      = ref(false)
const photoErrors    = ref({})

function openPhotoModal(acc) {
  photoAccId.value     = acc.id
  photoFile.value      = null
  driveLink.value      = ""
  photoErrors.value    = {}
  showPhotoModal.value = true
}

function closePhotoModal() { showPhotoModal.value = false }

function readFileAsDataUrl(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader()
    reader.onload = () => resolve(reader.result)
    reader.onerror = reject
    reader.readAsDataURL(file)
  })
}

const MAX_PROOF_BYTES = 5 * 1024 * 1024

function onProofFileChange(e) {
  const f = e.target.files[0] ?? null
  photoErrors.value = {}
  if (f && f.size > MAX_PROOF_BYTES) {
    photoErrors.value = { photo: `File is ${(f.size / 1048576).toFixed(1)} MB. Maximum is 5 MB.` }
    e.target.value = ""
    photoFile.value = null
    return
  }
  photoFile.value = f
}

async function submitPhoto() {
  if (!photoFile.value && !driveLink.value.trim()) {
    photoErrors.value = { proof: "Upload a file or paste a Drive link." }
    return
  }
  if (photoFile.value && photoFile.value.size > MAX_PROOF_BYTES) {
    photoErrors.value = { photo: "File is larger than 5 MB." }
    return
  }

  const payload = {}
  if (photoFile.value)      payload.photo_base64 = await readFileAsDataUrl(photoFile.value)
  if (driveLink.value.trim()) payload.drive_link  = driveLink.value.trim()

  uploading.value = true
  try {
    await axios.post(route("my-accomplishments.upload-photo", photoAccId.value), payload, {
      headers: { "X-CSRF-TOKEN": page.props.csrf_token ?? document.querySelector('meta[name="csrf-token"]')?.content },
    })
    closePhotoModal()
    router.reload({ only: ["accomplishments"] })
    flash("Proof added.")
  } catch (err) {
    const errors = err.response?.data?.errors
    if (errors) {
      const flat = Object.fromEntries(Object.entries(errors).map(([k, v]) => [k, v[0]]))
      if (flat.photo_base64 && !flat.photo) flat.photo = flat.photo_base64
      photoErrors.value = flat
    } else {
      Swal.fire("Error", err.response?.data?.message || "Upload failed.", "error")
    }
  } finally {
    uploading.value = false
  }
}

function proofUrl(photo) { return photo.url || null }

function proofLabel(photo) {
  if (photo.file_name && photo.file_name !== "Drive Link") return photo.file_name
  return photo.local_path ? "File" : "Drive Link"
}

function proofKind(photo) {
  if (!photo.local_path && photo.google_drive_link && !/\.(pdf|jpe?g|png|gif)$/i.test(photo.file_name || "")) return "link"
  return /\.pdf$/i.test(photo.file_name || photo.local_path || "") ? "pdf" : "image"
}

async function deletePhoto(photoId) {
  if (await confirmDelete("This will remove the photo permanently.")) {
    submit.delete(route("my-accomplishments.delete-photo", photoId), {
      resetOnSuccess: true,
      onSuccess: () => flash("Photo removed."),
    })
  }
}

// ─── Monthly report (print) ──────────────────────────────────────────────────
const reportMonth   = ref(filterMonth.value || currentMonth())
const reportData    = ref(null)
const showReport    = ref(false)
const loadingReport = ref(false)

async function loadReport() {
  loadingReport.value = true
  try {
    const { data } = await axios.get(route("my-accomplishments.monthly-report"), { params: { month: reportMonth.value } })
    reportData.value = data
    showReport.value = true
  } catch {
    Swal.fire("Error", "Could not load report.", "error")
  } finally {
    loadingReport.value = false
  }
}

function printReport() { window.print() }

// ─── Helpers ─────────────────────────────────────────────────────────────────
function today()        { return new Date().toISOString().slice(0, 10) }
function currentMonth() { return new Date().toISOString().slice(0, 7) }
function flash(msg)     { Swal.fire({ icon: "success", title: msg, timer: 1400, showConfirmButton: false }) }

function fmtDate(d, opts = { year: "numeric", month: "short", day: "numeric" }) {
  if (!d) return "—"
  return new Date(String(d).slice(0, 10) + "T00:00:00").toLocaleDateString("en-PH", opts)
}

// Unified "Linked IPCR item" info for a row (also used by report rows).
function itemInfo(acc) {
  if (acc.core_item)    return { kind: "Core",    label: acc.core_item.label, v2: true }
  if (acc.support_item) return { kind: "Support", label: acc.support_item.label, v2: true }
  if (acc.ipcr_plan) {
    return {
      kind: "Legacy",
      label: (acc.ipcr_plan.ipcr?.rating_period ?? "—") + " — " + (acc.ipcr_plan.plan?.success_indicator ?? "—"),
      v2: false,
    }
  }
  return null
}

function itemLabel(acc) { return itemInfo(acc)?.label ?? "—" }

function proofNames(acc) {
  return (acc.photos ?? []).map(proofLabel).join(", ") || "—"
}

// ─── Stats ───────────────────────────────────────────────────────────────────
const stats = computed(() => {
  const rows = props.accomplishments
  return [
    { label: "Entries",           value: rows.length },
    { label: "Linked to IPCR",    value: rows.filter(a => itemInfo(a)).length },
    { label: "Pulled into IPCR",  value: rows.filter(a => a.pulled_at).length },
    { label: "Missing proof",     value: rows.filter(a => !a.photos?.length).length, warn: true },
  ]
})

// ─── Row selection / Pull into IPCR ──────────────────────────────────────────
const selectedIds = ref([])

function isSelectable(acc) { return !acc.ipcr_plan_id }

const selectableRows = computed(() => props.accomplishments.filter(isSelectable))
const allSelected = computed(() =>
  selectableRows.value.length > 0 && selectableRows.value.every(a => selectedIds.value.includes(a.id))
)

function toggleRow(id) {
  selectedIds.value = selectedIds.value.includes(id)
    ? selectedIds.value.filter(x => x !== id)
    : [...selectedIds.value, id]
}

function toggleAll() {
  selectedIds.value = allSelected.value ? [] : selectableRows.value.map(a => a.id)
}

const selectedRows = computed(() =>
  props.accomplishments
    .filter(a => selectedIds.value.includes(a.id))
    .sort((a, b) => String(a.accomplishment_date).localeCompare(String(b.accomplishment_date)) || a.id - b.id)
)

const pullableItems = computed(() => props.v2Items.filter(i => i.pullable))
const showPull      = ref(false)
const pullTarget    = ref("")
const pullErrors    = ref({})
const pulling       = ref(false)

function rowItemKey(a) {
  if (a.ipcr_v2_core_item_id)    return "core:" + a.ipcr_v2_core_item_id
  if (a.ipcr_v2_support_item_id) return "support:" + a.ipcr_v2_support_item_id
  return null
}

function openPull() {
  const keys = new Set(selectedRows.value.map(rowItemKey).filter(Boolean))
  const common = keys.size === 1 ? [...keys][0] : ""
  pullTarget.value = pullableItems.value.some(i => i.key === common) ? common : ""
  pullErrors.value = {}
  showPull.value   = true
}

const pullPreview = computed(() =>
  selectedRows.value
    .map(a => "• " + fmtDate(a.accomplishment_date) + ": " + a.description)
    .join("\n")
)

const PULL_LIMIT = 1000

function submitPull() {
  const [type, id] = pullTarget.value.split(":")
  if (!id) { pullErrors.value = { item_id: "Select the IPCR item to pull into." }; return }
  pulling.value = true
  router.post(route("my-accomplishments.pull-into-ipcr"), {
    item_type: type,
    item_id: Number(id),
    accomplishment_ids: selectedRows.value.map(a => a.id),
  }, {
    preserveScroll: true,
    onSuccess: () => { showPull.value = false; selectedIds.value = []; flash("Pulled into IPCR.") },
    onError:   (e) => { pullErrors.value = e },
    onFinish:  () => { pulling.value = false },
  })
}

// ─── Committee accomplishments ───────────────────────────────────────────────
const committeeDismissed = ref(false)
const importing = ref(false)

function importUpdate(id) {
  importing.value = true
  router.post(route("my-accomplishments.committee-updates.import", id), {}, {
    preserveScroll: true,
    onFinish: () => { importing.value = false },
  })
}

function importAll() {
  importing.value = true
  router.post(route("my-accomplishments.committee-updates.import-all"), {}, {
    preserveScroll: true,
    onFinish: () => { importing.value = false },
  })
}

const monthLabel = computed(() => {
  if (!filterMonth.value) return "All"
  const [y, m] = filterMonth.value.split("-")
  return new Date(y, m - 1).toLocaleString("default", { month: "long", year: "numeric" })
})
</script>

<template>
  <Head title="My Accomplishments" />
  <AdminLayout title="My Accomplishments">
    <div class="space-y-5 print:hidden">

      <!-- ── Toolbar ─────────────────────────────────────────────────────── -->
      <AppFilterBar>
        <AppSelect :model-value="filterMonth" @update:model-value="onMonthChange" placeholder="All months" class="min-w-[160px]">
          <option v-for="m in months" :key="m" :value="m">{{ m }}</option>
        </AppSelect>

        <template #actions>
          <AppButton v-if="selectedIds.length" variant="secondary" @click="openPull">
            <ArrowUpTrayIcon class="w-4 h-4" /> Pull into IPCR ({{ selectedIds.length }})
          </AppButton>

          <AppButton @click="openAdd">
            <PlusIcon class="w-4 h-4" /> Add Accomplishment
          </AppButton>

          <div class="flex items-center gap-2">
            <AppInput v-model="reportMonth" type="month" />
            <AppButton variant="secondary" :loading="loadingReport" @click="loadReport">
              {{ loadingReport ? "Loading…" : "Monthly Report" }}
            </AppButton>
          </div>
        </template>
      </AppFilterBar>

      <!-- ── View tabs ───────────────────────────────────────────────────── -->
      <div class="flex gap-6 border-b border-slate-200" role="tablist">
        <button v-for="t in [{ k: 'diary', l: 'Diary' }, { k: 'targets', l: 'By target' }, { k: 'reports', l: 'Reports' }]" :key="t.k" type="button" role="tab"
          :aria-selected="view === t.k"
          class="-mb-px border-b-2 px-0.5 pb-2.5 text-sm font-medium transition-colors focus:outline-none focus-visible:text-indigo-700"
          :class="view === t.k ? 'border-indigo-600 text-indigo-900' : 'border-transparent text-slate-500 hover:text-slate-700'"
          @click="view = t.k">{{ t.l }}<span v-if="t.k === 'reports' && reportsOwed" class="ml-1.5 inline-flex min-w-[1.25rem] justify-center rounded-full bg-warning-50 px-1.5 text-[11px] font-medium text-warning-700">{{ reportsOwed }}</span></button>
      </div>

      <!-- ── Stats ───────────────────────────────────────────────────────── -->
      <div v-if="view === 'diary'" class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div v-for="st in stats" :key="st.label"
          class="bg-white rounded-xl ring-1 ring-slate-200/70 shadow-sm px-4 py-3">
          <p class="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">{{ st.label }}</p>
          <p class="text-2xl font-semibold mt-0.5" :class="st.warn && st.value ? 'text-warning-600' : 'text-slate-800'">{{ st.value }}</p>
        </div>
      </div>

      <!-- ── Committee accomplishments not yet in diary ──────────────────── -->
      <div v-if="view === 'diary' && committeeUpdates.length && !committeeDismissed"
        class="rounded-xl bg-purple-50/60 ring-1 ring-purple-200 p-4">
        <div class="flex items-start gap-3">
          <UsersIcon class="w-5 h-5 text-purple-700 shrink-0 mt-0.5" />
          <div class="flex-1 min-w-0">
            <p class="text-sm font-medium text-slate-800">
              {{ committeeUpdates.length }} accomplishment{{ committeeUpdates.length === 1 ? "" : "s" }} you posted on committee task boards
              {{ committeeUpdates.length === 1 ? "is" : "are" }} not in your diary yet
            </p>
            <ul class="mt-3 space-y-2">
              <li v-for="u in committeeUpdates.slice(0, 5)" :key="u.id"
                class="flex items-start gap-3 bg-white rounded-lg ring-1 ring-slate-200/70 px-3 py-2">
                <div class="flex-1 min-w-0">
                  <p class="text-xs text-slate-500">
                    {{ fmtDate(u.date) }} · {{ u.committee }} — {{ u.task }}
                  </p>
                  <p class="text-sm text-slate-700 line-clamp-2 break-words">{{ u.body }}</p>
                </div>
                <AppButton size="sm" variant="secondary" :disabled="importing" @click="importUpdate(u.id)">Add</AppButton>
              </li>
            </ul>
            <p v-if="committeeUpdates.length > 5" class="text-xs text-slate-500 mt-2">
              and {{ committeeUpdates.length - 5 }} more…
            </p>
            <div class="mt-3">
              <AppButton size="sm" :disabled="importing" @click="importAll">Add all ({{ committeeUpdates.length }})</AppButton>
            </div>
          </div>
          <button type="button" class="text-slate-400 hover:text-slate-600" title="Dismiss" @click="committeeDismissed = true">
            <XMarkIcon class="w-4 h-4" />
          </button>
        </div>
      </div>

      <!-- ── Accomplishments table ────────────────────────────────────────── -->
      <TargetBoard v-if="view === 'targets'" :targets="targets" @log-entry="openAddFor" />
      <ProgressReportsPanel v-if="view === 'reports'" :reports="progressReports" />

      <AppTable v-if="view === 'diary'" :is-empty="!accomplishments.length" :skeleton-cols="6">
        <template #head>
          <tr>
            <th class="px-4 py-3 w-10">
              <input type="checkbox" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                :checked="allSelected" :disabled="!selectableRows.length" aria-label="Select all" @change="toggleAll" />
            </th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Date</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Description</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Linked IPCR item</th>
            <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Proofs</th>
            <th class="px-4 py-3 text-center text-[11px] font-semibold text-slate-400 uppercase tracking-wider whitespace-nowrap">Actions</th>
          </tr>
        </template>

        <tr v-for="acc in accomplishments" :key="acc.id" class="hover:bg-indigo-50/40 align-top">
          <td class="px-4 py-3">
            <input v-if="isSelectable(acc)" type="checkbox"
              class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
              :checked="selectedIds.includes(acc.id)" aria-label="Select entry" @change="toggleRow(acc.id)" />
          </td>
          <td class="px-4 py-3 whitespace-nowrap font-medium text-slate-800 text-sm">
            {{ fmtDate(acc.accomplishment_date) }}
          </td>
          <td class="px-4 py-3 max-w-sm text-sm text-slate-700">
            <p class="whitespace-pre-wrap break-words">{{ acc.description }}</p>
            <div v-if="acc.quantity || acc.milestone" class="mt-1 flex flex-wrap gap-1.5">
              <AppBadge v-if="acc.quantity" color="indigo">Qty {{ Number(acc.quantity) }}</AppBadge>
              <AppBadge v-if="acc.milestone" color="slate">{{ acc.milestone.title }}</AppBadge>
            </div>
            <div v-if="acc.task_update" class="mt-1">
              <AppBadge color="purple">Committee{{ acc.task_update.task?.committee?.name ? ": " + acc.task_update.task.committee.name : "" }}</AppBadge>
            </div>
          </td>
          <td class="px-4 py-3 text-xs text-slate-600 max-w-xs">
            <template v-if="itemInfo(acc)">
              <div class="flex flex-wrap items-center gap-1.5">
                <AppBadge :color="itemInfo(acc).kind === 'Core' ? 'indigo' : itemInfo(acc).kind === 'Support' ? 'blue' : 'slate'">{{ itemInfo(acc).kind }}</AppBadge>
                <AppBadge v-if="itemInfo(acc).v2" :color="acc.pulled_at ? 'green' : 'amber'">{{ acc.pulled_at ? "In IPCR" : "Not pulled yet" }}</AppBadge>
              </div>
              <p class="mt-1 break-words">{{ itemInfo(acc).label }}</p>
            </template>
            <span v-else class="text-slate-400">—</span>
          </td>
          <td class="px-4 py-3">
            <div class="flex flex-col items-start gap-1">
              <span v-for="photo in acc.photos" :key="photo.id" class="flex items-center gap-1 max-w-[12rem]">
                <a v-if="proofUrl(photo)" :href="proofUrl(photo)" target="_blank" rel="noopener noreferrer"
                  class="inline-flex items-center gap-1 rounded-full bg-slate-100 hover:bg-indigo-50 px-2 py-0.5 text-xs text-indigo-700 min-w-0">
                  <DocumentTextIcon v-if="proofKind(photo) === 'pdf'" class="w-3.5 h-3.5 shrink-0" />
                  <LinkIcon v-else-if="proofKind(photo) === 'link'" class="w-3.5 h-3.5 shrink-0" />
                  <PhotoIcon v-else class="w-3.5 h-3.5 shrink-0" />
                  <span class="truncate">{{ proofLabel(photo) }}</span>
                </a>
                <button type="button" @click="deletePhoto(photo.id)"
                  class="text-danger-500 hover:text-danger-600 leading-none" title="Remove">
                  <XMarkIcon class="h-4 w-4 shrink-0" />
                </button>
              </span>
              <span v-if="!acc.photos.length" class="text-xs text-warning-600">No proof</span>
            </div>
            <button type="button" @click="openPhotoModal(acc)" class="mt-1 text-xs text-indigo-600 hover:underline">
              + Add proof
            </button>
          </td>
          <td class="px-4 py-3 text-center">
            <AppActionCell>
              <AppIconButton intent="edit" :disabled="isSubmitting" @click="openEdit(acc)" />
              <AppIconButton intent="delete" :disabled="isSubmitting" @click="deleteAccomplishment(acc.id)" />
            </AppActionCell>
          </td>
        </tr>

        <template #mobileCard>
          <div v-for="acc in accomplishments" :key="'m' + acc.id" class="p-4 space-y-2">
            <div class="flex items-start gap-3">
              <input v-if="isSelectable(acc)" type="checkbox" class="mt-1 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                :checked="selectedIds.includes(acc.id)" aria-label="Select entry" @change="toggleRow(acc.id)" />
              <div class="flex-1 min-w-0">
                <p class="text-sm font-medium text-slate-800">{{ fmtDate(acc.accomplishment_date) }}</p>
                <p class="text-sm text-slate-700 whitespace-pre-wrap break-words mt-0.5">{{ acc.description }}</p>
              </div>
              <div class="flex gap-1 shrink-0">
                <AppIconButton intent="edit" :disabled="isSubmitting" @click="openEdit(acc)" />
                <AppIconButton intent="delete" :disabled="isSubmitting" @click="deleteAccomplishment(acc.id)" />
              </div>
            </div>
            <div class="flex flex-wrap items-center gap-1.5">
              <AppBadge v-if="acc.task_update" color="purple">Committee{{ acc.task_update.task?.committee?.name ? ": " + acc.task_update.task.committee.name : "" }}</AppBadge>
              <template v-if="itemInfo(acc)">
                <AppBadge :color="itemInfo(acc).kind === 'Core' ? 'indigo' : itemInfo(acc).kind === 'Support' ? 'blue' : 'slate'">{{ itemInfo(acc).kind }}</AppBadge>
                <AppBadge v-if="itemInfo(acc).v2" :color="acc.pulled_at ? 'green' : 'amber'">{{ acc.pulled_at ? "In IPCR" : "Not pulled yet" }}</AppBadge>
              </template>
            </div>
            <p v-if="itemInfo(acc)" class="text-xs text-slate-600 break-words">{{ itemInfo(acc).label }}</p>
            <div class="flex flex-wrap items-center gap-2">
              <span v-for="photo in acc.photos" :key="photo.id" class="flex items-center gap-1 max-w-full">
                <a v-if="proofUrl(photo)" :href="proofUrl(photo)" target="_blank" rel="noopener noreferrer"
                  class="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-indigo-700 min-w-0">
                  <DocumentTextIcon v-if="proofKind(photo) === 'pdf'" class="w-3.5 h-3.5 shrink-0" />
                  <LinkIcon v-else-if="proofKind(photo) === 'link'" class="w-3.5 h-3.5 shrink-0" />
                  <PhotoIcon v-else class="w-3.5 h-3.5 shrink-0" />
                  <span class="truncate max-w-[10rem]">{{ proofLabel(photo) }}</span>
                </a>
                <button type="button" @click="deletePhoto(photo.id)" class="text-danger-500" title="Remove"><XMarkIcon class="h-4 w-4" /></button>
              </span>
              <span v-if="!acc.photos.length" class="text-xs text-warning-600">No proof</span>
              <button type="button" @click="openPhotoModal(acc)" class="text-xs text-indigo-600 hover:underline">+ Add proof</button>
            </div>
          </div>
        </template>

        <template #empty>
          <EmptyState title="No accomplishments found"
            :subtitle="filterMonth ? `No accomplishments found for ${monthLabel}.` : 'Log what you do each day, attach proof, then pull entries into your IPCR when your targets are approved.'">
            <div class="mt-4">
              <AppButton size="sm" @click="openAdd"><PlusIcon class="w-4 h-4" /> Add your first accomplishment</AppButton>
            </div>
          </EmptyState>
        </template>
      </AppTable>

    </div>

    <!-- ── Add / Edit Modal ─────────────────────────────────────────────── -->
    <AppModal :show="showModal" :title="(editingId ? 'Edit' : 'Add') + ' Accomplishment'" size="lg" @close="closeModal">
      <form id="accomplishment-form" @submit.prevent="submitForm" class="space-y-4">
        <p v-if="formErrors.message || formErrors.error" class="text-danger-600 text-xs">{{ formErrors.message || formErrors.error }}</p>
        <AppInput
          v-model="form.accomplishment_date"
          type="date"
          label="Date"
          required
          :error="formErrors.accomplishment_date"
        />

        <div class="-mt-2">
          <p v-if="periodHint" class="text-xs text-slate-500">{{ periodHint }}</p>
          <p v-if="dateOutsidePeriod" class="text-xs text-warning-700 bg-warning-50 rounded-lg px-2 py-1 mt-1">
            This date is outside the item's rating period. The server will reject it unless you change the date or the link.
          </p>
        </div>

        <AppSelect v-model="form.link" label="Link to IPCR item (optional)" placeholder="— Not linked —"
          :error="formErrors.ipcr_v2_core_item_id || formErrors.ipcr_v2_support_item_id || formErrors.ipcr_plan_id || formErrors.link">
          <optgroup v-if="coreItems.length" label="IPCR V2 — Core">
            <option v-for="i in coreItems" :key="i.key" :value="i.key">{{ i.label }}</option>
          </optgroup>
          <optgroup v-if="supportItems.length" label="IPCR V2 — Support">
            <option v-for="i in supportItems" :key="i.key" :value="i.key">{{ i.label }}</option>
          </optgroup>
          <optgroup v-if="ipcrPlans.length" label="Legacy IPCR plans">
            <option v-for="p in ipcrPlans" :key="p.id" :value="'plan:' + p.id">{{ p.label }}</option>
          </optgroup>
        </AppSelect>
        <p class="-mt-2 text-xs text-slate-500">
          Entries linked to an IPCR item are visible to your supervisor once your targets are approved. Entries left unlinked stay private.
        </p>

        <div v-if="selectedV2Item" class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <AppSelect v-model="form.milestone_id" label="Milestone (optional)" placeholder="— None —" :error="formErrors.milestone_id">
            <option v-for="m in milestoneOptions" :key="m.id" :value="String(m.id)">{{ m.title }}</option>
          </AppSelect>
          <AppInput v-model="form.quantity" type="number" min="0" step="any" label="Quantity (optional)" placeholder="e.g. 3" :error="formErrors.quantity" />
        </div>

        <AppTextarea
          v-model="form.description"
          label="Description"
          :rows="4"
          required
          placeholder="Describe what you accomplished..."
          :error="formErrors.description"
        />
      </form>

      <template #footer>
        <AppButton variant="secondary" @click="closeModal">Cancel</AppButton>
        <AppButton type="submit" form="accomplishment-form" :loading="isSubmitting">
          {{ isSubmitting ? 'Saving…' : (editingId ? 'Update' : 'Save') }}
        </AppButton>
      </template>
    </AppModal>

    <!-- ── Pull into IPCR Modal ─────────────────────────────────────────── -->
    <AppModal :show="showPull" title="Pull into IPCR" size="lg" @close="showPull = false">
      <EmptyState v-if="!pullableItems.length" title="No IPCR items available"
        subtitle="Your targets must be approved first." />
      <form v-else id="pull-form" @submit.prevent="submitPull" class="space-y-4">
        <div class="flex items-start gap-2 rounded-lg bg-indigo-50 text-indigo-700 text-xs px-3 py-2">
          <InformationCircleIcon class="w-4 h-4 shrink-0 mt-0.5" />
          <p>This copies the selected entries into the item's Actual Accomplishment and uses the first proof as the MOV link if it has none. Nothing is sent to your supervisor until you submit your IPCR.</p>
        </div>

        <AppSelect v-model="pullTarget" label="Target IPCR item" required placeholder="— Select item —" :error="pullErrors.item_id || pullErrors.item_type">
          <optgroup v-if="pullableItems.some(i => i.kind === 'core')" label="IPCR V2 — Core">
            <option v-for="i in pullableItems.filter(x => x.kind === 'core')" :key="i.key" :value="i.key">{{ i.label }}</option>
          </optgroup>
          <optgroup v-if="pullableItems.some(i => i.kind === 'support')" label="IPCR V2 — Support">
            <option v-for="i in pullableItems.filter(x => x.kind === 'support')" :key="i.key" :value="i.key">{{ i.label }}</option>
          </optgroup>
        </AppSelect>

        <div>
          <div class="flex items-center justify-between mb-1.5">
            <label class="text-xs font-medium text-slate-600">Lines to be appended ({{ selectedRows.length }})</label>
            <span class="text-xs" :class="pullPreview.length > PULL_LIMIT ? 'text-danger-600' : 'text-slate-400'">
              {{ pullPreview.length }} / {{ PULL_LIMIT }} characters
            </span>
          </div>
          <textarea readonly rows="6" :value="pullPreview"
            class="w-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700" />
          <p class="text-[11px] text-slate-400 mt-1">The {{ PULL_LIMIT }}-character limit includes any text the item already has.</p>
        </div>

        <ul v-if="Object.keys(pullErrors).length" class="text-danger-600 text-xs space-y-0.5">
          <li v-for="(msg, k) in pullErrors" :key="k">{{ Array.isArray(msg) ? msg[0] : msg }}</li>
        </ul>
      </form>

      <template #footer>
        <AppButton variant="secondary" @click="showPull = false">Cancel</AppButton>
        <AppButton v-if="pullableItems.length" type="submit" form="pull-form" :loading="pulling">
          {{ pulling ? "Pulling…" : "Pull into IPCR" }}
        </AppButton>
      </template>
    </AppModal>

    <!-- ── Proof Upload Modal ───────────────────────────────────────────── -->
    <AppModal :show="showPhotoModal" title="Add Proof" subtitle="You can upload a file, paste a link, or both at once." size="md" @close="closePhotoModal">
      <form id="proof-form" @submit.prevent="submitPhoto" class="space-y-4">
        <p v-if="photoErrors.proof" class="text-danger-600 text-xs">{{ photoErrors.proof }}</p>

        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Upload File <span class="text-slate-400 font-normal">(optional)</span></label>
          <input type="file" accept=".jpg,.jpeg,.png,.gif,.pdf,image/jpeg,image/png,image/gif,application/pdf"
            @change="onProofFileChange"
            class="w-full text-sm text-slate-600 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:bg-indigo-50 file:text-indigo-700 file:text-sm" />
          <p class="text-xs text-slate-400 mt-1">JPG, PNG, GIF, PDF — max 5 MB.</p>
          <p v-if="photoErrors.photo" class="text-danger-600 text-xs mt-1">{{ photoErrors.photo }}</p>
        </div>

        <AppInput
          v-model="driveLink"
          type="url"
          label="Google Drive / External Link"
          placeholder="https://drive.google.com/… or https://docs.google.com/…"
          :error="photoErrors.drive_link"
        />
      </form>

      <template #footer>
        <AppButton variant="secondary" @click="closePhotoModal">Cancel</AppButton>
        <AppButton type="submit" form="proof-form" :loading="uploading">
          {{ uploading ? "Uploading…" : "Add Proof" }}
        </AppButton>
      </template>
    </AppModal>

    <!-- ── Monthly Report Modal (screen only) ───────────────────────────── -->
    <AppModal :show="showReport" title="Monthly Accomplishment Report" size="3xl" @close="showReport = false">
      <template #header>
        <AppButton size="sm" @click="printReport">Print</AppButton>
      </template>

      <!-- Preview header -->
      <div class="text-center mb-4">
        <p class="font-semibold text-slate-700">
          {{ reportData?.employee?.name }} — {{ reportData?.employee?.position }}
        </p>
        <p class="text-sm text-slate-500 mt-0.5">
          {{ new Date(reportData?.month + "-01").toLocaleString("default", { month: "long", year: "numeric" }) }}
        </p>
      </div>

      <!-- Preview table -->
      <div class="overflow-x-auto">
      <table v-stack-table class="w-full text-sm border border-slate-200 min-w-[600px]">
        <thead class="bg-slate-50/80">
          <tr>
            <th class="px-3 py-2 text-left border border-slate-200 w-28 text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Date</th>
            <th class="px-3 py-2 text-left border border-slate-200 text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Description</th>
            <th class="px-3 py-2 text-left border border-slate-200 text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Linked IPCR item</th>
            <th class="px-3 py-2 text-left border border-slate-200 text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Proof</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="acc in reportData?.accomplishments" :key="acc.id" class="border-t border-slate-100 hover:bg-indigo-50/40">
            <td class="px-3 py-2 border border-slate-200 align-top whitespace-nowrap text-sm text-slate-700">
              {{ fmtDate(acc.accomplishment_date, { month:"short", day:"numeric" }) }}
            </td>
            <td class="px-3 py-2 border border-slate-200 align-top whitespace-pre-wrap text-sm text-slate-700">{{ acc.description }}</td>
            <td class="px-3 py-2 border border-slate-200 align-top text-xs text-slate-600">
              {{ itemLabel(acc) }}
            </td>
            <td class="px-3 py-2 border border-slate-200 align-top">
              <div v-for="photo in acc.photos" :key="photo.id">
                <a v-if="proofUrl(photo)" :href="proofUrl(photo)" target="_blank" rel="noopener noreferrer"
                  class="text-indigo-600 hover:underline text-xs">
                  {{ proofLabel(photo) }}
                </a>
              </div>
              <span v-if="!acc.photos?.length" class="text-xs text-slate-400">—</span>
            </td>
          </tr>
          <tr v-if="!reportData?.accomplishments?.length">
            <td colspan="4" class="px-3 py-6 text-center text-slate-400 border border-slate-200">
              No accomplishments recorded for this month.
            </td>
          </tr>
        </tbody>
      </table>
      </div>

      <p class="text-xs text-slate-400 mt-3">
        Total: {{ reportData?.accomplishments?.length ?? 0 }} accomplishment(s)
      </p>

      <template #footer>
        <AppButton variant="secondary" @click="showReport = false">Close</AppButton>
      </template>
    </AppModal>

  </AdminLayout>

  <!-- ── Print-only area (teleported outside #app for clean isolation) ── -->
  <Teleport to="body">
  <div v-if="reportData" id="print-area">
    <!--
      Outer wrapper table:
        <thead> → header image repeats at top of every page (browser-native, never cut)
        <tfoot> → footer image repeats at bottom of every page
        <tbody> → single cell holds all flowing content with 1in side margins
    -->
    <!-- Footer fixed to bottom of every page -->
    <div id="print-footer">
      <img src="/images/report_footer.jpeg" style="width:100%; display:block;" />
    </div>

    <table id="pt-wrap">
      <thead>
        <tr><td id="pt-head">
          <img src="/images/report_header.jpeg" style="width:100%; display:block;" />
        </td></tr>
      </thead>
      <tbody>
        <tr><td id="pt-body">

          <!-- Title -->
          <div style="text-align:center; margin:10px 0 10px;">
            <h2 style="font-size:14pt; font-weight:bold; margin:0;">MONTHLY ACCOMPLISHMENT REPORT</h2>
            <p style="margin:2px 0 0; font-size:9pt; color:#555;">
              {{ new Date(reportData?.month + "-01").toLocaleString("default", { month: "long", year: "numeric" }) }}
            </p>
          </div>

          <!-- Data table -->
          <table style="width:100%; border-collapse:collapse; font-size:9pt;">
            <thead>
              <tr style="background:#f3f4f6;">
                <th style="border:1px solid #999; padding:5px 8px; text-align:left; width:80px;">Date</th>
                <th style="border:1px solid #999; padding:5px 8px; text-align:left;">Description</th>
                <th style="border:1px solid #999; padding:5px 8px; text-align:left; width:150px;">Linked IPCR item</th>
                <th style="border:1px solid #999; padding:5px 8px; text-align:left; width:130px;">Proof</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="acc in reportData?.accomplishments" :key="'p'+acc.id">
                <td style="border:1px solid #999; padding:5px 8px; vertical-align:top; white-space:nowrap;">
                  {{ fmtDate(acc.accomplishment_date, { month:"short", day:"numeric" }) }}
                </td>
                <td style="border:1px solid #999; padding:5px 8px; vertical-align:top; white-space:pre-wrap;">{{ acc.description }}</td>
                <td style="border:1px solid #999; padding:5px 8px; vertical-align:top;">{{ itemLabel(acc) }}</td>
                <td style="border:1px solid #999; padding:5px 8px; vertical-align:top; word-break:break-word;">{{ proofNames(acc) }}</td>
              </tr>
              <tr v-if="!reportData?.accomplishments?.length">
                <td colspan="4" style="border:1px solid #999; padding:16px; text-align:center; color:#999;">
                  No accomplishments recorded for this month.
                </td>
              </tr>
            </tbody>
          </table>

          <!-- Signatures -->
          <div style="display:flex; justify-content:space-between; margin-top:40px;">
            <div style="text-align:center;">
              <p style="margin:0 0 4px; font-size:9pt;">Prepared by:</p>
              <div style="margin-top:32px; border-top:1px solid #333; padding-top:4px; min-width:180px; font-size:9pt;">
                <strong>{{ reportData?.employee?.name }}</strong><br />
                <span>{{ reportData?.employee?.position }}</span>
              </div>
            </div>
            <div style="text-align:center;">
              <p style="margin:0 0 4px; font-size:9pt;">Noted by:</p>
              <div style="margin-top:32px; border-top:1px solid #333; padding-top:4px; min-width:180px; font-size:9pt;">
                <strong>{{ reportData?.immediate_head?.name ?? '________________________________' }}</strong><br />
                <span>{{ reportData?.immediate_head?.position ?? '' }}</span>
              </div>
            </div>
          </div>

        </td></tr>
      </tbody>
    </table>
  </div>
  </Teleport>

</template>

<style>
#print-area {
  display: none;
}

@page {
  /* Small top margin prevents header from being clipped by printer unprintable area.
     Bottom/sides are 0 so images reach the edge; side margins set via #pt-body padding. */
  margin: 0.25in 0 0 0;
}

@media print {
  /* Hide entire Inertia app; #print-area is teleported to <body> */
  #app {
    display: none !important;
  }

  #print-area {
    display: block !important;
  }

  /* Outer wrapper table fills the full page */
  #pt-wrap {
    width: 100%;
    border-collapse: collapse;
  }

  /* Footer: fixed to the bottom of every page */
  #print-footer {
    position: fixed;
    bottom: 0;
    left: 0;
    width: 100%;
    z-index: 10;
  }

  /* Header cell: no padding so image reaches the page edge */
  #pt-head {
    padding: 0;
  }

  /* Content cell: 1-inch side margins; bottom padding clears the fixed footer */
  #pt-body {
    padding: 10px 1in 90px;  /* increase 90px if footer image is taller */
    vertical-align: top;
  }
}
</style>

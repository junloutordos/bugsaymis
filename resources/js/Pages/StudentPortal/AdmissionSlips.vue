<script setup>
import { ref, computed } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import StudentPortalLayout from '@/Layouts/StudentPortalLayout.vue'
import StudentPageHeader from '@/Components/StudentPortal/StudentPageHeader.vue'
import {
    CheckCircleIcon, XCircleIcon, XMarkIcon, DocumentTextIcon,
    ArrowDownTrayIcon, PaperClipIcon,
} from '@heroicons/vue/24/outline'
import { confirmDelete } from '@/Composables/useConfirm.js'

const props = defineProps({
    needs_slip: Array,
    requests:   Array,
    slips:      Array,
})

const selected   = ref([])
const showModal  = ref(false)
const submitting = ref(false)
const message    = ref(null) // { type: 'success' | 'error', text }
const form       = ref({ reason: '', attachment_type: '', document_base64: '', file_name: '' })

const MAX_BYTES = 8 * 1024 * 1024
const FILE_TYPES = ['application/pdf', 'image/png', 'image/jpeg']

const available = computed(() => props.needs_slip.filter((i) => !i.request_status))
const canSubmit = computed(() => form.value.reason.trim() && !submitting.value)

function toggle(key) {
    selected.value = selected.value.includes(key)
        ? selected.value.filter((k) => k !== key)
        : [...selected.value, key]
}

function openModal() {
    form.value = { reason: '', attachment_type: '', document_base64: '', file_name: '' }
    showModal.value = true
}

function onFile(e) {
    const file = e.target.files?.[0]
    if (!file) return
    if (!FILE_TYPES.includes(file.type)) {
        message.value = { type: 'error', text: 'Only PDF, PNG, or JPEG files can be attached.' }
        e.target.value = ''
        return
    }
    if (file.size > MAX_BYTES) {
        message.value = { type: 'error', text: 'The attached file is too large (max 8 MB).' }
        e.target.value = ''
        return
    }
    const reader = new FileReader()
    reader.onload = () => { form.value.document_base64 = reader.result; form.value.file_name = file.name }
    reader.readAsDataURL(file)
}

function errorText(e) {
    const errors = e.response?.data?.errors
    return (errors && Object.values(errors)[0]?.[0]) || e.response?.data?.message || 'Something went wrong. Please try again.'
}

async function submit() {
    submitting.value = true
    try {
        await axios.post(route('student-portal.admission-slips.store'), {
            item_keys: selected.value,
            reason: form.value.reason.trim(),
            attachment_type: form.value.attachment_type || null,
            document_base64: form.value.document_base64 || null,
        })
        showModal.value = false
        selected.value = []
        message.value = { type: 'success', text: 'Request sent to the Registrar.' }
        router.reload({ only: ['needs_slip', 'requests', 'slips'] })
    } catch (e) {
        message.value = { type: 'error', text: errorText(e) }
    } finally {
        submitting.value = false
    }
}

async function cancel(r) {
    if (!(await confirmDelete('This slip request will be cancelled.', { title: 'Cancel this request?', confirmText: 'Cancel request' }))) return
    try {
        await axios.delete(route('student-portal.admission-slips.destroy', r.id))
        message.value = { type: 'success', text: 'Request cancelled.' }
        router.reload({ only: ['needs_slip', 'requests', 'slips'] })
    } catch (e) {
        message.value = { type: 'error', text: errorText(e) }
    }
}

const fmtDate = (d) => d
    ? new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
    : '—'

const statusMeta = (s) => ({
    pending:   { label: 'Pending',   cls: 'bg-amber-100 text-amber-700' },
    approved:  { label: 'Approved',  cls: 'bg-emerald-100 text-emerald-700' },
    rejected:  { label: 'Returned',  cls: 'bg-amber-100 text-amber-700' },
    cancelled: { label: 'Cancelled', cls: 'bg-slate-100 text-slate-600' },
}[s] || { label: s, cls: 'bg-slate-100 text-slate-500' })

const outcomeLabel = (o) => (o === 'rejected' ? 'returned' : o.replace('_', ' '))

const excusedMeta = (s) => s === 'excused'
    ? { label: 'Excused', cls: 'bg-emerald-100 text-emerald-700' }
    : { label: 'Unexcused', cls: 'bg-rose-100 text-rose-700' }
</script>

<template>
    <Head title="Admission Slips" />
    <StudentPortalLayout>
        <div class="max-w-2xl mx-auto space-y-5">

            <StudentPageHeader title="Admission Slips" subtitle="Request a Class Admission Slip for an absence, tardy, or cut class" :back-href="route('student-portal.dashboard')" />

            <div v-if="message" class="flex items-start gap-3 rounded-xl border p-4"
                 :class="message.type === 'success' ? 'bg-emerald-50 border-emerald-200' : 'bg-rose-50 border-rose-200'">
                <CheckCircleIcon v-if="message.type === 'success'" class="w-5 h-5 text-emerald-500 shrink-0 mt-0.5" />
                <XCircleIcon v-else class="w-5 h-5 text-rose-500 shrink-0 mt-0.5" />
                <p class="flex-1 text-sm" :class="message.type === 'success' ? 'text-emerald-800' : 'text-rose-800'">{{ message.text }}</p>
                <button @click="message = null" class="text-slate-400 hover:text-slate-600" aria-label="Dismiss"><XMarkIcon class="w-4 h-4" /></button>
            </div>

            <!-- Needs a slip -->
            <section class="bg-white rounded-xl ring-1 ring-slate-200 shadow-sm">
                <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-slate-100">
                    <h2 class="text-xs font-semibold text-slate-500 uppercase tracking-wide">Needs a slip</h2>
                    <button v-if="available.length" :disabled="!selected.length" @click="openModal"
                            class="bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 text-white px-4 py-2 rounded-lg text-sm font-medium">
                        Request slip{{ selected.length ? ` (${selected.length})` : '' }}
                    </button>
                </div>
                <p v-if="!needs_slip.length" class="p-8 text-center text-sm text-slate-500">Nothing needs a slip right now.</p>
                <ul v-else class="divide-y divide-slate-100">
                    <li v-for="i in needs_slip" :key="i.item_key">
                        <label class="flex items-start gap-3 px-4 py-3" :class="i.request_status ? 'opacity-60' : 'cursor-pointer hover:bg-slate-50'">
                            <input type="checkbox" :disabled="!!i.request_status" :checked="selected.includes(i.item_key)" @change="toggle(i.item_key)"
                                   class="mt-1 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                            <span class="flex-1 min-w-0">
                                <span class="block text-sm font-medium text-slate-800">{{ i.label }}</span>
                                <span class="block text-xs text-slate-500">{{ fmtDate(i.date) }}<template v-if="i.subjects?.length"> · {{ i.subjects.join(', ') }}</template></span>
                            </span>
                            <span v-if="i.request_status" class="text-xs px-2 py-0.5 rounded-full font-semibold bg-amber-100 text-amber-700">Request pending</span>
                        </label>
                    </li>
                </ul>
            </section>

            <!-- My requests -->
            <section class="bg-white rounded-xl ring-1 ring-slate-200 shadow-sm">
                <h2 class="px-4 py-3 border-b border-slate-100 text-xs font-semibold text-slate-500 uppercase tracking-wide">My requests</h2>
                <p v-if="!requests.length" class="p-8 text-center text-sm text-slate-500">You haven't filed any requests.</p>
                <ul v-else class="divide-y divide-slate-100">
                    <li v-for="r in requests" :key="r.id" class="px-4 py-3 space-y-2">
                        <div class="flex items-start justify-between gap-3">
                            <p class="text-sm text-slate-800 min-w-0">{{ r.reason }}</p>
                            <span :class="['shrink-0 text-xs px-2 py-0.5 rounded-full font-semibold', statusMeta(r.status).cls]">{{ statusMeta(r.status).label }}</span>
                        </div>
                        <ul class="text-xs text-slate-500 space-y-0.5">
                            <li v-for="(it, n) in r.items" :key="n">
                                {{ it.label }} · {{ fmtDate(it.date) }}<template v-if="it.outcome"> — <span class="capitalize">{{ outcomeLabel(it.outcome) }}</span></template><template v-if="it.note"> <span class="text-amber-700">({{ it.note }})</span></template>
                            </li>
                        </ul>
                        <p v-if="r.decision_note" class="text-xs rounded-lg px-3 py-2" :class="r.status === 'rejected' ? 'text-amber-800 bg-amber-50' : 'text-slate-500 bg-slate-50'">
                            <span v-if="r.status === 'rejected'" class="font-semibold">Remarks: </span>{{ r.decision_note }}
                        </p>
                        <p v-if="r.status === 'rejected' || r.items.some((it) => it.outcome === 'rejected')" class="text-xs text-slate-500">
                            Correct or submit what is missing, then file a new request for the returned dates.
                        </p>
                        <div class="flex items-center justify-between gap-3 text-xs text-slate-400">
                            <span>Filed {{ fmtDate(r.created_at) }}</span>
                            <span class="flex items-center gap-3">
                                <a v-if="r.has_document" :href="route('student-portal.admission-slips.document', r.id)" class="inline-flex items-center gap-1 text-indigo-600 hover:underline font-medium">
                                    <PaperClipIcon class="w-4 h-4" /> Attachment
                                </a>
                                <button v-if="r.status === 'pending'" @click="cancel(r)" class="text-rose-600 hover:underline font-medium">Cancel request</button>
                            </span>
                        </div>
                    </li>
                </ul>
            </section>

            <!-- Issued slips -->
            <section class="bg-white rounded-xl ring-1 ring-slate-200 shadow-sm">
                <h2 class="px-4 py-3 border-b border-slate-100 text-xs font-semibold text-slate-500 uppercase tracking-wide">Issued slips</h2>
                <p v-if="!slips.length" class="p-8 text-center text-sm text-slate-500">No slips issued yet.</p>
                <ul v-else class="divide-y divide-slate-100">
                    <li v-for="s in slips" :key="s.id" class="flex items-center gap-3 px-4 py-3">
                        <DocumentTextIcon class="w-5 h-5 text-slate-300 shrink-0" />
                        <span class="flex-1 min-w-0">
                            <span class="block text-sm font-medium text-slate-800">{{ s.label }}</span>
                            <span class="block text-xs text-slate-500">{{ fmtDate(s.infraction_date) }}</span>
                        </span>
                        <span :class="['text-xs px-2 py-0.5 rounded-full font-semibold', excusedMeta(s.excused_status).cls]">{{ excusedMeta(s.excused_status).label }}</span>
                        <a :href="route('student-portal.admission-slips.pdf', s.id)" target="_blank" rel="noopener"
                           class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100" aria-label="Download slip PDF">
                            <ArrowDownTrayIcon class="w-5 h-5" />
                        </a>
                    </li>
                </ul>
            </section>
        </div>

        <!-- Request modal -->
        <div v-if="showModal" class="fixed inset-0 z-50 flex items-start justify-center bg-slate-900/50 overflow-y-auto py-8">
            <div class="bg-white rounded-xl shadow-xl w-full max-w-md mx-4 p-6 space-y-4">
                <div class="flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-800">Request Admission Slip</h3>
                    <button @click="showModal = false" class="p-1.5 rounded-lg hover:bg-slate-100 text-slate-500" aria-label="Close"><XMarkIcon class="w-4 h-4" /></button>
                </div>
                <p class="text-xs text-slate-500">{{ selected.length }} item{{ selected.length === 1 ? '' : 's' }} selected.</p>

                <div>
                    <label class="app-label">Reason <span class="text-rose-500">*</span></label>
                    <textarea v-model="form.reason" rows="3" maxlength="255" class="app-input" placeholder="Why were you absent, late, or out of class?"></textarea>
                </div>
                <div>
                    <label class="app-label">Supporting document</label>
                    <select v-model="form.attachment_type" class="app-input">
                        <option value="">None</option>
                        <option value="medical_certificate">Medical certificate</option>
                        <option value="parent_letter">Parent letter</option>
                        <option value="other">Others (Special Order, clinic slip, approved letter…)</option>
                    </select>
                </div>
                <div v-if="form.attachment_type">
                    <label class="app-label">File (PDF, PNG, or JPEG · max 8 MB)</label>
                    <input type="file" accept="application/pdf,image/png,image/jpeg" @change="onFile" class="block w-full text-sm text-slate-600" />
                </div>

                <div class="flex gap-3 pt-1">
                    <button @click="showModal = false" class="flex-1 px-4 py-2 rounded-lg border border-slate-200 text-slate-600 text-sm hover:bg-slate-50">Cancel</button>
                    <button @click="submit" :disabled="!canSubmit"
                            class="flex-1 bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 text-white px-4 py-2 rounded-lg text-sm font-medium">
                        {{ submitting ? 'Sending…' : 'Send request' }}
                    </button>
                </div>
            </div>
        </div>
    </StudentPortalLayout>
</template>

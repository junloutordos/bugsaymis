<script setup>
import { ref } from 'vue'
import axios from 'axios'

// "Check a PDF file" for the public verification pages. The file goes up as base64 JSON (Cloudflare blocks multipart).
const props = defineProps({ pdfRef: { type: String, required: true } })

const MAX = 15 * 1024 * 1024
const result = ref(null) // { kind: 'ok' | 'bad' | 'warn', text, note }
const busy = ref(false)

const card = 'rounded-2xl border border-[#DFE8F4] bg-white p-5 shadow-[0_10px_30px_rgba(10,42,94,.10)] break-words'
const label = 'mb-1.5 text-[11px] font-bold uppercase tracking-wider text-slate-500'

function readAsDataUrl(file) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader()
        reader.onload = () => resolve(reader.result)
        reader.onerror = () => reject(new Error('read'))
        reader.readAsDataURL(file)
    })
}

async function onPick(event) {
    const file = event.target.files?.[0]
    result.value = null
    if (!file) return
    if (file.size > MAX) { result.value = { kind: 'warn', text: 'That file is too large to check (15 MB limit).' }; return }
    busy.value = true
    try {
        const dataUrl = await readAsDataUrl(file)
        const { data } = await axios.post(route('verify.pdf-check'), { ref: props.pdfRef, pdf_base64: dataUrl })
        if (data.state === 'official') {
            result.value = {
                kind: 'ok', text: `Official copy. This exact file was issued by Atlas on ${data.issued_at}.`,
                note: data.older_than_latest_signature ? 'It was issued before the latest signature was added. Download the current copy to see every signature.' : '',
            }
        } else if (data.state === 'official_other_document') {
            result.value = { kind: 'warn', text: 'This is an official Atlas file, but it was issued for a different document than the one on this page.' }
        } else if (data.state === 'unreadable') {
            result.value = { kind: 'warn', text: 'Please choose a PDF file.' }
        } else {
            result.value = {
                kind: 'bad', text: 'Not an official copy. This file does not match any PDF Atlas has issued for this document.',
                note: data.document_has_records === false
                    ? 'Atlas has no recorded copy of this document yet, so this may be an older copy issued before copies were recorded (9 Dec 2026), or it may have been changed. Download a fresh copy from Atlas and compare.'
                    : 'It may have been edited, or re-saved or printed to PDF by another program. Download a fresh copy from Atlas and compare.',
            }
        }
    } catch (e) {
        result.value = { kind: 'warn', text: e.response?.data?.message || 'The file could not be checked. Check your connection and try again.' }
    } finally {
        busy.value = false
    }
}

const tone = { ok: 'bg-success-50 text-success-700', bad: 'bg-danger-50 text-danger-700', warn: 'bg-amber-50 text-amber-800' }
</script>

<template>
    <section :class="card">
        <p :class="label">Check a PDF file</p>
        <p class="text-lg font-bold leading-snug text-indigo-900">Is the PDF in your hand the official copy?</p>
        <p class="mt-1.5 text-sm text-slate-500">
            Choose the PDF file you received. Atlas compares it, byte for byte, with the files it has issued for this document.
            A single changed word makes it fail. Printed or scanned paper cannot be checked this way: compare it with a fresh download from Atlas.
        </p>
        <input type="file" accept="application/pdf,.pdf" class="mt-3 block w-full max-w-full text-sm" :disabled="busy" @change="onPick" />
        <div v-if="busy" class="mt-3 rounded-lg bg-slate-50 px-3 py-2.5 text-sm font-semibold text-slate-600" role="status">Checking…</div>
        <div v-else-if="result" class="mt-3 rounded-lg px-3 py-2.5 text-sm font-semibold" :class="tone[result.kind]" role="status">
            {{ result.kind === 'ok' ? '✓ ' : result.kind === 'bad' ? '✕ ' : '! ' }}{{ result.text }}
            <p v-if="result.note" class="mt-1.5 font-normal">{{ result.note }}</p>
        </div>
    </section>
</template>

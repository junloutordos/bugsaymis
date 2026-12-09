<script setup>
import { computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import VerifyShell from '@/Components/Verify/VerifyShell.vue'
import DigitalSignatureBlock from '@/Components/DigitalSignatureBlock.vue'
import PdfCheck from '@/Components/Verify/PdfCheck.vue'

const props = defineProps({
    valid:               Boolean,
    record:              { type: Object, default: null },
    signerSignatureUri:  { type: String, default: null },
    signatures:          { type: Array, default: () => [] },
    pdfRef:              { type: String, default: null },
})

const verified = computed(() => props.valid && !!props.record)
const someInvalid = computed(() => props.signatures.some(s => !s.valid))
const card = 'rounded-2xl border border-[#DFE8F4] bg-white p-5 shadow-[0_10px_30px_rgba(10,42,94,.10)] break-words'
const label = 'mb-1.5 text-[11px] font-bold uppercase tracking-wider text-slate-500'
</script>

<template>
    <Head title="Document Verification — Atlas" />

    <VerifyShell
        :tone="verified ? (someInvalid ? 'warning' : 'valid') : 'invalid'"
        :headline="verified ? (someInvalid ? 'Partially Verified' : 'Signatures Verified') : 'Invalid or Unknown Document'"
        :sub="verified
            ? (someInvalid ? 'Some signatures on this document may be invalid.' : 'These digital signatures are authentic. To check that a PDF has not been changed, use “Check a PDF file” below.')
            : 'This document could not be verified. It may have been altered or the link is invalid.'"
    >
        <template v-if="verified">
            <section :class="card">
                <p :class="label">Document</p>
                <p class="text-lg font-bold leading-snug text-indigo-900">{{ props.record.document_title }}</p>
            </section>

            <section :class="card">
                <p :class="label">{{ props.signatures.length > 1 ? `Digital Signatures (${props.signatures.length})` : 'Digital Signature' }}</p>
                <ol class="mt-3">
                    <li v-for="(sig, i) in props.signatures" :key="i" class="relative flex gap-3.5 pb-5 last:pb-0">
                        <span v-if="i < props.signatures.length - 1" class="absolute bottom-1 left-[13px] top-8 w-0.5 bg-indigo-100" aria-hidden="true" />
                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full font-bold"
                            :class="sig.valid === false ? 'bg-danger-50 text-danger-700' : 'bg-success-50 text-success-700'"
                            aria-hidden="true">{{ sig.valid === false ? '✕' : '✓' }}</span>
                        <div class="min-w-0 flex-1">
                            <p v-if="sig.stage" class="mb-1 flex flex-wrap items-center gap-2 text-[11px] font-bold uppercase tracking-wider text-indigo-600">
                                {{ sig.stage }}
                                <span v-if="sig.scanned" class="rounded bg-slate-100 px-1.5 py-0.5 text-slate-500">Scanned</span>
                                <span v-if="sig.valid === false" class="rounded bg-danger-50 px-1.5 py-0.5 text-danger-600">Invalid</span>
                            </p>
                            <DigitalSignatureBlock :image="sig.image" :name="sig.name" :position="sig.position" :signed-at="sig.signed_at" />
                        </div>
                    </li>
                </ol>
                <p v-if="props.record.signer.badge_id && props.signatures.length <= 1" class="mt-2 text-xs text-slate-500">
                    Badge No. {{ props.record.signer.badge_id }}
                </p>
            </section>

            <section v-if="props.record.metadata && Object.keys(props.record.metadata).length" :class="card">
                <p :class="label">Document Details</p>
                <dl class="space-y-1">
                    <div v-for="(val, key) in props.record.metadata" :key="key" class="flex gap-2 text-sm">
                        <dt class="shrink-0 capitalize text-slate-500">{{ String(key).replace(/_/g,' ') }}:</dt>
                        <dd class="min-w-0 text-slate-700">{{ val }}</dd>
                    </div>
                </dl>
            </section>

            <PdfCheck v-if="props.pdfRef" :pdf-ref="props.pdfRef" />

            <details :class="card">
                <summary class="cursor-pointer text-sm font-bold text-indigo-900">Technical details</summary>
                <p class="mt-2 text-xs text-slate-500">Verification token</p>
                <p class="break-all font-mono text-xs text-slate-500">{{ props.record.verification_token }}</p>
            </details>
        </template>

        <section v-else :class="card">
            <p :class="label">What you can do</p>
            <ul class="list-disc space-y-1 pl-5 text-sm text-slate-600">
                <li>Scan the QR code again from the original document.</li>
                <li>Check that the address begins with mis.crc.pshs.edu.ph.</li>
                <li>If you believe this is an error, contact the Atlas administrator.</li>
            </ul>
        </section>
    </VerifyShell>
</template>

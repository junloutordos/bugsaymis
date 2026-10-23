<script setup>
import { Head } from '@inertiajs/vue3'
import { CheckBadgeIcon, XCircleIcon, ShieldCheckIcon } from '@heroicons/vue/24/outline'
import DigitalSignatureBlock from '@/Components/DigitalSignatureBlock.vue'

const props = defineProps({
    valid:               Boolean,
    record:              { type: Object, default: null },
    signerSignatureUri:  { type: String, default: null },
    signatures:          { type: Array, default: () => [] },
})
</script>

<template>
    <Head title="Document Verification — Atlas" />

    <div class="min-h-screen bg-slate-50 flex flex-col items-center justify-center px-4 py-12">

        <!-- Header -->
        <div class="flex items-center gap-3 mb-8">
            <ShieldCheckIcon class="w-8 h-8 text-indigo-600" />
            <div>
                <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Philippine Science High School</p>
                <p class="text-lg font-bold text-slate-800 leading-tight">Atlas Document Verification</p>
            </div>
        </div>

        <!-- Valid -->
        <div v-if="props.valid && props.record" class="bg-white rounded-xl ring-1 ring-slate-200/70 shadow-sm w-full max-w-lg overflow-hidden">
            <!-- Green banner -->
            <div class="bg-success-600 px-6 py-5 flex items-center gap-3">
                <CheckBadgeIcon class="w-8 h-8 text-white shrink-0" />
                <div>
                    <p class="text-white font-bold text-lg leading-tight">Document Verified</p>
                    <p class="text-success-100 text-sm">This document is authentic and has not been altered.</p>
                </div>
            </div>

            <!-- Details -->
            <div class="px-6 py-5 space-y-4">
                <div>
                    <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-1">Document</p>
                    <p class="text-slate-800 font-semibold">{{ props.record.document_title }}</p>
                </div>

                <div class="border-t border-slate-100 pt-4">
                    <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-3">
                        {{ props.signatures.length > 1 ? `Digital Signatures (${props.signatures.length})` : 'Digital Signature' }}
                    </p>
                    <div class="space-y-3">
                        <div v-for="(sig, i) in props.signatures" :key="i">
                            <p v-if="sig.stage" class="mb-1 flex items-center gap-2 text-[11px] font-medium text-slate-500">
                                {{ sig.stage }}
                                <span v-if="sig.scanned" class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-slate-500">Scanned</span>
                                <span v-if="!sig.valid" class="rounded bg-danger-50 px-1.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-danger-600">Invalid</span>
                            </p>
                            <DigitalSignatureBlock :image="sig.image" :name="sig.name" :position="sig.position" :signed-at="sig.signed_at" />
                        </div>
                    </div>
                    <p v-if="props.record.signer.badge_id && props.signatures.length <= 1" class="mt-2 text-slate-400 text-xs">
                        Badge No. {{ props.record.signer.badge_id }}
                    </p>
                </div>

                <!-- Metadata -->
                <div v-if="props.record.metadata && Object.keys(props.record.metadata).length"
                     class="border-t border-slate-100 pt-4">
                    <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-2">Document Details</p>
                    <dl class="space-y-1">
                        <div v-for="(val, key) in props.record.metadata" :key="key" class="flex gap-2 text-sm">
                            <dt class="text-slate-500 capitalize shrink-0">{{ String(key).replace(/_/g,' ') }}:</dt>
                            <dd class="text-slate-700">{{ val }}</dd>
                        </div>
                    </dl>
                </div>

                <div class="border-t border-slate-100 pt-4">
                    <p class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider mb-1">Verification Token</p>
                    <p class="text-slate-400 text-xs font-mono break-all">{{ props.record.verification_token }}</p>
                </div>
            </div>
        </div>

        <!-- Invalid -->
        <div v-else class="bg-white rounded-xl ring-1 ring-slate-200/70 shadow-sm w-full max-w-lg overflow-hidden">
            <div class="bg-danger-600 px-6 py-5 flex items-center gap-3">
                <XCircleIcon class="w-8 h-8 text-white shrink-0" />
                <div>
                    <p class="text-white font-bold text-lg leading-tight">Invalid or Unknown Document</p>
                    <p class="text-danger-100 text-sm">This document could not be verified. It may have been altered or the link is invalid.</p>
                </div>
            </div>
            <div class="px-6 py-5">
                <p class="text-slate-600 text-sm">
                    If you believe this is an error, please contact the Atlas administrator.
                </p>
            </div>
        </div>

        <p class="mt-6 text-xs text-slate-400">Atlas &mdash; Document Integrity Verification System</p>
    </div>
</template>

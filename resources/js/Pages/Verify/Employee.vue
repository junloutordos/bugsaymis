<script setup>
import { Head } from '@inertiajs/vue3'
import { ShieldCheckIcon, UserIcon } from '@heroicons/vue/24/outline'
import VerifyShell from '@/Components/Verify/VerifyShell.vue'

const props = defineProps({
    valid:       Boolean,
    employee:    { type: Object, default: null },
    photoUri:    { type: String, default: null },
    verified_at: { type: String, default: null },
})

function formatDate(iso) {
    if (!iso) return ''
    return new Date(iso).toLocaleDateString('en-PH', {
        year: 'numeric', month: 'long', day: 'numeric',
        hour: '2-digit', minute: '2-digit',
    })
}
</script>

<template>
    <Head title="Employee ID Verification — Atlas" />

    <VerifyShell
        title="Employee ID Verification"
        :tone="valid && employee ? (employee.is_active ? 'valid' : 'warning') : 'invalid'"
        :headline="valid && employee ? (employee.is_active ? 'Verified — Active Employee' : 'No Longer Active') : 'Not Verified'"
        :sub="valid && employee
            ? (employee.is_active ? 'This ID belongs to a current PSHS-CRC employee.' : 'This ID is genuine but the holder is no longer an active PSHS-CRC employee.')
            : 'This code does not match any PSHS-CRC employee ID.'"
    >
        <section v-if="valid && employee" class="rounded-2xl border border-[#DFE8F4] bg-white p-5 shadow-[0_10px_30px_rgba(10,42,94,.10)] break-words">
            <!-- Details -->
            <div>
                <div class="flex items-start gap-4">
                    <div class="w-24 h-24 rounded-xl border border-slate-200 bg-slate-50 overflow-hidden flex items-center justify-center shrink-0">
                        <img v-if="photoUri" :src="photoUri" alt="Photo" class="w-full h-full object-cover" />
                        <UserIcon v-else class="w-10 h-10 text-slate-300" />
                    </div>
                    <div class="min-w-0">
                        <p class="text-slate-800 font-bold text-lg leading-tight">{{ employee.name }}</p>
                        <p class="text-slate-600 text-sm mt-0.5">{{ employee.position || '—' }}</p>
                        <p v-if="employee.office || employee.division" class="text-slate-500 text-sm">
                            {{ employee.office || employee.division }}
                        </p>
                        <p v-if="employee.employee_no" class="text-slate-400 text-xs mt-1.5">
                            Employee No. <span class="font-semibold text-slate-600">{{ employee.employee_no }}</span>
                        </p>
                    </div>
                </div>

                <div class="border-t border-slate-100 mt-5 pt-4 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-xs text-slate-500">
                    <span>Verified {{ formatDate(verified_at) }}</span>
                    <span class="inline-flex items-center gap-1">
                        <ShieldCheckIcon class="w-3.5 h-3.5" /> Live status from PSHS-CRC MIS
                    </span>
                </div>
            </div>
        </section>

        <section v-else class="rounded-2xl border border-[#DFE8F4] bg-white p-5 shadow-[0_10px_30px_rgba(10,42,94,.10)] break-words text-sm leading-relaxed text-slate-600">
            The QR code you scanned is not recognized. The card may be counterfeit, damaged,
            or its verification code may have been revoked. If you believe this is an error,
            contact the PSHS-CRC Records Office.
        </section>

        <template #footer>
            This page confirms employee identity in real time. It displays only the information
            printed on the ID card and the holder's current employment status.
        </template>
    </VerifyShell>
</template>

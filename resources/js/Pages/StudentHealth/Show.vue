<script setup>
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppCard from '@/Components/AppCard.vue'
import StudentProfileModal from '@/Components/StudentProfileModal.vue'
import {
    UserIcon, ArrowLeftIcon, ExclamationTriangleIcon,
    ShieldCheckIcon, ClipboardDocumentListIcon, BeakerIcon,
} from '@heroicons/vue/24/outline'

const props = defineProps({
    student: Object,
    health: Object,
    profile: Object,
})

const activeTab = ref('allergies')
const showProfile = ref(false)

const tabs = [
    { key: 'allergies',       label: 'Allergies',       icon: ExclamationTriangleIcon },
    { key: 'immunizations',   label: 'Immunizations',   icon: ShieldCheckIcon },
    { key: 'medical_history', label: 'Medical History', icon: ClipboardDocumentListIcon },
    { key: 'vitamins',        label: 'Vitamins',        icon: BeakerIcon },
]

const studentName = `${props.student.lastname}, ${props.student.firstname}${props.student.middlename ? ' ' + props.student.middlename : ''}`

function fmtDate(d) {
    if (!d || d === '0000-00-00') return '—'
    return new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
}
</script>

<template>
    <Head :title="`${studentName} — Medical Records`" />
    <AdminLayout :title="`${studentName} — Medical Records`">
        <div class="space-y-6">
            <!-- Back -->
            <button @click="router.visit(route('students.health.index'))" class="flex items-center gap-1 text-sm text-slate-500 hover:text-slate-700">
                <ArrowLeftIcon class="w-4 h-4" /> Back to list
            </button>

            <!-- Student Card -->
            <AppCard>
                <div class="flex flex-wrap items-center gap-6">
                    <div class="flex items-center gap-3">
                        <div class="w-12 h-12 rounded-full bg-danger-50 flex items-center justify-center">
                            <UserIcon class="w-6 h-6 text-danger-600" />
                        </div>
                        <div>
                            <p class="font-semibold text-slate-800 text-base">{{ studentName }}</p>
                            <p class="text-sm text-slate-500">{{ student.pisaysystemID || 'No barcode' }}</p>
                        </div>
                    </div>
                    <div class="grid grid-cols-2 sm:grid-cols-3 gap-x-8 gap-y-1 text-sm">
                        <div><span class="text-slate-400">Batch</span><p class="font-medium text-slate-700">{{ student.batch || '—' }}</p></div>
                        <div><span class="text-slate-400">Status</span><p class="font-medium text-slate-700">{{ student.status || '—' }}</p></div>
                        <div><span class="text-slate-400">Sex</span><p class="font-medium text-slate-700">{{ student.sex || '—' }}</p></div>
                    </div>
                    <div class="ml-auto flex items-center gap-4">
                        <button
                            type="button"
                            @click="showProfile = true"
                            class="text-sm text-indigo-600 hover:text-indigo-800 font-medium"
                        >
                            View Full Profile
                        </button>
                        <a
                            :href="route('guidance.cumulative.show', student.pisaysystemID)"
                            class="text-sm text-indigo-600 hover:text-indigo-800 font-medium"
                        >
                            Cumulative Profile →
                        </a>
                    </div>
                </div>
            </AppCard>

            <!-- Tabs -->
            <AppCard :padded="false">
                <div class="flex overflow-x-auto border-b border-slate-200">
                    <button
                        v-for="tab in tabs"
                        :key="tab.key"
                        @click="activeTab = tab.key"
                        class="flex items-center gap-1.5 px-4 py-3 text-sm font-medium whitespace-nowrap border-b-2 transition-colors"
                        :class="activeTab === tab.key
                            ? 'border-danger-500 text-danger-600 bg-danger-50'
                            : 'border-transparent text-slate-500 hover:text-slate-700'"
                    >
                        <component :is="tab.icon" class="w-4 h-4" />
                        {{ tab.label }}
                        <span
                            v-if="health[tab.key]?.length"
                            class="ml-1 px-1.5 py-0.5 rounded-full text-xs font-semibold"
                            :class="activeTab === tab.key ? 'bg-danger-100 text-danger-700' : 'bg-slate-100 text-slate-500'"
                        >{{ health[tab.key].length }}</span>
                    </button>
                </div>

                <div class="p-5">

                    <!-- ALLERGIES -->
                    <template v-if="activeTab === 'allergies'">
                        <div v-if="!health.allergies.length" class="text-sm text-slate-400">No allergy records.</div>
                        <div v-else class="space-y-3">
                            <div
                                v-for="r in health.allergies"
                                :key="r.id"
                                class="flex flex-wrap items-start gap-4 bg-slate-50 rounded-lg p-4 text-sm"
                                :class="r.allergy === 'yes' ? 'border-l-4 border-danger-500' : ''"
                            >
                                <div class="min-w-0 flex-1">
                                    <p class="font-medium text-slate-800">
                                        {{ r.allergy === 'yes' ? 'Has allergy' : 'No known allergy' }}
                                    </p>
                                    <p v-if="r.medication" class="text-slate-600 mt-0.5">Medication: {{ r.medication }}</p>
                                </div>
                                <p class="text-xs text-slate-400 shrink-0">{{ fmtDate(r.created_at) }}</p>
                            </div>
                        </div>
                    </template>

                    <!-- IMMUNIZATIONS -->
                    <template v-if="activeTab === 'immunizations'">
                        <div v-if="!health.immunizations.length" class="text-sm text-slate-400">No immunization records.</div>
                        <table v-stack-table v-else class="min-w-full text-sm">
                            <thead>
                                <tr class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">
                                    <th class="text-left pb-2">Vaccine</th>
                                    <th class="text-left pb-2">Date Administered</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="r in health.immunizations" :key="r.id" class="py-2">
                                    <td class="py-2 pr-4 font-medium text-slate-700">{{ r.vaccine || '—' }}</td>
                                    <td class="py-2 text-slate-500">{{ fmtDate(r.date_administered) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </template>

                    <!-- MEDICAL HISTORY -->
                    <template v-if="activeTab === 'medical_history'">
                        <div v-if="!health.medical_history.length" class="text-sm text-slate-400">No medical history recorded.</div>
                        <div v-else class="space-y-3">
                            <div
                                v-for="r in health.medical_history"
                                :key="r.id"
                                class="bg-slate-50 rounded-lg p-4 text-sm"
                            >
                                <div class="flex flex-wrap items-start justify-between gap-2">
                                    <p class="font-medium text-slate-800">{{ r.disease || 'Unspecified' }}</p>
                                    <p class="text-xs text-slate-400">{{ fmtDate(r.date_sustained) }}</p>
                                </div>
                                <div class="mt-1 flex gap-4 text-xs text-slate-500">
                                    <span v-if="r.opd" class="text-warning-600 font-medium">OPD</span>
                                    <span v-if="r.hospital_confinement" class="text-danger-600 font-medium">Hospital confinement</span>
                                </div>
                            </div>
                        </div>
                    </template>

                    <!-- VITAMINS -->
                    <template v-if="activeTab === 'vitamins'">
                        <div v-if="!health.vitamins.length" class="text-sm text-slate-400">No vitamins/supplements recorded.</div>
                        <table v-stack-table v-else class="min-w-full text-sm">
                            <thead>
                                <tr class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">
                                    <th class="text-left pb-2">Supplement</th>
                                    <th class="text-left pb-2">Date Taken</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="r in health.vitamins" :key="r.id">
                                    <td class="py-2 pr-4 font-medium text-slate-700">{{ r.vitamin || '—' }}</td>
                                    <td class="py-2 text-slate-500">{{ fmtDate(r.date_taken) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </template>

                </div>
            </AppCard>
        </div>

        <StudentProfileModal :show="showProfile" :student="profile" @close="showProfile = false" />
    </AdminLayout>
</template>

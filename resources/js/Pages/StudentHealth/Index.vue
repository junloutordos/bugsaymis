<script setup>
import { ref, computed, watch } from 'vue'
import StudentSortToggle from '@/Components/StudentSortToggle.vue'
import { Head, router } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppFilterBar from '@/Components/AppFilterBar.vue'
import AppTable from '@/Components/AppTable.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import EmptyState from '@/Components/EmptyState.vue'
import PaginationControl from '@/Components/PaginationControl.vue'
import { MagnifyingGlassIcon, UserIcon, HeartIcon, CheckCircleIcon } from '@heroicons/vue/24/outline'
import SearchInput from '@/Components/SearchInput.vue'
import AppActionCell from '@/Components/AppActionCell.vue'
import AppIconButton from '@/Components/AppIconButton.vue'

const props = defineProps({
    students: Array,
    filters: Object,
})

const search = ref(props.filters.search ?? '')

const PER_PAGE = ref(15)
const currentPage = ref(1)

const doSearch = () => {
    currentPage.value = 1
    router.get(route('students.health.index'), { search: search.value }, { preserveState: true, replace: true })
}

const totalPages = computed(() => Math.max(1, Math.ceil(props.students.length / PER_PAGE.value)))
const displayed = computed(() => {
    const start = (currentPage.value - 1) * PER_PAGE.value
    return props.students.slice(start, start + PER_PAGE.value)
})
</script>

<template>
    <Head title="Student Medical Records" />
    <AdminLayout title="Student Medical Records">
      <div class="mb-3 flex justify-end"><StudentSortToggle default-mode="alpha" /></div>
        <div class="space-y-5">
            <AppPageHeader title="Student Medical Records" :subtitle="`Allergies, immunizations, medical history, vitamins — ${students.length} students`">
                <template #actions>
                    <AppButton as="a" variant="secondary" :href="route('guidance.cumulative.index')">Cumulative Records</AppButton>
                </template>
            </AppPageHeader>

            <AppFilterBar>
                <SearchInput v-model="search" placeholder="Search by name or student ID…" @search="doSearch" />
            </AppFilterBar>

            <AppTable :is-empty="displayed.length === 0" :skeleton-cols="5">
                <template #head>
                    <tr>
                        <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Student</th>
                        <th class="text-left px-4 py-3 text-[11px] font-semibold text-slate-500 uppercase tracking-wider hidden sm:table-cell">Barcode</th>
                        <th class="text-left px-4 py-3 text-[11px] font-semibold text-slate-500 uppercase tracking-wider hidden md:table-cell">Batch</th>
                        <th class="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Records</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </template>

                <tr
                    v-for="s in displayed"
                    :key="s.id"
                    class="hover:bg-slate-50 cursor-pointer"
                    @click="router.visit(route('students.health.show', s.pisaysystemID))"
                >
                    <td class="px-4 py-3">
                        <div class="flex items-center gap-2">
                            <div class="w-8 h-8 rounded-full bg-danger-50 flex items-center justify-center shrink-0">
                                <UserIcon class="w-4 h-4 text-danger-600" />
                            </div>
                            <div>
                                <p class="font-medium text-slate-800">{{ s.lastname }}, {{ s.firstname }}</p>
                                <p class="text-xs text-slate-400">{{ s.sex }}</p>
                            </div>
                        </div>
                    </td>
                    <td class="px-4 py-3 text-slate-500 font-mono text-xs hidden sm:table-cell">{{ s.pisaysystemID || '—' }}</td>
                    <td class="px-4 py-3 text-slate-500 hidden md:table-cell">{{ s.batch || '—' }}</td>
                    <td class="px-4 py-3">
                        <span v-if="s.has_health_record" class="inline-flex items-center gap-1 text-success-600 text-xs font-medium">
                            <CheckCircleIcon class="w-3.5 h-3.5" /> Has records
                        </span>
                        <span v-else class="text-slate-400 text-xs">—</span>
                    </td>
                    <td class="px-4 py-3 text-right">
                      <AppActionCell>
                        <AppIconButton intent="view" external :href="route('students.health.show', s.pisaysystemID)" @click.stop />
                      </AppActionCell>
                    </td>
                </tr>

                <template #empty>
                    <EmptyState title="No students found" />
                </template>

                <template #footer>
                    <PaginationControl
                        :current-page="currentPage"
                        :total-pages="totalPages"
                        @prev="currentPage--"
                        @next="currentPage++"
                        @page="currentPage = $event" :per-page="PER_PAGE" :total="students.length" :page-sizes="[10, 15, 25, 50, 100]" @per-page="PER_PAGE = $event; currentPage = 1"
                    />
                </template>
            </AppTable>
        </div>
    </AdminLayout>
</template>

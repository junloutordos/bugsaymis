<script setup>
import { ref } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import { PrinterIcon, DocumentArrowDownIcon, ArrowLeftIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  pdsId: Number,
  htmlUrl: String,
  pdfUrl: String,
  excelUrl: String,
  backUrl: String,
})

const frame = ref(null)
const loaded = ref(false)

function printForm() {
  frame.value?.contentWindow?.focus()
  frame.value?.contentWindow?.print()
}
</script>

<template>
  <Head title="Print PDS" />
  <AdminLayout title="Print PDS">
    <div class="max-w-5xl mx-auto">
      <AppPageHeader title="Print Personal Data Sheet" subtitle="CS Form No. 212 (Revised 2026) — preview exactly as it prints">
        <template #actions>
          <Link :href="backUrl" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50">
            <ArrowLeftIcon class="h-4 w-4" /> Back
          </Link>
          <AppButton variant="primary" :disabled="!loaded" @click="printForm">
            <PrinterIcon class="h-4 w-4" /> Print
          </AppButton>
          <AppButton as="a" :href="pdfUrl" variant="secondary">
            <DocumentArrowDownIcon class="h-4 w-4" /> PDF
          </AppButton>
          <AppButton as="a" :href="excelUrl" variant="secondary">
            <DocumentArrowDownIcon class="h-4 w-4" /> Excel
          </AppButton>
        </template>
      </AppPageHeader>

      <p class="mb-3 text-xs text-slate-500">
        Print on A4 with margins set to "Default" and scale 100%. The PDF button gives the same pages as a file.
      </p>

      <div class="rounded-lg border border-slate-200 bg-slate-200 overflow-hidden">
        <iframe
          ref="frame"
          :src="htmlUrl"
          title="Personal Data Sheet preview"
          class="w-full bg-slate-200"
          style="height: 80vh"
          @load="loaded = true"
        />
      </div>
    </div>
  </AdminLayout>
</template>

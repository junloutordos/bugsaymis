<script setup>
import { computed } from 'vue'
import { MONTHS, cellFor, printRows, printNotes } from '@/Composables/pmsSheet.js'

// Official form PSHS-00-F-GSM-06. Always black on white, whatever the app theme.
const props = defineProps({
  pms: { type: Object, required: true },
  equipments: { type: Array, required: true },
  scheduled: { type: Object, required: true },
  prepared_by: Object,
  noted_by: Object,
  approval_status: String,
  declined_reason: String,
})

const rows = computed(() => printRows(props.equipments))
const notes = computed(() => printNotes(props.equipments))

const signedDate = (iso) => {
  if (!iso) return ''
  const d = new Date(iso)
  return isNaN(d) ? '' : d.toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
}
</script>

<template>
  <div class="theme-light bg-white text-slate-900">
    <div class="text-center mb-2">
      <h2 class="text-sm font-semibold">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</h2>
      <h3 class="text-sm">CAMPUS: CARAGA REGION</h3>
      <h1 class="text-lg font-semibold mt-1 underline tracking-tight">PREVENTIVE MAINTENANCE SCHEDULE</h1>
      <p class="mt-1">For the School Year <span class="underline">{{ pms.school_year }}</span></p>
    </div>
    <div class="flex justify-between text-sm mb-2">
      <p><strong>AREA:</strong> <span class="underline">{{ pms.office_area }}</span></p>
      <p><strong>Page:</strong>  ___ of ____</p>
    </div>
    <table class="border-collapse w-full text-center text-[10pt] border border-black">
      <thead>
        <tr>
          <th class="border border-black px-1 py-0.5">Eqpt/Instrmt No.</th>
          <th class="border border-black px-1 py-0.5">Description</th>
          <th class="border border-black px-1 py-0.5">Location</th>
          <th class="border border-black px-1 py-0.5">Frequency</th>
          <th v-for="m in MONTHS" :key="m" class="border border-black px-1 py-0.5">{{ m }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="(eq, i) in rows" :key="eq.id">
          <td class="border border-black px-1 py-0.5">{{ i + 1 }}</td>
          <td class="border border-black px-1 py-0.5" :class="eq.removed ? 'line-through' : ''">{{ eq.description }}</td>
          <td class="border border-black px-1 py-0.5">{{ eq.room || '-' }}</td>
          <td class="border border-black px-1 py-0.5">{{ pms.frequency }}</td>
          <td v-for="(m, idx) in MONTHS" :key="m" class="border border-black px-1 py-0.5 text-lg leading-tight font-bold">
            <template v-for="c in [cellFor(eq, idx, scheduled)]" :key="c.state">
              <span v-if="c.state === 'done'" class="text-blue-600">*</span>
              <span v-else-if="c.state === 'not_attended'" class="text-red-600">×</span>
              <span v-else-if="c.state === 'scheduled'" class="text-green-600">✓</span>
            </template>
          </td>
        </tr>
        <tr v-if="!rows.length">
          <td :colspan="MONTHS.length + 4" class="border border-black px-1 py-0.5">No equipments assigned.</td>
        </tr>
      </tbody>
    </table>
    <div class="mt-2 text-xs">
      <p>
        <strong>Legend:</strong>
        <span class="ml-6 text-green-600">✓</span> - scheduled;
        <span class="ml-6 text-red-600">×</span> - not attended;
        <span class="ml-6 text-blue-600">*</span> - done as scheduled
      </p>
      <div v-if="notes.length" class="mt-2">
        <p class="font-semibold">Remarks:</p>
        <p v-for="(n, i) in notes" :key="i">{{ n }}</p>
      </div>
    </div>
    <div class="avoid-break">
    <!-- Footer -->
    <div class="mt-2 border text-sm">
      <table class="w-full border-collapse">
        <tbody>
          <tr>
            <td class="border border-black px-2 py-2 align-top w-1/4">
              <p class="mb-2">Prepared By:</p>
              <div class="h-10 flex items-end justify-center">
                <img v-if="prepared_by?.signature_uri" :src="prepared_by.signature_uri" alt="Signature" class="theme-light max-h-10 object-contain" />
              </div>
              <p class="font-semibold underline text-center uppercase">
                {{ prepared_by?.name || "________________" }}
              </p>
              <p class="text-center">
                {{ prepared_by?.position || "________________" }}
              </p>
            </td>
            <td class="border border-black px-2 py-2 w-1/4 align-top">
              <p>Date: {{ signedDate(prepared_by?.signed_at) }}</p>
            </td>
            <td class="border border-black px-2 py-2 align-top w-1/4">
              <p class="mb-2">Noted By:</p>
              <div class="h-10 flex items-end justify-center">
                <img v-if="noted_by?.signature_uri" :src="noted_by.signature_uri" alt="Signature" class="theme-light max-h-10 object-contain" />
              </div>
              <template v-if="noted_by">
                <p class="font-semibold underline text-center uppercase">{{ noted_by.name }}</p>
                <p class="text-center">{{ noted_by.position || "________________" }}</p>
              </template>
              <template v-else>
                <p class="text-center text-slate-500 italic">
                  {{ approval_status === 'declined' ? `Declined${declined_reason ? ': ' + declined_reason : ''}` : 'Pending OCD Approval' }}
                </p>
              </template>
            </td>
            <td class="border border-black px-2 py-2 w-1/4 align-top">
              <p>Date: {{ signedDate(noted_by?.signed_at) }}</p>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="flex justify-between text-sm mb-4 mt-2">
      <p>PSHS-00-F-GSM-06-Ver02-Rev0-02/01/20</p>
    </div>
    </div>
  </div>
</template>

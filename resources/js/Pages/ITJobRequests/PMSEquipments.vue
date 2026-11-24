<script setup>
import { Head, useForm } from "@inertiajs/vue3"
import AdminLayout from "@/Layouts/AdminLayout.vue"
import { computed, ref, reactive } from "vue"
import html2pdf from "html2pdf.js"
import { ArrowDownTrayIcon } from "@heroicons/vue/24/outline"
import Swal from "sweetalert2"
import { useSubmit } from "@/Composables/useSubmit"
import AppPageHeader from "@/Components/AppPageHeader.vue"
import AppButton from "@/Components/AppButton.vue"
import AppCard from "@/Components/AppCard.vue"
import AppModal from "@/Components/AppModal.vue"
import AppInput from "@/Components/AppInput.vue"
import AppTextarea from "@/Components/AppTextarea.vue"

const props = defineProps({
  pms: Object,
  equipments: Array, // equipments should now include `history_dates` array from backend
  prepared_by: Object,
  noted_by: Object,
  approval_status: String,
  declined_reason: String,
})

const { isSubmitting, submit } = useSubmit()

function formatSignedDate(iso) {
  if (!iso) return ''
  const d = new Date(iso)
  return isNaN(d) ? '' : d.toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
}

// Months
const months = [
  "Aug", "Sept", "Oct", "Nov", "Dec",
  "Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul"
]

// Modal state
const showModal = ref(false)
const selectedEquipment = ref(null)
const selectedMonth = ref(null)
const checklistItems = ref([])
const checklistStatus = reactive([])

// Additional modal inputs
const modalData = reactive({
  actualDate: "",
  pmsType: "PMS",
  cost: 0,
  remarks: ""
})

// Equipment checklist mapping
const equipmentChecklist = {
  "CPU/System Unit": [
    "Clean external casing and vents",
    "Check power cables and plugs",
    "Verify fans and temperature",
    "Update OS & antivirus",
    "Backup important files",
    "Inspect for unusual noises or errors"
  ],
  "Monitor": [
    "Clean screen and casing",
    "Inspect power cable and connectors",
    "Check display brightness & resolution",
    "Look for dead pixels or flickering"
  ],
  "Mouse": [
    "Clean exterior",
    "Check cable or wireless connection",
    "Test responsiveness and buttons"
  ],
  "Keyboard": [
    "Clean keys and casing",
    "Test all keys",
    "Check connection/cable or wireless functionality"
  ],
  "UPS": [
    "Check battery health and charge",
    "Inspect cables and connections",
    "Test output voltage and backup duration"
  ],
  "AVR (Automatic Voltage Regulator)": [
    "Inspect input/output connections",
    "Check voltage regulation performance",
    "Test overload and protection functionality"
  ],
  "Printer": [
    "Clean exterior and interior (rollers, trays)",
    "Check cartridges/toner levels",
    "Test print quality",
    "Inspect cables and connections"
  ],
  "Laptop": [
    "Clean screen, keyboard, and touchpad",
    "Check battery health and charging",
    "Update OS & antivirus",
    "Backup critical files"
  ],
  "Scanner": [
    "Clean scanning surface and exterior",
    "Check cables and connection",
    "Test scanning quality and calibration"
  ],
  "Projector": [
    "Clean lens and vents",
    "Check lamp hours",
    "Test display quality",
    "Inspect cables and connectivity"
  ],
  "Network Devices": [
    "Inspect cables, ports, and connectors",
    "Check firmware updates",
    "Test network speed and connectivity",
    "Clean dust from vents"
  ],
  "CCTV Camera": [
    "Clean lens and exterior",
    "Verify positioning and focus",
    "Check cabling and connections",
    "Test video feed"
  ],
  "CCTV NVR/DVR": [
    "Check hard drive health",
    "Verify recording settings",
    "Update firmware",
    "Inspect power and network connections"
  ],
  "Access Point": [
    "Check signal strength and coverage",
    "Inspect cabling and power supply",
    "Update firmware",
    "Test connectivity"
  ],
  "Other": [
    "Follow manufacturer's recommended preventive maintenance",
    "Clean, inspect, and test functionality as applicable"
  ]
}

// Open modal
const openModal = (equipment, monthIdx) => {
  selectedEquipment.value = equipment
  selectedMonth.value = monthIdx
  checklistItems.value = equipmentChecklist[equipment.category] || ["No checklist available."]

  // Init checklist state
  if (!selectedEquipment.value.checklistStatus) selectedEquipment.value.checklistStatus = {}
  if (!selectedEquipment.value.checklistStatus[monthIdx]) {
    selectedEquipment.value.checklistStatus[monthIdx] = checklistItems.value.map(() => false)
  }

  checklistStatus.length = 0
  checklistStatus.push(...selectedEquipment.value.checklistStatus[monthIdx])

  // Reset modal inputs
  modalData.actualDate = ""
  modalData.pmsType = "PMS"
  modalData.cost = 0
  modalData.remarks = ""

  showModal.value = true
}

// Inertia form
const form = useForm({
  ict_pms_id: props.pms.id,
  equipment_id: null,
  pms_date: "",
  description: "",
  type: "PMS",
  cost_of_repair: 0,
  remarks: ""
})

// Save activity
const saveActivity = () => {
  const description = checklistItems.value
    .filter((_, idx) => checklistStatus[idx])
    .join(", ")

  // ✅ Always PMS regardless of checked items
  const type = "PMS"

  form.ict_pms_id = props.pms.id
  form.equipment_id = selectedEquipment.value.id
  form.pms_date = modalData.actualDate || new Date().toISOString().split("T")[0]
  form.description = description
  form.type = type
  form.cost_of_repair = modalData.cost
  form.remarks = modalData.remarks

  Swal.fire({ title: 'Saving PMS activity...', allowOutsideClick: false, allowEscapeKey: false, showConfirmButton: false, didOpen: () => { Swal.showLoading() } })
  submit.post(route("ict-pms-history.store"), form, {
    preserveScroll: true,
    onSuccess: () => {
      // immediately reflect done state
      if (!selectedEquipment.value.history_dates) {
        selectedEquipment.value.history_dates = []
      }
      selectedEquipment.value.history_dates.push(form.pms_date)

      Swal.fire({
        icon: "success",
        title: "Saved!",
        text: "PMS history has been recorded successfully.",
        timer: 2000,
        showConfirmButton: false
      })

      showModal.value = false
      form.reset("equipment_id", "pms_date", "description", "type", "cost_of_repair", "remarks")
    },
    onError: () => {
      Swal.fire({
        icon: "error",
        title: "Error",
        text: "Failed to save PMS history. Please try again."
      })
    }
  })
}


// Export PDF
const exportPDF = () => {
  const content = document.getElementById("pdfContent")
  const opt = {
    margin: 0.5,
    filename: `PMS_${props.pms.office_area}_${props.pms.school_year}.pdf`,
    image: { type: "jpeg", quality: 0.98 },
    html2canvas: { scale: 2, backgroundColor: null },
    jsPDF: { unit: "in", format: "a4", orientation: "landscape" }
  }
  // Open the PDF in a browser tab (like the ITJR PDF) instead of auto-downloading it. The tab is opened
  // synchronously on click so the popup blocker allows it; the PDF is rendered, then loaded into it.
  const tab = window.open("", "_blank")
  html2pdf().set(opt).from(content).outputPdf("blob").then((blob) => {
    const url = URL.createObjectURL(new Blob([blob], { type: "application/pdf" }))
    if (tab) tab.location.href = url
    else window.location.href = url
  }).catch(() => { if (tab) tab.close() })
}

// Scheduled map
const monthStatusMap = computed(() => {
  const map = {}
  if (props.pms?.schedule_dates?.length) {
    props.pms.schedule_dates.forEach(d => {
      const date = new Date(d.schedule_date)
      const month = date.toLocaleString("en-US", { month: "short" })
      const idx = months.findIndex(m => m.toLowerCase().startsWith(month.toLowerCase()))
      if (idx !== -1) {
        map[idx] = d.status
      }
    })
  }
  return map
})

// History map: equipment -> [monthIdx]
const equipmentHistoryMap = computed(() => {
  const map = {}
  props.equipments.forEach(eq => {
    map[eq.id] = []
    if (eq.history_dates?.length) {
      eq.history_dates.forEach(d => {
        const date = new Date(d)
        const month = date.toLocaleString("en-US", { month: "short" })
        const idx = months.findIndex(m => m.toLowerCase().startsWith(month.toLowerCase()))
        if (idx !== -1) map[eq.id].push(idx)
      })
    }
  })
  return map
})
</script>

<template>
  <Head title="Preventive Maintenance Schedule" />
  <AdminLayout title="Preventive Maintenance Schedule">

    <!-- Page Header -->
    <AppPageHeader title="PMS Equipment Details" :subtitle="`${pms.office_area} — ${pms.school_year}`">
      <template #actions>
        <AppButton variant="secondary" @click="exportPDF">
          <ArrowDownTrayIcon class="w-4 h-4" />
          Export PDF
        </AppButton>
      </template>
    </AppPageHeader>

    <!-- Card Display -->
    <AppCard>
      <div id="pdfContent">
        <!-- Header -->
        <div class="text-center mb-4">
          <h2 class="text-sm font-semibold">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</h2>
          <h3 class="text-sm">CAMPUS: CARAGA REGION</h3>
          <h1 class="font-heading text-xl sm:text-2xl font-semibold mt-2 underline text-slate-900 tracking-tight">PREVENTIVE MAINTENANCE SCHEDULE</h1>
          <p class="mt-1">For the School Year <span class="underline">{{ pms.school_year }}</span></p>
        </div>

        <!-- Area / Page -->
        <div class="flex justify-between text-sm mb-4">
          <p><strong>AREA:</strong> <span class="underline">{{ pms.office_area }}</span></p>
          <p><strong>Page:</strong>  ___ of ____</p>
        </div>

        <!-- Table -->
        <div class="overflow-x-auto">
          <table class="border-collapse w-full text-center text-[10pt] border border-black">
            <thead>
              <tr>
                <th class="border border-black p-1">Eqpt/Instrmt No.</th>
                <th class="border border-black p-1">Description</th>
                <th class="border border-black p-1">Location</th>
                <th class="border border-black p-1">Frequency</th>
                <th v-for="m in months" :key="m" class="border border-black p-1">{{ m }}</th>
              </tr>
            </thead>
            <tbody>
            <tr v-for="(eq, i) in equipments" :key="eq.id">
              <td class="border border-black p-1">{{ i + 1 }}</td>
              <td class="border border-black p-1">{{ eq.description }}</td>
              <td class="border border-black p-1">{{ eq.room || '-' }}</td>
              <td class="border border-black p-1">{{ pms.frequency }}</td>

              <!-- PMS history per month -->
              <td v-for="(m, idx) in months" :key="m" class="border border-black p-1 text-center">
                <!-- PMS history exists -->
                <span
                  v-if="equipmentHistoryMap[eq.id]?.includes(idx)"
                  class="text-blue-600 text-2xl font-bold"
                >*</span>

                <!-- Scheduled but not yet done -->
                <span
                  v-else-if="monthStatusMap[idx]"
                  class="text-green-600 text-2xl font-bold cursor-pointer"
                  @click="openModal(eq, idx)"
                >✓</span>
              </td>
            </tr>

            <!-- No equipments fallback -->
            <tr v-if="equipments.length === 0">
              <td :colspan="months.length + 4" class="border border-black p-1 text-slate-500 text-center">
                No equipments assigned.
              </td>
            </tr>
          </tbody>

          </table>
        </div>

        <!-- Legend -->
        <div class="mt-4 text-xs">
          <p>
            <strong>Legend:</strong> &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
            <span class="text-green-600">✓</span> - scheduled; &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
            <span class="text-red-600">×</span> - not attended; &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
            <span class="text-blue-600">*</span> - done as scheduled
          </p>
        </div>

        <!-- Footer -->
        <div class="mt-4 border text-sm">
          <table class="w-full border-collapse">
            <tbody>
              <tr>
                <td class="border border-black px-2 py-2 align-top w-1/4">
                  <p class="mb-2">Prepared By:</p>
                  <div class="h-10 flex items-end justify-center">
                    <img v-if="prepared_by?.signature_uri" :src="prepared_by.signature_uri" alt="Signature" class="max-h-10 object-contain" />
                  </div>
                  <p class="font-semibold underline text-center uppercase">
                    {{ prepared_by?.name || "________________" }}
                  </p>
                  <p class="text-center">
                    {{ prepared_by?.position || "________________" }}
                  </p>
                </td>
                <td class="border border-black px-2 py-2 w-1/4 align-top">
                  <p>Date: {{ formatSignedDate(prepared_by?.signed_at) }}</p>
                </td>
                <td class="border border-black px-2 py-2 align-top w-1/4">
                  <p class="mb-2">Noted By:</p>
                  <div class="h-10 flex items-end justify-center">
                    <img v-if="noted_by?.signature_uri" :src="noted_by.signature_uri" alt="Signature" class="max-h-10 object-contain" />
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
                  <p>Date: {{ formatSignedDate(noted_by?.signed_at) }}</p>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="flex justify-between text-sm mb-4 mt-2">
          <p>PSHS-00-F-GSM-06-Ver02-Rev0-02/01/20</p>
        </div>
      </div>
    </AppCard>

    <!-- PMS Checklist Modal -->
    <AppModal :show="showModal" title="PMS Checklist" @close="showModal = false">
      <div class="space-y-4">
        <div class="text-sm text-slate-700 space-y-1">
          <p><span class="font-medium text-slate-600">Equipment:</span> {{ selectedEquipment.description }}</p>
          <p><span class="font-medium text-slate-600">Month:</span> {{ months[selectedMonth] }}</p>
        </div>

        <!-- Checklist -->
        <div class="space-y-2">
          <label v-for="(item, idx) in checklistItems" :key="idx" class="flex items-center gap-2 text-sm text-slate-700 cursor-pointer">
            <input type="checkbox" v-model="checklistStatus[idx]" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
            <span>{{ item }}</span>
          </label>
        </div>

        <!-- Additional Inputs -->
        <div class="space-y-3 pt-2 border-t border-slate-100">
          <AppInput type="date" v-model="modalData.actualDate" label="Actual PMS Date" />
          <input type="hidden" v-model="modalData.pmsType" />
          <AppInput type="number" v-model="modalData.cost" min="0" step="0.01" label="Cost of Repair (if any)" />
          <AppTextarea v-model="modalData.remarks" :rows="2" label="Remarks" />
        </div>
      </div>

      <template #footer>
        <AppButton variant="secondary" @click="showModal = false">Cancel</AppButton>
        <AppButton :loading="isSubmitting" :disabled="isSubmitting" @click="saveActivity">
          {{ isSubmitting ? 'Saving…' : 'Save' }}
        </AppButton>
      </template>
    </AppModal>
  </AdminLayout>
</template>

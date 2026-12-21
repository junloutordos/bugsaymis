<script setup>
// The rater's view of the add/remove-function requests waiting on this IPCR. The Approvals inbox lists the same
// requests; deciding here goes through the same approve/decline routes, so the two can never disagree.
import { ref } from "vue"
import { router } from "@inertiajs/vue3"
import Swal from "sweetalert2"
import AppModal from "@/Components/AppModal.vue"
import AppButton from "@/Components/AppButton.vue"
import FunctionRequestChangePlanModal from "@/Components/IPCRV2/FunctionRequestChangePlanModal.vue"
import { planLabel } from "@/Utils/ipcrFunctionRequests.js"

defineProps({ requests: { type: Array, default: () => [] } })

const reviewing = ref(null)
const declining = ref(null)
const note = ref("")
const busy = ref(false)

const explain = (errors) => Swal.fire({ icon: "error", title: "Could not complete this", text: errors?.request ?? errors?.reason ?? errors?.message ?? "It may have already been decided." })

const finish = () => {
  reviewing.value = null
  declining.value = null
  note.value = ""
  busy.value = false
}

function approve(planIds) {
  const item = reviewing.value
  busy.value = true
  router.post(route("approvals.approve", { type: item.type, id: item.id }), planIds ? { plan_ids: planIds } : {}, {
    preserveScroll: true,
    onSuccess: finish,
    onError: (errors) => { finish(); explain(errors) },
    onFinish: () => { busy.value = false },
  })
}

function decline() {
  const item = declining.value
  if (!note.value.trim()) return
  busy.value = true
  router.post(route("approvals.decline", { type: item.type, id: item.id }), { reason: note.value.trim() }, {
    preserveScroll: true,
    onSuccess: finish,
    onError: (errors) => { finish(); explain(errors) },
    onFinish: () => { busy.value = false },
  })
}
</script>

<template>
  <section v-if="requests.length" class="mb-4 rounded-xl border border-indigo-200 bg-white shadow-sm" aria-label="Function requests waiting">
    <div class="flex items-center gap-2 border-b border-indigo-100 bg-indigo-50/60 px-4 py-3">
      <h2 class="text-sm font-semibold text-indigo-900">Function requests waiting</h2>
      <span class="rounded-full bg-indigo-600 px-2 py-0.5 text-[11px] font-semibold text-white">{{ requests.length }}</span>
    </div>
    <ul class="divide-y divide-slate-100">
      <li v-for="r in requests" :key="r.id" class="px-4 py-3">
        <p class="text-sm font-semibold text-slate-900">{{ r.summary }}</p>
        <p class="mt-0.5 text-xs text-slate-500">{{ r.requester_name }} asks for this. Weights are shared out again if you approve.</p>
        <p v-if="r.reason" class="mt-2 break-words text-sm text-slate-600"><span class="font-medium text-slate-700">Why:</span> {{ r.reason }}</p>
        <ul v-if="r.extra.is_add && r.extra.plans.length" class="mt-2 space-y-1">
          <li v-for="p in r.extra.plans" :key="p.id" class="break-words rounded-lg bg-slate-50 px-3 py-1.5 text-xs text-slate-600">{{ planLabel(p) }}</li>
        </ul>
        <div class="mt-3 flex flex-col gap-2 sm:flex-row">
          <AppButton @click="reviewing = r">Review and approve</AppButton>
          <AppButton variant="secondary" @click="declining = r">Decline</AppButton>
        </div>
      </li>
    </ul>

    <FunctionRequestChangePlanModal :show="!!reviewing" :item="reviewing" :busy="busy" @close="reviewing = null" @confirm="approve" />

    <AppModal :show="!!declining" title="Decline this request?" :subtitle="declining?.summary" size="md" @close="finish">
      <label for="fr-decline-note" class="mb-1 block text-sm font-medium text-slate-700">Tell the employee why <span class="text-danger-600">*</span></label>
      <textarea id="fr-decline-note" v-model="note" rows="3" maxlength="1000" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
      <template #footer>
        <AppButton variant="secondary" @click="finish">Cancel</AppButton>
        <AppButton :disabled="busy || !note.trim()" @click="decline">Decline request</AppButton>
      </template>
    </AppModal>
  </section>
</template>

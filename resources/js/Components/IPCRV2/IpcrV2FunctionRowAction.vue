<script setup>
// Under a function's name in an item table: ask to remove it, see it is locked to its source, or see a removal is waiting.
import { computed } from "vue"
import { LockClosedIcon, ClockIcon } from "@heroicons/vue/24/outline"

const props = defineProps({
  item: { type: Object, required: true },
  functionType: { type: String, required: true }, // core | support
  meta: { type: Object, default: null },          // { canRequest, locked: {id: reason}, pendingRemoval: [ids] }
})
const emit = defineEmits(["request-removal"])

const id = computed(() => props.item.employee_function_id)
const lockReason = computed(() => (id.value != null ? props.meta?.locked?.[id.value] ?? null : null))
const pending = computed(() => id.value != null && (props.meta?.pendingRemoval ?? []).includes(id.value))
</script>

<template>
  <div v-if="meta && id != null" class="mt-1 font-normal">
    <span v-if="lockReason" class="inline-flex items-center gap-1 text-[11px] text-slate-400" :title="`${lockReason}: changed where it comes from, not here.`">
      <LockClosedIcon class="h-3 w-3" aria-hidden="true" />{{ lockReason }}
    </span>
    <span v-else-if="pending" class="inline-flex items-center gap-1 text-[11px] font-medium text-amber-700">
      <ClockIcon class="h-3 w-3" aria-hidden="true" />Removal requested
    </span>
    <button v-else-if="meta.canRequest" type="button" class="text-[11px] font-medium text-indigo-600 hover:underline" @click.stop="emit('request-removal', { id, label: item.label, function_type: functionType })">Request removal</button>
  </div>
</template>

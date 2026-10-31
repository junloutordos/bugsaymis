<script setup>
import { computed } from 'vue'
import { PencilSquareIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  signer: { type: Object, required: true }, // { name, isMe, hasPin, hasSignatureImage }
  sign: { type: Boolean, default: false },
  pin: { type: String, default: '' },
  idPrefix: { type: String, default: 'sign' },
})
const emit = defineEmits(['update:sign', 'update:pin'])

const canSignNow = computed(() => props.signer.isMe && props.signer.hasSignatureImage)
</script>

<template>
  <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4">
    <div class="flex items-start gap-3">
      <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-white text-slate-500 ring-1 ring-slate-200"><PencilSquareIcon class="h-4 w-4" /></span>
      <div class="min-w-0 flex-1">
        <label :for="`${idPrefix}-sign-now`" class="flex cursor-pointer items-center gap-2 text-sm font-medium text-slate-800">
          <input
            :id="`${idPrefix}-sign-now`"
            type="checkbox"
            class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
            :checked="sign"
            :disabled="!canSignNow"
            @change="emit('update:sign', $event.target.checked)"
          />
          Sign now as Registrar
        </label>
        <input
          v-if="sign && signer.hasPin"
          type="password"
          inputmode="numeric"
          autocomplete="off"
          maxlength="12"
          :value="pin"
          placeholder="Signature PIN"
          class="app-input mt-2 sm:w-56"
          @input="emit('update:pin', $event.target.value)"
        />
        <p v-if="!signer.isMe" class="mt-1.5 text-xs text-slate-500">
          Only the Registrar Unit head<template v-if="signer.name"> ({{ signer.name }})</template> can sign. The slip will wait in their “For Signatures” queue.
        </p>
        <p v-else-if="!signer.hasSignatureImage" class="mt-1.5 text-xs text-amber-600">Set your signature image first (Profile → Signature) to sign now.</p>
      </div>
    </div>
  </div>
</template>

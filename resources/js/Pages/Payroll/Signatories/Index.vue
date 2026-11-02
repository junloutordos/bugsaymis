<script setup>
import { Head, router, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppInput from '@/Components/AppInput.vue'
import { useSubmit } from '@/Composables/useSubmit'

const props = defineProps({ slots: Array, resolvers: Array })

const { isSubmitting, submit } = useSubmit()
const errors = computed(() => usePage().props.errors ?? {})
const flash = computed(() => usePage().props.flash ?? {})

const RESOLVER = { position: 'By position', role: 'By role', user: 'A named person' }
const editing = ref(null)
const form = ref({})
const q = ref('')
const found = ref([])
const actingName = ref('')

function open(slot) {
  editing.value = slot
  form.value = {
    designation: slot.designation ?? '', resolver: slot.resolver, resolver_value: slot.resolver_value, is_active: slot.is_active,
    acting_user_id: slot.acting_user?.id ?? null, acting_from: slot.acting_from ?? '', acting_to: slot.acting_to ?? '',
  }
  actingName.value = slot.acting_user?.name ?? ''
  q.value = ''
  found.value = []
}

let timer
function search() {
  clearTimeout(timer)
  timer = setTimeout(async () => {
    found.value = q.value.trim().length < 2 ? [] : (await axios.get(route('payroll.signatories.lookup'), { params: { q: q.value } })).data
  }, 250)
}
function pickActing(u) { form.value.acting_user_id = u.id; actingName.value = u.name; found.value = []; q.value = '' }
function clearActing() { form.value.acting_user_id = null; actingName.value = ''; form.value.acting_from = ''; form.value.acting_to = '' }

function save() {
  const body = { ...form.value, acting_from: form.value.acting_from || null, acting_to: form.value.acting_to || null }
  submit((opts) => router.patch(route('payroll.signatories.update', editing.value.id), body, { ...opts, preserveScroll: true, onSuccess: () => { editing.value = null } }))
}
</script>

<template>
  <Head title="Payroll Signatories" />
  <AdminLayout title="Payroll Signatories">
    <div class="space-y-5">
      <AppPageHeader data-help="sig-header" title="Payroll signatories" subtitle="Who certifies each box of the payroll form. People are found by position, so a new office holder is picked up automatically." />
      <div v-if="flash.success" class="rounded-lg border border-success-100 bg-success-50 px-4 py-3 text-sm text-success-700">{{ flash.success }}</div>

      <div data-help="sig-slots" class="grid gap-3 lg:grid-cols-2">
        <div v-for="s in slots" :key="s.id" class="rounded-xl bg-white p-4 ring-1 ring-slate-200/70">
          <div class="flex items-start justify-between gap-2">
            <div>
              <p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Box {{ s.box }}<span v-if="['A1', 'A2'].includes(s.code)"> · signer {{ s.code === 'A1' ? 1 : 2 }}</span></p>
              <p class="mt-0.5 text-sm text-slate-700">{{ s.label }}</p>
            </div>
            <AppBadge v-if="!s.is_active" color="slate">Off</AppBadge>
          </div>
          <div class="mt-3 rounded-lg bg-slate-50 px-3 py-2 text-sm">
            <p v-if="s.holder" class="font-medium text-slate-900">{{ s.holder.name }}</p>
            <p v-else class="font-medium text-danger-600">No holder found</p>
            <p class="text-xs text-slate-500">{{ s.designation }} · {{ RESOLVER[s.resolver] }}: {{ s.resolver_value }}</p>
            <p v-if="s.acting_user" class="mt-1 text-xs text-warning-700">Acting: {{ s.acting_user.name }}<span v-if="s.acting_from"> from {{ s.acting_from }}</span><span v-if="s.acting_to"> to {{ s.acting_to }}</span></p>
          </div>
          <AppButton data-help="sig-edit" class="mt-3" size="sm" variant="secondary" @click="open(s)">Edit</AppButton>
        </div>
      </div>
    </div>

    <AppModal :show="!!editing" :title="editing ? `Box ${editing.box} — ${editing.code}` : ''" size="lg" @close="editing = null">
      <form v-if="editing" class="space-y-4" @submit.prevent="save">
        <AppInput v-model="form.designation" label="Designation printed under the name" :error="errors.designation" />
        <div class="grid gap-3 sm:grid-cols-2">
          <label class="text-sm"><span class="mb-1 block font-medium text-slate-700">Find the person</span>
            <select v-model="form.resolver" class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm"><option v-for="r in resolvers" :key="r" :value="r">{{ RESOLVER[r] }}</option></select>
            <span v-if="errors.resolver" class="text-xs text-danger-600">{{ errors.resolver }}</span></label>
          <AppInput v-model="form.resolver_value" :label="form.resolver === 'user' ? 'User id' : form.resolver === 'role' ? 'Role name' : 'Position (exactly as in the employee record)'" :error="errors.resolver_value" />
        </div>
        <div class="rounded-lg border border-slate-200 p-3">
          <p class="text-sm font-medium text-slate-700">Acting / OIC (optional)</p>
          <p v-if="actingName" class="mt-1 text-sm">{{ actingName }} <button type="button" class="ml-2 text-xs text-indigo-600" @click="clearActing">Remove</button></p>
          <template v-else>
            <input v-model="q" type="text" placeholder="Search a person…" class="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2 text-sm" @input="search" />
            <ul v-if="found.length" class="mt-1 max-h-36 divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-200">
              <li v-for="u in found" :key="u.id"><button type="button" class="block w-full px-3 py-2 text-left text-sm hover:bg-indigo-50" @click="pickActing(u)">{{ u.name }} <span class="text-xs text-slate-400">{{ u.position }}</span></button></li>
            </ul>
          </template>
          <div v-if="form.acting_user_id" class="mt-2 grid grid-cols-2 gap-3"><AppInput v-model="form.acting_from" label="From" type="date" /><AppInput v-model="form.acting_to" label="To" type="date" :error="errors.acting_to" /></div>
        </div>
        <label class="inline-flex items-center gap-2 text-sm text-slate-700"><input v-model="form.is_active" type="checkbox" class="rounded border-slate-300 text-indigo-600" /> This box is used on the form</label>
        <div class="flex justify-end gap-2"><AppButton type="button" variant="secondary" @click="editing = null">Cancel</AppButton><AppButton type="submit" :loading="isSubmitting">Save</AppButton></div>
      </form>
    </AppModal>
  </AdminLayout>
</template>

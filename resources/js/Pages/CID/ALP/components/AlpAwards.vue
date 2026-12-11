<script setup>
import { router, useForm } from '@inertiajs/vue3'
import AppBadge from '@/Components/AppBadge.vue'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import AppInput from '@/Components/AppInput.vue'
import AppSelect from '@/Components/AppSelect.vue'
import EmptyState from '@/Components/EmptyState.vue'
import { confirmDelete } from '@/Composables/useConfirm.js'

const props = defineProps({
  cycleId: { type: Number, required: true },
  awards: { type: Array, default: () => [] },
  options: { type: Object, required: true },
  members: { type: Array, default: () => [] },
  clubName: { type: String, default: '' },
  canManage: Boolean,
})

const form = useForm({ id: null, title: '', date_received: '', classification: '', classification_other: '', placement: '', level: '', recipient: '', field: '', field_other: '', awarding_body: '' })
const reset = () => { form.reset(); form.clearErrors() }
const save = () => {
  const options = { preserveScroll: true, onSuccess: reset }
  return form.id
    ? form.put(route('alp.awards.update', [props.cycleId, form.id]), options)
    : form.post(route('alp.awards.store', props.cycleId), options)
}
const edit = (award) => {
  form.clearErrors()
  Object.keys(form.data()).forEach((key) => { form[key] = award[key] ?? '' })
  form.id = award.id
  window.scrollTo({ top: 0, behavior: 'smooth' })
}
const remove = async (award) => (await confirmDelete(`Delete "${award.title}" from this club's awards?`, { title: 'Delete award?', confirmText: 'Delete' }))
  && router.delete(route('alp.awards.destroy', [props.cycleId, award.id]), { preserveScroll: true, onSuccess: reset })

const named = (value, other) => (value === 'Other' && other ? `Other: ${other}` : value)
const date = (value) => new Date(value).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
</script>

<template>
  <div class="space-y-4">
    <AppCard v-if="canManage" :title="form.id ? 'Edit award' : 'Record an award'">
      <form class="mt-4 space-y-3" @submit.prevent="save">
        <div class="grid gap-3 sm:grid-cols-2">
          <AppInput v-model="form.title" label="Award title / event" required maxlength="255" :error="form.errors.title" />
          <AppInput v-model="form.date_received" label="Date received" type="date" required :error="form.errors.date_received" />
          <AppSelect v-model="form.classification" label="Award classification" required :error="form.errors.classification">
            <option v-for="item in options.classifications" :key="item" :value="item">{{ item }}</option>
          </AppSelect>
          <AppInput v-if="form.classification === 'Other'" v-model="form.classification_other" label="Specify the classification" required maxlength="100" :error="form.errors.classification_other" />
          <AppSelect v-model="form.placement" label="Rank / placement" required :error="form.errors.placement">
            <option v-for="item in options.placements" :key="item" :value="item">{{ item }}</option>
          </AppSelect>
          <AppSelect v-model="form.level" label="Level" required :error="form.errors.level">
            <option v-for="item in options.levels" :key="item" :value="item">{{ item }}</option>
          </AppSelect>
          <AppInput v-model="form.recipient" label="Recipient (member or club)" list="alp-award-recipients" required maxlength="255" :error="form.errors.recipient" />
          <datalist id="alp-award-recipients">
            <option :value="clubName" />
            <option v-for="member in members" :key="member.id" :value="member.student?.full_name" />
          </datalist>
          <AppSelect v-model="form.field" label="Field / discipline" required :error="form.errors.field">
            <option v-for="item in options.fields" :key="item" :value="item">{{ item }}</option>
          </AppSelect>
          <AppInput v-if="form.field === 'Other'" v-model="form.field_other" label="Specify the field" required maxlength="100" :error="form.errors.field_other" />
          <AppInput v-model="form.awarding_body" label="Awarding body" required maxlength="255" :error="form.errors.awarding_body" />
        </div>
        <div class="flex flex-wrap gap-2">
          <AppButton type="submit" :loading="form.processing">{{ form.id ? 'Save changes' : 'Add award' }}</AppButton>
          <AppButton v-if="form.id" type="button" variant="ghost" @click="reset">Cancel</AppButton>
        </div>
      </form>
    </AppCard>

    <AppCard v-for="award in awards" :key="award.id">
      <div class="flex flex-wrap items-start justify-between gap-2">
        <div class="min-w-0">
          <p class="break-words text-sm font-semibold text-slate-800">{{ award.title }}</p>
          <p class="break-words text-xs text-slate-500">{{ award.recipient }} · {{ date(award.date_received) }}</p>
        </div>
        <AppBadge color="indigo">{{ award.placement }}</AppBadge>
      </div>
      <dl class="mt-3 grid gap-2 text-sm sm:grid-cols-2 lg:grid-cols-4">
        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Classification</dt><dd class="text-slate-700">{{ named(award.classification, award.classification_other) }}</dd></div>
        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Level</dt><dd class="text-slate-700">{{ award.level }}</dd></div>
        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Field</dt><dd class="text-slate-700">{{ named(award.field, award.field_other) }}</dd></div>
        <div><dt class="text-xs font-semibold uppercase tracking-wide text-slate-500">Awarding body</dt><dd class="break-words text-slate-700">{{ award.awarding_body }}</dd></div>
      </dl>
      <div v-if="canManage" class="mt-3 flex flex-wrap gap-2">
        <AppButton size="sm" variant="secondary" @click="edit(award)">Edit</AppButton>
        <AppButton size="sm" variant="ghost" @click="remove(award)">Delete</AppButton>
      </div>
    </AppCard>
    <EmptyState v-if="!awards.length" title="No awards recorded yet" />
  </div>
</template>

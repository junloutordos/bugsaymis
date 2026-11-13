<script setup>
import { computed, reactive, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppInput from '@/Components/AppInput.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import AppSelect from '@/Components/AppSelect.vue'
import TypePicker from '@/Components/SoftwareRequests/TypePicker.vue'
import AttachmentDropzone from '@/Components/SoftwareRequests/AttachmentDropzone.vue'
import { URGENCY_META } from '@/Components/SoftwareRequests/meta'

const props = defineProps({ modules: Array })

const prefill = typeof window !== 'undefined' ? new URLSearchParams(window.location.search) : new URLSearchParams()
const prefillType = ['new_module', 'enhancement', 'modification'].includes(prefill.get('type')) ? prefill.get('type') : ''

const form = reactive({
  type: prefillType, title: (prefill.get('title') ?? '').slice(0, 200), description: (prefill.get('description') ?? '').slice(0, 8000), module_key: '', justification: '', urgency: 'normal', affected_roles: '',
})
const files = ref([])
const errors = ref({})
const sending = ref(false)
const failure = ref('')

const needsModule = computed(() => form.type === 'enhancement' || form.type === 'modification')
const valid = computed(() => form.type && form.title.trim().length >= 4 && form.description.trim().length >= 20)

async function submit() {
  if (!valid.value || sending.value) return
  sending.value = true
  errors.value = {}
  failure.value = ''
  try {
    const { data } = await axios.post(route('software-requests.store'), {
      ...form,
      module_key: needsModule.value ? form.module_key || null : null,
      attachments: files.value.map(f => ({ kind: f.kind, name: f.name, data_uri: f.data_uri })),
    })
    router.visit(data.url)
  } catch (e) {
    if (e.response?.status === 422) {
      errors.value = Object.fromEntries(Object.entries(e.response.data.errors ?? {}).map(([k, v]) => [k.split('.')[0], v[0]]))
      failure.value = 'Please fix the highlighted fields and send again.'
    } else if (e.response?.status === 413) {
      failure.value = 'Your attachments are too large to send together. Remove a file or use smaller images.'
    } else {
      failure.value = 'We could not send your request. Check your connection and try again.'
    }
    sending.value = false
  }
}

const STEPS = [
  ['You send it', 'It goes to the MIS team with your attachments.'],
  ['It is reviewed', 'The MIS administrator reads an analysis of your request. They may ask you a question.'],
  ['A decision', 'You are notified when it is approved, deferred or declined.'],
  ['It is built', 'You can follow its progress here until it is released.'],
]
</script>

<template>
  <Head title="New software request" />
  <AdminLayout title="New software request">
    <div class="mx-auto max-w-6xl">
      <AppPageHeader
        title="New software request"
        subtitle="The clearer the request and flowchart, the faster it can be reviewed."
        :breadcrumb="[{ label: 'Software Requests', href: route('software-requests.index') }, { label: 'New request' }]"
      />

      <form class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_340px]" @submit.prevent="submit">
        <div class="space-y-6">
          <div class="space-y-5 rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 sm:p-6">
            <TypePicker v-model="form.type" :error="errors.type" />

            <AppInput v-model="form.title" label="Title" required maxlength="200" placeholder="e.g. Visitor logbook for the guard house" :error="errors.title" />

            <div v-if="needsModule">
              <AppSelect v-model="form.module_key" label="Which module is this about?" placeholder="Choose a module" :error="errors.module_key">
                <option v-for="m in modules" :key="m.value" :value="m.value">{{ m.label }}</option>
              </AppSelect>
            </div>

            <div>
              <AppTextarea v-model="form.description" label="What do you need?" required :rows="7" maxlength="8000"
                placeholder="Describe the problem, who uses it, and what should happen step by step." :error="errors.description" />
              <p class="mt-1 text-right text-xs" :class="form.description.trim().length >= 20 ? 'text-slate-400' : 'text-slate-500'">
                {{ form.description.trim().length < 20 ? `${20 - form.description.trim().length} more characters needed` : `${form.description.length} / 8000` }}
              </p>
            </div>

            <AppTextarea v-model="form.justification" label="Why is this needed?" :rows="3" maxlength="4000"
              placeholder="What goes wrong today, or what would improve? Mention any policy or deadline." :error="errors.justification" />

            <div class="grid gap-5 sm:grid-cols-2">
              <AppInput v-model="form.affected_roles" label="Who will use it?" maxlength="1000" placeholder="e.g. Guards, GSU, Division Chiefs" :error="errors.affected_roles" />
              <div>
                <p class="mb-1 block text-xs font-medium text-slate-600">How urgent is it?</p>
                <div class="inline-flex w-full rounded-lg bg-slate-100 p-0.5" role="radiogroup" aria-label="Urgency">
                  <button v-for="(u, key) in URGENCY_META" :key="key" type="button" role="radio" :aria-checked="form.urgency === key"
                    :class="['flex-1 rounded-md px-3 py-1.5 text-sm font-medium transition-colors', form.urgency === key ? 'bg-white text-indigo-700 shadow-sm' : 'text-slate-500 hover:text-slate-700']"
                    @click="form.urgency = key">{{ u.label }}</button>
                </div>
              </div>
            </div>
          </div>

          <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 sm:p-6">
            <h2 class="font-heading text-sm font-semibold text-slate-800">Flowchart and supporting files</h2>
            <p class="mb-4 mt-0.5 text-xs text-slate-500">A flowchart of the process you want is the most useful thing you can attach.</p>
            <AttachmentDropzone v-model="files" :error="errors.attachments" />
          </div>

          <div class="sticky bottom-0 z-10 -mx-1 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-white/95 px-5 py-3 shadow-sm ring-1 ring-slate-200/70 backdrop-blur-sm">
            <p v-if="failure" class="text-sm text-red-600" role="alert">{{ failure }}</p>
            <p v-else class="text-xs text-slate-500">{{ valid ? 'Ready to send.' : 'Choose a type, add a title, and describe what you need.' }}</p>
            <div class="flex items-center gap-2">
              <AppButton as="link" variant="secondary" :href="route('software-requests.index')">Cancel</AppButton>
              <AppButton type="submit" :disabled="!valid" :loading="sending">Send request</AppButton>
            </div>
          </div>
        </div>

        <aside class="lg:sticky lg:top-6 lg:self-start">
          <div class="rounded-xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
            <h2 class="font-heading text-sm font-semibold text-slate-800">What happens next</h2>
            <ol class="mt-4 space-y-4">
              <li v-for="([t, d], i) in STEPS" :key="t" class="flex gap-3">
                <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700">{{ i + 1 }}</span>
                <div>
                  <p class="text-sm font-medium text-slate-800">{{ t }}</p>
                  <p class="text-xs leading-relaxed text-slate-500">{{ d }}</p>
                </div>
              </li>
            </ol>
          </div>
        </aside>
      </form>
    </div>
  </AdminLayout>
</template>

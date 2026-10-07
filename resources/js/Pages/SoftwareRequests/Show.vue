<script setup>
import { ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppPageHeader from '@/Components/AppPageHeader.vue'
import AppButton from '@/Components/AppButton.vue'
import AppModal from '@/Components/AppModal.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import StatusStepper from '@/Components/SoftwareRequests/StatusStepper.vue'
import StatusPill from '@/Components/SoftwareRequests/StatusPill.vue'
import Timeline from '@/Components/SoftwareRequests/Timeline.vue'
import { TYPE_META, URGENCY_META, formatDate, formatSize } from '@/Components/SoftwareRequests/meta'
import { DocumentIcon, ChatBubbleLeftEllipsisIcon } from '@heroicons/vue/24/outline'

const props = defineProps({ request: Object })

const lightbox = ref(null)
const reply = ref('')
const sending = ref(false)
const replyError = ref('')

async function sendReply() {
  if (!reply.value.trim() || sending.value) return
  sending.value = true
  replyError.value = ''
  try {
    await axios.post(route('software-requests.comments.store', props.request.id), { body: reply.value })
    reply.value = ''
    router.reload({ only: ['request'] })
  } catch (e) {
    replyError.value = e.response?.data?.errors?.body?.[0] ?? 'Your reply could not be sent. Try again.'
  } finally {
    sending.value = false
  }
}

const flowcharts = () => props.request.attachments.filter(a => a.kind === 'flowchart')
const documents = () => props.request.attachments.filter(a => a.kind !== 'flowchart')
const isImage = (a) => a.mime.startsWith('image/')
</script>

<template>
  <Head :title="request.request_no" />
  <AdminLayout :title="request.request_no">
    <div class="mx-auto max-w-5xl space-y-6">
      <AppPageHeader
        :title="request.title"
        :subtitle="`${request.request_no} · ${TYPE_META[request.type]?.label} · filed ${formatDate(request.created_at)}`"
        :breadcrumb="[{ label: 'Software Requests', href: route('software-requests.index') }, { label: request.request_no }]"
      >
        <template #actions><StatusPill :status="request.status" /></template>
      </AppPageHeader>

      <div class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 sm:p-6">
        <StatusStepper :status="request.status" />
      </div>

      <div v-if="request.decision_note && ['needs_info','declined','deferred','approved'].includes(request.status)"
        :class="['rounded-2xl border px-5 py-4', request.status === 'needs_info' ? 'border-amber-200 bg-amber-50/60' : 'border-slate-200 bg-white']">
        <p class="text-sm font-semibold text-indigo-900">
          {{ request.status === 'needs_info' ? 'The MIS team needs more information' : 'Note from the MIS administrator' }}
        </p>
        <p class="mt-1.5 whitespace-pre-wrap text-sm text-slate-700">{{ request.decision_note }}</p>
      </div>

      <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_320px]">
        <div class="space-y-6">
          <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 sm:p-6">
            <h2 class="font-heading text-sm font-semibold text-slate-800">Request</h2>
            <p class="mt-3 whitespace-pre-wrap text-sm leading-relaxed text-slate-700">{{ request.description }}</p>
            <template v-if="request.justification">
              <h3 class="mt-5 text-xs font-semibold text-slate-500">Why it is needed</h3>
              <p class="mt-1 whitespace-pre-wrap text-sm leading-relaxed text-slate-700">{{ request.justification }}</p>
            </template>
          </section>

          <section v-if="request.attachments.length" class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 sm:p-6">
            <h2 class="font-heading text-sm font-semibold text-slate-800">Attachments</h2>
            <div v-if="flowcharts().length" class="mt-3 grid gap-3 sm:grid-cols-2">
              <button v-for="a in flowcharts()" :key="a.id" type="button"
                class="group overflow-hidden rounded-xl border border-slate-200 bg-slate-50 text-left focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                @click="isImage(a) ? (lightbox = a) : null">
                <img v-if="isImage(a)" :src="a.url" :alt="a.name" class="h-40 w-full object-contain" loading="lazy" />
                <a v-else :href="a.url" target="_blank" rel="noopener" class="flex h-40 items-center justify-center"><DocumentIcon class="h-10 w-10 text-slate-300" /></a>
                <p class="truncate border-t border-slate-200 bg-white px-3 py-2 text-xs text-slate-600">{{ a.name }} · {{ formatSize(a.size) }}</p>
              </button>
            </div>
            <ul v-if="documents().length" class="mt-3 divide-y divide-slate-100 rounded-xl border border-slate-200">
              <li v-for="a in documents()" :key="a.id">
                <a :href="a.url" target="_blank" rel="noopener" class="flex items-center gap-3 px-3 py-2.5 text-sm text-slate-700 hover:bg-slate-50">
                  <DocumentIcon class="h-5 w-5 text-slate-400" /><span class="min-w-0 flex-1 truncate">{{ a.name }}</span>
                  <span class="text-xs text-slate-400">{{ formatSize(a.size) }}</span>
                </a>
              </li>
            </ul>
          </section>

          <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70 sm:p-6">
            <h2 class="font-heading text-sm font-semibold text-slate-800">{{ request.status === 'needs_info' ? 'Reply to the MIS team' : 'Add a comment' }}</h2>
            <AppTextarea v-model="reply" :rows="3" maxlength="2000" class="mt-3"
              :placeholder="request.status === 'needs_info' ? 'Answer the question above. Your request goes back into review.' : 'Add detail or a question for the MIS team.'"
              :error="replyError" />
            <div class="mt-3 flex justify-end">
              <AppButton size="sm" :disabled="!reply.trim()" :loading="sending" @click="sendReply">
                <ChatBubbleLeftEllipsisIcon class="h-4 w-4" />{{ request.status === 'needs_info' ? 'Send reply' : 'Post comment' }}
              </AppButton>
            </div>
          </section>
        </div>

        <aside class="space-y-6">
          <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
            <h2 class="font-heading text-sm font-semibold text-slate-800">Details</h2>
            <dl class="mt-3 space-y-3 text-sm">
              <div><dt class="text-xs text-slate-500">Urgency</dt><dd class="text-slate-800">{{ URGENCY_META[request.urgency]?.label }}</dd></div>
              <div v-if="request.module_key"><dt class="text-xs text-slate-500">Module</dt><dd class="text-slate-800">{{ request.module_label }}</dd></div>
              <div v-if="request.affected_roles"><dt class="text-xs text-slate-500">Who will use it</dt><dd class="text-slate-800">{{ request.affected_roles }}</dd></div>
              <div><dt class="text-xs text-slate-500">Requested by</dt><dd class="text-slate-800">{{ request.reporter.name }}</dd></div>
            </dl>
          </section>

          <section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200/70">
            <h2 class="mb-4 font-heading text-sm font-semibold text-slate-800">Activity</h2>
            <Timeline :events="request.events" />
          </section>
        </aside>
      </div>
    </div>

    <AppModal :show="!!lightbox" :title="lightbox?.name ?? ''" size="4xl" @close="lightbox = null">
      <img v-if="lightbox" :src="lightbox.url" :alt="lightbox.name" class="mx-auto max-h-[75vh] object-contain" />
    </AppModal>
  </AdminLayout>
</template>

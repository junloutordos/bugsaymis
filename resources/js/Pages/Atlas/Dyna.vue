<script setup>
import { onMounted, ref } from 'vue'
import { Head } from '@inertiajs/vue3'
import { ClockIcon, PencilSquareIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import DynaChat from '@/Components/Dyna/DynaChat.vue'
import DynaHistoryList from '@/Components/Dyna/DynaHistoryList.vue'
import { useDynaChat } from '@/Composables/useDynaChat'

const props = defineProps({
  conversations: { type: Array, default: () => [] },
  suggested: { type: Array, default: () => [] },
  settings: { type: Object, default: () => ({}) },
})

const chat = useDynaChat()
const historyOpen = ref(false)
onMounted(() => { chat.conversations.value = props.conversations })
</script>

<template>
  <Head title="Dyna" />
  <AdminLayout title="Dyna">
    <div class="-mx-4 -my-4 flex h-[calc(100dvh-3.5rem-var(--imp-banner-h,0px))] overflow-hidden bg-white md:-mx-6 md:-my-6 lg:-mx-8 lg:-my-7">
      <aside class="hidden w-72 shrink-0 flex-col border-r border-slate-200/70 bg-slate-50/50 pt-3 md:flex" aria-label="Chat history">
        <div class="px-3 pb-3">
          <button type="button" class="flex w-full items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="chat.newChat()">
            <PencilSquareIcon class="h-4 w-4" aria-hidden="true" /> New chat
          </button>
        </div>
        <DynaHistoryList />
      </aside>
      <section class="relative flex min-w-0 flex-1 flex-col">
        <!-- Phones have no sidebar: a slim bar gives history and a new chat -->
        <div class="flex items-center justify-between border-b border-slate-100 px-3 py-1.5 md:hidden">
          <button type="button" class="inline-flex h-11 items-center gap-2 rounded-lg px-3 text-sm font-medium text-slate-700 hover:bg-slate-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="historyOpen = true">
            <ClockIcon class="h-5 w-5" aria-hidden="true" /> History
          </button>
          <button type="button" class="inline-flex h-11 items-center gap-2 rounded-lg px-3 text-sm font-medium text-indigo-600 hover:bg-indigo-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="chat.newChat()">
            <PencilSquareIcon class="h-5 w-5" aria-hidden="true" /> New chat
          </button>
        </div>
        <div v-if="historyOpen" class="absolute inset-0 z-20 flex flex-col bg-white md:hidden" role="dialog" aria-label="Chat history">
          <div class="flex items-center justify-between px-3 py-2">
            <h2 class="font-heading text-sm font-semibold text-slate-900">Chat history</h2>
            <button type="button" class="inline-flex h-11 w-11 items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100" aria-label="Close history" @click="historyOpen = false"><XMarkIcon class="h-5 w-5" /></button>
          </div>
          <DynaHistoryList @picked="historyOpen = false" />
        </div>
        <DynaChat :suggested="suggested" autofocus />
      </section>
    </div>
  </AdminLayout>
</template>

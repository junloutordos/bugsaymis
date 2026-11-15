<script setup>
import { onMounted } from 'vue'
import { Head } from '@inertiajs/vue3'
import { PencilSquareIcon } from '@heroicons/vue/24/outline'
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
onMounted(() => { chat.conversations.value = props.conversations })
</script>

<template>
  <Head title="Dyna" />
  <AdminLayout title="Dyna">
    <div class="-mx-4 -my-4 flex h-[calc(100vh-3.5rem-var(--imp-banner-h,0px))] overflow-hidden bg-white md:-mx-6 md:-my-6 lg:-mx-8 lg:-my-7">
      <aside class="hidden w-72 shrink-0 flex-col border-r border-slate-200/70 bg-slate-50/50 pt-3 md:flex" aria-label="Chat history">
        <div class="px-3 pb-3">
          <button type="button" class="flex w-full items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="chat.newChat()">
            <PencilSquareIcon class="h-4 w-4" aria-hidden="true" /> New chat
          </button>
        </div>
        <DynaHistoryList />
      </aside>
      <section class="flex min-w-0 flex-1 flex-col">
        <DynaChat :suggested="suggested" autofocus />
      </section>
    </div>
  </AdminLayout>
</template>

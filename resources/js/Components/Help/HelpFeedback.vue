<script setup>
// "Was this helpful?" — thumbs up sends right away; thumbs down asks what was missing.
import { computed, ref } from 'vue'
import { CheckCircleIcon, HandThumbDownIcon, HandThumbUpIcon } from '@heroicons/vue/24/outline'
import { feedbackGiven, sendFeedback } from '@/Composables/useHelpGuide'

const props = defineProps({ ctx: { type: Object, required: true } })

const justSent = ref(false)
const asking = ref(false)
const comment = ref('')
const busy = ref(false)
const failed = ref(false)
const answered = computed(() => justSent.value || feedbackGiven(props.ctx))

async function send(rating) {
  busy.value = true
  failed.value = false
  try {
    await sendFeedback(props.ctx, rating, rating === 'not_helpful' ? comment.value : null)
    justSent.value = true
    asking.value = false
  } catch {
    failed.value = true
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="text-sm">
    <p v-if="answered" class="flex items-center gap-1.5 text-emerald-700" role="status">
      <CheckCircleIcon class="h-4 w-4" /> Thanks, that helps us improve this guide.
    </p>
    <template v-else>
      <div class="flex items-center justify-between gap-3">
        <span class="font-medium text-slate-700">Was this guide helpful?</span>
        <span class="flex gap-1.5">
          <button
            type="button" :disabled="busy"
            class="inline-flex items-center gap-1 rounded-lg px-2.5 py-1.5 text-xs font-medium text-slate-600 ring-1 ring-slate-200 transition-colors hover:bg-emerald-50 hover:text-emerald-700 hover:ring-emerald-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:opacity-50"
            @click="send('helpful')"
          ><HandThumbUpIcon class="h-4 w-4" /> Yes</button>
          <button
            type="button" :disabled="busy"
            class="inline-flex items-center gap-1 rounded-lg px-2.5 py-1.5 text-xs font-medium text-slate-600 ring-1 ring-slate-200 transition-colors hover:bg-rose-50 hover:text-rose-700 hover:ring-rose-200 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:opacity-50"
            :aria-expanded="asking"
            @click="asking = true"
          ><HandThumbDownIcon class="h-4 w-4" /> No</button>
        </span>
      </div>
      <div v-if="asking" class="mt-2.5 space-y-2">
        <label for="help-feedback-comment" class="block text-xs text-slate-500">What was missing or unclear? (optional)</label>
        <textarea
          id="help-feedback-comment" v-model="comment" rows="3" maxlength="500"
          class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500"
          placeholder="Tell the MIS team what to improve"
        ></textarea>
        <div class="flex items-center justify-between">
          <span class="text-xs text-slate-400">{{ comment.length }}/500</span>
          <button
            type="button" :disabled="busy"
            class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-1 disabled:opacity-50"
            @click="send('not_helpful')"
          >Send feedback</button>
        </div>
      </div>
      <p v-if="failed" class="mt-2 text-xs text-rose-600" role="alert">Could not send right now. Please try again.</p>
    </template>
  </div>
</template>

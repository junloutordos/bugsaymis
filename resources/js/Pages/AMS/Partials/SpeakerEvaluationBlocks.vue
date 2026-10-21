<script setup>
import AppTextarea from '@/Components/AppTextarea.vue'
import { MicrophoneIcon } from '@heroicons/vue/24/outline'
import { agreeFull, topicScale, speakerPartI, speakerPartII } from '../speakerEvaluation'

// `form` is the page's Inertia form; its `speakers` array holds one answer row
// per entry in `speakers` (see blankSpeakerRows()).
defineProps({
  speakers: { type: Array, required: true },
  form:     { type: Object, required: true },
})
</script>

<template>
  <div class="space-y-6">
    <div v-for="(sp, si) in speakers" :key="sp.id" class="space-y-4">
      <div class="flex items-center gap-2 pt-2">
        <MicrophoneIcon class="w-5 h-5 text-indigo-500" />
        <h2 class="text-base font-bold text-slate-800">
          Speaker/Topic Evaluation — {{ sp.name }}
          <span v-if="sp.topic" class="font-normal text-slate-500">({{ sp.topic }})</span>
        </h2>
      </div>

      <!-- Part I — Topic/Subject Matter -->
      <div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="bg-indigo-50 border-b border-indigo-100 px-6 py-3">
          <h3 class="text-sm font-semibold text-indigo-700 uppercase tracking-wide">Part I — Topic/Subject Matter</h3>
        </div>
        <div class="divide-y divide-slate-50">
          <div v-for="(q, i) in speakerPartI" :key="q.field" class="px-6 py-4">
            <p class="text-sm text-slate-700 mb-3">
              <span class="font-semibold text-slate-500 mr-1.5">{{ String.fromCharCode(65 + i) }}.</span>{{ q.text }}
            </p>
            <div class="flex flex-wrap gap-2">
              <label v-for="opt in topicScale" :key="opt.value"
                     class="flex items-center gap-1.5 cursor-pointer text-sm px-3 py-1.5 rounded-full border transition-colors"
                     :class="form.speakers[si][q.field] === opt.value
                       ? 'bg-indigo-600 text-white border-indigo-600'
                       : 'border-slate-200 text-slate-600 hover:border-indigo-300 hover:text-indigo-600'">
                <input type="radio" :name="`${q.field}_${si}`" :value="opt.value" v-model="form.speakers[si][q.field]" class="sr-only" />
                {{ opt.label }}
              </label>
            </div>
            <p v-if="form.errors[`speakers.${si}.${q.field}`]" class="text-xs text-red-500 mt-1.5">{{ form.errors[`speakers.${si}.${q.field}`] }}</p>
          </div>
        </div>
      </div>

      <!-- Part II — Resource Person -->
      <div class="bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="bg-indigo-50 border-b border-indigo-100 px-6 py-3">
          <h3 class="text-sm font-semibold text-indigo-700 uppercase tracking-wide">Part II — Resource Person</h3>
        </div>
        <div class="divide-y divide-slate-50">
          <div v-for="(q, i) in speakerPartII" :key="q.field" class="px-6 py-4">
            <p class="text-sm text-slate-700 mb-3">
              <span class="font-semibold text-slate-500 mr-1.5">{{ i + 1 }}.</span>{{ q.text }}
            </p>
            <div class="flex flex-wrap gap-2">
              <label v-for="opt in agreeFull" :key="opt.value"
                     class="flex items-center gap-1.5 cursor-pointer text-sm px-3 py-1.5 rounded-full border transition-colors"
                     :class="form.speakers[si][q.field] === opt.value
                       ? 'bg-indigo-600 text-white border-indigo-600'
                       : 'border-slate-200 text-slate-600 hover:border-indigo-300 hover:text-indigo-600'">
                <input type="radio" :name="`${q.field}_${si}`" :value="opt.value" v-model="form.speakers[si][q.field]" class="sr-only" />
                {{ opt.label }}
              </label>
            </div>
            <p v-if="form.errors[`speakers.${si}.${q.field}`]" class="text-xs text-red-500 mt-1.5">{{ form.errors[`speakers.${si}.${q.field}`] }}</p>
          </div>
        </div>
      </div>

      <!-- Part III — Open-ended (per speaker) -->
      <div class="bg-white rounded-2xl shadow-sm border border-slate-200 px-6 py-5 space-y-4">
        <AppTextarea v-model="form.speakers[si].effectiveness_reason" :rows="2"
                     label="Over-all, was the resource person effective? Why or why not?" />
        <AppTextarea v-model="form.speakers[si].improvement_suggestions" :rows="2"
                     label="How can he/she best improve on this topic/presentation?" />
        <AppTextarea v-model="form.speakers[si].other_topics_wanted" :rows="2"
                     label="What other topic would you have wanted covered?" />
      </div>
    </div>
  </div>
</template>

<script setup>
/** Read-only lines for work that lives in other modules: tagged Submission Ratings and the committee board. */
defineProps({ item: { type: Object, required: true } })

const fmtDate = (d) =>
  d ? new Date(d + "T00:00:00").toLocaleDateString("en-PH", { month: "short", day: "numeric", year: "numeric" }) : ""
const ROLE = { chairperson: "Chairperson", co_chair: "Co-chair", member: "Member", secretary: "Secretary" }
</script>

<template>
  <div v-if="item.submissions || item.committee" class="mt-1.5 space-y-1">
    <p v-if="item.submissions" class="text-xs text-slate-600 tabular-nums">
      <span class="font-medium text-slate-500">Submission Ratings: </span>
      {{ item.submissions.count }} {{ item.submissions.count === 1 ? "submission" : "submissions" }} tagged
      <template v-if="item.submissions.avg.quality !== null"> · average Q {{ item.submissions.avg.quality }}, E {{ item.submissions.avg.efficiency }}, T {{ item.submissions.avg.timeliness }}</template>
      <template v-if="item.submissions.last"> · last {{ fmtDate(item.submissions.last) }}</template>
    </p>
    <p v-if="item.committee" class="text-xs text-slate-600 tabular-nums">
      <span class="font-medium text-slate-500">{{ item.committee.name }}<template v-if="ROLE[item.committee.role]"> ({{ ROLE[item.committee.role] }})</template>: </span>
      {{ item.committee.tasks.done }} of {{ item.committee.tasks.total }} {{ item.committee.tasks.total === 1 ? "task" : "tasks" }} done<template v-if="item.committee.tasks.overdue"> (<span class="text-danger-600">{{ item.committee.tasks.overdue }} overdue</span>)</template>
      · {{ item.committee.posts.count }} {{ item.committee.posts.count === 1 ? "post" : "posts" }} on the board<template v-if="item.committee.posts.last"> · last {{ fmtDate(item.committee.posts.last) }}</template>
    </p>
  </div>
</template>

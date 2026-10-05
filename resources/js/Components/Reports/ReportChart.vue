<script setup>
import { computed } from 'vue'
import { Bar, Doughnut } from 'vue-chartjs'
import { Chart as ChartJS, CategoryScale, LinearScale, BarElement, ArcElement, Tooltip, Legend } from 'chart.js'
import { BRAND, CHART_COLORS, seriesColor } from '@/Utils/chartTheme'

ChartJS.register(CategoryScale, LinearScale, BarElement, ArcElement, Tooltip, Legend)

const props = defineProps({ chart: { type: Object, required: true } })

const isDoughnut = computed(() => props.chart.type === 'doughnut')

const data = computed(() => ({
  labels: props.chart.labels,
  datasets: props.chart.datasets.map((ds, i) => ({
    label: ds.label,
    data: ds.data,
    backgroundColor: isDoughnut.value ? ds.data.map((_, j) => seriesColor(j)) : (i === 0 ? BRAND : CHART_COLORS[i % CHART_COLORS.length]),
    borderRadius: isDoughnut.value ? 0 : 6,
    maxBarThickness: 36,
  })),
}))

const options = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  plugins: { legend: { display: isDoughnut.value || props.chart.datasets.length > 1, position: 'bottom' } },
  scales: isDoughnut.value ? {} : { y: { beginAtZero: true, ticks: { precision: 0 } }, x: { grid: { display: false } } },
}))
</script>

<template>
  <div class="mb-5 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200/70">
    <div class="h-64">
      <Doughnut v-if="isDoughnut" :data="data" :options="options" />
      <Bar v-else :data="data" :options="options" />
    </div>
  </div>
</template>

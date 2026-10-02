<script setup>
import { computed } from 'vue'
import { Bar } from 'vue-chartjs'
import { Chart as ChartJS, Title, Tooltip, Legend, BarElement, CategoryScale, LinearScale } from 'chart.js'

ChartJS.register(Title, Tooltip, Legend, BarElement, CategoryScale, LinearScale)

const props = defineProps({ months: Array, series: Object })
const colors = { 'Perfect Attendance': '#4f46e5', Tardies: '#f59e0b', 'Cutting Class': '#ef4444', Absences: '#64748b' }

const data = computed(() => ({
  labels: props.months,
  datasets: Object.entries(props.series).map(([label, values]) => ({
    label, data: values, backgroundColor: colors[label] || '#94a3b8', borderRadius: 4,
  })),
}))
const options = { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
</script>

<template>
  <div class="h-72 rounded-xl border border-slate-200 bg-white p-4"><Bar :data="data" :options="options" /></div>
</template>

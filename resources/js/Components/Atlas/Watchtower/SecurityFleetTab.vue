<script setup>
import { ref } from 'vue'
import CoverageCard from '@/Components/Mfa/CoverageCard.vue'
import WatchtowerMfaTab from '@/Components/Mfa/WatchtowerMfaTab.vue'
import AtlasGoUsersCard from '@/Components/Atlas/AtlasGoUsersCard.vue'

defineProps({ mfa: { type: Object, default: null } })

// The full per-person two-step table loads only once someone asks for it.
const showMfaTable = ref(false)
</script>

<template>
  <div class="space-y-6">
    <CoverageCard v-if="mfa" :mfa="mfa" @open="showMfaTable = true" />
    <WatchtowerMfaTab v-if="mfa && showMfaTable" />
    <AtlasGoUsersCard />
  </div>
</template>

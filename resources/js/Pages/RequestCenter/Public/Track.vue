<script setup>
import { Head } from '@inertiajs/vue3'
import PublicShell from '../Components/PublicShell.vue'
import RequestCard from '../Components/RequestCard.vue'

defineProps({ request: Object, token: String, claimLocation: String })
</script>

<template>
  <Head :title="request.number" />
  <PublicShell>
    <div class="mx-auto max-w-3xl">
      <RequestCard
        :request="request"
        :claim-location="claimLocation"
        :resubmit-url="route('request-center.public.resubmit', token)"
        :cancel-url="route('request-center.public.cancel', token)"
        :slip-url="route('request-center.public.slip', token)"
        :order-url="route('request-center.public.order', token)"
        :survey-url="route('request-center.public.survey', token)"
      />
    </div>
  </PublicShell>
</template>

import Swal from 'sweetalert2'
import { computed, ref } from 'vue'
import { router, useForm } from '@inertiajs/vue3'

/** Moved out of FacultyLoading/Schedules/Index.vue. */
export function useScheduleSwaps({ props, requestSignaturePin }) {
    const swapRequestModal = ref(false)
    const swapReviewModal = ref(false)
    const selectedSwapRequest = ref(null)
    const swapCandidates = ref([])
    const swapCandidatesLoading = ref(false)
    const swapCandidatesLoaded = ref(false)
    const openSwapRequests = computed(() => props.swapRequests.filter(r => ['pending', 'recommended', 'pending_ocd'].includes(r.status)))
    const swapRequests = computed(() => props.swapRequests)
    const requestableSchedules = computed(() => props.schedules.filter(s => s.entry_type === 'class' && s.status !== 'cancelled'))
    const swapRequestForm = useForm({
      source_schedule_id: null,
      reason: '',
      preferred_day: '',
      preferred_start_time: '',
      preferred_end_time: '',
    })

    function openSwapRequest() {
      swapRequestForm.reset()
      swapRequestModal.value = true
    }

    function submitSwapRequest() {
      if (!swapRequestForm.source_schedule_id) return
      swapRequestForm.post(route('faculty-loading.schedules.swap-requests.store', swapRequestForm.source_schedule_id), {
        preserveScroll: true,
        onSuccess: () => { swapRequestModal.value = false },
      })
    }

    function cancelSwapRequest(request) {
      router.post(route('faculty-loading.schedules.swap-requests.cancel', request.id), {}, {
        preserveScroll: true,
        onSuccess: () => { swapRequestModal.value = false },
      })
    }

    function selectSwapRequest(request) {
      selectedSwapRequest.value = request
      swapCandidates.value = []
      swapCandidatesLoaded.value = false
    }

    async function findSwapCandidates() {
      if (!selectedSwapRequest.value) return
      swapCandidatesLoading.value = true
      try {
        const { data } = await axios.get(route('faculty-loading.schedules.swap-requests.candidates', selectedSwapRequest.value.id))
        swapCandidates.value = data.candidates ?? []
        swapCandidatesLoaded.value = true
      } catch (error) {
        Swal.fire({ icon: 'error', title: 'Unable to find swaps', text: error.response?.data?.message ?? 'The request could not be evaluated.' })
      } finally {
        swapCandidatesLoading.value = false
      }
    }

    async function applySwapCandidate(candidate) {
      let pin = null
      if (props.approvalBatch?.status === 'approved') {
        pin = await requestSignaturePin('Submit this swap amendment to OCD?', 'Sign and submit')
        if (!pin) return
      }
      const result = await Swal.fire({
        icon: 'question',
        title: candidate.type === 'vacant_slot' ? 'Move to this vacant slot?' : 'Apply this schedule swap?',
        text: props.approvalBatch?.status === 'approved' ? 'The official schedule will change only after OCD approval.' : 'Both schedules will be revalidated before saving.',
        showCancelButton: true,
        confirmButtonText: props.approvalBatch?.status === 'approved' ? 'Submit amendment' : 'Apply',
      })
      if (!result.isConfirmed) return
      router.post(route('faculty-loading.schedules.swap-requests.apply', selectedSwapRequest.value.id), {
        candidate_id: candidate.id,
        pin,
      }, { preserveScroll: true, onSuccess: closeSwapReview })
    }

    function declineSwapRequest() {
      router.post(route('faculty-loading.schedules.swap-requests.decline', selectedSwapRequest.value.id), {}, {
        preserveScroll: true,
        onSuccess: closeSwapReview,
      })
    }

    function closeSwapReview() {
      swapReviewModal.value = false
      selectedSwapRequest.value = null
      swapCandidates.value = []
      swapCandidatesLoaded.value = false
    }

    return {
        swapRequestModal,
        swapReviewModal,
        selectedSwapRequest,
        swapCandidates,
        swapCandidatesLoading,
        swapCandidatesLoaded,
        openSwapRequests,
        swapRequests,
        requestableSchedules,
        swapRequestForm,
        openSwapRequest,
        submitSwapRequest,
        cancelSwapRequest,
        selectSwapRequest,
        findSwapCandidates,
        applySwapCandidate,
        declineSwapRequest,
        closeSwapReview,
    }
}

import { ref } from 'vue'

/*
 * Step-up for sensitive actions. When the server answers an axios call with 428 {mfa_step_up:true},
 * the interceptor opens the code modal, waits for a correct code, then replays the original request.
 */
export const stepUpOpen = ref(false)
let waiters = []

export function requestStepUp() {
  return new Promise((resolve, reject) => {
    waiters.push({ resolve, reject })
    stepUpOpen.value = true
  })
}

export function finishStepUp(ok) {
  stepUpOpen.value = false
  const pending = waiters
  waiters = []
  pending.forEach((w) => (ok ? w.resolve() : w.reject()))
}

export function installStepUpInterceptor(axios) {
  axios.interceptors.response.use(
    (response) => response,
    async (error) => {
      const res = error.response
      if (res?.status === 428 && res.data?.mfa_step_up && error.config && !error.config.__stepUpRetried) {
        try {
          await requestStepUp()
        } catch {
          return Promise.reject(error)
        }
        error.config.__stepUpRetried = true
        return axios.request(error.config)
      }
      return Promise.reject(error)
    },
  )
}

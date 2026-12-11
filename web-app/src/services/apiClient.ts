import axios, { AxiosError } from 'axios'

const BASE_URL = import.meta.env.VITE_API_BASE_URL || '/tourcompanion/api'

export const apiClient = axios.create({
  baseURL: BASE_URL,
  timeout: 15000,
  headers: {
    'Content-Type': 'application/json',
  },
})

apiClient.interceptors.request.use((config) => {
  const token = localStorage.getItem('tc_token')
  if (token) {
    config.headers = config.headers || {}
    config.headers.Authorization = `Bearer ${token}`
  }
  return config
})

apiClient.interceptors.response.use(
  (response) => response,
  (error: AxiosError<{ message?: string }>) => {
    const status = error.response?.status
    if (status === 401) {
      localStorage.removeItem('tc_user')
      window.dispatchEvent(new Event('tc-session-expired'))
    }
    return Promise.reject(error)
  }
)

export function extractApiError(error: unknown, fallback = 'Request failed'): string {
  if (axios.isAxiosError(error)) {
    const msg = (error.response?.data as { message?: string } | undefined)?.message
    if (msg) return msg
    if (error.code === 'ECONNABORTED') return 'Backend request timed out.'
    if (!error.response) return 'Cannot reach XAMPP backend. Verify Apache & MySQL are running.'
  }
  if (error instanceof Error && error.message) return error.message
  return fallback
}

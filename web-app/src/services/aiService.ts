import { apiClient } from './apiClient'
import type { QueryApiResponse } from '../types/api'

export const aiService = {
  async checkHealth() {
    const { data } = await apiClient.get('/health.php')
    return data
  },

  async askQuery(payload: {
    question: string
    user_id?: number
    latitude?: number
    longitude?: number
    conversation_history?: Array<{ role: string; content: string }>
  }): Promise<QueryApiResponse> {
    const { data } = await apiClient.post<QueryApiResponse>('/query.php', payload)
    return data
  },
}

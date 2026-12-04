import { apiClient } from './apiClient'
import type { SafetyStatus } from '../types/api'

export const safetyService = {
  async checkIn(userId: number, status: 'safe' | 'need_help'): Promise<{ status: string; message?: string }> {
    const { data } = await apiClient.post('/safety-checkin.php', { user_id: userId, status })
    return data
  },

  async getLatestStatus(userId: number): Promise<{ status: string; checkin?: SafetyStatus | null }> {
    const { data } = await apiClient.post('/safety-status.php', { user_id: userId })
    return data
  },
}

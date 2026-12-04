import { apiClient } from './apiClient'
import type { AuthResponse, User } from '../types/api'

export const authService = {
  async login(email: string, password: string): Promise<AuthResponse> {
    const { data } = await apiClient.post<AuthResponse>('/login.php', { email, password })
    return data
  },

  async register(name: string, email: string, password: string): Promise<AuthResponse> {
    const { data } = await apiClient.post<AuthResponse>('/register.php', { name, email, password })
    return data
  },

  async getProfile(userId: number): Promise<{ status: string; user?: User; message?: string }> {
    const { data } = await apiClient.post<{ status: string; user?: User; message?: string }>(
      '/profile.php',
      { user_id: userId }
    )
    return data
  },
}

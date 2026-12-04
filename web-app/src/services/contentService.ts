import { apiClient } from './apiClient'
import type { TravelTip, UsefulPhrase } from '../types/api'

let cachedTips: Promise<TravelTip[]> | null = null
let cachedAllPhrases: Promise<UsefulPhrase[]> | null = null

export const contentService = {
  getTravelTips(): Promise<TravelTip[]> {
    if (!cachedTips) {
      cachedTips = apiClient
        .get<{ status: string; data?: TravelTip[] }>('/travel-tips.php')
        .then((res) => res.data.data ?? [])
        .catch((err) => {
          cachedTips = null
          throw err
        })
    }
    return cachedTips
  },

  getUsefulPhrases(language?: string): Promise<UsefulPhrase[]> {
    if (!language || language === 'All') {
      if (!cachedAllPhrases) {
        cachedAllPhrases = apiClient
          .get<{ status: string; data?: UsefulPhrase[] }>('/useful-phrases.php')
          .then((res) => res.data.data ?? [])
          .catch((err) => {
            cachedAllPhrases = null
            throw err
          })
      }
      return cachedAllPhrases
    }
    return apiClient
      .get<{ status: string; data?: UsefulPhrase[] }>('/useful-phrases.php', {
        params: { language },
      })
      .then((res) => res.data.data ?? [])
  },
}

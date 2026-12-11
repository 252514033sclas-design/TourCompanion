import { apiClient } from './apiClient'
import type { QueryApiResponse } from '../types/api'

const RECENT_KEY_PREFIX = 'tc_recent_queries_'

export interface RecentQueryItem {
  question: string
  answer?: string
}

function recentStorageKey(userId?: number): string {
  return `${RECENT_KEY_PREFIX}${userId && userId > 0 ? userId : 'guest'}`
}

export function getLocalRecentQueries(userId?: number): RecentQueryItem[] {
  try {
    const raw = localStorage.getItem(recentStorageKey(userId))
    if (!raw) return []
    const parsed = JSON.parse(raw)
    if (!Array.isArray(parsed)) return []
    return parsed
      .map((x): RecentQueryItem | null => {
        if (typeof x === 'string' && x.trim()) return { question: x.trim() }
        if (x && typeof x === 'object' && typeof (x as RecentQueryItem).question === 'string' && (x as RecentQueryItem).question.trim()) {
          return {
            question: (x as RecentQueryItem).question.trim(),
            answer: typeof (x as RecentQueryItem).answer === 'string' ? (x as RecentQueryItem).answer : undefined,
          }
        }
        return null
      })
      .filter((x): x is RecentQueryItem => x !== null)
      .slice(0, 3)
  } catch {
    return []
  }
}

export function saveLocalRecentQuery(query: string, userId?: number, answer?: string): RecentQueryItem[] {
  const clean = query.trim()
  if (!clean) return getLocalRecentQueries(userId)
  const existingList = getLocalRecentQueries(userId)
  const prevMatch = existingList.find((q) => q.question.toLowerCase() === clean.toLowerCase())
  const mergedAnswer = answer && answer.trim() ? answer.trim() : prevMatch?.answer
  const existing = existingList.filter((q) => q.question.toLowerCase() !== clean.toLowerCase())
  const updated: RecentQueryItem[] = [{ question: clean, answer: mergedAnswer }, ...existing].slice(0, 3)
  try {
    localStorage.setItem(recentStorageKey(userId), JSON.stringify(updated))
  } catch {
    // Ignore storage quota errors
  }
  return updated
}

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

  async getRecentQueries(userId?: number): Promise<RecentQueryItem[]> {
    const local = getLocalRecentQueries(userId)
    if (!userId || userId <= 0) return local
    try {
      const { data } = await apiClient.post<{
        status?: string
        queries?: string[]
        items?: RecentQueryItem[]
      }>('/recent-queries.php', {
        user_id: userId,
        limit: 3,
      })
      const remoteItems: RecentQueryItem[] = Array.isArray(data?.items)
        ? data.items
            .filter((it) => it && typeof it.question === 'string' && it.question.trim().length > 0)
            .map((it) => ({
              question: it.question.trim(),
              answer: typeof it.answer === 'string' && it.answer.trim() ? it.answer.trim() : undefined,
            }))
            .slice(0, 3)
        : Array.isArray(data?.queries)
          ? data.queries
              .filter((q): q is string => typeof q === 'string' && q.trim().length > 0)
              .map((q) => ({ question: q.trim() }))
              .slice(0, 3)
          : []
      if (remoteItems.length > 0) {
        const merged = remoteItems.map((r) => {
          const localMatch = local.find((l) => l.question.toLowerCase() === r.question.toLowerCase())
          return {
            question: r.question,
            answer: r.answer || localMatch?.answer,
          }
        })
        try {
          localStorage.setItem(recentStorageKey(userId), JSON.stringify(merged))
        } catch {
          // Ignore storage quota errors
        }
        return merged
      }
      return local
    } catch {
      return local
    }
  },

  async recordRecentQuery(query: string, userId?: number, answer = ''): Promise<void> {
    saveLocalRecentQuery(query, userId, answer)
    if (!userId || userId <= 0) return
    try {
      await apiClient.post('/recent-queries.php', {
        user_id: userId,
        question: query.trim(),
        answer,
        limit: 3,
      })
    } catch {
      // Non-fatal: local cache already saved
    }
  },
}

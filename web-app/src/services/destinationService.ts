import { apiClient } from './apiClient'
import type { Destination, DestinationAlias } from '../types/api'

let cachedDestinations: Promise<Destination[]> | null = null
let cachedAliases: Promise<DestinationAlias[]> | null = null

export const destinationService = {
  listDestinations(): Promise<Destination[]> {
    if (!cachedDestinations) {
      cachedDestinations = apiClient
        .get<{ status: string; destinations?: Destination[] }>('/destinations.php')
        .then((res) => res.data.destinations ?? [])
        .catch((err) => {
          cachedDestinations = null
          throw err
        })
    }
    return cachedDestinations
  },

  listAliases(): Promise<DestinationAlias[]> {
    if (!cachedAliases) {
      cachedAliases = apiClient
        .get<{ status: string; aliases?: DestinationAlias[] }>('/destination-aliases.php')
        .then((res) => res.data.aliases ?? [])
        .catch((err) => {
          cachedAliases = null
          throw err
        })
    }
    return cachedAliases
  },

  async getNearby(params: {
    lat?: number
    lon?: number
    destination?: string
    category?: string
    radius_km?: number
    limit?: number
  }) {
    const { data } = await apiClient.get('/destinations-nearby.php', { params })
    return data
  },

  async getDistance(params: { lat: number; lon: number; destination: string }) {
    const { data } = await apiClient.get('/destinations-distance.php', { params })
    return data
  },
}

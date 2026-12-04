import { apiClient } from './apiClient'
import type { DestinationTransportResponse } from '../types/api'

export const transportService = {
  async getDestinationTransport(destination: string): Promise<DestinationTransportResponse> {
    const { data } = await apiClient.get<DestinationTransportResponse>('/destination-transport.php', {
      params: { destination },
    })
    return data
  },

  async getNearbyStops(params: {
    lat: number
    lon: number
    radius_km?: number
    mode?: string
    agency?: string
  }) {
    const { data } = await apiClient.get('/transport-nearby.php', { params })
    return data
  },

  async getRoutes(params: {
    origin?: string
    destination?: string
    stop_id?: string
    mode?: string
    agency?: string
  }) {
    const { data } = await apiClient.get('/transport-routes.php', { params })
    return data
  },

  async getMtcTiming(params: { route: string; from?: string; to?: string }) {
    const { data } = await apiClient.get('/mtc-timing.php', { params })
    return data
  },
}

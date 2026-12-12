export interface User {
  id: number
  name: string
  email: string
  language?: string
  is_admin?: number
  created_at?: string
}

export interface AuthResponse {
  status: 'ok' | 'success' | 'error'
  message?: string
  token?: string
  user_id?: number
  user?: User
}

export interface NearbyMall {
  mall_destination_id: number
  name: string
  distance_km: number
  distance_label: string
}

export interface Destination {
  id: number
  name: string
  name_ta?: string | null
  name_hi?: string | null
  city: string
  district?: string
  area?: string | null
  category: string
  latitude: number
  longitude: number
  search_tags?: string
  overview?: string
  timings?: string | null
  entry_fee?: string | null
  how_to_reach?: string | null
  nearest_metro?: string | null
  nearest_bus_stop?: string | null
  best_time_to_visit?: string | null
  things_to_do?: string | null
  safety_tips?: string | null
  nearby_attractions?: string | null
  nearby_malls?: NearbyMall[]
  source_url?: string | null
  verified_on?: string | null
  verification_level?: 'verified' | 'collected'
  timings_status?: 'verified' | 'not_verified'
  entry_fee_status?: 'verified' | 'not_verified'
  overview_source?: string | null
  overview_licence?: string | null
}

export interface DestinationAlias {
  id: number
  destination_id: number
  destination_name: string
  alias: string
  language: string
}

export interface TransportStop {
  stop_id: string
  stop_name: string
  distance_m: number
  latitude: number
  longitude: number
  parent_station?: string | null
  agency_id?: string
}

export interface DestinationTransportResponse {
  status: 'success' | 'error'
  destination_id: number
  destination: string
  category: string
  coordinates: { latitude: number; longitude: number }
  transport: {
    bus: TransportStop[]
    metro: TransportStop[]
  }
  summary: {
    nearest_bus_stop: { stop_id: string; stop_name: string; distance_m: number } | null
    nearest_metro_station: { stop_id: string; stop_name: string; distance_m: number } | null
  }
}

export interface TravelTip {
  id: string | number
  topic: string
  keywords: string
  answer: string
}

export interface UsefulPhrase {
  id: string | number
  language: string
  category: string
  phrase: string
  meaning: string
}

export interface SafetyStatus {
  id?: number
  status: 'safe' | 'need_help'
  checked_at?: string
}

export interface QueryApiResponse {
  success?: boolean
  status?: string
  intent?: string
  topic?: string | null
  verified_info_available?: boolean
  verified_facts?: Record<string, unknown> | string | unknown[]
  gemma_available?: boolean
  gemma_used?: boolean
  answer?: string | null
  deterministic_answer?: string | null
  message?: string
}

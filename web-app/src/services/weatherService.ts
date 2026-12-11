import { apiClient } from './apiClient'

export interface ImdStationWeather {
  station_name: string
  obs_date: string
  temp_max_c: number | string | null
  temp_min_c: number | string | null
  humidity_0830: number | null
  humidity_1730: number | null
  rainfall_mm: number | string | null
  rainfall_text: string | null
  forecast_text: string
  issued_at: string | null
  source_name: string
  source_url: string
  scraped_at: string
}

export interface ImdDistrictWarning {
  district: string
  warning_type: string
  severity: string
  valid_from: string
  valid_to: string
  warning_text: string
  source_name: string
  source_url: string
  scraped_at: string
}

export interface WeatherStatusResponse {
  status: 'success' | 'error'
  data: ImdStationWeather[]
  primary: ImdStationWeather | null
  warnings: ImdDistrictWarning[]
  chennai_warning: ImdDistrictWarning | null
  updated_at: string | null
  updated_display: string | null
  source_name: string
  source_url: string
  umbrella_advisory: boolean
  packing_suggestion: string
  message?: string
}

export const weatherService = {
  async getStatus(): Promise<WeatherStatusResponse> {
    const res = await apiClient.get<WeatherStatusResponse>('/weather-status.php')
    return res.data
  },
}

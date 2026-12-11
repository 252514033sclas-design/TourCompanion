import { useEffect, useState } from 'react'
import { AlertTriangle, CloudRain, CloudSun, RefreshCw, ShieldCheck, Umbrella } from 'lucide-react'
import { Card, Skeleton } from './ui'
import { extractApiError } from '../services/apiClient'
import { weatherService, type WeatherStatusResponse } from '../services/weatherService'

export function useImdWeather() {
  const [data, setData] = useState<WeatherStatusResponse | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const reload = async () => {
    setLoading(true)
    setError('')
    try {
      const res = await weatherService.getStatus()
      if (res.status !== 'success') {
        setError(res.message || 'Unable to load IMD Chennai weather.')
      } else {
        setData(res)
      }
    } catch (err) {
      setError(extractApiError(err, 'Unable to reach weather-status.php'))
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    reload()
  }, [])

  return { data, loading, error, reload }
}

function formatFooter(data: WeatherStatusResponse | null): string {
  const updated = data?.updated_display || data?.updated_at || 'Not yet synced'
  const source = data?.source_name || 'IMD Chennai'
  return `Updated ${updated} - Source: ${source}`
}

export function DashboardWeatherCard() {
  const { data, loading, error, reload } = useImdWeather()
  const primary = data?.primary ?? null
  const warning = data?.chennai_warning ?? null

  return (
    <Card className="space-y-3 border-teal-200 bg-gradient-to-br from-white to-teal-50/40">
      <div className="flex items-center justify-between gap-2">
        <div className="flex items-center gap-2">
          {data?.umbrella_advisory ? (
            <CloudRain className="w-5 h-5 text-blue-600" />
          ) : (
            <CloudSun className="w-5 h-5 text-amber-500" />
          )}
          <h2 className="font-bold text-slate-900">Chennai Live Weather (IMD)</h2>
        </div>
        <button
          type="button"
          onClick={reload}
          className="text-xs text-teal-700 hover:underline inline-flex items-center gap-1"
        >
          <RefreshCw className="w-3.5 h-3.5" /> Refresh
        </button>
      </div>

      {loading ? (
        <div className="space-y-2">
          <Skeleton className="h-6 w-48" />
          <Skeleton className="h-4 w-full" />
        </div>
      ) : error ? (
        <div className="rounded-lg bg-red-50 border border-red-200 px-3 py-2 text-xs text-red-700">
          {error}
        </div>
      ) : !primary ? (
        <div className="rounded-lg bg-slate-50 border border-slate-200 px-3 py-2 text-xs text-slate-600">
          No weather observations stored yet. Run the IMD Chennai scraper to populate live weather.
        </div>
      ) : (
        <div className="space-y-2">
          <div className="flex flex-wrap items-baseline gap-x-4 gap-y-1">
            <div className="text-2xl font-bold text-slate-900">
              {primary.temp_max_c ?? '--'}°C
              <span className="text-sm font-normal text-slate-500 ml-1">
                / Min {primary.temp_min_c ?? '--'}°C
              </span>
            </div>
            <div className="text-xs font-medium text-teal-800 bg-teal-100 px-2 py-0.5 rounded-full">
              {primary.station_name}
            </div>
          </div>

          <p className="text-sm text-slate-700">{primary.forecast_text}</p>

          {warning && (
            <div className="text-xs text-slate-700 bg-white/80 rounded-lg border border-slate-200 px-2.5 py-1.5">
              <span className="font-semibold">{warning.district}:</span> {warning.warning_type} — {warning.warning_text}
            </div>
          )}

          <div className="flex items-start gap-2 text-xs text-slate-700 pt-1">
            <Umbrella className="w-4 h-4 text-teal-700 shrink-0 mt-0.5" />
            <span>{data?.packing_suggestion}</span>
          </div>
        </div>
      )}

      <div className="text-[11px] text-slate-500 border-t border-slate-200/80 pt-2">
        {formatFooter(data)}
      </div>
    </Card>
  )
}

export function SafetyWarningsCard() {
  const { data, loading, error, reload } = useImdWeather()
  const warnings = data?.warnings ?? []

  return (
    <Card className="space-y-3">
      <div className="flex items-center justify-between gap-2">
        <div className="flex items-center gap-2">
          <AlertTriangle className="w-5 h-5 text-amber-600" />
          <h2 className="font-bold text-slate-900">Chennai District Weather Warnings</h2>
        </div>
        <button
          type="button"
          onClick={reload}
          className="text-xs text-teal-700 hover:underline inline-flex items-center gap-1"
        >
          <RefreshCw className="w-3.5 h-3.5" /> Refresh
        </button>
      </div>

      {loading ? (
        <div className="space-y-2">
          <Skeleton className="h-5 w-52" />
          <Skeleton className="h-12 w-full" />
        </div>
      ) : error ? (
        <div className="rounded-lg bg-red-50 border border-red-200 px-3 py-2 text-xs text-red-700">
          {error}
        </div>
      ) : warnings.length === 0 ? (
        <div className="rounded-lg bg-slate-50 border border-slate-200 px-3 py-2 text-xs text-slate-600">
          No district warnings stored yet. Run the IMD Chennai scraper to load current warnings.
        </div>
      ) : (
        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
          {warnings.map((w) => {
            const isGreen = w.severity.toLowerCase() === 'green'
            const tone = isGreen
              ? 'border-emerald-200 bg-emerald-50/70 text-emerald-900'
              : 'border-amber-300 bg-amber-50 text-amber-950'
            return (
              <div key={`${w.district}-${w.valid_from}`} className={`rounded-xl border p-3 ${tone}`}>
                <div className="flex items-center justify-between gap-2">
                  <span className="font-bold text-xs tracking-wide">{w.district}</span>
                  <span className="text-[11px] font-semibold inline-flex items-center gap-1">
                    {isGreen ? <ShieldCheck className="w-3.5 h-3.5" /> : <AlertTriangle className="w-3.5 h-3.5" />}
                    {w.warning_type}
                  </span>
                </div>
                <p className="text-xs mt-1">{w.warning_text}</p>
                <div className="text-[11px] opacity-75 mt-1">Valid: {w.valid_from}</div>
              </div>
            )
          })}
        </div>
      )}

      <div className="text-[11px] text-slate-500 border-t border-slate-200 pt-2">
        {formatFooter(data)}
      </div>
    </Card>
  )
}

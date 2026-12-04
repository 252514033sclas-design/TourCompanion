import { useEffect, useMemo, useState } from 'react'
import { Lightbulb, Search } from 'lucide-react'
import { Card, Input, Skeleton } from '../components/ui'
import { useDebounce } from '../hooks/useDebounce'
import { extractApiError } from '../services/apiClient'
import { contentService } from '../services/contentService'
import type { TravelTip } from '../types/api'

export default function TravelTipsPage() {
  const [tips, setTips] = useState<TravelTip[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [search, setSearch] = useState('')
  const debouncedSearch = useDebounce(search, 180)

  useEffect(() => {
    let active = true
    contentService
      .getTravelTips()
      .then((list) => {
        if (active) setTips(list)
      })
      .catch((err) => {
        if (active) setError(extractApiError(err, 'Failed to load travel tips.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => {
      active = false
    }
  }, [])

  const filtered = useMemo(() => {
    const q = debouncedSearch.trim().toLowerCase()
    if (!q) return tips
    return tips.filter(
      (t) =>
        t.topic.toLowerCase().includes(q) ||
        t.keywords.toLowerCase().includes(q) ||
        t.answer.toLowerCase().includes(q)
    )
  }, [tips, debouncedSearch])

  return (
    <div className="space-y-6">
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-slate-900">Travel Tips</h1>
          <p className="text-sm text-slate-600">{tips.length} verified tips for travelling in Chennai</p>
        </div>
        <div className="relative sm:w-72">
          <Search className="w-4 h-4 text-slate-400 absolute left-3 top-3" />
          <Input
            placeholder="Search tips (e.g., water, SIM, metro)..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            className="pl-9"
          />
        </div>
      </div>

      {error && (
        <div className="rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700">
          {error}
        </div>
      )}

      {loading ? (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {Array.from({ length: 6 }).map((_, i) => (
            <Skeleton key={i} className="h-28 rounded-2xl" />
          ))}
        </div>
      ) : filtered.length === 0 ? (
        <Card className="text-center py-10 text-sm text-slate-500">No travel tips matched your search.</Card>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {filtered.map((t) => (
            <Card key={t.id} className="space-y-2">
              <div className="flex items-center gap-2">
                <Lightbulb className="w-4 h-4 text-amber-500 shrink-0" />
                <h3 className="font-bold text-slate-900 text-sm">{t.topic}</h3>
              </div>
              <p className="text-sm text-slate-600 leading-relaxed">{t.answer}</p>
            </Card>
          ))}
        </div>
      )}
    </div>
  )
}

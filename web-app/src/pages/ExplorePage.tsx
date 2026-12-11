import { useEffect, useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { MapPin, Search, Navigation } from 'lucide-react'
import { Badge, Button, Card, Input, Modal, Skeleton } from '../components/ui'
import { useDebounce } from '../hooks/useDebounce'
import { extractApiError } from '../services/apiClient'
import { destinationService } from '../services/destinationService'
import {
  dataSourcesService,
  type DestinationNoteItem,
  type DestinationSourceCheck,
} from '../services/dataSourcesService'
import type { Destination } from '../types/api'

export default function ExplorePage() {
  const navigate = useNavigate()
  const [destinations, setDestinations] = useState<Destination[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [search, setSearch] = useState('')
  const debouncedSearch = useDebounce(search, 180)
  const [category, setCategory] = useState('')
  const [selected, setSelected] = useState<Destination | null>(null)
  const [sourceMap, setSourceMap] = useState<Record<number, DestinationSourceCheck>>({})
  const [notes, setNotes] = useState<DestinationNoteItem[]>([])

  useEffect(() => {
    let active = true
    Promise.all([
      destinationService.listDestinations(),
      dataSourcesService.getDestinationSources().catch(() => ({ destination_checks: [], notes: [] })),
    ])
      .then(([list, src]) => {
        if (!active) return
        setDestinations(list)
        const map: Record<number, DestinationSourceCheck> = {}
        src.destination_checks.forEach((c) => {
          map[c.destination_id] = c
        })
        setSourceMap(map)
        setNotes(src.notes)
      })
      .catch((err) => {
        if (active) setError(extractApiError(err, 'Failed to load destinations.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => {
      active = false
    }
  }, [])

  const categories = useMemo(
    () => Array.from(new Set(destinations.map((d) => d.category).filter(Boolean))).sort(),
    [destinations]
  )

  const filtered = useMemo(() => {
    const q = debouncedSearch.trim().toLowerCase()
    return destinations.filter((d) => {
      const catOk = !category || d.category === category
      const qOk =
        !q ||
        d.name.toLowerCase().includes(q) ||
        (d.search_tags || '').toLowerCase().includes(q) ||
        (d.overview || '').toLowerCase().includes(q)
      return catOk && qOk
    })
  }, [destinations, debouncedSearch, category])

  return (
    <div className="space-y-6">
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-slate-900">Explore Chennai</h1>
          <p className="text-sm text-slate-600">
            {destinations.length} verified destinations from MySQL
          </p>
        </div>
        <div className="flex flex-col sm:flex-row gap-2.5 w-full sm:w-auto">
          <div className="relative sm:w-64">
            <Search className="w-4 h-4 text-slate-400 absolute left-3 top-3" />
            <Input
              placeholder="Search places..."
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              className="pl-9"
            />
          </div>
          <select
            value={category}
            onChange={(e) => setCategory(e.target.value)}
            className="rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-teal-600/25"
          >
            <option value="">All Categories</option>
            {categories.map((c) => (
              <option key={c} value={c}>
                {c}
              </option>
            ))}
          </select>
        </div>
      </div>

      {error && (
        <div className="rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700">
          {error}
        </div>
      )}

      {notes.length > 0 && (
        <Card className="bg-teal-50/40 border-teal-200 space-y-2">
          <div className="text-xs font-bold uppercase tracking-wide text-teal-800">
            Chennai Travel Notes ({notes[0]?.attribution})
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-2.5 text-xs text-slate-700">
            {notes.slice(0, 2).map((n) => (
              <div key={n.note_type} className="bg-white rounded-xl p-2.5 border border-slate-200/70">
                <div className="font-semibold text-slate-900 capitalize">{n.note_type.replace(/_/g, ' ')}</div>
                <p className="mt-1 line-clamp-3">{n.note_text}</p>
              </div>
            ))}
          </div>
        </Card>
      )}

      {loading ? (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
          {Array.from({ length: 6 }).map((_, i) => (
            <Skeleton key={i} className="h-40 rounded-2xl" />
          ))}
        </div>
      ) : filtered.length === 0 ? (
        <Card className="text-center py-10 text-sm text-slate-500">
          No Chennai destinations matched your search.
        </Card>
      ) : (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
          {filtered.map((d) => (
            <Card key={d.id} onClick={() => setSelected(d)} className="flex flex-col justify-between gap-3 overflow-hidden">
              <div>
                <div className="mb-3 -mx-5 -mt-5 overflow-hidden bg-slate-100">
                  <img
                    src={`/places/dest_${d.id}.jpg`}
                    alt={d.name}
                    loading="lazy"
                    className="h-40 w-full object-cover"
                    onError={(e) => {
                      e.currentTarget.style.display = 'none'
                    }}
                  />
                </div>
                <Badge tone="teal">{d.category || 'Chennai'}</Badge>
                <h3 className="font-bold text-slate-900 mt-2">{d.name}</h3>
                {(sourceMap[d.id]?.tamil_name || sourceMap[d.id]?.hindi_name) && (
                  <div className="text-[11px] text-teal-800 mt-0.5 space-y-0.5">
                    {sourceMap[d.id]?.tamil_name && <div>TA: {sourceMap[d.id].tamil_name}</div>}
                    {sourceMap[d.id]?.hindi_name && <div>HI: {sourceMap[d.id].hindi_name}</div>}
                    <div className="text-[10px] text-slate-400">Source: {sourceMap[d.id].attribution}</div>
                  </div>
                )}
                <p className="text-xs text-slate-600 mt-1 line-clamp-3">{d.overview}</p>
              </div>
              <div className="flex items-center justify-between text-xs text-teal-700 font-semibold pt-2 border-t border-slate-100">
                <span className="inline-flex items-center gap-1">
                  <MapPin className="w-3.5 h-3.5" /> {d.city || 'Chennai'}
                </span>
                <span>View details &rarr;</span>
              </div>
            </Card>
          ))}
        </div>
      )}

      <Modal open={Boolean(selected)} onClose={() => setSelected(null)} title={selected?.name || ''}>
        {selected && (
          <div className="space-y-4 text-sm">
            <img
              src={`/places/dest_${selected.id}.jpg`}
              alt={selected.name}
              className="h-48 w-full rounded-xl object-cover bg-slate-100"
              onError={(e) => {
                e.currentTarget.style.display = 'none'
              }}
            />
            <Badge tone="teal">{selected.category}</Badge>
            <p className="text-slate-700 leading-relaxed">{selected.overview}</p>
            <div className="grid gap-2.5 rounded-xl bg-slate-50 p-4 border border-slate-200/80 text-xs sm:text-sm">
              <div>
                <strong className="text-slate-900">Timings:</strong>{' '}
                <span className="text-slate-600">{selected.timings || 'Check locally'}</span>
              </div>
              <div>
                <strong className="text-slate-900">Entry Fee:</strong>{' '}
                <span className="text-slate-600">{selected.entry_fee || 'Free / varies'}</span>
              </div>
              <div>
                <strong className="text-slate-900">How to Reach:</strong>{' '}
                <span className="text-slate-600">{selected.how_to_reach || 'Accessible by MTC / CMRL'}</span>
              </div>
              <div>
                <strong className="text-slate-900">Safety Tips:</strong>{' '}
                <span className="text-slate-600">{selected.safety_tips || 'Standard visitor precautions'}</span>
              </div>
              {selected.nearby_attractions && (
                <div>
                  <strong className="text-slate-900">Nearby:</strong>{' '}
                  <span className="text-slate-600">{selected.nearby_attractions}</span>
                </div>
              )}
            </div>
            <div className="flex justify-end gap-2">
              <Button variant="secondary" onClick={() => setSelected(null)}>
                Close
              </Button>
              <Button
                icon={<Navigation className="w-4 h-4" />}
                onClick={() => {
                  const destName = selected.name
                  setSelected(null)
                  navigate(`/chat?q=${encodeURIComponent(`Which transport should I use to reach ${destName}?`)}`)
                }}
              >
                Ask Semmozhi for Transport
              </Button>
            </div>
          </div>
        )}
      </Modal>
    </div>
  )
}

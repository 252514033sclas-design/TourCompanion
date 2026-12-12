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

const PAGE_SIZE = 24

export default function ExplorePage() {
  const navigate = useNavigate()
  const [destinations, setDestinations] = useState<Destination[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [search, setSearch] = useState('')
  const debouncedSearch = useDebounce(search, 180)
  const [category, setCategory] = useState('')
  const [levelFilter, setLevelFilter] = useState<'all' | 'verified' | 'collected'>('all')
  const [visibleCount, setVisibleCount] = useState(PAGE_SIZE)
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

  const verifiedCount = useMemo(
    () => destinations.filter((d) => (d.verification_level ?? 'verified') === 'verified').length,
    [destinations]
  )

  const categories = useMemo(
    () => Array.from(new Set(destinations.map((d) => d.category).filter(Boolean))).sort(),
    [destinations]
  )

  const filtered = useMemo(() => {
    const q = debouncedSearch.trim().toLowerCase()
    return destinations.filter((d) => {
      const level = d.verification_level ?? 'verified'
      const lvlOk = levelFilter === 'all' || level === levelFilter
      const catOk = !category || d.category === category
      const qOk =
        !q ||
        d.name.toLowerCase().includes(q) ||
        (d.name_ta || '').toLowerCase().includes(q) ||
        (d.name_hi || '').toLowerCase().includes(q) ||
        (d.area || '').toLowerCase().includes(q) ||
        (d.search_tags || '').toLowerCase().includes(q) ||
        (d.overview || '').toLowerCase().includes(q)
      return lvlOk && catOk && qOk
    })
  }, [destinations, debouncedSearch, category, levelFilter])

  const shown = filtered.slice(0, visibleCount)

  return (
    <div className="space-y-6">
      <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-slate-900">Explore Chennai</h1>
          <p className="text-sm text-slate-600">
            {destinations.length} destinations ({verifiedCount} verified)
          </p>
        </div>
        <div className="flex flex-col sm:flex-row gap-2.5 w-full lg:w-auto">
          <div className="relative sm:w-64">
            <Search className="w-4 h-4 text-slate-400 absolute left-3 top-3" />
            <Input
              placeholder="Search EN / TA / HI..."
              value={search}
              onChange={(e) => {
                setSearch(e.target.value)
                setVisibleCount(PAGE_SIZE)
              }}
              className="pl-9"
            />
          </div>
          <select
            value={levelFilter}
            onChange={(e) => {
              setLevelFilter(e.target.value as 'all' | 'verified' | 'collected')
              setVisibleCount(PAGE_SIZE)
            }}
            className="rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-800 focus:outline-none focus:ring-2 focus:ring-teal-600/25"
          >
            <option value="all">All Tiers</option>
            <option value="verified">Verified ({verifiedCount})</option>
            <option value="collected">Collected ({destinations.length - verifiedCount})</option>
          </select>
          <select
            value={category}
            onChange={(e) => {
              setCategory(e.target.value)
              setVisibleCount(PAGE_SIZE)
            }}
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
        <>
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            {shown.map((d) => {
              const isCollected = d.verification_level === 'collected'
              const taName = d.name_ta || sourceMap[d.id]?.tamil_name
              const hiName = d.name_hi || sourceMap[d.id]?.hindi_name
              return (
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
                    <div className="flex flex-wrap items-center gap-1.5">
                      <Badge tone="slate">{d.category || 'Chennai'}</Badge>
                      {isCollected ? (
                        <Badge tone="amber">Collected data</Badge>
                      ) : (
                        <Badge tone="teal">Verified</Badge>
                      )}
                    </div>
                    <h3 className="font-bold text-slate-900 mt-2">{d.name}</h3>
                    {(taName || hiName) && (
                      <div className="text-[11px] text-teal-800 mt-0.5 space-y-0.5">
                        {taName && <div>TA: {taName}</div>}
                        {hiName && <div>HI: {hiName}</div>}
                      </div>
                    )}
                    <p className="text-xs text-slate-600 mt-1 line-clamp-3">{d.overview}</p>
                  </div>
                  <div className="flex items-center justify-between text-xs text-teal-700 font-semibold pt-2 border-t border-slate-100">
                    <span className="inline-flex items-center gap-1">
                      <MapPin className="w-3.5 h-3.5" /> {d.area || d.city || 'Chennai'}
                    </span>
                    <span>View details &rarr;</span>
                  </div>
                </Card>
              )
            })}
          </div>
          {filtered.length > shown.length && (
            <div className="flex justify-center pt-2">
              <Button variant="secondary" onClick={() => setVisibleCount((c) => c + PAGE_SIZE)}>
                Load more ({filtered.length - shown.length} remaining)
              </Button>
            </div>
          )}
        </>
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
            <div className="flex flex-wrap items-center gap-1.5">
              <Badge tone="slate">{selected.category}</Badge>
              {selected.verification_level === 'collected' ? (
                <Badge tone="amber">Collected data</Badge>
              ) : (
                <Badge tone="teal">Verified</Badge>
              )}
            </div>
            {(selected.name_ta || selected.name_hi) && (
              <div className="text-xs text-teal-800 space-y-0.5">
                {selected.name_ta && <div><strong>Tamil:</strong> {selected.name_ta}</div>}
                {selected.name_hi && <div><strong>Hindi:</strong> {selected.name_hi}</div>}
              </div>
            )}
            <p className="text-slate-700 leading-relaxed">{selected.overview}</p>
            <div className="grid gap-2.5 rounded-xl bg-slate-50 p-4 border border-slate-200/80 text-xs sm:text-sm">
              <div>
                <strong className="text-slate-900">Timings:</strong>{' '}
                <span className="text-slate-600">
                  {selected.timings_status === 'not_verified'
                    ? 'Not verified — please check the official source.'
                    : selected.timings || 'Check locally'}
                </span>
              </div>
              <div>
                <strong className="text-slate-900">Entry Fee:</strong>{' '}
                <span className="text-slate-600">
                  {selected.entry_fee_status === 'not_verified'
                    ? 'Not verified — please check the official source.'
                    : selected.entry_fee || 'Free / varies'}
                </span>
              </div>
              {selected.nearest_metro && (
                <div>
                  <strong className="text-slate-900">Nearest Metro:</strong>{' '}
                  <span className="text-slate-600">{selected.nearest_metro}</span>
                </div>
              )}
              {selected.nearest_bus_stop && (
                <div>
                  <strong className="text-slate-900">Nearest MTC Stop:</strong>{' '}
                  <span className="text-slate-600">{selected.nearest_bus_stop}</span>
                </div>
              )}
              {selected.nearby_malls && selected.nearby_malls.length > 0 && (
                <div>
                  <strong className="text-slate-900">Nearby Malls:</strong>{' '}
                  <span className="text-slate-600">
                    {selected.nearby_malls.map((m) => `${m.name} (${m.distance_label})`).join(', ')}
                  </span>
                </div>
              )}
              {selected.how_to_reach && (
                <div>
                  <strong className="text-slate-900">How to Reach:</strong>{' '}
                  <span className="text-slate-600">{selected.how_to_reach}</span>
                </div>
              )}
              {selected.safety_tips && (
                <div>
                  <strong className="text-slate-900">Safety Tips:</strong>{' '}
                  <span className="text-slate-600">{selected.safety_tips}</span>
                </div>
              )}
              {selected.overview_source && (
                <div className="text-xs text-slate-500 pt-1 border-t border-slate-200/70">
                  Source: {selected.overview_source}
                  {selected.overview_licence ? ` (${selected.overview_licence})` : ''}
                  {selected.verified_on ? ` · Checked ${selected.verified_on}` : ''}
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

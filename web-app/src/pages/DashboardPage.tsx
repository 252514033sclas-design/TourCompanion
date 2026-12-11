import { useEffect, useMemo, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import {
  Compass,
  Lightbulb,
  Luggage,
  MessageSquare,
  PhoneCall,
  ArrowRight,
  Clock,
} from 'lucide-react'
import { Badge, Button, Card, Skeleton } from '../components/ui'
import { DashboardWeatherCard } from '../components/WeatherWidget'
import { aiService, getLocalRecentQueries, type RecentQueryItem } from '../services/aiService'
import { extractApiError } from '../services/apiClient'
import { contentService } from '../services/contentService'
import { destinationService } from '../services/destinationService'
import { useAuth } from '../store/AuthContext'
import type { Destination, TravelTip } from '../types/api'
import semmozhiAvatar from '../assets/semmozhi.png'

export default function DashboardPage() {
  const { user, refreshProfile } = useAuth()
  const navigate = useNavigate()

  const [destinations, setDestinations] = useState<Destination[]>([])
  const [tips, setTips] = useState<TravelTip[]>([])
  const [recentQueries, setRecentQueries] = useState<RecentQueryItem[]>(() => getLocalRecentQueries(user?.id))
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  useEffect(() => {
    let active = true
    async function load() {
      setLoading(true)
      setError('')
      try {
        const [destList, tipList] = await Promise.all([
          destinationService.listDestinations(),
          contentService.getTravelTips(),
        ])
        if (!active) return
        setDestinations(destList)
        setTips(tipList)

        if (user?.id) {
          refreshProfile().catch(() => {})
          const recent = await aiService
            .getRecentQueries(user.id)
            .catch(() => getLocalRecentQueries(user.id))
          if (active) {
            setRecentQueries(recent)
          }
        } else if (active) {
          setRecentQueries(getLocalRecentQueries(undefined))
        }
      } catch (err) {
        if (active) setError(extractApiError(err, 'Failed to load dashboard data.'))
      } finally {
        if (active) setLoading(false)
      }
    }
    load()
    return () => {
      active = false
    }
  }, [user?.id, refreshProfile])

  const categoryCounts = useMemo(() => {
    const counts = new Map<string, number>()
    destinations.forEach((d) => {
      const cat = d.category || 'Other'
      counts.set(cat, (counts.get(cat) || 0) + 1)
    })
    return Array.from(counts.entries())
      .sort((a, b) => b[1] - a[1])
      .slice(0, 5)
  }, [destinations])

  const featuredDestinations = useMemo(() => destinations.slice(0, 4), [destinations])

  const quickActions = [
    { to: '/chat', title: 'Ask Semmozhi', desc: 'Bus, metro & REMEMBER route cards', icon: MessageSquare, tone: 'bg-teal-50 text-teal-700' },
    { to: '/explore', title: 'Explore Chennai', desc: 'Browse verified destinations', icon: Compass, tone: 'bg-amber-50 text-amber-700' },
    { to: '/tips', title: 'Travel Tips', desc: 'Local guidance & etiquette', icon: Lightbulb, tone: 'bg-emerald-50 text-emerald-700' },
    { to: '/packing', title: 'Packing List', desc: 'Track trip essentials', icon: Luggage, tone: 'bg-purple-50 text-purple-700' },
  ]

  return (
    <div className="space-y-6">
      {/* Hero Banner */}
      <div className="rounded-2xl bg-teal-700 text-white p-6 sm:p-8 shadow-sm flex flex-col md:flex-row md:items-center justify-between gap-6">
        <div className="space-y-3 max-w-2xl">
          <span className="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-white/15 text-white">
            Chennai Travel Companion &bull; {user?.language || 'English'}
          </span>
          <h1 className="text-2xl sm:text-3xl font-bold leading-tight">
            Vanakkam, {user?.name || 'Traveller'}! Where to next?
          </h1>
          <p className="text-teal-50 text-sm sm:text-base">
            Access verified MTC bus routes, CMRL Blue/Green/Yellow Line metro transfers, curated
            destinations, and emergency 112 support backed by your TourCompanion database.
          </p>
          <div className="flex flex-wrap gap-3 pt-1">
            <Button
              onClick={() => navigate('/chat')}
              className="bg-amber-400! text-slate-900! hover:bg-amber-300!"
              icon={<MessageSquare className="w-4 h-4" />}
            >
              Ask Semmozhi
            </Button>
            <Button
              variant="secondary"
              onClick={() => navigate('/explore')}
              className="bg-white/15! text-white! border-white/25! hover:bg-white/25!"
            >
              Browse Destinations
            </Button>
          </div>
        </div>
        <div className="flex items-center gap-4 md:flex-col md:text-center shrink-0">
          <img
            src={semmozhiAvatar}
            alt="Semmozhi"
            className="w-20 h-20 sm:w-24 sm:h-24 rounded-full bg-white p-1 border-2 border-white/40 object-cover"
          />
          <div className="text-xs font-semibold text-teal-100">Semmozhi &bull; Ready to help</div>
        </div>
      </div>

      {error && (
        <div className="rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700">
          {error}
        </div>
      )}

      <DashboardWeatherCard />

      {/* Live Database Summary Row */}
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <Card>
          <div className="text-xs font-semibold text-slate-500 uppercase tracking-wide">
            Active Destinations
          </div>
          {loading ? (
            <Skeleton className="h-8 w-20 mt-2" />
          ) : (
            <div className="mt-2 flex items-baseline gap-2">
              <span className="text-3xl font-bold text-slate-900">{destinations.length}</span>
              <span className="text-xs text-teal-700 font-medium">Verified in MySQL</span>
            </div>
          )}
        </Card>

        <Card>
          <div className="text-xs font-semibold text-slate-500 uppercase tracking-wide">
            Travel Tips Catalog
          </div>
          {loading ? (
            <Skeleton className="h-8 w-20 mt-2" />
          ) : (
            <div className="mt-2 flex items-baseline gap-2">
              <span className="text-3xl font-bold text-slate-900">{tips.length}</span>
              <span className="text-xs text-slate-500 font-medium">Curated topics</span>
            </div>
          )}
        </Card>

        <Card
          onClick={() => navigate('/emergency')}
          className="border-red-200! bg-red-50/60!"
        >
          <div className="text-xs font-semibold text-red-700 uppercase tracking-wide">
            Emergency Assistance
          </div>
          <div className="mt-2 flex items-center justify-between">
            <div>
              <div className="text-xl font-bold text-red-700">SOS 112</div>
              <div className="text-xs text-red-600">Police &bull; Ambulance &bull; Fire</div>
            </div>
            <PhoneCall className="w-6 h-6 text-red-600" />
          </div>
        </Card>
      </div>

      {/* Quick Access */}
      <div className="space-y-3">
        <h2 className="text-lg font-bold text-slate-900">Quick Access</h2>
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
          {quickActions.map(({ to, title, desc, icon: Icon, tone }) => (
            <Card key={to} onClick={() => navigate(to)} className="p-4 flex items-start gap-3.5">
              <div className={`p-2.5 rounded-xl shrink-0 ${tone}`}>
                <Icon className="w-5 h-5" />
              </div>
              <div className="min-w-0">
                <div className="font-semibold text-sm text-slate-900">{title}</div>
                <div className="text-xs text-slate-500 mt-0.5">{desc}</div>
              </div>
            </Card>
          ))}
        </div>
      </div>

      {/* Recently Asked */}
      <div className="space-y-3">
        <div className="flex items-center justify-between">
          <h2 className="text-lg font-bold text-slate-900">Recently asked</h2>
          <span className="text-xs text-slate-500">
            {user?.id ? 'Synced with your account' : 'Saved on this browser'}
          </span>
        </div>
        {recentQueries.length > 0 ? (
          <div className="grid grid-cols-1 md:grid-cols-3 gap-3.5">
            {recentQueries.map((item) => (
              <Card
                key={item.question}
                onClick={() => {
                  if (item.answer) {
                    navigate('/chat', { state: { savedQuery: item.question, savedAnswer: item.answer } })
                  } else {
                    navigate(`/chat?q=${encodeURIComponent(item.question)}`)
                  }
                }}
                className="p-4 flex items-center gap-3.5"
              >
                <div className="p-2.5 rounded-full bg-teal-50 text-teal-700 shrink-0">
                  <Clock className="w-4 h-4" />
                </div>
                <div className="min-w-0 flex-1">
                  <div className="font-semibold text-sm text-slate-900 truncate">{item.question}</div>
                  <div className="text-xs text-slate-500 mt-0.5">
                    {item.answer ? 'Tap to view saved answer' : 'Tap to ask again'}
                  </div>
                </div>
                <ArrowRight className="w-4 h-4 text-slate-400 shrink-0" />
              </Card>
            ))}
          </div>
        ) : (
          <Card
            onClick={() => navigate('/chat')}
            className="p-4 flex items-center justify-between gap-3.5"
          >
            <div className="flex items-center gap-3.5 min-w-0">
              <div className="p-2.5 rounded-full bg-teal-50 text-teal-700 shrink-0">
                <Clock className="w-4 h-4" />
              </div>
              <div className="min-w-0">
                <div className="font-semibold text-sm text-slate-900">No recent questions yet</div>
                <div className="text-xs text-slate-500 mt-0.5">
                  Ask Semmozhi about bus routes, metro stops, or Chennai places — your recent questions will appear here and sync with the app.
                </div>
              </div>
            </div>
            <ArrowRight className="w-4 h-4 text-slate-400 shrink-0" />
          </Card>
        )}
      </div>

      {/* Categories & Featured Destinations */}
      <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <Card className="space-y-3">
          <h3 className="font-bold text-slate-900">Destinations by Category</h3>
          {loading ? (
            <div className="space-y-2">
              <Skeleton className="h-6" />
              <Skeleton className="h-6" />
              <Skeleton className="h-6" />
            </div>
          ) : categoryCounts.length === 0 ? (
            <p className="text-sm text-slate-500">No categories available.</p>
          ) : (
            <div className="space-y-2.5">
              {categoryCounts.map(([cat, count]) => (
                <div key={cat} className="flex items-center justify-between text-sm">
                  <span className="text-slate-700 truncate pr-2">{cat}</span>
                  <Badge tone="slate">{count}</Badge>
                </div>
              ))}
            </div>
          )}
        </Card>

        <Card className="lg:col-span-2 space-y-3">
          <div className="flex items-center justify-between">
            <h3 className="font-bold text-slate-900">Featured Chennai Destinations</h3>
            <button
              onClick={() => navigate('/explore')}
              className="text-xs font-semibold text-teal-700 hover:text-teal-800 inline-flex items-center gap-1 cursor-pointer"
            >
              View all <ArrowRight className="w-3.5 h-3.5" />
            </button>
          </div>
          {loading ? (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <Skeleton className="h-20" />
              <Skeleton className="h-20" />
            </div>
          ) : (
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              {featuredDestinations.map((d) => (
                <div
                  key={d.id}
                  onClick={() => navigate('/explore')}
                  className="rounded-xl border border-slate-200 p-3.5 hover:bg-slate-50 cursor-pointer transition"
                >
                  <Badge tone="teal">{d.category}</Badge>
                  <div className="font-semibold text-sm text-slate-900 mt-1.5">{d.name}</div>
                  <p className="text-xs text-slate-500 line-clamp-2 mt-0.5">{d.overview}</p>
                </div>
              ))}
            </div>
          )}
        </Card>
      </div>
    </div>
  )
}

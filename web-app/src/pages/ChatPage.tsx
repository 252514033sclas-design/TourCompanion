import React, { useEffect, useRef, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { MapPin, RefreshCw, RotateCcw, Send, Volume2, VolumeX } from 'lucide-react'
import { Button, Card } from '../components/ui'
import { aiService } from '../services/aiService'
import { extractApiError } from '../services/apiClient'
import { destinationService } from '../services/destinationService'
import { transportService } from '../services/transportService'
import { useAuth } from '../store/AuthContext'
import type { Destination, DestinationAlias, QueryApiResponse } from '../types/api'
import semmozhiAvatar from '../assets/semmozhi.png'

interface ChatMessage {
  id: string
  role: 'user' | 'assistant'
  text: string
  remember?: string[]
  retryQuery?: string
}

const STARTERS = [
  'Which transport should I use to reach Marina Beach?',
  'I want to go vr mall',
  'Which transport should I use to reach Theosophical Society?',
  'Tell me about Arulmigu Kapaleeshwarar Temple',
  'What malls are near Marina Beach?',
]

export default function ChatPage() {
  const { user } = useAuth()
  const [searchParams, setSearchParams] = useSearchParams()
  const [lang, setLang] = useState<'en' | 'ta' | 'hi'>('en')
  const [voiceOn, setVoiceOn] = useState(true)
  const [coords, setCoords] = useState<{ lat: number; lon: number } | null>(null)
  const [thinking, setThinking] = useState(false)
  const [input, setInput] = useState('')
  const [aliases, setAliases] = useState<DestinationAlias[]>([])
  const [destinations, setDestinations] = useState<Destination[]>([])
  const [messages, setMessages] = useState<ChatMessage[]>([
    {
      id: 'welcome',
      role: 'assistant',
      text: `Vanakkam ${user?.name?.split(' ')[0] || 'Traveller'}! I'm Semmozhi, your Chennai travel buddy. Ask me about bus/metro routes, places, nearby malls, or safety.`,
    },
  ])

  const scrollRef = useRef<HTMLDivElement>(null)
  const autoSentRef = useRef<string | null>(null)

  useEffect(() => {
    Promise.all([
      destinationService.listAliases().catch(() => []),
      destinationService.listDestinations().catch(() => []),
    ]).then(([a, d]) => {
      setAliases(a)
      setDestinations(d)
    })
    return () => {
      if ('speechSynthesis' in window) window.speechSynthesis.cancel()
    }
  }, [])

  useEffect(() => {
    scrollRef.current?.scrollTo({ top: scrollRef.current.scrollHeight, behavior: 'smooth' })
  }, [messages, thinking])

  const speak = (text: string) => {
    if (!voiceOn || !('speechSynthesis' in window)) return
    window.speechSynthesis.cancel()
    const utter = new SpeechSynthesisUtterance(text)
    utter.lang = lang === 'ta' ? 'ta-IN' : lang === 'hi' ? 'hi-IN' : 'en-IN'
    utter.rate = 0.95
    window.speechSynthesis.speak(utter)
  }

  const toggleVoice = () => {
    const next = !voiceOn
    setVoiceOn(next)
    if (!next && 'speechSynthesis' in window) window.speechSynthesis.cancel()
  }

  const requestGps = () => {
    if (!('geolocation' in navigator)) return
    navigator.geolocation.getCurrentPosition(
      (pos) => setCoords({ lat: pos.coords.latitude, lon: pos.coords.longitude }),
      () => {},
      { timeout: 8000 }
    )
  }

  const resolveDestination = (query: string): string | null => {
    const lower = query.toLowerCase()
    const sorted = [...aliases].sort((a, b) => b.alias.length - a.alias.length)
    for (const a of sorted) {
      if (a.alias && lower.includes(a.alias.toLowerCase())) {
        return a.destination_name
      }
    }
    for (const d of destinations) {
      if (lower.includes(d.name.toLowerCase())) return d.name
    }
    return null
  }

  const formatQueryApiReply = (data: QueryApiResponse): string => {
    const direct = data.answer || data.deterministic_answer || data.message
    if (direct) return direct
    if (data.verified_facts) {
      if (typeof data.verified_facts === 'string') return data.verified_facts
      if (Array.isArray(data.verified_facts)) {
        return data.verified_facts.map((f) => (typeof f === 'string' ? f : JSON.stringify(f))).join('\n')
      }
      const vf = data.verified_facts
      const parts: string[] = []
      const title = (vf.name as string) || data.topic
      if (title) parts.push(`${title}:`)
      if (vf.overview) parts.push(String(vf.overview))
      if (vf.timings) parts.push(`Timings: ${vf.timings}`)
      if (vf.entry_fee) parts.push(`Entry Fee: ${vf.entry_fee}`)
      if (vf.how_to_reach) parts.push(`How to Reach: ${vf.how_to_reach}`)
      if (vf.nearby_attractions) parts.push(`Nearby: ${vf.nearby_attractions}`)
      if (parts.length > 0) return parts.join('\n')
    }
    return "I couldn't find verified information for that query right now."
  }

  const handleTransportOrRag = async (query: string): Promise<{ text: string; remember?: string[] } | null> => {
    const lower = query.toLowerCase()

    // 1. Out-of-scope guard (matches Android AnswerRepository)
    const outOfScope = ['ooty', 'coimbatore', 'madurai', 'bangalore', 'bengaluru', 'kodaikanal', 'munnar']
    for (const city of outOfScope) {
      if (new RegExp(`\\b${city}\\b`, 'i').test(lower)) {
        const cap = city.charAt(0).toUpperCase() + city.slice(1)
        return {
          text: `Verified travel information for ${cap} is not available right now. Semmozhi currently provides verified Chennai travel, transport, and attraction information.`,
        }
      }
    }

    // 2. Nearby attractions / malls query -> destinations-nearby.php
    const isNearby = /\b(near|nearby|around|closest)\b/i.test(lower) && !/\b(bus|metro|transport|stop|station)\b/i.test(lower)
    if (isNearby) {
      const destName = resolveDestination(query)
      const cat = /\bmalls?\b/i.test(lower) ? 'mall' : /\bbeach(es)?\b/i.test(lower) ? 'beach' : /\btemples?\b/i.test(lower) ? 'temple' : undefined
      if (destName || coords) {
        const res = await destinationService.getNearby({
          destination: destName || undefined,
          lat: !destName && coords ? coords.lat : undefined,
          lon: !destName && coords ? coords.lon : undefined,
          category: cat,
          limit: 5,
        })
        const places = (res?.places || res?.destinations || res?.data || []) as Array<{ name: string; distance_km?: number }>
        if (places.length > 0) {
          const summary = places
            .slice(0, 3)
            .map((p) => (p.distance_km != null ? `${p.name} (${Number(p.distance_km).toFixed(1)} km)` : p.name))
            .join(', ')
          return {
            text: destName ? `${summary} are the nearest places near ${destName}.` : `Nearest places to you: ${summary}.`,
          }
        }
      }
    }

    // 3. Transport / natural travel phrases -> destination-transport.php + transport-routes.php
    const isTransport = /\b(bus|metro|subway|train|transport|transit|travel\s+to|want\s+to\s+go|need\s+to\s+go|going\s+to|how\s+(?:can|do|to)\s+(?:i\s+)?(?:go|get|reach)|government\s+transport|from\s+.+\s+to)\b/i.test(
      lower
    )
    if (isTransport) {
      const destName = resolveDestination(query)
      if (!destName) return null

      const modePref = /\b(metro|subway)\b/i.test(lower) ? 'subway' : /\b(bus)\b/i.test(lower) ? 'bus' : 'both'
      const destRes = await transportService.getDestinationTransport(destName)
      if (destRes.status !== 'success') return null

      const nearestBus = destRes.summary?.nearest_bus_stop
      const nearestMetro = destRes.summary?.nearest_metro_station
      const lines: string[] = []
      const remember: string[] = []

      if (coords && modePref !== 'subway' && nearestBus) {
        const nearby = await transportService.getNearbyStops({ lat: coords.lat, lon: coords.lon, radius_km: 2.5 }).catch(() => null)
        const originBus = nearby?.stops?.[0]
        if (originBus) {
          const routeRes = await transportService
            .getRoutes({ origin: originBus.stop_name, destination: nearestBus.stop_name })
            .catch(() => null)
          const direct = routeRes?.direct_routes?.[0]
          const transfer = routeRes?.transfer_routes?.[0]
          if (direct) {
            lines.push(
              `Your nearest verified bus stop is ${originBus.stop_name} (~${Math.round(originBus.distance_m || 0)} m).\nTake Bus ${direct.route_short_name || direct.route_name} directly to ${nearestBus.stop_name} (~${nearestBus.distance_m} m from ${destRes.destination}).`
            )
            remember.push(`🚌 ${direct.route_short_name || direct.route_name}`)
            remember.push(`${originBus.stop_name} → ${nearestBus.stop_name}`)
          } else if (transfer) {
            lines.push(
              `Your nearest verified bus stop is ${originBus.stop_name}.\nNo direct bus was found. Take a 2-bus route:\n1. Board Bus ${transfer.leg1_route} to ${transfer.transfer_stop}.\n2. Change to Bus ${transfer.leg2_route} and get down at ${nearestBus.stop_name} (~${nearestBus.distance_m} m from ${destRes.destination}).`
            )
            remember.push(`🚌 ${transfer.leg1_route} → ${transfer.transfer_stop}`)
            remember.push(`🔄 Change at ${transfer.transfer_stop}`)
            remember.push(`🚌 ${transfer.leg2_route} → ${nearestBus.stop_name}`)
          }
        }
      }

      if (lines.length === 0) {
        lines.push(`Verified transport stops near ${destRes.destination}:`)
        if (nearestBus && modePref !== 'subway') {
          lines.push(`• Nearest MTC Bus Stop: ${nearestBus.stop_name} (~${nearestBus.distance_m} m away)`)
          remember.push(`🚌 Nearest stop: ${nearestBus.stop_name} (${nearestBus.distance_m} m)`)
        }
        if (nearestMetro && modePref !== 'bus') {
          lines.push(`• Nearest CMRL Metro: ${nearestMetro.stop_name} (~${nearestMetro.distance_m} m away)`)
          remember.push(`🚇 Nearest metro: ${nearestMetro.stop_name} (${nearestMetro.distance_m} m)`)
        } else if (modePref === 'subway' && !nearestMetro) {
          lines.push(`• No verified CMRL metro station is within walking range of ${destRes.destination}.`)
        }
        if (!coords) {
          lines.push(`\nTip: Click "GPS" above to compute routes from your live location.`)
        }
      }

      return { text: lines.join('\n'), remember }
    }

    return null
  }

  const sendQuery = async (rawQuery: string) => {
    const query = rawQuery.trim()
    if (!query || thinking) return

    const userMsg: ChatMessage = { id: `u_${Date.now()}`, role: 'user', text: query }
    setMessages((prev) => [...prev, userMsg])
    setInput('')
    setThinking(true)

    const streamAssistantReply = (fullText: string, remember?: string[]) => {
      const msgId = `b_${Date.now()}`
      setMessages((prev) => [...prev, { id: msgId, role: 'assistant', text: '', remember }])
      const chunkSize = Math.max(3, Math.floor(fullText.length / 85))
      let cursor = 0
      const timer = window.setInterval(() => {
        cursor = Math.min(fullText.length, cursor + chunkSize)
        const slice = fullText.slice(0, cursor)
        setMessages((prev) => prev.map((m) => (m.id === msgId ? { ...m, text: slice } : m)))
        if (cursor >= fullText.length) {
          window.clearInterval(timer)
        }
      }, 16)
    }

    try {
      const localOrTransport = await handleTransportOrRag(query)
      if (localOrTransport) {
        streamAssistantReply(localOrTransport.text, localOrTransport.remember)
        speak(localOrTransport.text)
        return
      }

      const history = messages.slice(-6).map((m) => ({ role: m.role, content: m.text }))
      const res = await aiService.askQuery({
        question: query,
        user_id: user?.id,
        latitude: coords?.lat,
        longitude: coords?.lon,
        conversation_history: history,
      })
      const reply = formatQueryApiReply(res)
      streamAssistantReply(reply)
      speak(reply)
    } catch (err) {
      setMessages((prev) => [
        ...prev,
        {
          id: `e_${Date.now()}`,
          role: 'assistant',
          text: extractApiError(err, 'Unable to get a response right now.'),
          retryQuery: query,
        },
      ])
    } finally {
      setThinking(false)
    }
  }

  // Handle ?q= from Explore modal
  useEffect(() => {
    const qParam = searchParams.get('q')
    if (qParam && autoSentRef.current !== qParam && (aliases.length > 0 || destinations.length > 0)) {
      autoSentRef.current = qParam
      setSearchParams({}, { replace: true })
      sendQuery(qParam)
    }
  }, [searchParams, aliases.length, destinations.length])

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault()
    sendQuery(input)
  }

  return (
    <Card className="p-0! overflow-hidden flex flex-col h-[calc(100vh-11rem)] min-h-[540px]">
      {/* Chat Header */}
      <div className="bg-teal-700 text-white px-4 sm:px-5 py-3.5 flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-3">
          <img src={semmozhiAvatar} alt="Semmozhi" className="w-10 h-10 rounded-full bg-white object-cover" />
          <div>
            <div className="font-bold text-sm sm:text-base">Semmozhi</div>
            <div className="text-xs text-teal-100">
              {thinking ? 'Online • thinking...' : coords ? 'Online • GPS active' : 'Online • ready to help'}
            </div>
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <div className="inline-flex rounded-full bg-white/15 p-0.5 text-xs font-semibold">
            {([
              { id: 'en', label: 'English' },
              { id: 'ta', label: 'தமிழ்' },
              { id: 'hi', label: 'हिन्दी' },
            ] as const).map((l) => (
              <button
                key={l.id}
                onClick={() => setLang(l.id)}
                className={`px-3 py-1 rounded-full cursor-pointer transition ${
                  lang === l.id ? 'bg-white text-teal-800' : 'text-white hover:bg-white/10'
                }`}
              >
                {l.label}
              </button>
            ))}
          </div>
          <button
            onClick={toggleVoice}
            className="inline-flex items-center gap-1 rounded-full bg-white/15 hover:bg-white/25 px-3 py-1.5 text-xs font-semibold cursor-pointer"
          >
            {voiceOn ? <Volume2 className="w-3.5 h-3.5" /> : <VolumeX className="w-3.5 h-3.5" />}
            {voiceOn ? 'Voice ON' : 'Voice OFF'}
          </button>
          <button
            onClick={requestGps}
            className="inline-flex items-center gap-1 rounded-full bg-white/15 hover:bg-white/25 px-3 py-1.5 text-xs font-semibold cursor-pointer"
          >
            <MapPin className="w-3.5 h-3.5" />
            {coords ? 'GPS Ready' : 'GPS'}
          </button>
          <button
            onClick={() => {
              if ('speechSynthesis' in window) window.speechSynthesis.cancel()
              setMessages([
                {
                  id: 'welcome',
                  role: 'assistant',
                  text: `Vanakkam ${user?.name?.split(' ')[0] || 'Traveller'}! I'm Semmozhi, your Chennai travel buddy. Ask me about bus/metro routes, places, nearby malls, or safety.`,
                },
              ])
            }}
            title="Clear chat"
            className="inline-flex items-center gap-1 rounded-full bg-white/15 hover:bg-white/25 px-2.5 py-1.5 text-xs font-semibold cursor-pointer"
          >
            <RotateCcw className="w-3.5 h-3.5" />
            <span className="hidden sm:inline">Clear</span>
          </button>
        </div>
      </div>

      {/* Messages */}
      <div ref={scrollRef} className="flex-1 overflow-y-auto p-4 sm:p-5 space-y-3 bg-slate-100/70">
        {messages.map((m) => (
          <div key={m.id} className="space-y-2">
            <div className={`flex items-end gap-2 ${m.role === 'user' ? 'justify-end' : 'justify-start'}`}>
              {m.role === 'assistant' && (
                <img src={semmozhiAvatar} alt="Semmozhi" className="w-7 h-7 rounded-full bg-white shrink-0" />
              )}
              <div
                className={`max-w-[82%] sm:max-w-[72%] rounded-2xl px-4 py-2.5 text-sm whitespace-pre-line shadow-xs ${
                  m.role === 'user'
                    ? 'bg-teal-700 text-white rounded-br-xs'
                    : 'bg-white text-slate-800 border border-slate-200 rounded-bl-xs'
                }`}
              >
                {m.text}
                {m.retryQuery && (
                  <div className="mt-2">
                    <Button
                      variant="secondary"
                      icon={<RefreshCw className="w-3.5 h-3.5" />}
                      onClick={() => sendQuery(m.retryQuery!)}
                      className="py-1! px-2.5! text-xs!"
                    >
                      Retry
                    </Button>
                  </div>
                )}
              </div>
            </div>

            {m.remember && m.remember.length > 0 && (
              <div className="ml-9 max-w-md rounded-xl border border-amber-300 bg-amber-50 px-4 py-2.5">
                <div className="text-[11px] font-extrabold tracking-wider text-amber-800 uppercase mb-1">
                  REMEMBER
                </div>
                {m.remember.map((line, idx) => (
                  <div key={idx} className="text-xs sm:text-sm font-semibold text-slate-900">
                    {line}
                  </div>
                ))}
              </div>
            )}
          </div>
        ))}

        {thinking && (
          <div className="flex items-center gap-2 pl-9">
            <div className="inline-flex items-center gap-1.5 rounded-2xl bg-white border border-slate-200 px-4 py-2.5 shadow-xs">
              <span className="w-2 h-2 rounded-full bg-teal-700 animate-bounce" />
              <span className="w-2 h-2 rounded-full bg-teal-700 animate-bounce [animation-delay:150ms]" />
              <span className="w-2 h-2 rounded-full bg-teal-700 animate-bounce [animation-delay:300ms]" />
            </div>
          </div>
        )}
      </div>

      {/* Starter Chips */}
      <div className="flex gap-2 px-4 py-2.5 bg-white border-t border-slate-100 overflow-x-auto">
        {STARTERS.map((q) => (
          <button
            key={q}
            onClick={() => sendQuery(q)}
            className="whitespace-nowrap rounded-full border border-slate-200 bg-slate-50 hover:bg-teal-50 hover:border-teal-200 px-3 py-1 text-xs font-medium text-teal-800 cursor-pointer"
          >
            {q}
          </button>
        ))}
      </div>

      {/* Input Bar */}
      <form onSubmit={handleSubmit} className="flex items-center gap-2.5 p-3 sm:p-4 bg-white border-t border-slate-200">
        <input
          type="text"
          value={input}
          onChange={(e) => setInput(e.target.value)}
          placeholder="Ask Semmozhi (e.g., I want to go vr mall, or Tell me about Marina Beach)..."
          className="flex-1 rounded-xl border border-slate-200 px-3.5 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-teal-600/25 focus:border-teal-700"
        />
        <Button type="submit" disabled={thinking || !input.trim()} icon={<Send className="w-4 h-4" />}>
          Send
        </Button>
      </form>
    </Card>
  )
}

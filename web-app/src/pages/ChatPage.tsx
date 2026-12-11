import React, { useEffect, useRef, useState } from 'react'
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom'
import { MapPin, RefreshCw, RotateCcw, Send, Volume2, VolumeX } from 'lucide-react'
import { Button, Card } from '../components/ui'
import { aiService, saveLocalRecentQuery } from '../services/aiService'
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
  const location = useLocation()
  const navigate = useNavigate()
  const [searchParams, setSearchParams] = useSearchParams()
  const [voiceOn, setVoiceOn] = useState(true)
  const [coords, setCoords] = useState<{ lat: number; lon: number } | null>(null)
  const [thinking, setThinking] = useState(false)
  const [input, setInput] = useState('')
  const [aliases, setAliases] = useState<DestinationAlias[]>([])
  const [destinations, setDestinations] = useState<Destination[]>([])
  const [metadataLoaded, setMetadataLoaded] = useState(false)
  const [pendingDestination, setPendingDestination] = useState<string | null>(null)
  const [lastRouteContext, setLastRouteContext] = useState<{
    origin: string
    destination: string
    nearestBus?: string
    nearestMetro?: string
    nearestMetroDistM?: number
  } | null>(null)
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
    ])
      .then(([a, d]) => {
        setAliases(a)
        setDestinations(d)
      })
      .finally(() => {
        setMetadataLoaded(true)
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
    utter.lang = 'en-IN'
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

  const normalizeQueryTypos = (raw: string): string => {
    return raw
      .replace(/\bmetero\b/gi, 'metro')
      .replace(/\bmtero\b/gi, 'metro')
      .replace(/\bwabt\b/gi, 'want')
      .replace(/\bwnat\b/gi, 'want')
      .replace(/\bbuss\b/gi, 'bus')
      .replace(/\btransprot\b/gi, 'transport')
  }

  const resolveDestination = (query: string): string | null => {
    const lower = normalizeQueryTypos(query).toLowerCase()
    const sorted = [...aliases].sort((a, b) => b.alias.length - a.alias.length)
    for (const a of sorted) {
      if (a.alias && lower.includes(a.alias.toLowerCase())) {
        return a.destination_name
      }
    }
    for (const d of destinations) {
      if (lower.includes(d.name.toLowerCase())) return d.name
    }
    // Token-overlap fallback (e.g. "saveetha college" -> "Saveetha Engineering College")
    const stopWords = new Set(['i', 'am', 'in', 'at', 'near', 'from', 'to', 'the', 'a', 'an', 'of', 'is', 'my', 'go', 'going', 'reach', 'want', 'bus', 'metro', 'take', 'by'])
    const tokens = lower
      .replace(/[^a-z0-9\s]/g, ' ')
      .split(/\s+/)
      .filter((t) => t.length >= 3 && !stopWords.has(t))
    if (tokens.length > 0) {
      let best: { name: string; score: number } | null = null
      for (const d of destinations) {
        const nameLower = d.name.toLowerCase()
        const matched = tokens.filter((t) => nameLower.includes(t)).length
        if (matched === tokens.length || (tokens.length >= 2 && matched >= 2)) {
          if (!best || matched > best.score) {
            best = { name: d.name, score: matched }
          }
        }
      }
      if (best) return best.name
    }
    return null
  }

  const resolveStopNameForPlace = async (placeQuery: string): Promise<{ label: string; stopName: string }> => {
    const matchedDest = resolveDestination(placeQuery)
    if (matchedDest) {
      const res = await transportService.getDestinationTransport(matchedDest).catch(() => null)
      const busStop = res?.summary?.nearest_bus_stop?.stop_name
      if (busStop) {
        return { label: matchedDest, stopName: busStop }
      }
      return { label: matchedDest, stopName: matchedDest }
    }
    const cleaned = placeQuery
      .replace(/^(?:i\s*(?:am|'m)\s*(?:currently\s*)?(?:in|at|near)|starting\s*(?:from|at)|from)\s+/i, '')
      .replace(/[?.!,]+$/g, '')
      .trim()
    return { label: cleaned || placeQuery, stopName: cleaned || placeQuery }
  }

  const formatRouteResult = (
    routeRes: {
      status?: string
      is_transfer?: boolean
      data?: Array<Record<string, unknown>>
      direct_routes?: Array<Record<string, unknown>>
      transfer_routes?: Array<Record<string, unknown>>
    } | null,
    originLabel: string,
    originStopFallback: string,
    destStopName: string,
    destName: string,
    destDistanceM?: number
  ): { text: string; remember: string[] } | null => {
    if (!routeRes) return null
    const distNote = destDistanceM != null ? ` (~${destDistanceM} m from ${destName})` : ''
    const firstData = Array.isArray(routeRes.data) ? routeRes.data[0] : undefined

    // 1. Handle transport-routes.php standard response: { is_transfer, data: [...] }
    if (firstData) {
      const isMetro = firstData.mode === 'subway' || Number(firstData.route_type) === 1
      const vehicle = isMetro ? 'Metro' : 'Bus'
      const emoji = isMetro ? '🚇' : '🚌'
      if (routeRes.is_transfer || firstData.type === 'two_leg_transfer') {
        const leg1 = (firstData.leg_1 || {}) as Record<string, unknown>
        const leg2 = (firstData.leg_2 || {}) as Record<string, unknown>
        const xfer = (firstData.transfer_stop || {}) as Record<string, unknown>
        const leg1Route = String(leg1.route_short_name || leg1.route_name || '')
        const leg2Route = String(leg2.route_short_name || leg2.route_name || '')
        const boardStop = String(leg1.board_stop_name || originStopFallback)
        const transferStop = String(xfer.stop_name || leg1.alight_stop_name || '')
        const alightStop = String(leg2.alight_stop_name || destStopName)
        if (leg1Route && leg2Route && transferStop) {
          return {
            text:
              `From ${originLabel} (nearest stop: ${boardStop}), take a 2-leg ${vehicle.toLowerCase()} transfer:\n` +
              `1. Board ${vehicle} ${leg1Route} at ${boardStop} to ${transferStop}.\n` +
              `2. Change to ${vehicle} ${leg2Route} and get down at ${alightStop}${distNote}.`,
            remember: [
              `${emoji} ${leg1Route}: ${boardStop} → ${transferStop}`,
              `🔄 Change at ${transferStop}`,
              `${emoji} ${leg2Route} → ${alightStop}`,
            ],
          }
        }
      } else {
        const routeName = String(firstData.route_short_name || firstData.route_name || '')
        const boardStop = String(firstData.board_stop_name || originStopFallback)
        const alightStop = String(firstData.alight_stop_name || destStopName)
        if (routeName) {
          return {
            text: `From ${originLabel} (stop: ${boardStop}), take ${vehicle} ${routeName} directly to ${alightStop}${distNote}.`,
            remember: [`${emoji} ${routeName}`, `${boardStop} → ${alightStop}`],
          }
        }
      }
    }

    // 2. Fallback for legacy { direct_routes, transfer_routes } shape
    const direct = routeRes.direct_routes?.[0]
    if (direct) {
      const routeName = String(direct.route_short_name || direct.route_name || '')
      return {
        text: `From ${originLabel} (stop: ${originStopFallback}), take Bus ${routeName} directly to ${destStopName}${distNote}.`,
        remember: [`🚌 ${routeName}`, `${originStopFallback} → ${destStopName}`],
      }
    }
    const transfer = routeRes.transfer_routes?.[0]
    if (transfer) {
      const leg1Route = String(transfer.leg1_route || '')
      const leg2Route = String(transfer.leg2_route || '')
      const transferStop = String(transfer.transfer_stop || '')
      return {
        text:
          `From ${originLabel} (stop: ${originStopFallback}), no direct bus was found. Take a 2-bus route:\n` +
          `1. Board Bus ${leg1Route} to ${transferStop}.\n` +
          `2. Change to Bus ${leg2Route} and get down at ${destStopName}${distNote}.`,
        remember: [
          `🚌 ${leg1Route} → ${transferStop}`,
          `🔄 Change at ${transferStop}`,
          `🚌 ${leg2Route} → ${destStopName}`,
        ],
      }
    }

    return null
  }

  const fetchRoutesWithKeywordFallback = async (originStop: string, destStop: string) => {
    const primary = await transportService
      .getRoutes({ origin: originStop, destination: destStop })
      .catch(() => null)
    const hasData = (Array.isArray(primary?.data) && primary.data.length > 0) ||
      (Array.isArray(primary?.direct_routes) && primary.direct_routes.length > 0) ||
      (Array.isArray(primary?.transfer_routes) && primary.transfer_routes.length > 0)
    if (hasData) return primary

    const tokens = originStop
      .toLowerCase()
      .replace(/[^a-z0-9\s]/g, ' ')
      .split(/\s+/)
      .filter((t) => t.length >= 4 && !['college', 'engineering', 'university', 'station', 'stop', 'nagar', 'road'].includes(t))
    for (const tok of tokens) {
      const retry = await transportService
        .getRoutes({ origin: tok, destination: destStop })
        .catch(() => null)
      if (Array.isArray(retry?.data) && retry.data.length > 0) {
        return retry
      }
    }
    return primary
  }

  const computeOriginToDestRoute = async (
    originPlace: string,
    destName: string,
    modePref: 'bus' | 'subway' | 'both'
  ): Promise<{ text: string; remember?: string[] } | null> => {
    const [originInfo, destRes] = await Promise.all([
      resolveStopNameForPlace(originPlace),
      transportService.getDestinationTransport(destName).catch(() => null),
    ])
    if (!destRes || destRes.status !== 'success') return null

    const nearestBus = destRes.summary?.nearest_bus_stop
    const nearestMetro = destRes.summary?.nearest_metro_station
    const lines: string[] = []
    const remember: string[] = []

    if (modePref !== 'subway' && nearestBus) {
      const routeRes = await fetchRoutesWithKeywordFallback(originInfo.stopName, nearestBus.stop_name)
      const formatted = formatRouteResult(
        routeRes,
        originInfo.label,
        originInfo.stopName,
        nearestBus.stop_name,
        destRes.destination,
        nearestBus.distance_m
      )
      if (formatted) {
        lines.push(formatted.text)
        remember.push(...formatted.remember)
      } else {
        lines.push(
          `No direct or 1-transfer MTC bus route was found between ${originInfo.stopName} and ${nearestBus.stop_name}.`
        )
        remember.push(`Origin stop: ${originInfo.stopName}`)
        remember.push(`Destination stop: ${nearestBus.stop_name}`)
      }
    }

    if (nearestMetro && modePref !== 'bus') {
      let metroOrigin = /poonamallee|poonamalle|saveetha/i.test(originPlace)
        ? 'POONAMALLEE BUS STAND METRO'
        : originInfo.stopName
      let originMetroDistNote = ''
      if (coords && modePref === 'subway' && !/poonamallee|poonamalle|saveetha/i.test(originPlace)) {
        const nearbyMetro = await transportService
          .getNearbyStops({ lat: coords.lat, lon: coords.lon, radius_km: 15, mode: 'metro' })
          .catch(() => null)
        const nearestOriginMetro = nearbyMetro?.data?.[0] || nearbyMetro?.stops?.[0]
        if (nearestOriginMetro?.stop_name) {
          metroOrigin = nearestOriginMetro.stop_name
          const dM = nearestOriginMetro.distance_m != null
            ? Math.round(Number(nearestOriginMetro.distance_m))
            : Math.round(Number(nearestOriginMetro.distance_km || 0) * 1000)
          originMetroDistNote = ` (~${dM} m from you)`
        }
      }
      const metroRouteRes = await transportService
        .getRoutes({ origin: metroOrigin, destination: nearestMetro.stop_name, mode: 'metro' })
        .catch(() => null)
      const metroFormatted = formatRouteResult(
        metroRouteRes,
        `${originInfo.label}${originMetroDistNote}`,
        metroOrigin,
        nearestMetro.stop_name,
        destRes.destination,
        nearestMetro.distance_m
      )
      if (metroFormatted) {
        lines.push(metroFormatted.text)
        remember.push(...metroFormatted.remember)
      } else {
        if (modePref === 'subway') {
          lines.push(
            `Nearest CMRL Metro to your starting point: ${metroOrigin}${originMetroDistNote}.`
          )
          remember.push(`🚇 Origin metro: ${metroOrigin}`)
        }
        lines.push(`• Nearest CMRL Metro to ${destRes.destination}: ${nearestMetro.stop_name} (~${nearestMetro.distance_m} m away)`)
        remember.push(`🚇 Destination metro: ${nearestMetro.stop_name} (${nearestMetro.distance_m} m)`)
        if (modePref === 'subway') {
          lines.push(`No direct or 1-transfer CMRL line connects ${metroOrigin} to ${nearestMetro.stop_name} (requires changing lines at Vadapalani / Alandur / Central).`)
        }
      }
    }

    setLastRouteContext({
      origin: originPlace,
      destination: destRes.destination,
      nearestBus: nearestBus?.stop_name,
      nearestMetro: nearestMetro?.stop_name,
      nearestMetroDistM: nearestMetro?.distance_m,
    })

    return lines.length > 0 ? { text: lines.join('\n'), remember } : null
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

  const handleTransportOrRag = async (rawQuery: string): Promise<{ text: string; remember?: string[] } | null> => {
    const query = normalizeQueryTypos(rawQuery)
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

    // 2.2 Delayed / missed bus fallback (e.g., "154ct5 bus is not came I waited 10 mins, what can I do")
    const isBusDelayed = /\b(not\s+cam[e]|didn'?t\s+come|not\s+coming|no\s+bus|waited\s+\d+|missed\s+(?:the\s+)?bus|what\s+(?:can|should)\s+i\s+do|alternative)\b/i.test(
      lower
    )
    if (isBusDelayed && (lastRouteContext || pendingDestination || /saveetha|poonamalle/i.test(lower))) {
      const targetDest = lastRouteContext?.destination || pendingDestination || resolveDestination(query)
      const originHint = lastRouteContext?.origin || (/saveetha|poonamalle/i.test(lower) ? 'Saveetha' : 'Poonamallee')
      const lines: string[] = [
        `If your bus hasn't arrived after waiting, you can board any frequent bus crossing your stop or a white auto (share-auto) to Poonamallee Bus Stand (POONAMALLEE BUS STAND METRO), where both frequent MTC buses and the CMRL Yellow Line Metro operate.`,
      ]
      const remember: string[] = ['🚕/🚌 Board any bus or white auto → Poonamallee Bus Stand']

      if (targetDest) {
        const destRes = await transportService.getDestinationTransport(targetDest).catch(() => null)
        const metroStop = destRes?.summary?.nearest_metro_station?.stop_name || lastRouteContext?.nearestMetro
        const metroDist = destRes?.summary?.nearest_metro_station?.distance_m ?? lastRouteContext?.nearestMetroDistM
        if (metroStop) {
          const metroRes = await transportService
            .getRoutes({ origin: 'POONAMALLEE BUS STAND METRO', destination: metroStop, mode: 'metro' })
            .catch(() => null)
          const formattedMetro = formatRouteResult(
            metroRes,
            'Poonamallee Bus Stand Metro',
            'POONAMALLEE BUS STAND METRO',
            metroStop,
            targetDest,
            metroDist
          )
          if (formattedMetro) {
            lines.push(`\nFastest Metro alternative to ${targetDest}:`)
            lines.push(formattedMetro.text)
            remember.push(...formattedMetro.remember)
          }
        }
      } else if (/saveetha|poonamalle/i.test(originHint)) {
        lines.push(`\nFrom POONAMALLEE BUS STAND METRO, you can take the CMRL Yellow Line to Vadapalani and transfer to the Green Line for CMBT, Thirumangalam (VR Chennai), Ashok Nagar, or Central.`)
        remember.push('🚇 Yellow Line: Poonamallee → Vadapalani')
      }

      return { text: lines.join('\n'), remember }
    }

    // 2.3 Follow-up mode switch for active route/destination (e.g., "metro?", "what about metro", "by bus")
    const hasExplicitDestInQuery = resolveDestination(query) !== null
    const isModeOnlyFollowUp =
      !hasExplicitDestInQuery &&
      /\b(metro|subway|bus)\b/i.test(lower) &&
      (lastRouteContext !== null || pendingDestination !== null)
    if (isModeOnlyFollowUp) {
      const modePref: 'bus' | 'subway' = /\b(metro|subway)\b/i.test(lower) ? 'subway' : 'bus'
      const targetDest = lastRouteContext?.destination || pendingDestination!
      const originLabel = lastRouteContext?.origin || (coords ? 'your location' : '')
      if (originLabel) {
        const routed = await computeOriginToDestRoute(originLabel, targetDest, modePref)
        if (routed) return routed
      }
      const destRes = await transportService.getDestinationTransport(targetDest).catch(() => null)
      const nearestMetro = destRes?.summary?.nearest_metro_station
      const nearestBus = destRes?.summary?.nearest_bus_stop
      if (modePref === 'subway' && nearestMetro) {
        return {
          text: `Nearest CMRL Metro to ${targetDest}: ${nearestMetro.stop_name} (~${nearestMetro.distance_m} m away).`,
          remember: [`🚇 Nearest metro: ${nearestMetro.stop_name} (${nearestMetro.distance_m} m)`],
        }
      }
      if (modePref === 'bus' && nearestBus) {
        return {
          text: `Nearest MTC Bus Stop to ${targetDest}: ${nearestBus.stop_name} (~${nearestBus.distance_m} m away).`,
          remember: [`🚌 Nearest stop: ${nearestBus.stop_name} (${nearestBus.distance_m} m)`],
        }
      }
    }

    // 2.5 Follow-up origin reply for a pending destination (e.g., "I am in saveetha college")
    const isNewQueryIntent =
      /\b(want\s+to\s+go|need\s+to\s+go|going\s+to|travel\s+to|how\s+(?:can|do|to)\s+(?:i\s+)?(?:go|get|reach)|tell\s+me\s+about|timings?|entry\s+fee|which\s+transport|from\s+.+\s+to)\b/i.test(
        lower
      )
    if (pendingDestination) {
      if (!isNewQueryIntent) {
        const originCue = /^(?:i\s*(?:am|'m)\s*(?:currently\s*)?(?:in|at|near)|starting\s*(?:from|at)|from)\s+/i.test(lower)
        const matchedOrigin = resolveDestination(query)
        if (originCue || (matchedOrigin && matchedOrigin.toLowerCase() !== pendingDestination.toLowerCase())) {
          const destToRoute = pendingDestination
          setPendingDestination(null)
          const modePref = /\b(metro|subway)\b/i.test(lower) ? 'subway' : /\b(bus)\b/i.test(lower) ? 'bus' : 'both'
          const routed = await computeOriginToDestRoute(query, destToRoute, modePref)
          if (routed) return routed
        }
      } else {
        setPendingDestination(null)
      }
    }

    // 3. Transport / natural travel phrases -> destination-transport.php + transport-routes.php
    const isTransport =
      /\b(bus|metro|subway|train|transport|transit|travel\s+to|want\s+to\s+go|need\s+to\s+go|going\s+to|go\s+to|how\s+(?:can|do|to)\s+(?:i\s+)?(?:go|get|reach)|government\s+transport|from\s+.+\s+to)\b/i.test(
        lower
      ) ||
      (resolveDestination(query) !== null && /\b(go|going|reach|visit|get|take)\b/i.test(lower))
    if (isTransport) {
      const fromToMatch = query.match(/(?:from|in|at)\s+(.+?)\s+(?:to|->)\s+(.+)/i)
      if (fromToMatch) {
        const originPart = fromToMatch[1].trim()
        const destPart = fromToMatch[2].trim()
        const destName = resolveDestination(destPart) || resolveDestination(query)
        if (destName) {
          setPendingDestination(null)
          const modePref = /\b(metro|subway)\b/i.test(lower) ? 'subway' : /\b(bus)\b/i.test(lower) ? 'bus' : 'both'
          const routed = await computeOriginToDestRoute(originPart, destName, modePref)
          if (routed) return routed
        }
      }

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
        const nearby = await transportService.getNearbyStops({ lat: coords.lat, lon: coords.lon, radius_km: 2.5, mode: 'bus' }).catch(() => null)
        const originBus = nearby?.data?.[0] || nearby?.stops?.[0]
        if (originBus) {
          const originDistM = originBus.distance_m != null
            ? Math.round(Number(originBus.distance_m))
            : Math.round(Number(originBus.distance_km || 0) * 1000)
          const routeRes = await fetchRoutesWithKeywordFallback(originBus.stop_name, nearestBus.stop_name)
          const formatted = formatRouteResult(
            routeRes,
            `your location (~${originDistM} m to ${originBus.stop_name})`,
            originBus.stop_name,
            nearestBus.stop_name,
            destRes.destination,
            nearestBus.distance_m
          )
          if (formatted) {
            lines.push(formatted.text)
            remember.push(...formatted.remember)
            setLastRouteContext({
              origin: 'your location',
              destination: destRes.destination,
              nearestBus: nearestBus?.stop_name,
              nearestMetro: nearestMetro?.stop_name,
              nearestMetroDistM: nearestMetro?.distance_m,
            })
          }
        }
      }

      if (lines.length === 0) {
        setPendingDestination(destRes.destination)
        if (!coords) {
          return {
            text: `Tell me your starting location (origin) or click "GPS" above to turn on location so I can find the best bus and metro routes to ${destRes.destination}.`,
          }
        }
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
    saveLocalRecentQuery(query, user?.id)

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
        aiService.recordRecentQuery(query, user?.id, localOrTransport.text).catch(() => {})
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
      saveLocalRecentQuery(query, user?.id, reply)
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

  // Handle saved answer opened directly from Dashboard "Recently asked"
  useEffect(() => {
    const state = location.state as { savedQuery?: string; savedAnswer?: string } | null
    if (state?.savedQuery && state?.savedAnswer && autoSentRef.current !== `saved:${state.savedQuery}`) {
      autoSentRef.current = `saved:${state.savedQuery}`
      setMessages((prev) => [
        ...prev,
        { id: `u_saved_${Date.now()}`, role: 'user', text: state.savedQuery! },
        { id: `b_saved_${Date.now()}`, role: 'assistant', text: state.savedAnswer! },
      ])
      navigate('/chat', { replace: true, state: null })
    }
  }, [location.state, navigate])

  // Handle ?q= from Explore modal or Dashboard Recently asked
  useEffect(() => {
    const qParam = searchParams.get('q')
    if (qParam && autoSentRef.current !== qParam && metadataLoaded) {
      autoSentRef.current = qParam
      setSearchParams({}, { replace: true })
      sendQuery(qParam)
    }
  }, [searchParams, metadataLoaded])

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault()
    sendQuery(input)
  }

  return (
    <Card className="p-0! overflow-hidden flex flex-col h-[calc(100dvh-11.5rem)] lg:h-[calc(100dvh-3rem)] min-h-[340px]">
      {/* Chat Header */}
      <div className="bg-teal-700 text-white px-4 sm:px-6 py-4 flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-3">
          <img src={semmozhiAvatar} alt="Semmozhi" className="w-11 h-11 rounded-full bg-white object-cover" />
          <div>
            <div className="font-bold text-base sm:text-lg">Semmozhi</div>
            <div className="text-xs text-teal-100">
              {thinking ? 'Online • thinking...' : coords ? 'Online • GPS active' : 'Online • ready to help'}
            </div>
          </div>
        </div>

        <div className="flex flex-wrap items-center gap-2">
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
              setPendingDestination(null)
              setLastRouteContext(null)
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
      <div className="flex flex-wrap gap-2 px-4 py-2.5 bg-white border-t border-slate-100">
        {STARTERS.map((q) => (
          <button
            key={q}
            onClick={() => sendQuery(q)}
            className="rounded-full border border-slate-200 bg-slate-50 hover:bg-teal-50 hover:border-teal-200 px-3 py-1.5 text-xs font-medium text-teal-800 cursor-pointer"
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

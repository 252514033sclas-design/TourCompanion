import React, { useEffect, useRef, useState } from 'react'
import { Bus, Languages, ShieldAlert, MapPin, PhoneCall } from 'lucide-react'
import { Card } from './ui'
import semmozhiAvatar from '../assets/semmozhi.png'

const CHENNAI_BACKDROPS = [
  {
    name: 'Marina Beach & Lighthouse',
    subtitle: 'Triplicane • Bay of Bengal Coastline',
    gradient: 'from-teal-900 via-cyan-900 to-emerald-950',
    image: 'https://images.unsplash.com/photo-1582510003544-4d00b7f74220?auto=format&fit=crop&w=1000&q=70',
  },
  {
    name: 'Kapaleeshwarar Temple',
    subtitle: 'Mylapore • Dravidian Heritage Gopuram',
    gradient: 'from-emerald-950 via-teal-900 to-slate-900',
    image: 'https://images.unsplash.com/photo-1621427636993-224d3632e10a?auto=format&fit=crop&w=1000&q=70',
  },
  {
    name: 'Fort St. George & Central',
    subtitle: 'George Town • Historic Civic Landmarks',
    gradient: 'from-slate-900 via-teal-950 to-emerald-900',
    image: 'https://images.unsplash.com/photo-1590050752117-238cb0fb12b1?auto=format&fit=crop&w=1000&q=70',
  },
  {
    name: 'Mahabalipuram Shore',
    subtitle: 'ECR Heritage Corridor • Coastal Temples',
    gradient: 'from-cyan-950 via-teal-900 to-slate-950',
    image: 'https://images.unsplash.com/photo-1602216056096-3b40cc0c9944?auto=format&fit=crop&w=1000&q=70',
  },
]

const FEATURES = [
  { icon: Bus, title: 'Bus & Metro routes', desc: 'MTC buses & CMRL Blue, Green, Yellow lines' },
  { icon: Languages, title: 'Tamil / English / Hindi voice', desc: 'Multilingual answers & NameSpeaker TTS' },
  { icon: ShieldAlert, title: 'Emergency 112 safety', desc: 'Instant SOS dialer & Safety Check-in' },
]

export type AuthLang = 'en' | 'ta' | 'hi'

interface AuthShellProps {
  title: string
  subtitle: string
  welcomeText?: string
  lang?: AuthLang
  onLangChange?: (lang: AuthLang) => void
  emergencyPrompt?: string
  emergencyCta?: string
  children: React.ReactNode
}

export default function AuthShell({
  title,
  subtitle,
  welcomeText = 'வணக்கம்! • Welcome to Chennai',
  lang,
  onLangChange,
  emergencyPrompt = 'Emergency?',
  emergencyCta = 'Call 112',
  children,
}: AuthShellProps) {
  const [slideIdx, setSlideIdx] = useState(0)
  const [isPaused, setIsPaused] = useState(false)
  const [prefersReducedMotion, setPrefersReducedMotion] = useState(false)
  const touchStartX = useRef<number | null>(null)

  useEffect(() => {
    const mq = window.matchMedia('(prefers-reduced-motion: reduce)')
    setPrefersReducedMotion(mq.matches)
    const handler = (e: MediaQueryListEvent) => setPrefersReducedMotion(e.matches)
    mq.addEventListener('change', handler)
    return () => mq.removeEventListener('change', handler)
  }, [])

  useEffect(() => {
    if (isPaused || prefersReducedMotion) return
    const timer = window.setInterval(() => {
      setSlideIdx((prev) => (prev + 1) % CHENNAI_BACKDROPS.length)
    }, 4800)
    return () => window.clearInterval(timer)
  }, [isPaused, prefersReducedMotion])

  const handleTouchStart = (e: React.TouchEvent) => {
    touchStartX.current = e.touches[0]?.clientX ?? null
  }

  const handleTouchEnd = (e: React.TouchEvent) => {
    if (touchStartX.current === null) return
    const endX = e.changedTouches[0]?.clientX ?? touchStartX.current
    const delta = endX - touchStartX.current
    touchStartX.current = null
    if (Math.abs(delta) < 40) return
    setSlideIdx((prev) =>
      delta < 0
        ? (prev + 1) % CHENNAI_BACKDROPS.length
        : (prev - 1 + CHENNAI_BACKDROPS.length) % CHENNAI_BACKDROPS.length
    )
  }

  const activeSlide = CHENNAI_BACKDROPS[slideIdx]

  return (
    <div className="relative min-h-screen w-full overflow-x-hidden bg-gradient-to-br from-teal-50 via-white to-emerald-100 flex flex-col justify-between p-4 sm:p-6 lg:px-10 lg:py-6">
      {/* Decorative blurred teal/emerald blobs */}
      <div className="pointer-events-none fixed -top-24 -left-24 h-96 w-96 rounded-full bg-teal-300/30 blur-3xl z-0" />
      <div className="pointer-events-none fixed top-1/3 -right-24 h-80 w-80 rounded-full bg-emerald-300/30 blur-3xl z-0" />
      <div className="pointer-events-none fixed -bottom-24 left-1/3 h-96 w-96 rounded-full bg-cyan-200/35 blur-3xl z-0" />

      {/* Faint Chennai landmark silhouettes along bottom edge */}
      <svg
        aria-hidden="true"
        viewBox="0 0 1440 180"
        preserveAspectRatio="none"
        className="pointer-events-none fixed bottom-0 left-0 w-full h-24 sm:h-32 text-teal-900/10 z-0"
        fill="currentColor"
      >
        <path d="M0,162 Q180,150 360,162 T720,162 T1080,162 T1440,162 L1440,180 L0,180 Z" />
        <path d="M130,162 L138,70 L152,70 L160,162 Z M136,70 L136,56 L154,56 L154,70 Z M141,56 L145,42 L149,56 Z" />
        <path d="M460,162 L474,110 L482,110 L488,82 L496,82 L502,54 L518,54 L524,82 L532,82 L538,110 L546,110 L560,162 Z M505,54 L510,38 L515,54 Z" />
        <path d="M840,162 L840,115 L865,115 L865,98 Q878,86 890,98 L890,115 L930,115 L930,68 L942,50 L954,68 L954,115 L994,115 L994,98 Q1006,86 1018,98 L1018,115 L1045,115 L1045,162 Z" />
        <path d="M1260,162 L1264,112 L1268,162 Z M1264,114 Q1244,104 1236,116 Q1250,112 1264,114 Z M1264,114 Q1284,102 1294,114 Q1278,110 1264,114 Z" />
      </svg>

      {/* Top bar: Language switcher on top right */}
      <header className="relative z-10 w-full max-w-5xl mx-auto flex justify-end mb-3 lg:mb-2">
        {onLangChange && lang && (
          <nav aria-label="Language selector" className="inline-flex items-center gap-1 rounded-full bg-white/90 backdrop-blur-sm border border-teal-200/80 p-1 shadow-sm">
            {(
              [
                { code: 'en', label: 'English' },
                { code: 'ta', label: 'தமிழ்' },
                { code: 'hi', label: 'हिन्दी' },
              ] as const
            ).map((item) => {
              const active = lang === item.code
              return (
                <button
                  key={item.code}
                  type="button"
                  onClick={() => onLangChange(item.code)}
                  aria-pressed={active}
                  className={`px-3 py-1 rounded-full text-xs font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 ${
                    active
                      ? 'bg-teal-700 text-white shadow-xs'
                      : 'text-slate-700 hover:bg-teal-50'
                  }`}
                >
                  {item.label}
                </button>
              )
            })}
          </nav>
        )}
      </header>

      {/* Main Split-Screen Area */}
      <main className="relative z-10 w-full max-w-5xl mx-auto my-auto grid grid-cols-1 md:grid-cols-12 gap-6 items-stretch">
        {/* Compact Header below 768px */}
        <div className="md:hidden flex items-center justify-center gap-3 rounded-2xl bg-white/85 backdrop-blur-sm border border-teal-100 px-4 py-3 shadow-sm">
          <img
            src={semmozhiAvatar}
            alt="Semmozhi"
            className="w-11 h-11 rounded-full border border-teal-200 bg-teal-50 object-cover shrink-0"
          />
          <div className="min-w-0">
            <div className="text-base font-bold text-slate-900 truncate">TourCompanion • Semmozhi</div>
            <div className="text-xs text-teal-800 font-medium">Your Chennai travel buddy</div>
          </div>
        </div>

        {/* Left Branded Landmark Panel (>= 768px) */}
        <section
          aria-label="Chennai featured landmarks"
          onMouseEnter={() => setIsPaused(true)}
          onMouseLeave={() => setIsPaused(false)}
          onFocus={() => setIsPaused(true)}
          onBlur={() => setIsPaused(false)}
          onTouchStart={handleTouchStart}
          onTouchEnd={handleTouchEnd}
          className="hidden md:flex md:col-span-6 relative rounded-2xl overflow-hidden shadow-xl border border-teal-900/15 flex-col justify-between p-7 lg:p-8 text-white min-h-[500px]"
        >
          {/* Full-bleed crossfading landmark photos with 55-65% dark teal overlay */}
          {CHENNAI_BACKDROPS.map((slide, idx) => (
            <div
              key={slide.name}
              aria-hidden={idx !== slideIdx}
              className={`absolute inset-0 bg-gradient-to-br ${slide.gradient} ${
                prefersReducedMotion ? '' : 'transition-opacity duration-1000'
              } ${idx === slideIdx ? 'opacity-100' : 'opacity-0'}`}
            >
              <img
                src={slide.image}
                alt={slide.name}
                loading="lazy"
                onError={(e) => {
                  e.currentTarget.style.display = 'none'
                }}
                className="w-full h-full object-cover opacity-70"
              />
              <div className="absolute inset-0 bg-gradient-to-t from-teal-950/80 via-teal-900/60 to-teal-950/55" />
            </div>
          ))}

          {/* Top brand header */}
          <div className="relative z-10 flex items-center gap-3.5">
            <img
              src={semmozhiAvatar}
              alt="Semmozhi"
              className="w-14 h-14 rounded-full border-2 border-teal-200/90 bg-teal-50 object-cover shadow-md"
            />
            <div>
              <div className="text-xl font-bold tracking-tight text-white">TourCompanion • Semmozhi</div>
              <div className="text-sm text-white/90">Your Chennai travel buddy</div>
            </div>
          </div>

          {/* Center feature highlights */}
          <div className="relative z-10 space-y-4 my-auto py-5">
            <div className="inline-flex items-center gap-1.5 rounded-full bg-black/25 backdrop-blur-sm px-3 py-1 text-xs font-semibold text-white border border-white/25">
              <MapPin className="w-3.5 h-3.5" />
              Verified &amp; Collected Chennai Destinations
            </div>
            <h2 className="text-xl lg:text-2xl font-bold leading-snug text-white drop-shadow-xs">
              Explore Namma Chennai with verified local transit &amp; instant voice guidance.
            </h2>
            <div className="space-y-2.5 pt-1">
              {FEATURES.map((f) => {
                const Icon = f.icon
                return (
                  <div
                    key={f.title}
                    className="flex items-start gap-3 rounded-2xl bg-slate-950/35 backdrop-blur-sm px-4 py-3 border border-white/20"
                  >
                    <div className="p-2 rounded-xl bg-teal-400/25 text-white shrink-0">
                      <Icon className="w-4 h-4" />
                    </div>
                    <div>
                      <div className="text-sm font-semibold text-white">{f.title}</div>
                      <div className="text-xs text-white/90">{f.desc}</div>
                    </div>
                  </div>
                )
              })}
            </div>
          </div>

          {/* Bottom rotating destination indicator & accessible dots */}
          <div className="relative z-10 flex items-center justify-between gap-3 border-t border-white/25 pt-4">
            <div>
              <div className="text-xs uppercase tracking-wider text-white/90 font-semibold">
                Featured landmark
              </div>
              <div className="text-sm font-bold text-white">{activeSlide.name}</div>
              <div className="text-xs text-white/90">{activeSlide.subtitle}</div>
            </div>
            <div className="flex items-center gap-2" role="tablist" aria-label="Landmark slides">
              {CHENNAI_BACKDROPS.map((slide, idx) => {
                const active = idx === slideIdx
                return (
                  <button
                    key={slide.name}
                    type="button"
                    role="tab"
                    aria-selected={active}
                    aria-label={`Show ${slide.name}`}
                    onClick={() => setSlideIdx(idx)}
                    className={`h-3 rounded-full transition-all focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white ${
                      active ? 'w-7 bg-white' : 'w-3 bg-white/55 hover:bg-white/85'
                    }`}
                  />
                )
              })}
            </div>
          </div>
        </section>

        {/* Right Auth Card Column */}
        <section className="md:col-span-6 flex flex-col justify-center items-center">
          <div className="mb-3 inline-flex items-center gap-2 rounded-full bg-white/90 backdrop-blur-sm border border-teal-200/80 px-4 py-1.5 shadow-sm">
            <span className="text-sm font-semibold text-teal-800">{welcomeText}</span>
          </div>

          <Card className="w-full max-w-md p-6 sm:p-8 space-y-5 bg-white/95 backdrop-blur-md shadow-xl border border-teal-100 rounded-2xl">
            <div className="text-center space-y-1.5">
              <img
                src={semmozhiAvatar}
                alt="Semmozhi"
                className="hidden md:block w-16 h-16 rounded-full mx-auto border-2 border-teal-200 bg-teal-50 object-cover shadow-sm"
              />
              <h1 className="text-2xl font-bold text-slate-900">{title}</h1>
              <p className="text-sm text-slate-600">{subtitle}</p>
            </div>

            {children}
          </Card>
        </section>
      </main>

      {/* Bottom Emergency 112 Safety Link */}
      <footer className="relative z-10 w-full max-w-5xl mx-auto flex justify-center mt-4 lg:mt-3">
        <a
          href="tel:112"
          className="inline-flex items-center gap-2 rounded-full bg-amber-50/95 hover:bg-red-50 border border-red-200 px-4 py-1.5 text-xs font-semibold text-red-800 shadow-xs transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red-500"
        >
          <PhoneCall className="w-3.5 h-3.5 text-red-600" />
          <span>{emergencyPrompt}</span>
          <span className="underline">{emergencyCta}</span>
        </a>
      </footer>
    </div>
  )
}

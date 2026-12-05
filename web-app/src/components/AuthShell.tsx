import React, { useEffect, useState } from 'react'
import { Bus, Languages, ShieldAlert, MapPin } from 'lucide-react'
import { Card } from './ui'
import semmozhiAvatar from '../assets/semmozhi.png'

const CHENNAI_BACKDROPS = [
  {
    name: 'Marina Beach & Lighthouse',
    subtitle: 'Triplicane • Bay of Bengal Coastline',
    gradient: 'from-teal-900 via-cyan-900 to-emerald-950',
    image: 'https://images.unsplash.com/photo-1582510003544-4d00b7f74220?auto=format&fit=crop&w=900&q=60',
  },
  {
    name: 'Kapaleeshwarar Temple',
    subtitle: 'Mylapore • Dravidian Heritage Gopuram',
    gradient: 'from-emerald-950 via-teal-900 to-slate-900',
    image: 'https://images.unsplash.com/photo-1621427636993-224d3632e10a?auto=format&fit=crop&w=900&q=60',
  },
  {
    name: 'Fort St. George & Central',
    subtitle: 'George Town • Historic Civic Landmarks',
    gradient: 'from-slate-900 via-teal-950 to-emerald-900',
    image: 'https://images.unsplash.com/photo-1590050752117-238cb0fb12b1?auto=format&fit=crop&w=900&q=60',
  },
  {
    name: 'Mahabalipuram Shore',
    subtitle: 'ECR Heritage Corridor • Coastal Temples',
    gradient: 'from-cyan-950 via-teal-900 to-slate-950',
    image: 'https://images.unsplash.com/photo-1602216056096-3b40cc0c9944?auto=format&fit=crop&w=900&q=60',
  },
]

const FEATURES = [
  { icon: Bus, title: 'Bus & Metro routes', desc: 'MTC buses & CMRL Blue, Green, Yellow lines' },
  { icon: Languages, title: 'Tamil / English / Hindi voice', desc: 'Multilingual answers & NameSpeaker TTS' },
  { icon: ShieldAlert, title: 'Emergency 112 safety', desc: 'Instant SOS dialer & Safety Check-in' },
]

interface AuthShellProps {
  title: string
  subtitle: string
  children: React.ReactNode
}

export default function AuthShell({ title, subtitle, children }: AuthShellProps) {
  const [slideIdx, setSlideIdx] = useState(0)

  useEffect(() => {
    const timer = window.setInterval(() => {
      setSlideIdx((prev) => (prev + 1) % CHENNAI_BACKDROPS.length)
    }, 4500)
    return () => window.clearInterval(timer)
  }, [])

  const activeSlide = CHENNAI_BACKDROPS[slideIdx]

  return (
    <div className="relative min-h-screen overflow-hidden bg-gradient-to-br from-teal-50 via-white to-emerald-100 flex items-center justify-center p-4 sm:p-6 lg:p-10">
      {/* Decorative blurred teal/emerald blobs */}
      <div className="pointer-events-none absolute -top-24 -left-24 h-96 w-96 rounded-full bg-teal-300/30 blur-3xl" />
      <div className="pointer-events-none absolute top-1/3 -right-24 h-80 w-80 rounded-full bg-emerald-300/30 blur-3xl" />
      <div className="pointer-events-none absolute -bottom-24 left-1/3 h-96 w-96 rounded-full bg-cyan-200/35 blur-3xl" />

      {/* Faint Chennai landmark silhouettes along bottom edge (Marina Lighthouse, Kapaleeshwarar Gopuram, Chennai Central) */}
      <svg
        aria-hidden="true"
        viewBox="0 0 1440 180"
        preserveAspectRatio="none"
        className="pointer-events-none fixed bottom-0 left-0 w-full h-28 sm:h-36 text-teal-900/10"
        fill="currentColor"
      >
        {/* Ground & Marina waves */}
        <path d="M0,162 Q180,150 360,162 T720,162 T1080,162 T1440,162 L1440,180 L0,180 Z" />
        {/* Marina Lighthouse */}
        <path d="M130,162 L138,70 L152,70 L160,162 Z M136,70 L136,56 L154,56 L154,70 Z M141,56 L145,42 L149,56 Z" />
        {/* Kapaleeshwarar Temple Gopuram */}
        <path d="M460,162 L474,110 L482,110 L488,82 L496,82 L502,54 L518,54 L524,82 L532,82 L538,110 L546,110 L560,162 Z M505,54 L510,38 L515,54 Z" />
        {/* MGR Chennai Central Clock Tower & Domes */}
        <path d="M840,162 L840,115 L865,115 L865,98 Q878,86 890,98 L890,115 L930,115 L930,68 L942,50 L954,68 L954,115 L994,115 L994,98 Q1006,86 1018,98 L1018,115 L1045,115 L1045,162 Z" />
        {/* Palm silhouettes */}
        <path d="M1260,162 L1264,112 L1268,162 Z M1264,114 Q1244,104 1236,116 Q1250,112 1264,114 Z M1264,114 Q1284,102 1294,114 Q1278,110 1264,114 Z" />
      </svg>

      {/* Split-screen container */}
      <div className="relative z-10 w-full max-w-5xl grid grid-cols-1 lg:grid-cols-12 gap-6 items-stretch">
        {/* Left Branded Panel with Rotating Chennai Showcase */}
        <div className="hidden lg:flex lg:col-span-6 relative rounded-3xl overflow-hidden shadow-xl border border-teal-900/10 flex-col justify-between p-8 text-white min-h-[540px]">
          {/* Rotating destination photo layers with slow fade */}
          {CHENNAI_BACKDROPS.map((slide, idx) => (
            <div
              key={slide.name}
              className={`absolute inset-0 transition-opacity duration-1000 bg-gradient-to-br ${slide.gradient} ${
                idx === slideIdx ? 'opacity-100' : 'opacity-0'
              }`}
            >
              <img
                src={slide.image}
                alt={slide.name}
                loading="lazy"
                onError={(e) => {
                  e.currentTarget.style.display = 'none'
                }}
                className="w-full h-full object-cover opacity-35 mix-blend-luminosity"
              />
              <div className="absolute inset-0 bg-gradient-to-t from-teal-950/90 via-teal-900/75 to-teal-950/60" />
            </div>
          ))}

          {/* Top brand header */}
          <div className="relative z-10 flex items-center gap-3.5">
            <img
              src={semmozhiAvatar}
              alt="Semmozhi"
              className="w-14 h-14 rounded-full border-2 border-teal-200/80 bg-teal-50 object-cover shadow-md"
            />
            <div>
              <div className="text-xl font-bold tracking-tight">TourCompanion • Semmozhi</div>
              <div className="text-sm text-teal-100/90">Your Chennai travel buddy</div>
            </div>
          </div>

          {/* Center feature highlights */}
          <div className="relative z-10 space-y-4 my-auto py-6">
            <div className="inline-flex items-center gap-1.5 rounded-full bg-white/15 backdrop-blur-sm px-3 py-1 text-xs font-medium text-teal-50 border border-white/15">
              <MapPin className="w-3.5 h-3.5" />
              56 Verified Chennai Destinations
            </div>
            <h2 className="text-2xl font-bold leading-snug">
              Explore Namma Chennai with verified local transit &amp; instant voice guidance.
            </h2>
            <div className="space-y-3 pt-2">
              {FEATURES.map((f) => {
                const Icon = f.icon
                return (
                  <div key={f.title} className="flex items-start gap-3 rounded-2xl bg-white/10 backdrop-blur-sm px-4 py-3 border border-white/10">
                    <div className="p-2 rounded-xl bg-teal-400/20 text-teal-100 shrink-0">
                      <Icon className="w-4 h-4" />
                    </div>
                    <div>
                      <div className="text-sm font-semibold text-white">{f.title}</div>
                      <div className="text-xs text-teal-100/80">{f.desc}</div>
                    </div>
                  </div>
                )
              })}
            </div>
          </div>

          {/* Bottom rotating destination indicator */}
          <div className="relative z-10 flex items-center justify-between border-t border-white/15 pt-4">
            <div>
              <div className="text-xs uppercase tracking-wider text-teal-200/80 font-semibold">Featured Landmark</div>
              <div className="text-sm font-semibold">{activeSlide.name}</div>
              <div className="text-xs text-teal-100/75">{activeSlide.subtitle}</div>
            </div>
            <div className="flex gap-1.5">
              {CHENNAI_BACKDROPS.map((slide, idx) => (
                <button
                  key={slide.name}
                  type="button"
                  aria-label={`Show ${slide.name}`}
                  onClick={() => setSlideIdx(idx)}
                  className={`h-2 rounded-full transition-all ${
                    idx === slideIdx ? 'w-6 bg-white' : 'w-2 bg-white/40 hover:bg-white/65'
                  }`}
                />
              ))}
            </div>
          </div>
        </div>

        {/* Right Auth Card Column */}
        <div className="lg:col-span-6 flex flex-col justify-center items-center">
          {/* Multilingual Tamil welcome line */}
          <div className="mb-3 inline-flex items-center gap-2 rounded-full bg-white/85 backdrop-blur-sm border border-teal-200/80 px-4 py-1.5 shadow-sm">
            <span className="text-sm font-semibold text-teal-800">வணக்கம்!</span>
            <span className="text-xs text-slate-400">•</span>
            <span className="text-sm font-medium text-slate-700">Welcome to Chennai</span>
          </div>

          <Card className="w-full max-w-md p-7 sm:p-8 space-y-6 bg-white/95 backdrop-blur-md shadow-xl border-teal-100">
            <div className="text-center space-y-2">
              <img
                src={semmozhiAvatar}
                alt="Semmozhi"
                className="w-16 h-16 rounded-full mx-auto border-2 border-teal-200 bg-teal-50 object-cover shadow-sm"
              />
              <h1 className="text-2xl font-bold text-slate-900">{title}</h1>
              <p className="text-sm text-slate-600">{subtitle}</p>
            </div>

            {children}
          </Card>

          {/* Compact mobile-only feature pills */}
          <div className="lg:hidden mt-4 flex flex-wrap justify-center gap-2 text-xs text-teal-800">
            <span className="rounded-full bg-white/80 border border-teal-200 px-3 py-1">Bus &amp; Metro routes</span>
            <span className="rounded-full bg-white/80 border border-teal-200 px-3 py-1">TA / EN / HI voice</span>
            <span className="rounded-full bg-white/80 border border-teal-200 px-3 py-1">Emergency 112</span>
          </div>
        </div>
      </div>
    </div>
  )
}

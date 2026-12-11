import { PhoneCall } from 'lucide-react'
import { Link } from 'react-router-dom'
import { Card } from '../components/ui'
import { SafetyWarningsCard } from '../components/WeatherWidget'

const HELPLINES = [
  { number: '112', label: 'National Emergency (Police / Fire / Ambulance)' },
  { number: '100', label: 'Chennai City Police' },
  { number: '108', label: 'Medical Emergency / Ambulance' },
  { number: '101', label: 'Fire & Rescue' },
  { number: '1091', label: 'Women Helpline' },
  { number: '1363', label: 'Incredible India Tourist Helpline' },
]

export default function SafetyPage() {
  return (
    <div className="space-y-6">
      <div className="rounded-2xl bg-red-600 text-white p-6 flex flex-wrap items-center justify-between gap-4">
        <div>
          <span className="inline-block px-2.5 py-0.5 rounded-full bg-white/20 text-xs font-bold">SOS</span>
          <h1 className="text-2xl font-bold mt-1">Safety &amp; Emergency Support</h1>
          <p className="text-red-100 text-sm">Verified Chennai helplines and immediate India Emergency 112 access.</p>
        </div>
        <Link
          to="/emergency"
          className="inline-flex items-center gap-2 rounded-xl bg-white text-red-700 font-bold px-4 py-2.5 text-sm hover:bg-red-50"
        >
          <PhoneCall className="w-4 h-4" /> Open Emergency 112
        </Link>
      </div>

      <SafetyWarningsCard />

      <Card className="space-y-3">
        <h2 className="font-bold text-slate-900">Verified Chennai Helplines</h2>
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
          {HELPLINES.map((h) => (
            <a
              key={h.number}
              href={`tel:${h.number}`}
              className="rounded-xl border border-slate-200 p-3.5 hover:bg-slate-50 flex items-center justify-between gap-3"
            >
              <div>
                <div className="font-bold text-teal-800 text-base">{h.number}</div>
                <div className="text-xs text-slate-600">{h.label}</div>
              </div>
              <PhoneCall className="w-4 h-4 text-teal-700 shrink-0" />
            </a>
          ))}
        </div>
      </Card>
    </div>
  )
}

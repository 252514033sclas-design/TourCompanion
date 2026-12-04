import React, { useEffect, useState } from 'react'
import { AlertTriangle, PhoneCall, ShieldCheck, UserCheck } from 'lucide-react'
import { Link } from 'react-router-dom'
import { Badge, Button, Card, Input } from '../components/ui'
import { extractApiError } from '../services/apiClient'
import { safetyService } from '../services/safetyService'
import { useAuth } from '../store/AuthContext'
import { useToast } from '../store/ToastContext'
import type { SafetyStatus } from '../types/api'

const HELPLINES = [
  { number: '112', label: 'National Emergency (Police / Fire / Ambulance)' },
  { number: '100', label: 'Chennai City Police' },
  { number: '108', label: 'Medical Emergency / Ambulance' },
  { number: '101', label: 'Fire & Rescue' },
  { number: '1091', label: 'Women Helpline' },
  { number: '1363', label: 'Incredible India Tourist Helpline' },
]

const CONTACT_KEY = 'tc_emergency_contact'

export default function SafetyPage() {
  const { user } = useAuth()
  const { showToast } = useToast()
  const [latest, setLatest] = useState<SafetyStatus | null>(null)
  const [saving, setSaving] = useState(false)
  const [contactName, setContactName] = useState('')
  const [contactPhone, setContactPhone] = useState('')

  useEffect(() => {
    try {
      const saved = localStorage.getItem(CONTACT_KEY)
      if (saved) {
        const parsed = JSON.parse(saved) as { name?: string; phone?: string }
        setContactName(parsed.name || '')
        setContactPhone(parsed.phone || '')
      }
    } catch {
      // ignore
    }
  }, [])

  useEffect(() => {
    if (!user?.id) return
    safetyService
      .getLatestStatus(user.id)
      .then((res) => {
        if (res.checkin) setLatest(res.checkin)
      })
      .catch(() => {})
  }, [user?.id])

  const submitCheckIn = async (status: 'safe' | 'need_help') => {
    if (!user?.id) return
    setSaving(true)
    try {
      await safetyService.checkIn(user.id, status)
      const updated = await safetyService.getLatestStatus(user.id)
      if (updated.checkin) setLatest(updated.checkin)
      showToast(
        status === 'safe' ? 'Safety check-in recorded as Safe.' : 'Help status recorded. Call 112 if in immediate danger.',
        status === 'safe' ? 'success' : 'error'
      )
    } catch (err) {
      showToast(extractApiError(err, 'Unable to update safety status.'), 'error')
    } finally {
      setSaving(false)
    }
  }

  const saveContact = (e: React.FormEvent) => {
    e.preventDefault()
    localStorage.setItem(CONTACT_KEY, JSON.stringify({ name: contactName.trim(), phone: contactPhone.trim() }))
    showToast('Trusted emergency contact saved locally.', 'success')
  }

  return (
    <div className="space-y-6">
      <div className="rounded-2xl bg-red-600 text-white p-6 flex flex-wrap items-center justify-between gap-4">
        <div>
          <span className="inline-block px-2.5 py-0.5 rounded-full bg-white/20 text-xs font-bold">SOS</span>
          <h1 className="text-2xl font-bold mt-1">Safety &amp; Emergency Support</h1>
          <p className="text-red-100 text-sm">Record your safety check-in or dial India Emergency 112 immediately.</p>
        </div>
        <Link
          to="/emergency"
          className="inline-flex items-center gap-2 rounded-xl bg-white text-red-700 font-bold px-4 py-2.5 text-sm hover:bg-red-50"
        >
          <PhoneCall className="w-4 h-4" /> Open Emergency 112
        </Link>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <Card className="space-y-4">
          <div className="flex items-center justify-between">
            <h2 className="font-bold text-slate-900">Safety Check-In (MySQL Synced)</h2>
            {latest && (
              <Badge tone={latest.status === 'safe' ? 'teal' : 'red'}>
                {latest.status === 'safe' ? 'Safe' : 'Need Help'}
              </Badge>
            )}
          </div>
          <p className="text-xs text-slate-500">
            {latest?.checked_at
              ? `Last recorded check-in: ${latest.checked_at}`
              : 'No safety check-in recorded yet for your account.'}
          </p>
          <div className="flex flex-wrap gap-3">
            <Button
              loading={saving}
              icon={<ShieldCheck className="w-4 h-4" />}
              onClick={() => submitCheckIn('safe')}
            >
              I am Safe
            </Button>
            <Button
              variant="danger"
              loading={saving}
              icon={<AlertTriangle className="w-4 h-4" />}
              onClick={() => submitCheckIn('need_help')}
            >
              Need Help
            </Button>
          </div>
        </Card>

        <Card className="space-y-4">
          <div className="flex items-center gap-2">
            <UserCheck className="w-5 h-5 text-teal-700" />
            <h2 className="font-bold text-slate-900">My Emergency Contact</h2>
          </div>
          <form onSubmit={saveContact} className="space-y-3">
            <Input
              label="Contact Name"
              placeholder="e.g. Family / Friend"
              value={contactName}
              onChange={(e) => setContactName(e.target.value)}
            />
            <Input
              label="Phone Number"
              placeholder="+91 98XXXXXXXX"
              value={contactPhone}
              onChange={(e) => setContactPhone(e.target.value)}
            />
            <Button type="submit" variant="secondary">
              Save Contact
            </Button>
          </form>
        </Card>
      </div>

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

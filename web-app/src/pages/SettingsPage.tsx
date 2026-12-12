import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Globe, Volume2, Sparkles, User, Trash2, Info } from 'lucide-react'
import { Button, Card } from '../components/ui'
import { useAuth } from '../store/AuthContext'
import { useToast } from '../store/ToastContext'

const LANGUAGES = [
  { code: 'en', label: 'English' },
  { code: 'ta', label: 'தமிழ் (Tamil)' },
  { code: 'hi', label: 'हिन्दी (Hindi)' },
]

export default function SettingsPage() {
  const navigate = useNavigate()
  const { user } = useAuth()
  const { showToast } = useToast()

  const [language, setLanguage] = useState(
    () => localStorage.getItem('tc_language') || 'en'
  )
  const [spokenReplies, setSpokenReplies] = useState(
    () => localStorage.getItem('tc_spoken_replies') !== 'false'
  )
  const [speechRate, setSpeechRate] = useState(
    () => localStorage.getItem('tc_speech_rate') || '1.0'
  )
  const [streamingReplies, setStreamingReplies] = useState(
    () => localStorage.getItem('tc_streaming_replies') !== 'false'
  )

  const handleLanguageChange = (code: string) => {
    setLanguage(code)
    localStorage.setItem('tc_language', code)
    showToast('Language preference saved.')
  }

  const handleSpokenToggle = () => {
    const next = !spokenReplies
    setSpokenReplies(next)
    localStorage.setItem('tc_spoken_replies', String(next))
    showToast(next ? 'Spoken replies enabled.' : 'Spoken replies muted.')
  }

  const handleRateChange = (rate: string) => {
    setSpeechRate(rate)
    localStorage.setItem('tc_speech_rate', rate)
    showToast(`Speech speed set to ${rate}x.`)
  }

  const handleStreamingToggle = () => {
    const next = !streamingReplies
    setStreamingReplies(next)
    localStorage.setItem('tc_streaming_replies', String(next))
    showToast(next ? 'Streaming replies enabled.' : 'Streaming replies disabled.')
  }

  const handleClearPreferences = () => {
    localStorage.removeItem('tc_language')
    localStorage.removeItem('tc_spoken_replies')
    localStorage.removeItem('tc_speech_rate')
    localStorage.removeItem('tc_streaming_replies')
    setLanguage('en')
    setSpokenReplies(true)
    setSpeechRate('1.0')
    setStreamingReplies(true)
    showToast('Settings reset to defaults.')
  }

  return (
    <div className="space-y-6 max-w-3xl">
      <div>
        <h1 className="text-2xl font-bold text-slate-900">Settings</h1>
        <p className="text-sm text-slate-600">
          Customize language, Semmozhi voice output, and app preferences.
        </p>
      </div>

      {/* Language Preference */}
      <Card className="p-5 space-y-3">
        <div className="flex items-center gap-2.5">
          <Globe className="w-5 h-5 text-teal-700" />
          <h2 className="text-base font-semibold text-slate-900">Preferred Language</h2>
        </div>
        <p className="text-xs text-slate-500">
          Applies to Semmozhi replies, Useful Phrases, and voice output.
        </p>
        <div className="flex flex-wrap gap-2 pt-1">
          {LANGUAGES.map((lang) => (
            <button
              key={lang.code}
              onClick={() => handleLanguageChange(lang.code)}
              className={`px-4 py-2 rounded-xl text-sm font-medium border transition ${
                language === lang.code
                  ? 'bg-teal-700 text-white border-teal-700'
                  : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'
              }`}
            >
              {lang.label}
            </button>
          ))}
        </div>
      </Card>

      {/* Voice & Spoken Replies */}
      <Card className="p-5 space-y-4">
        <div className="flex items-center justify-between gap-4">
          <div className="flex items-start gap-2.5">
            <Volume2 className="w-5 h-5 text-teal-700 mt-0.5" />
            <div>
              <h2 className="text-base font-semibold text-slate-900">Spoken Voice Replies</h2>
              <p className="text-xs text-slate-500">
                Automatically speak Semmozhi answers using Web Speech / NameSpeaker.
              </p>
            </div>
          </div>
          <button
            onClick={handleSpokenToggle}
            className={`px-3.5 py-1.5 rounded-full text-xs font-semibold transition ${
              spokenReplies
                ? 'bg-teal-700 text-white'
                : 'bg-slate-200 text-slate-700'
            }`}
          >
            {spokenReplies ? 'ON' : 'OFF'}
          </button>
        </div>

        <div className="border-t border-slate-100 pt-3 flex flex-wrap items-center justify-between gap-3">
          <span className="text-sm text-slate-700 font-medium">Speech Speed</span>
          <div className="flex gap-2">
            {['0.85', '1.0', '1.2'].map((r) => (
              <button
                key={r}
                onClick={() => handleRateChange(r)}
                className={`px-3 py-1.5 rounded-lg text-xs font-medium border ${
                  speechRate === r
                    ? 'bg-teal-50 text-teal-800 border-teal-600'
                    : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'
                }`}
              >
                {r}x
              </button>
            ))}
          </div>
        </div>
      </Card>

      {/* Chat Experience */}
      <Card className="p-5 flex items-center justify-between gap-4">
        <div className="flex items-start gap-2.5">
          <Sparkles className="w-5 h-5 text-teal-700 mt-0.5" />
          <div>
            <h2 className="text-base font-semibold text-slate-900">Streaming Reply Effect</h2>
            <p className="text-xs text-slate-500">
              Reveal Semmozhi responses smoothly word-by-word like live typing.
            </p>
          </div>
        </div>
        <button
          onClick={handleStreamingToggle}
          className={`px-3.5 py-1.5 rounded-full text-xs font-semibold transition ${
            streamingReplies
              ? 'bg-teal-700 text-white'
              : 'bg-slate-200 text-slate-700'
          }`}
        >
          {streamingReplies ? 'ON' : 'OFF'}
        </button>
      </Card>

      {/* Account & Reset */}
      <Card className="p-5 space-y-3">
        <div className="flex items-center justify-between gap-3">
          <div className="flex items-center gap-2.5">
            <User className="w-5 h-5 text-teal-700" />
            <div>
              <h2 className="text-base font-semibold text-slate-900">Account & Profile</h2>
              <p className="text-xs text-slate-500">
                Signed in as {user?.name || 'Traveller'} ({user?.email || 'Local Session'})
              </p>
            </div>
          </div>
          <Button variant="secondary" onClick={() => navigate('/profile')}>
            Open Profile
          </Button>
        </div>

        <div className="border-t border-slate-100 pt-3 flex items-center justify-between gap-3">
          <div className="flex items-center gap-2.5">
            <Trash2 className="w-4 h-4 text-slate-500" />
            <span className="text-sm text-slate-700">Reset settings to defaults</span>
          </div>
          <Button variant="ghost" onClick={handleClearPreferences}>
            Reset
          </Button>
        </div>
      </Card>

      {/* About */}
      <Card className="p-5 flex items-start gap-2.5 bg-slate-50/70">
        <Info className="w-5 h-5 text-teal-700 mt-0.5 shrink-0" />
        <div className="text-xs text-slate-600 space-y-1">
          <p className="font-semibold text-slate-800">TourCompanion (Semmozhi) • Web Edition</p>
          <p>Connected to live MySQL `tour_companion` database (155 Chennai destinations — 56 verified, 99 collected — MTC/CMRL transit &amp; 112 safety guidance).</p>
        </div>
      </Card>
    </div>
  )
}

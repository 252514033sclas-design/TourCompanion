import { useEffect, useMemo, useState } from 'react'
import { Play, RotateCcw } from 'lucide-react'
import { Badge, Button, Card, Input } from '../components/ui'
import { useToast } from '../store/ToastContext'

interface VoicePrefsState {
  lang: 'en' | 'ta' | 'hi'
  pitch: number
  rate: number
  useTamilForName: boolean
  respelling: string
  voiceUriByLang: Record<string, string>
}

const DEFAULT_PREFS: VoicePrefsState = {
  lang: 'en',
  pitch: 1.0,
  rate: 0.95,
  useTamilForName: true,
  respelling: 'Sem-moh-zhee',
  voiceUriByLang: {},
}

const STORAGE_KEY = 'tc_voice_prefs'

export default function VoiceLabPage() {
  const { showToast } = useToast()
  const [prefs, setPrefs] = useState<VoicePrefsState>(() => {
    try {
      const saved = localStorage.getItem(STORAGE_KEY)
      return saved ? { ...DEFAULT_PREFS, ...(JSON.parse(saved) as Partial<VoicePrefsState>) } : DEFAULT_PREFS
    } catch {
      return DEFAULT_PREFS
    }
  })
  const [voices, setVoices] = useState<SpeechSynthesisVoice[]>([])

  useEffect(() => {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(prefs))
  }, [prefs])

  useEffect(() => {
    if (!('speechSynthesis' in window)) return
    const loadVoices = () => setVoices(window.speechSynthesis.getVoices())
    loadVoices()
    window.speechSynthesis.addEventListener('voiceschanged', loadVoices)
    return () => window.speechSynthesis.removeEventListener('voiceschanged', loadVoices)
  }, [])

  const langPrefix = prefs.lang
  const filteredVoices = useMemo(
    () => voices.filter((v) => v.lang.toLowerCase().startsWith(langPrefix)),
    [voices, langPrefix]
  )
  const hasTamilVoice = useMemo(
    () => voices.some((v) => v.lang.toLowerCase().startsWith('ta')),
    [voices]
  )

  const nameSourceLabel =
    prefs.useTamilForName && hasTamilVoice ? 'Tamil voice (ta-IN)' : 'Fallback respelling'

  const speakSample = (text: string) => {
    if (!('speechSynthesis' in window)) {
      showToast('Browser speech synthesis is unavailable.', 'error')
      return
    }
    window.speechSynthesis.cancel()
    const spoken =
      prefs.useTamilForName && hasTamilVoice
        ? text
        : text.replace(/Semmozhi/gi, prefs.respelling || 'Sem-moh-zhee')

    const utter = new SpeechSynthesisUtterance(spoken)
    utter.lang = prefs.lang === 'ta' ? 'ta-IN' : prefs.lang === 'hi' ? 'hi-IN' : 'en-IN'
    utter.pitch = prefs.pitch
    utter.rate = prefs.rate
    const savedUri = prefs.voiceUriByLang[prefs.lang]
    const match = voices.find((v) => v.voiceURI === savedUri)
    if (match) utter.voice = match
    window.speechSynthesis.speak(utter)
  }

  return (
    <div className="space-y-6 max-w-3xl">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-slate-900">Voice &amp; Pronunciation Lab</h1>
          <p className="text-sm text-slate-600">Configure Semmozhi&apos;s browser TTS voice, pitch, speed &amp; name pronunciation</p>
        </div>
        <Button
          variant="secondary"
          icon={<RotateCcw className="w-4 h-4" />}
          onClick={() => setPrefs(DEFAULT_PREFS)}
        >
          Reset Defaults
        </Button>
      </div>

      <Card className="space-y-5">
        <div className="inline-flex rounded-xl bg-slate-100 p-1 gap-1">
          {([
            { id: 'en', label: 'English' },
            { id: 'ta', label: 'தமிழ் (Tamil)' },
            { id: 'hi', label: 'हिन्दी (Hindi)' },
          ] as const).map((tab) => (
            <button
              key={tab.id}
              onClick={() => setPrefs((p) => ({ ...p, lang: tab.id }))}
              className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold cursor-pointer ${
                prefs.lang === tab.id ? 'bg-teal-700 text-white' : 'text-slate-700 hover:bg-white'
              }`}
            >
              {tab.label}
            </button>
          ))}
        </div>

        <div className="space-y-1.5">
          <label className="block text-sm font-medium text-slate-700">Available Browser Voices</label>
          <select
            value={prefs.voiceUriByLang[prefs.lang] || ''}
            onChange={(e) =>
              setPrefs((p) => ({
                ...p,
                voiceUriByLang: { ...p.voiceUriByLang, [p.lang]: e.target.value },
              }))
            }
            className="w-full rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 text-sm"
          >
            <option value="">Browser Default ({prefs.lang})</option>
            {filteredVoices.map((v) => (
              <option key={v.voiceURI} value={v.voiceURI}>
                {v.name} ({v.lang})
              </option>
            ))}
          </select>
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <div className="flex justify-between text-sm font-medium text-slate-700 mb-1">
              <span>Pitch</span>
              <span>{prefs.pitch.toFixed(2)}x</span>
            </div>
            <input
              type="range"
              min="0.6"
              max="1.4"
              step="0.05"
              value={prefs.pitch}
              onChange={(e) => setPrefs((p) => ({ ...p, pitch: parseFloat(e.target.value) }))}
              className="w-full accent-teal-700"
            />
          </div>
          <div>
            <div className="flex justify-between text-sm font-medium text-slate-700 mb-1">
              <span>Speech Speed</span>
              <span>{prefs.rate.toFixed(2)}x</span>
            </div>
            <input
              type="range"
              min="0.6"
              max="1.4"
              step="0.05"
              value={prefs.rate}
              onChange={(e) => setPrefs((p) => ({ ...p, rate: parseFloat(e.target.value) }))}
              className="w-full accent-teal-700"
            />
          </div>
        </div>
      </Card>

      <Card className="space-y-4">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h3 className="font-bold text-slate-900">Advanced: Name Pronunciation</h3>
            <p className="text-xs text-slate-500">How should Semmozhi say her name?</p>
          </div>
          <Badge tone={prefs.useTamilForName && hasTamilVoice ? 'teal' : 'amber'}>
            Source: {nameSourceLabel}
          </Badge>
        </div>

        <label className="flex items-center justify-between gap-4 cursor-pointer">
          <span className="text-sm font-medium text-slate-800">Use Tamil voice for the name</span>
          <input
            type="checkbox"
            checked={prefs.useTamilForName}
            onChange={(e) => setPrefs((p) => ({ ...p, useTamilForName: e.target.checked }))}
            className="w-5 h-5 accent-teal-700"
          />
        </label>

        <div className="flex flex-col sm:flex-row gap-3">
          <div className="flex-1">
            <Input
              placeholder="Fallback respelling (e.g. Sem-moh-zhee)"
              value={prefs.respelling}
              onChange={(e) => setPrefs((p) => ({ ...p, respelling: e.target.value }))}
            />
          </div>
          <Button
            icon={<Play className="w-4 h-4" />}
            onClick={() => speakSample("Vanakkam! I'm Semmozhi, your travel companion.")}
          >
            Test Pronunciation
          </Button>
        </div>
      </Card>
    </div>
  )
}

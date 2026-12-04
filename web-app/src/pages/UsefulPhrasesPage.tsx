import { useEffect, useMemo, useState } from 'react'
import { Volume2 } from 'lucide-react'
import { Badge, Button, Card, Skeleton } from '../components/ui'
import { extractApiError } from '../services/apiClient'
import { contentService } from '../services/contentService'
import { useToast } from '../store/ToastContext'
import type { UsefulPhrase } from '../types/api'

export default function UsefulPhrasesPage() {
  const { showToast } = useToast()
  const [phrases, setPhrases] = useState<UsefulPhrase[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [lang, setLang] = useState<'All' | 'Tamil' | 'Hindi' | 'English'>('All')

  useEffect(() => {
    let active = true
    contentService
      .getUsefulPhrases()
      .then((list) => {
        if (active) setPhrases(list)
      })
      .catch((err) => {
        if (active) setError(extractApiError(err, 'Failed to load useful phrases.'))
      })
      .finally(() => {
        if (active) setLoading(false)
      })
    return () => {
      active = false
    }
  }, [])

  const filtered = useMemo(() => {
    if (lang === 'All') return phrases
    return phrases.filter((p) => p.language.toLowerCase() === lang.toLowerCase())
  }, [phrases, lang])

  const speak = (phrase: UsefulPhrase) => {
    if (!('speechSynthesis' in window)) {
      showToast('Browser speech synthesis is not supported.', 'error')
      return
    }
    window.speechSynthesis.cancel()
    const utter = new SpeechSynthesisUtterance(phrase.phrase)
    const l = phrase.language.toLowerCase()
    utter.lang = l.startsWith('ta') ? 'ta-IN' : l.startsWith('hi') ? 'hi-IN' : 'en-IN'
    utter.rate = 0.95
    window.speechSynthesis.speak(utter)
  }

  return (
    <div className="space-y-6">
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-slate-900">Useful Phrases</h1>
          <p className="text-sm text-slate-600">Tap Speak to hear Tamil, Hindi &amp; English travel phrases</p>
        </div>
        <div className="inline-flex rounded-xl bg-slate-200/70 p-1 gap-1 self-start">
          {(['All', 'Tamil', 'Hindi', 'English'] as const).map((tab) => (
            <button
              key={tab}
              onClick={() => setLang(tab)}
              className={`px-3.5 py-1.5 rounded-lg text-xs font-semibold transition cursor-pointer ${
                lang === tab ? 'bg-teal-700 text-white shadow-xs' : 'text-slate-700 hover:bg-white/60'
              }`}
            >
              {tab}
            </button>
          ))}
        </div>
      </div>

      {error && (
        <div className="rounded-xl bg-red-50 border border-red-200 px-4 py-3 text-sm text-red-700">
          {error}
        </div>
      )}

      {loading ? (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {Array.from({ length: 6 }).map((_, i) => (
            <Skeleton key={i} className="h-24 rounded-2xl" />
          ))}
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {filtered.map((p) => (
            <Card key={p.id} className="flex items-center justify-between gap-4">
              <div className="space-y-1 min-w-0">
                <div className="flex items-center gap-2">
                  <Badge tone="teal">{p.language}</Badge>
                  <Badge tone="slate">{p.category}</Badge>
                </div>
                <div className="font-bold text-slate-900 text-base pt-1">{p.phrase}</div>
                <div className="text-xs text-slate-500">{p.meaning}</div>
              </div>
              <Button variant="secondary" icon={<Volume2 className="w-4 h-4" />} onClick={() => speak(p)}>
                Speak
              </Button>
            </Card>
          ))}
        </div>
      )}
    </div>
  )
}

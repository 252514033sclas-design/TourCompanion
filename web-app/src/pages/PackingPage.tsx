import React, { useEffect, useState } from 'react'
import { CheckSquare, Plus, RotateCcw, Square, Trash2, Umbrella } from 'lucide-react'
import { Button, Card, Input } from '../components/ui'
import { useImdWeather } from '../components/WeatherWidget'

interface PackingItem {
  id: string
  label: string
  checked: boolean
}

const DEFAULT_ITEMS: PackingItem[] = [
  { id: '1', label: 'Passport / Government Photo ID + backup copy', checked: false },
  { id: '2', label: 'Light breathable cotton clothes (Chennai humid weather)', checked: false },
  { id: '3', label: 'Sunscreen, sunglasses & cap/hat', checked: false },
  { id: '4', label: 'Reusable water bottle & ORS packets', checked: false },
  { id: '5', label: 'Phone charger, power bank & Type C/D/M adapter', checked: false },
  { id: '6', label: 'Comfortable walking footwear for beaches & temples', checked: false },
  { id: '7', label: 'Cash (small INR notes) + UPI / cards', checked: false },
  { id: '8', label: 'Personal medicines & basic first-aid kit', checked: false },
]

const STORAGE_KEY = 'tc_packing_list'

export default function PackingPage() {
  const [items, setItems] = useState<PackingItem[]>(() => {
    try {
      const saved = localStorage.getItem(STORAGE_KEY)
      return saved ? (JSON.parse(saved) as PackingItem[]) : DEFAULT_ITEMS
    } catch {
      return DEFAULT_ITEMS
    }
  })
  const { data: weather } = useImdWeather()
  const [newItem, setNewItem] = useState('')

  useEffect(() => {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(items))
  }, [items])

  const checkedCount = items.filter((i) => i.checked).length
  const pct = items.length > 0 ? Math.round((checkedCount / items.length) * 100) : 0

  const addItem = (e: React.FormEvent) => {
    e.preventDefault()
    const trimmed = newItem.trim()
    if (!trimmed) return
    setItems((prev) => [...prev, { id: String(Date.now()), label: trimmed, checked: false }])
    setNewItem('')
  }

  const toggle = (id: string) =>
    setItems((prev) => prev.map((it) => (it.id === id ? { ...it, checked: !it.checked } : it)))

  const remove = (id: string) => setItems((prev) => prev.filter((it) => it.id !== id))

  const resetDefaults = () => setItems(DEFAULT_ITEMS)

  const hasRainGear = items.some((i) => /umbrella|raincoat/i.test(i.label))
  const addRainGear = () => {
    if (!hasRainGear) {
      setItems((prev) => [{ id: String(Date.now()), label: 'Umbrella / Raincoat (IMD weather rule)', checked: false }, ...prev])
    }
  }

  return (
    <div className="space-y-6 max-w-3xl">
      {weather?.primary && (
        <Card className="border-teal-200 bg-teal-50/50 flex flex-wrap items-center justify-between gap-3">
          <div className="flex items-start gap-2.5 text-sm text-slate-800">
            <Umbrella className="w-4 h-4 text-teal-700 shrink-0 mt-0.5" />
            <div>
              <div className="font-semibold">IMD Packing Rule</div>
              <div className="text-xs text-slate-600">{weather.packing_suggestion}</div>
              <div className="text-[11px] text-slate-500 mt-0.5">
                Updated {weather.updated_display || weather.updated_at} - Source: {weather.source_name}
              </div>
            </div>
          </div>
          {weather.umbrella_advisory && !hasRainGear && (
            <Button type="button" onClick={addRainGear}>
              Add Umbrella / Raincoat
            </Button>
          )}
        </Card>
      )}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-slate-900">Packing Checklist</h1>
          <p className="text-sm text-slate-600">
            {checkedCount} of {items.length} items packed ({pct}%)
          </p>
        </div>
        <Button variant="secondary" icon={<RotateCcw className="w-4 h-4" />} onClick={resetDefaults}>
          Reset Defaults
        </Button>
      </div>

      <div className="w-full h-2.5 rounded-full bg-slate-200 overflow-hidden">
        <div className="h-full bg-teal-700 transition-all duration-300" style={{ width: `${pct}%` }} />
      </div>

      <form onSubmit={addItem} className="flex gap-2.5">
        <div className="flex-1">
          <Input
            placeholder="Add custom packing item..."
            value={newItem}
            onChange={(e) => setNewItem(e.target.value)}
          />
        </div>
        <Button type="submit" icon={<Plus className="w-4 h-4" />}>
          Add
        </Button>
      </form>

      <Card className="divide-y divide-slate-100 p-0!">
        {items.map((item) => (
          <div
            key={item.id}
            className="flex items-center justify-between gap-3 px-4 py-3 hover:bg-slate-50 transition"
          >
            <button
              onClick={() => toggle(item.id)}
              className="flex items-center gap-3 text-left flex-1 cursor-pointer"
            >
              {item.checked ? (
                <CheckSquare className="w-5 h-5 text-teal-700 shrink-0" />
              ) : (
                <Square className="w-5 h-5 text-slate-400 shrink-0" />
              )}
              <span className={`text-sm ${item.checked ? 'line-through text-slate-400' : 'text-slate-800'}`}>
                {item.label}
              </span>
            </button>
            <button
              onClick={() => remove(item.id)}
              className="p-1.5 text-slate-400 hover:text-red-600 cursor-pointer"
              aria-label="Remove item"
            >
              <Trash2 className="w-4 h-4" />
            </button>
          </div>
        ))}
      </Card>
    </div>
  )
}

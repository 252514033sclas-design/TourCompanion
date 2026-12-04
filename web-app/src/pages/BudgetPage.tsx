import { useEffect, useState } from 'react'
import { RotateCcw, Wallet } from 'lucide-react'
import { Button, Card, Input } from '../components/ui'

interface BudgetState {
  days: number
  stayPerDay: number
  foodPerDay: number
  transitPerDay: number
  ticketsTotal: number
}

const DEFAULT_BUDGET: BudgetState = {
  days: 3,
  stayPerDay: 1800,
  foodPerDay: 600,
  transitPerDay: 150,
  ticketsTotal: 500,
}

const STORAGE_KEY = 'tc_budget_calc'

export default function BudgetPage() {
  const [state, setState] = useState<BudgetState>(() => {
    try {
      const saved = localStorage.getItem(STORAGE_KEY)
      return saved ? (JSON.parse(saved) as BudgetState) : DEFAULT_BUDGET
    } catch {
      return DEFAULT_BUDGET
    }
  })

  useEffect(() => {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(state))
  }, [state])

  const updateNum = (key: keyof BudgetState, val: string) => {
    const n = Math.max(0, Number(val) || 0)
    setState((prev) => ({ ...prev, [key]: n }))
  }

  const dailyTotal = state.stayPerDay + state.foodPerDay + state.transitPerDay
  const grandTotal = state.days * dailyTotal + state.ticketsTotal

  return (
    <div className="space-y-6 max-w-3xl">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-slate-900">Budget Calculator</h1>
          <p className="text-sm text-slate-600">Estimate your Chennai trip expenses in INR (&#8377;)</p>
        </div>
        <Button variant="secondary" icon={<RotateCcw className="w-4 h-4" />} onClick={() => setState(DEFAULT_BUDGET)}>
          Reset
        </Button>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <Card className="bg-teal-700! text-white! border-teal-700!">
          <div className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-teal-100">
            <Wallet className="w-4 h-4" /> Estimated Total
          </div>
          <div className="text-3xl font-bold mt-2">&#8377;{grandTotal.toLocaleString('en-IN')}</div>
          <div className="text-xs text-teal-100 mt-1">For {state.days} day(s) in Chennai</div>
        </Card>
        <Card>
          <div className="text-xs font-semibold uppercase tracking-wide text-slate-500">Daily Recurring Cost</div>
          <div className="text-3xl font-bold text-slate-900 mt-2">&#8377;{dailyTotal.toLocaleString('en-IN')}</div>
          <div className="text-xs text-slate-500 mt-1">Stay + Food + MTC/CMRL transit per day</div>
        </Card>
      </div>

      <Card className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <Input
          id="days"
          type="number"
          min={1}
          label="Trip Duration (Days)"
          value={state.days}
          onChange={(e) => updateNum('days', e.target.value)}
        />
        <Input
          id="stay"
          type="number"
          min={0}
          label="Accommodation / Night (₹)"
          value={state.stayPerDay}
          onChange={(e) => updateNum('stayPerDay', e.target.value)}
        />
        <Input
          id="food"
          type="number"
          min={0}
          label="Food & Drinks / Day (₹)"
          value={state.foodPerDay}
          onChange={(e) => updateNum('foodPerDay', e.target.value)}
        />
        <Input
          id="transit"
          type="number"
          min={0}
          label="MTC Bus & CMRL Metro / Day (₹)"
          value={state.transitPerDay}
          onChange={(e) => updateNum('transitPerDay', e.target.value)}
        />
        <Input
          id="tickets"
          type="number"
          min={0}
          label="Entry Tickets & Misc Total (₹)"
          value={state.ticketsTotal}
          onChange={(e) => updateNum('ticketsTotal', e.target.value)}
        />
      </Card>
    </div>
  )
}

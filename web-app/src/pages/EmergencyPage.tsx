import { ArrowLeft, PhoneCall } from 'lucide-react'
import { useNavigate } from 'react-router-dom'
import { Button, Card } from '../components/ui'
import semmozhiAvatar from '../assets/semmozhi.png'

export default function EmergencyPage() {
  const navigate = useNavigate()

  return (
    <div className="max-w-2xl mx-auto space-y-6">
      <div className="rounded-2xl bg-linear-to-br from-red-600 to-red-700 text-white p-7 text-center space-y-3 shadow-md">
        <img
          src={semmozhiAvatar}
          alt="Semmozhi"
          className="w-16 h-16 rounded-full mx-auto bg-white p-0.5 object-cover"
        />
        <h1 className="text-2xl font-bold">Emergency 112</h1>
        <p className="text-sm text-red-100">Immediate emergency assistance in India (Police, Ambulance &amp; Fire)</p>
      </div>

      <Card className="text-center space-y-4">
        <p className="text-sm font-medium text-slate-800">
          If you are in immediate danger, contact emergency services right away.
        </p>
        <a
          href="tel:112"
          className="inline-flex items-center justify-center gap-2 w-full sm:w-auto px-8 py-3 rounded-xl bg-red-600 hover:bg-red-700 text-white font-bold text-base shadow-sm"
        >
          <PhoneCall className="w-5 h-5" /> Call 112
        </a>
      </Card>

      <Card className="space-y-2.5">
        <h2 className="font-bold text-red-700 text-sm">While you wait</h2>
        <ul className="list-disc pl-5 text-sm text-slate-700 space-y-1.5">
          <li>Stay calm and move to a safe, well-lit, busy public place if you can.</li>
          <li>Tell the operator where you are (nearby landmark, bus stop, or metro station) and what happened.</li>
          <li>Stay on the line until emergency assistance arrives.</li>
        </ul>
      </Card>

      <Button variant="secondary" icon={<ArrowLeft className="w-4 h-4" />} onClick={() => navigate(-1)}>
        Back
      </Button>
    </div>
  )
}

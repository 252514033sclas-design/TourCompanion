import { useEffect } from 'react'
import { LogOut, Mic, ShieldAlert, User as UserIcon } from 'lucide-react'
import { useNavigate } from 'react-router-dom'
import { Badge, Button, Card } from '../components/ui'
import { useAuth } from '../store/AuthContext'
import semmozhiAvatar from '../assets/semmozhi.png'

export default function ProfilePage() {
  const { user, refreshProfile, logout } = useAuth()
  const navigate = useNavigate()

  useEffect(() => {
    refreshProfile().catch(() => {})
  }, [refreshProfile])

  return (
    <div className="space-y-6 max-w-2xl">
      <h1 className="text-2xl font-bold text-slate-900">Profile &amp; Settings</h1>

      <Card className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div className="flex items-center gap-4">
          <img
            src={semmozhiAvatar}
            alt="Profile"
            className="w-16 h-16 rounded-full bg-teal-50 border border-teal-200 object-cover"
          />
          <div>
            <div className="flex items-center gap-2">
              <h2 className="text-lg font-bold text-slate-900">{user?.name || 'Traveller'}</h2>
              <Badge tone="teal">{user?.language || 'English'}</Badge>
            </div>
            <p className="text-sm text-slate-600">{user?.email}</p>
            {user?.created_at && (
              <p className="text-xs text-slate-400 mt-0.5">Joined: {user.created_at}</p>
            )}
          </div>
        </div>
        <Button
          variant="secondary"
          icon={<LogOut className="w-4 h-4" />}
          onClick={() => {
            logout()
            navigate('/login', { replace: true })
          }}
        >
          Sign Out
        </Button>
      </Card>

      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <Card onClick={() => navigate('/voice-lab')} className="flex items-center gap-3">
          <div className="p-2.5 rounded-xl bg-teal-50 text-teal-700">
            <Mic className="w-5 h-5" />
          </div>
          <div>
            <div className="font-semibold text-sm text-slate-900">Voice Lab</div>
            <div className="text-xs text-slate-500">Pitch, speed &amp; Tamil name pronunciation</div>
          </div>
        </Card>

        <Card onClick={() => navigate('/safety')} className="flex items-center gap-3">
          <div className="p-2.5 rounded-xl bg-red-50 text-red-600">
            <ShieldAlert className="w-5 h-5" />
          </div>
          <div>
            <div className="font-semibold text-sm text-slate-900">Safety &amp; Helplines</div>
            <div className="text-xs text-slate-500">MySQL check-in &amp; emergency contact</div>
          </div>
        </Card>
      </div>

      <Card className="flex items-start gap-3 text-sm text-slate-600">
        <UserIcon className="w-4 h-4 text-teal-700 mt-0.5 shrink-0" />
        <div>
          Your account is synced directly with the shared TourCompanion MySQL database (user ID{' '}
          <span className="font-semibold text-slate-900">#{user?.id}</span>), so you can sign in on both Android and Web.
        </div>
      </Card>
    </div>
  )
}

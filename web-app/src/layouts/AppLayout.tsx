import { useState } from 'react'
import { NavLink, Outlet, useNavigate } from 'react-router-dom'
import {
  Compass,
  Home,
  MessageSquare,
  ShieldAlert,
  Languages,
  User,
  Mic,
  Luggage,
  Wallet,
  Lightbulb,
  Menu,
  X,
  PhoneCall,
  LogOut,
  Settings,
} from 'lucide-react'
import semmozhiAvatar from '../assets/semmozhi.png'
import { useAuth } from '../store/AuthContext'

const navItems = [
  { to: '/', label: 'Home', icon: Home },
  { to: '/chat', label: 'Ask Semmozhi', icon: MessageSquare },
  { to: '/explore', label: 'Explore (56)', icon: Compass },
  { to: '/tips', label: 'Travel Tips', icon: Lightbulb },
  { to: '/phrases', label: 'Useful Phrases', icon: Languages },
  { to: '/packing', label: 'Packing List', icon: Luggage },
  { to: '/budget', label: 'Budget', icon: Wallet },
  { to: '/voice-lab', label: 'Voice Lab', icon: Mic },
  { to: '/safety', label: 'Safety & 112', icon: ShieldAlert },
  { to: '/profile', label: 'Profile', icon: User },
  { to: '/settings', label: 'Settings', icon: Settings },
]

export default function AppLayout() {
  const [mobileOpen, setMobileOpen] = useState(false)
  const navigate = useNavigate()
  const { user, logout } = useAuth()

  const handleLogout = () => {
    logout()
    navigate('/login', { replace: true })
  }

  return (
    <div className="min-h-screen bg-slate-50 text-slate-900 flex flex-col lg:flex-row">
      {/* Desktop Sidebar */}
      <aside className="hidden lg:flex lg:w-64 lg:flex-col lg:fixed lg:inset-y-0 bg-white border-r border-slate-200">
        <div
          onClick={() => navigate('/')}
          className="flex items-center gap-3 px-5 py-4 border-b border-slate-100 cursor-pointer"
        >
          <img
            src={semmozhiAvatar}
            alt="Semmozhi"
            className="w-10 h-10 rounded-full object-cover border border-teal-200 bg-teal-50"
          />
          <div>
            <div className="font-bold text-slate-900 leading-tight">TourCompanion</div>
            <div className="text-xs text-teal-700 font-medium">Semmozhi &bull; Chennai</div>
          </div>
        </div>

        <nav className="flex-1 overflow-y-auto px-3 py-4 space-y-1">
          {navItems.map(({ to, label, icon: Icon }) => (
            <NavLink
              key={to}
              to={to}
              end={to === '/'}
              className={({ isActive }) =>
                `flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-sm font-medium transition ${
                  isActive
                    ? 'bg-teal-700 text-white shadow-xs'
                    : 'text-slate-600 hover:bg-slate-100 hover:text-slate-900'
                }`
              }
            >
              <Icon className="w-4 h-4 shrink-0" />
              <span>{label}</span>
            </NavLink>
          ))}
        </nav>

        <div className="p-3 border-t border-slate-100 space-y-2">
          {user && (
            <div className="px-2 py-1 text-xs text-slate-500 truncate">
              Signed in as <span className="font-semibold text-slate-800">{user.name}</span>
            </div>
          )}
          <button
            onClick={() => navigate('/emergency')}
            className="w-full flex items-center justify-center gap-2 rounded-xl bg-red-600 hover:bg-red-700 text-white py-2.5 px-3 text-sm font-semibold transition cursor-pointer"
          >
            <PhoneCall className="w-4 h-4" />
            Emergency 112
          </button>
          <button
            onClick={handleLogout}
            className="w-full flex items-center justify-center gap-2 rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 py-2 px-3 text-sm font-medium transition cursor-pointer"
          >
            <LogOut className="w-4 h-4" />
            Sign Out
          </button>
        </div>
      </aside>

      {/* Mobile & Tablet Topbar */}
      <header className="lg:hidden sticky top-0 z-40 bg-teal-700 text-white px-4 py-3 flex items-center justify-between shadow-sm">
        <div onClick={() => navigate('/')} className="flex items-center gap-2.5 cursor-pointer">
          <img src={semmozhiAvatar} alt="Semmozhi" className="w-9 h-9 rounded-full bg-white object-cover" />
          <div>
            <div className="font-bold text-sm leading-tight">TourCompanion</div>
            <div className="text-[11px] text-teal-100">Semmozhi &bull; Chennai</div>
          </div>
        </div>
        <div className="flex items-center gap-2">
          <button
            onClick={() => navigate('/emergency')}
            className="rounded-lg bg-red-600 px-2.5 py-1.5 text-xs font-bold text-white cursor-pointer"
          >
            SOS 112
          </button>
          <button
            onClick={() => setMobileOpen(!mobileOpen)}
            className="p-2 rounded-lg bg-white/15 hover:bg-white/25 cursor-pointer"
            aria-label="Toggle navigation"
          >
            {mobileOpen ? <X className="w-5 h-5" /> : <Menu className="w-5 h-5" />}
          </button>
        </div>
      </header>

      {/* Mobile Drawer */}
      {mobileOpen && (
        <div className="lg:hidden fixed inset-0 z-30 bg-slate-900/40" onClick={() => setMobileOpen(false)}>
          <div
            className="w-72 bg-white h-full p-4 pb-24 space-y-1 shadow-xl overflow-y-auto"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="font-bold text-slate-900 px-2 pb-3 border-b border-slate-100 mb-2">
              Navigation
            </div>
            {navItems.map(({ to, label, icon: Icon }) => (
              <NavLink
                key={to}
                to={to}
                end={to === '/'}
                onClick={() => setMobileOpen(false)}
                className={({ isActive }) =>
                  `flex items-center gap-3 px-3.5 py-2.5 rounded-xl text-sm font-medium ${
                    isActive ? 'bg-teal-700 text-white' : 'text-slate-700 hover:bg-slate-100'
                  }`
                }
              >
                <Icon className="w-4 h-4" />
                <span>{label}</span>
              </NavLink>
            ))}
            <div className="pt-3 mt-3 border-t border-slate-100 space-y-2">
              {user && (
                <div className="px-2 text-xs text-slate-500 truncate">
                  Signed in as <span className="font-semibold text-slate-800">{user.name}</span>
                </div>
              )}
              <button
                onClick={() => {
                  setMobileOpen(false)
                  handleLogout()
                }}
                className="w-full flex items-center justify-center gap-2 rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 py-2 px-3 text-sm font-medium cursor-pointer"
              >
                <LogOut className="w-4 h-4" />
                Sign Out
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Main Content Area */}
      <div className="flex-1 lg:pl-64 flex flex-col min-h-screen">
        <main className="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-6 pb-24 lg:pb-8">
          <Outlet />
        </main>
      </div>

      {/* Mobile Bottom Nav */}
      <nav className="lg:hidden fixed bottom-0 inset-x-0 z-30 bg-white border-t border-slate-200 grid grid-cols-4 py-1.5">
        {[
          { to: '/', label: 'Home', icon: Home },
          { to: '/chat', label: 'Semmozhi', icon: MessageSquare },
          { to: '/explore', label: 'Explore', icon: Compass },
          { to: '/safety', label: 'Safety', icon: ShieldAlert },
        ].map(({ to, label, icon: Icon }) => (
          <NavLink
            key={to}
            to={to}
            end={to === '/'}
            className={({ isActive }) =>
              `flex flex-col items-center justify-center py-1 text-[11px] font-medium ${
                isActive ? 'text-teal-700' : 'text-slate-500'
              }`
            }
          >
            <Icon className="w-5 h-5 mb-0.5" />
            <span>{label}</span>
          </NavLink>
        ))}
      </nav>
    </div>
  )
}

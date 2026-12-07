import React, { useState } from 'react'
import { Link, Navigate, useLocation, useNavigate } from 'react-router-dom'
import { Eye, EyeOff, LogIn } from 'lucide-react'
import axios from 'axios'
import AuthShell, { type AuthLang } from '../components/AuthShell'
import { Button, Input } from '../components/ui'
import { extractApiError } from '../services/apiClient'
import { useAuth } from '../store/AuthContext'
import { useToast } from '../store/ToastContext'

const LOGIN_I18N: Record<
  AuthLang,
  {
    welcomeLine: string
    title: string
    subtitle: string
    emailLabel: string
    emailPlaceholder: string
    passwordLabel: string
    passwordPlaceholder: string
    showPassword: string
    hidePassword: string
    rememberMe: string
    forgotPassword: string
    forgotHelp: string
    signIn: string
    noAccount: string
    createOne: string
    emergencyPrompt: string
    emergencyCta: string
    errorEmpty: string
    errorInvalidEmail: string
    errorServerUnreachable: string
  }
> = {
  en: {
    welcomeLine: 'வணக்கம்! • Welcome to Chennai',
    title: 'Welcome back',
    subtitle: 'Sign in with your TourCompanion account',
    emailLabel: 'Email',
    emailPlaceholder: 'you@example.com',
    passwordLabel: 'Password',
    passwordPlaceholder: 'Enter your password',
    showPassword: 'Show password',
    hidePassword: 'Hide password',
    rememberMe: 'Remember me',
    forgotPassword: 'Forgot password?',
    forgotHelp: 'Password resets are not self-service in this local/demo build. Please create a new account or contact your TourCompanion administrator.',
    signIn: 'Sign In',
    noAccount: "Don't have an account?",
    createOne: 'Create one',
    emergencyPrompt: 'Emergency?',
    emergencyCta: 'Call 112',
    errorEmpty: 'Email and password are required.',
    errorInvalidEmail: 'Please enter a valid email address.',
    errorServerUnreachable: 'Cannot reach the server. Make sure the backend is running on the same network.',
  },
  ta: {
    welcomeLine: 'வணக்கம்! • சென்னைக்கு வரவேற்கிறோம்',
    title: 'மீண்டும் வருக',
    subtitle: 'உங்கள் TourCompanion கணக்கில் உள்நுழையவும்',
    emailLabel: 'மின்னஞ்சல்',
    emailPlaceholder: 'you@example.com',
    passwordLabel: 'கடவுச்சொல்',
    passwordPlaceholder: 'உங்கள் கடவுச்சொல்லை உள்ளிடவும்',
    showPassword: 'கடவுச்சொல்லைக் காட்டு',
    hidePassword: 'கடவுச்சொல்லை மறை',
    rememberMe: 'என்னை நினைவில் கொள்',
    forgotPassword: 'கடவுச்சொல் மறந்ததா?',
    forgotHelp: 'இந்த உள்ளூர் பதிப்பில் கடவுச்சொல் மீட்டமைப்பு இல்லை. புதிய கணக்கை உருவாக்கவும் அல்லது நிர்வாகியை தொடர்பு கொள்ளவும்.',
    signIn: 'உள்நுழைக',
    noAccount: 'கணக்கு இல்லையா?',
    createOne: 'புதிய கணக்கு',
    emergencyPrompt: 'அவசரமா?',
    emergencyCta: '112 அழைக்கவும்',
    errorEmpty: 'மின்னஞ்சல் மற்றும் கடவுச்சொல் தேவை.',
    errorInvalidEmail: 'சரியான மின்னஞ்சல் முகவரியை உள்ளிடவும்.',
    errorServerUnreachable: 'Cannot reach the server. Make sure the backend is running on the same network.',
  },
  hi: {
    welcomeLine: 'வணக்கம்! • चेन्नई में आपका स्वागत है',
    title: 'वापसी पर स्वागत है',
    subtitle: 'अपने TourCompanion खाते से साइन इन करें',
    emailLabel: 'ईमेल',
    emailPlaceholder: 'you@example.com',
    passwordLabel: 'पासवर्ड',
    passwordPlaceholder: 'अपना पासवर्ड दर्ज करें',
    showPassword: 'पासवर्ड दिखाएँ',
    hidePassword: 'पासवर्ड छिपाएँ',
    rememberMe: 'मुझे याद रखें',
    forgotPassword: 'पासवर्ड भूल गए?',
    forgotHelp: 'इस स्थानीय बिल्ड में पासवर्ड रीसेट उपलब्ध नहीं है। कृपया नया खाता बनाएँ या व्यवस्थापक से संपर्क करें।',
    signIn: 'साइन इन करें',
    noAccount: 'खाता नहीं है?',
    createOne: 'नया खाता बनाएँ',
    emergencyPrompt: 'आपातकाल?',
    emergencyCta: '112 पर कॉल करें',
    errorEmpty: 'ईमेल और पासवर्ड आवश्यक हैं।',
    errorInvalidEmail: 'कृपया एक मान्य ईमेल पता दर्ज करें।',
    errorServerUnreachable: 'Cannot reach the server. Make sure the backend is running on the same network.',
  },
}

function getInitialLang(): AuthLang {
  const saved = localStorage.getItem('tc_language')
  return saved === 'ta' || saved === 'hi' ? saved : 'en'
}

export default function LoginPage() {
  const { login, isAuthenticated, isLoading } = useAuth()
  const { showToast } = useToast()
  const navigate = useNavigate()
  const location = useLocation()
  const from = (location.state as { from?: { pathname: string } } | null)?.from?.pathname || '/'

  const [lang, setLang] = useState<AuthLang>(getInitialLang)
  const [email, setEmail] = useState(() => localStorage.getItem('tc_remember_email') || '')
  const [password, setPassword] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const [rememberMe, setRememberMe] = useState(() => Boolean(localStorage.getItem('tc_remember_email')))
  const [showForgotHelp, setShowForgotHelp] = useState(false)
  const [error, setError] = useState('')

  const t = LOGIN_I18N[lang]

  if (isAuthenticated) {
    return <Navigate to={from} replace />
  }

  const handleLangChange = (next: AuthLang) => {
    setLang(next)
    localStorage.setItem('tc_language', next)
  }

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    setError('')
    const trimmedEmail = email.trim()
    if (!trimmedEmail || !password) {
      setError(t.errorEmpty)
      return
    }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(trimmedEmail)) {
      setError(t.errorInvalidEmail)
      return
    }

    try {
      await login(trimmedEmail, password)
      if (rememberMe) {
        localStorage.setItem('tc_remember_email', trimmedEmail)
      } else {
        localStorage.removeItem('tc_remember_email')
      }
      showToast('Vanakkam! Signed in successfully.', 'success')
      navigate(from, { replace: true })
    } catch (err) {
      if (axios.isAxiosError(err) && !err.response) {
        setError(t.errorServerUnreachable)
      } else {
        setError(extractApiError(err, 'Unable to sign in.'))
      }
    }
  }

  return (
    <AuthShell
      title={t.title}
      subtitle={t.subtitle}
      welcomeText={t.welcomeLine}
      lang={lang}
      onLangChange={handleLangChange}
      emergencyPrompt={t.emergencyPrompt}
      emergencyCta={t.emergencyCta}
    >
      <form onSubmit={handleSubmit} noValidate className="space-y-4">
        <Input
          id="email"
          type="email"
          label={t.emailLabel}
          placeholder={t.emailPlaceholder}
          value={email}
          onChange={(e) => setEmail(e.target.value)}
          autoComplete="email"
        />

        <div className="space-y-1.5">
          <label htmlFor="password" className="block text-sm font-medium text-slate-700">
            {t.passwordLabel}
          </label>
          <div className="relative">
            <input
              id="password"
              type={showPassword ? 'text' : 'password'}
              placeholder={t.passwordPlaceholder}
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              autoComplete="current-password"
              className="w-full rounded-xl border border-slate-200 bg-white px-3.5 py-2.5 pr-11 text-sm text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-teal-600/30 focus:border-teal-600 transition"
            />
            <button
              type="button"
              onClick={() => setShowPassword((prev) => !prev)}
              aria-label={showPassword ? t.hidePassword : t.showPassword}
              aria-pressed={showPassword}
              className="absolute right-2.5 top-1/2 -translate-y-1/2 p-1.5 rounded-lg text-slate-500 hover:text-slate-800 hover:bg-slate-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600"
            >
              {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
            </button>
          </div>
        </div>

        <div className="flex items-center justify-between gap-2 text-sm">
          <label htmlFor="remember-me" className="inline-flex items-center gap-2 text-slate-700 cursor-pointer select-none">
            <input
              id="remember-me"
              type="checkbox"
              checked={rememberMe}
              onChange={(e) => setRememberMe(e.target.checked)}
              className="h-4 w-4 rounded border-slate-300 text-teal-700 focus:ring-teal-600"
            />
            <span>{t.rememberMe}</span>
          </label>

          <button
            type="button"
            onClick={() => setShowForgotHelp((prev) => !prev)}
            className="font-medium text-teal-700 hover:text-teal-800 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 rounded"
          >
            {t.forgotPassword}
          </button>
        </div>

        {showForgotHelp && (
          <div
            role="note"
            className="rounded-xl bg-teal-50 border border-teal-200 px-3.5 py-2.5 text-xs text-teal-900"
          >
            {t.forgotHelp}
          </div>
        )}

        {error && (
          <div
            role="alert"
            aria-live="assertive"
            className="rounded-xl bg-red-50 border border-red-200 px-3.5 py-2.5 text-sm text-red-700"
          >
            {error}
          </div>
        )}

        <Button
          type="submit"
          loading={isLoading}
          disabled={isLoading}
          icon={<LogIn className="w-4 h-4" />}
          className="w-full"
        >
          {t.signIn}
        </Button>
      </form>

      <p className="text-center text-sm text-slate-600">
        {t.noAccount}{' '}
        <Link
          to="/register"
          className="font-semibold text-teal-700 hover:text-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-600 rounded"
        >
          {t.createOne}
        </Link>
      </p>
    </AuthShell>
  )
}

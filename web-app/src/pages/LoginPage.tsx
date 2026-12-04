import React, { useState } from 'react'
import { Link, Navigate, useLocation, useNavigate } from 'react-router-dom'
import { LogIn } from 'lucide-react'
import { Button, Card, Input } from '../components/ui'
import { extractApiError } from '../services/apiClient'
import { useAuth } from '../store/AuthContext'
import { useToast } from '../store/ToastContext'
import semmozhiAvatar from '../assets/semmozhi.png'

export default function LoginPage() {
  const { login, isAuthenticated, isLoading } = useAuth()
  const { showToast } = useToast()
  const navigate = useNavigate()
  const location = useLocation()
  const from = (location.state as { from?: { pathname: string } } | null)?.from?.pathname || '/'

  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [error, setError] = useState('')

  if (isAuthenticated) {
    return <Navigate to={from} replace />
  }

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    setError('')
    const trimmedEmail = email.trim()
    if (!trimmedEmail || !password) {
      setError('Email and password are required.')
      return
    }
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(trimmedEmail)) {
      setError('Please enter a valid email address.')
      return
    }

    try {
      await login(trimmedEmail, password)
      showToast('Vanakkam! Signed in successfully.', 'success')
      navigate(from, { replace: true })
    } catch (err) {
      setError(extractApiError(err, 'Unable to sign in.'))
    }
  }

  return (
    <div className="min-h-screen bg-slate-50 flex items-center justify-center p-4">
      <Card className="w-full max-w-md p-7 space-y-6">
        <div className="text-center space-y-2">
          <img
            src={semmozhiAvatar}
            alt="Semmozhi"
            className="w-16 h-16 rounded-full mx-auto border-2 border-teal-200 bg-teal-50 object-cover"
          />
          <h1 className="text-2xl font-bold text-slate-900">Welcome back</h1>
          <p className="text-sm text-slate-600">Sign in with your TourCompanion account</p>
        </div>

        <form onSubmit={handleSubmit} className="space-y-4">
          <Input
            id="email"
            type="email"
            label="Email"
            placeholder="you@example.com"
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            autoComplete="email"
          />
          <Input
            id="password"
            type="password"
            label="Password"
            placeholder="Enter your password"
            value={password}
            onChange={(e) => setPassword(e.target.value)}
            autoComplete="current-password"
          />

          {error && (
            <div className="rounded-xl bg-red-50 border border-red-200 px-3.5 py-2.5 text-sm text-red-700">
              {error}
            </div>
          )}

          <Button type="submit" loading={isLoading} icon={<LogIn className="w-4 h-4" />} className="w-full">
            Sign In
          </Button>
        </form>

        <p className="text-center text-sm text-slate-600">
          Don&apos;t have an account?{' '}
          <Link to="/register" className="font-semibold text-teal-700 hover:text-teal-800">
            Create one
          </Link>
        </p>
      </Card>
    </div>
  )
}

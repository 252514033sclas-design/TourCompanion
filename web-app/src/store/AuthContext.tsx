import React, { createContext, useCallback, useContext, useEffect, useState } from 'react'
import { authService } from '../services/authService'
import type { User } from '../types/api'

interface AuthContextValue {
  user: User | null
  isAuthenticated: boolean
  isLoading: boolean
  login: (email: string, password: string) => Promise<void>
  register: (name: string, email: string, password: string) => Promise<void>
  refreshProfile: () => Promise<void>
  logout: () => void
}

const AuthContext = createContext<AuthContextValue | null>(null)
const STORAGE_KEY = 'tc_user'

export function AuthProvider({ children }: { children: React.ReactNode }) {
  const [user, setUser] = useState<User | null>(() => {
    try {
      const raw = localStorage.getItem(STORAGE_KEY)
      return raw ? (JSON.parse(raw) as User) : null
    } catch {
      return null
    }
  })
  const [isLoading, setIsLoading] = useState(false)

  const persistUser = useCallback((u: User | null) => {
    setUser(u)
    if (u) {
      localStorage.setItem(STORAGE_KEY, JSON.stringify(u))
    } else {
      localStorage.removeItem(STORAGE_KEY)
    }
  }, [])

  useEffect(() => {
    const onExpired = () => {
      localStorage.removeItem('tc_token')
      persistUser(null)
    }
    window.addEventListener('tc-session-expired', onExpired)
    return () => window.removeEventListener('tc-session-expired', onExpired)
  }, [persistUser])

  const isOkStatus = (s?: string) => s === 'ok' || s === 'success'

  const login = useCallback(
    async (email: string, password: string) => {
      setIsLoading(true)
      try {
        const res = await authService.login(email, password)
        if (!isOkStatus(res.status) || !res.user) {
          throw new Error(res.message || 'Invalid email or password')
        }
        if (res.token) {
          localStorage.setItem('tc_token', res.token)
        }
        persistUser(res.user)
      } finally {
        setIsLoading(false)
      }
    },
    [persistUser]
  )

  const register = useCallback(
    async (name: string, email: string, password: string) => {
      setIsLoading(true)
      try {
        const res = await authService.register(name, email, password)
        if (!isOkStatus(res.status)) {
          throw new Error(res.message || 'Registration failed')
        }
        if (res.token) {
          localStorage.setItem('tc_token', res.token)
        }
        if (res.user) {
          persistUser(res.user)
        } else if (res.user_id) {
          const prof = await authService.getProfile(res.user_id).catch(() => null)
          persistUser(prof?.user ?? { id: res.user_id, name, email })
        } else {
          throw new Error(res.message || 'Registration failed')
        }
      } finally {
        setIsLoading(false)
      }
    },
    [persistUser]
  )

  const refreshProfile = useCallback(async () => {
    if (!user?.id) return
    const res = await authService.getProfile(user.id)
    if (isOkStatus(res.status) && res.user) {
      persistUser(res.user)
    }
  }, [user?.id, persistUser])

  const logout = useCallback(() => {
    localStorage.removeItem('tc_token')
    persistUser(null)
  }, [persistUser])

  return (
    <AuthContext.Provider
      value={{
        user,
        isAuthenticated: Boolean(user?.id),
        isLoading,
        login,
        register,
        refreshProfile,
        logout,
      }}
    >
      {children}
    </AuthContext.Provider>
  )
}

export function useAuth() {
  const ctx = useContext(AuthContext)
  if (!ctx) throw new Error('useAuth must be used inside AuthProvider')
  return ctx
}
